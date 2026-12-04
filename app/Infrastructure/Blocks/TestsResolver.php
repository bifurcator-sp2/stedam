<?php

namespace App\Infrastructure\Blocks;

use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Application\Learn\Ports\SnapshotReaderInterface;
use App\Domain\Learn\Exceptions\LearnNotFound;
use App\Domain\Learn\ValueObjects\SnapshotHash;
use App\Infrastructure\Grade\StrokesRender;
use App\Models\LearnGrade;

class TestsResolver
{
    public function __construct(
        private readonly StrokesRender $render,
        private readonly LearnRepositoryInterface $learns,
        private readonly SnapshotReaderInterface $snapshots,
    ) {
    }

    public function resolveTestsWithAnswers(LearnGrade $grade): array
    {
        $learn = $grade->learn;
        if ($learn === null) {
            throw new LearnNotFound("Learn {$grade->learn_id} not found");
        }

        return $this->resolveForLearn($learn);
    }

    /**
     * Тот же пайплайн, что и в pregrade, но по Eloquent-модели прохождения:
     * снапшот + тексты заданий (learns.questions) + ответы ученика
     * (learns.answers) → задания, готовые к проверке.
     *
     * @param \App\Models\Learn $learn
     * @return list<array<string, mixed>>
     */
    public function resolveForLearn(\App\Models\Learn $learn): array
    {
        // Без снапшота (старые/битые прохождения) заданий нет — это пустой набор,
        // а не ошибка: метод используют и читающие эндпоинты, не только воркер.
        $rawHash = (string) $learn->lesson_snapshot;
        if (!preg_match('/^[a-f0-9]{64}$/', $rawHash)) {
            return [];
        }
        $hash = new SnapshotHash($rawHash);
        $snapshotJson = $this->snapshots->read($hash);

        //процедурные задания, если они есть в уроке
        //каждый из learn->questions имеет index = order блока + 1 (номер задания в уроке, 1-based)
        $procedureTests = $learn->questions;

        // Один декод на весь пайплайн: дальше всё идёт по ссылке (&$snapshot),
        // без копий массива на каждом шаге — в долгоживущем воркере это
        // иначе даёт 2-3 копии JSON снапшота плюс base64 всех картинок.
        $snapshot = is_array($snapshotJson)
            ? $snapshotJson
            : json_decode((string) $snapshotJson, true);

        if (!is_array($snapshot) || !isset($snapshot['blocks']) || !is_array($snapshot['blocks'])) {
            return [];
        }

        self::fillProcTests($snapshot, $procedureTests);

        //массив объектов с ответами ученика на все задания в уроке
        //естественный порядок ответов строго соответствует порядку блоков в уроке:
        //ответ на позиции i адресует блок с order = i.
        //Берём сырой JSON из Eloquent-модели, чтобы не собирать доменный VO
        //только ради чтения.
        $studentAnswers = $learn->getAttribute('answers');

        $this->fillStudentAnswers($snapshot, $studentAnswers);
        unset($snapshotJson, $procedureTests, $studentAnswers);

        // Задания без ответа получают пустую заготовку штрихов (не null).
        self::fillEmptyStudentAnswers($snapshot);

        return self::extractTestsWithQuestionsEthalonsAndStudentAnswers($snapshot);
    }

    /*
     * Находит в снапшоте процедурные задания по признаку is_proc
     * заполняет ими содержание процедурных заданий из $procedureTests
     *
     * $procedureTests — массив learn->questions: [{index, question, answer, solution, ...}],
     * где index = order блока + 1 (номер задания в уроке, 1-based; та же
     * нумерация, что у answers[].index, см. LearnQuestionsBuilder).
     * В снапшоте генеративный текст proc-узла обнулён ассемблером, поэтому
     * условие задачи и эталон подставляются из $procedureTests.
     *
     * Модифицирует переданный snapshot по ссылке (без копии массива).
     * */
    public static function fillProcTests(&$snapshot, $procedureTests): void
    {
        if (!is_array($snapshot) || !isset($snapshot['blocks']) || !is_array($snapshot['blocks'])) {
            return;
        }

        $byIndex = [];
        foreach ((array) $procedureTests as $item) {
            if (is_array($item) && isset($item['index'])) {
                $byIndex[(int) $item['index']] = $item;
            }
        }

        if ($byIndex === []) {
            return;
        }

        $position = 0;
        foreach ($snapshot['blocks'] as $k => $block) {
            $currentPosition = $position++;
            if (!is_array($block) || empty($block['is_proc'])) {
                continue;
            }

            $order = (int) ($block['order'] ?? $k);
            // index задания 1-based, order блока 0-based. У глобальных заданий
            // order = 0, поэтому их номер берём по позиции в снапшоте (= позиция
            // в Lesson::allBlocksOrdered(), из которой строится QuestionItem::index).
            $procedureTest = $byIndex[$order + 1] ?? $byIndex[$currentPosition + 1] ?? null;
            if ($procedureTest === null) {
                continue;
            }

            $snapshot['blocks'][$k]['settings'] = self::fillBlockSettings(
                is_array($block['settings'] ?? null) ? $block['settings'] : [],
                (string) ($procedureTest['question'] ?? ''),
                self::buildEthalon($procedureTest),
            );
        }
    }

    /*
     * Все задания, которые есть в снапшоте урока, заполняет ответами ученика
     * из $studentAnswers в строгом соответствии с их порядком.
     *
     * $studentAnswers — массив learn->answers: JSON-блоки whiteboard.
     *
     * Ответы на ВСЕ задания (а не только на процедурные) идут в натуральном
     * порядке блоков: ответ на позиции i адресует блок с order = i. Это та же
     * нумерация, что у вопросов (QuestionItem::index = order + 1): элемент с
     * явным index ставится в блок order = index - 1.
     *
     * Модифицирует переданный snapshot по ссылке (без копии массива).
     * */
    public function fillStudentAnswers(&$snapshot, $studentAnswers): void
    {
        if (!is_array($snapshot) || !isset($snapshot['blocks']) || !is_array($snapshot['blocks'])) {
            return;
        }

        if (!(array) $studentAnswers) {
            return;
        }

        // $byIndex — только ответы с явным index (позиция задания в уроке, 1-based)
        $byIndex = [];
        // $positional — ответы без index, в том порядке, в котором пришли (1-based)
        $positional = [];
        foreach (array_values((array) $studentAnswers) as $position => $answer) {
            if (!is_array($answer)) {
                continue;
            }

            // Ответ на whiteboard хранится по-разному: блоком ({strokes: [...],
            // whiteboard_width, ...}), голым списком штрихов или одним штрихом.
            $entry = ['strokes' => self::normalizeStrokeSource($answer)];
            if ($entry['strokes'] === null) {
                continue;
            }

            if (isset($answer['index'])) {
                $byIndex[(int) $answer['index']] = $entry;
            } else {
                $positional[] = $entry;
            }
        }

        // Ответы без index (whiteboard-блоки) адресуют задания по их порядку:
        // ответ на позиции i относится к i-му заданию урока. Задание — это
        // процедурный блок (is_proc) либо блок с формулировкой и эталоном
        // (testLabel + ethalon). Опираться на порядок/позицию среди ВСЕХ
        // блоков нельзя: между заданиями стоят статические блоки (теория с
        // текстом, гляделки и т.п.), а у глобальных заданий из pivot order
        // вообще равен 0, из-за чего позиционные ответы уезжали в статические
        // блоки в начале урока вместо самих заданий.
        $taskPositions = [];
        foreach ($snapshot['blocks'] as $k => $block) {
            if (!self::isAnswerTarget($block)) {
                continue;
            }
            $taskPositions[] = $k;
        }

        $answerIndex = 0;
        foreach ($snapshot['blocks'] as $k => $block) {
            if (!is_array($block)) {
                continue;
            }

            $order = (int) ($block['order'] ?? $k);
            // Явный index адресует задание по order + 1 (его проставляет клиент),
            // позиционный ответ — по порядку заданий в уроке. Сдвигаем курсор
            // позиционных ответов на КАЖДОМ задании, даже если ответ на него
            // пришёл явным index: иначе ответы «съезжают» на предыдущие блоки.
            $answer = $byIndex[$order + 1] ?? null;
            if (($taskPositions[$answerIndex] ?? null) === $k) {
                $answer ??= $positional[$answerIndex] ?? null;
                $answerIndex++;
            }

            if ($answer === null) {
                continue;
            }

            $block['student_answer'] = self::buildStrokeAnswer($answer['strokes']);
            $snapshot['blocks'][$k] = $block;
        }
    }

    /**
     * Задания без ответа ученика заполняет пустой заготовкой штрихов —
     * ровно в том же формате, что и реальный ответ:
     * {strokeBlocks: [], width, height}. Так грейдер и фронт всегда видят
     * одинаковую структуру ответа, а не null.
     *
     * Модифицирует переданный snapshot по ссылке (без копии массива).
     * */
    public static function fillEmptyStudentAnswers(&$snapshot): void
    {
        if (!is_array($snapshot) || !isset($snapshot['blocks']) || !is_array($snapshot['blocks'])) {
            return;
        }

        foreach ($snapshot['blocks'] as $k => $block) {
            if (!is_array($block) || !self::isAnswerTarget($block)) {
                continue;
            }

            if (is_array($block['student_answer'] ?? null)) {
                continue;
            }

            $block['student_answer'] = self::buildStrokeAnswer(null);
            $snapshot['blocks'][$k] = $block;
        }
    }

    /**
     * Собирает student_answer в формате whiteboard-ответа.
     *
     * null — ответа ученика нет (пустые штрихи), иначе блок ответа
     * {strokes, whiteboard_width, whiteboard_height}. В обоих случаях
     * структура результата одинаковая.
     *
     * @param array<string, mixed>|null $source
     * @return array{strokeBlocks: array<mixed>, width: int, height: int}
     */
    private static function buildStrokeAnswer(?array $source): array
    {
        return [
            'strokeBlocks' => is_array($source['strokes'] ?? null) ? $source['strokes'] : [],
            'width'        => (int) ($source['whiteboard_width'] ?? 854),
            'height'       => (int) ($source['whiteboard_height'] ?? 314),
        ];
    }

    /**
     * Приводит ответ на whiteboard к блоку {strokes: [...], whiteboard_width, whiteboard_height}.
     *
     * Поддерживаются три формы: блок whiteboard, плоский список штрихов
     * и один штрих без обёртки. null — если это не ответ на whiteboard.
     *
     * @param mixed $answer
     * @return array<string, mixed>|null
     */
    private static function normalizeStrokeSource($answer): ?array
    {
        if (!is_array($answer)) {
            return null;
        }

        // блок whiteboard
        if (isset($answer['strokes']) && is_array($answer['strokes'])) {
            return $answer;
        }

        // плоский список штрихов
        if (array_is_list($answer) && isset($answer[0]['points']) && is_array($answer[0]['points'])) {
            return ['strokes' => $answer];
        }

        // один штрих без обёртки
        if (isset($answer['points']) && is_array($answer['points'])) {
            return ['strokes' => [$answer]];
        }

        return null;
    }

    /*
     * Забирает из полностью актуализированного снапшта с заданиями и ответами ученика данные для отправки на оценку нейросетью
     *
     * */
    public static function extractTestsWithQuestionsEthalonsAndStudentAnswers($snapshotWithsFilledProcTestsAndStudentAnswers): array
    {
        /* формат элемена списка
         *  [
                'order'=>123, //индекс блока задания в снапшоте урока
                'complexity'=>0.225, // сдлжность задания
                'task'=>'формулировка вопроса задания',
                'solution'=>'идеальное решени с ответом',
                'student_answer'=>'Решение ученика с ответом'
            ]
         * */

        $snapshot = is_array($snapshotWithsFilledProcTestsAndStudentAnswers)
            ? $snapshotWithsFilledProcTestsAndStudentAnswers
            : json_decode((string) $snapshotWithsFilledProcTestsAndStudentAnswers, true);
        if (!is_array($snapshot) || !isset($snapshot['blocks']) || !is_array($snapshot['blocks'])) {
            return [];
        }

        $allTestsWithQuestionsEthalonsAndStudentAnswers = [];

        foreach ($snapshot['blocks'] as $k => $block) {
            if (!is_array($block) || empty($block['is_test'])) {
                continue;
            }

            // Задание — это блок с формулировкой (testLabel). У обычных статических
            // блоков и у блоков-заглушек с is_test=true testLabel нет, хотя в
            // настройках может лежать посторонний ethalon. Без такой проверки в
            // оценку попадали блоки с чужим эталоном-заглушкой.
            if (self::extractText($block['settings'] ?? null) === '') {
                continue;
            }

            $ethalon = self::extractEthalon($block['settings'] ?? null);
            if ($ethalon === null) {
                continue;
            }

            $studentAnswer = $block['student_answer'] ?? null;

            $allTestsWithQuestionsEthalonsAndStudentAnswers[] = [
                'order'          => (int) ($block['order'] ?? $k),
                'complexity'     => (float) ($block['complexity'] ?? 0.0),
                'task'           => self::extractText($block['settings'] ?? null),
                'solution'       => $ethalon,
                // Ответ ученика — штрихи ({strokeBlocks, width, height}).
                // Отдаём структуру как есть: MLpregrader рендерит штрихи в PNG.
                'student_answer' => is_array($studentAnswer) ? $studentAnswer : null,
            ];
        }

        return $allTestsWithQuestionsEthalonsAndStudentAnswers;
    }

    /**
     * Заполняет proc-узлы текстом задачи и эталоном внутри настроек блока.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private static function fillBlockSettings(array $node, string $question, string $ethalon): array
    {
        if (isset($node['key'])) {
            if ($node['key'] === 'random' && self::hasChildKey($node, 'testLabel')) {
                $node['default'] = $question;
            }

            // узел test в content-blocks: ethalon лежит ребёнком, а не полем
            if ($node['key'] === 'test' && self::hasChildKey($node, 'ethalon')) {
                foreach ((array) ($node['children'] ?? []) as $k => $child) {
                    if (is_array($child) && ($child['key'] ?? null) === 'ethalon') {
                        $node['children'][$k]['default'] = $ethalon;
                    }
                }
            }
        }

        foreach ((array) ($node['children'] ?? []) as $k => $child) {
            if (is_array($child)) {
                $node['children'][$k] = self::fillBlockSettings($child, $question, $ethalon);
            }
        }

        return $node;
    }

    /**
     * Эталонное решение с ответом — то, что видит ученик как правильный ответ.
     *
     * @param array<string, mixed> $procedureTest
     */
    private static function buildEthalon(array $procedureTest): string
    {
        $solution = trim((string) ($procedureTest['solution'] ?? ''));
        $answer   = trim((string) ($procedureTest['answer'] ?? ''));

        if ($answer !== '' && !str_contains($solution, $answer)) {
            $solution .= "\n\nОтвет: {$answer}";
        }

        return $solution;
    }

    /**
     * Текст эталона: sibling-поле 'ethalon' либо дочерний узел с key='ethalon'.
     *
     * @param mixed $node
     */
    private static function extractEthalon($node): ?string
    {
        if (!is_array($node)) {
            return null;
        }

        if (isset($node['ethalon']) && is_string($node['ethalon'])) {
            return $node['ethalon'];
        }

        foreach ((array) ($node['children'] ?? []) as $child) {
            if (is_array($child) && ($child['key'] ?? null) === 'ethalon') {
                return (string) ($child['default'] ?? '');
            }
        }

        foreach ((array) ($node['children'] ?? []) as $child) {
            $found = self::extractEthalon($child);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Достаёт текст proc-узла (узел, среди детей которого есть 'testLabel').
     * Ассемблер снапшота обнуляет default таких узлов, поэтому сюда он попадает
     * только после fillProcTests.
     *
     * @param mixed $node
     */
    private static function extractText($node): string
    {
        if (!is_array($node)) {
            return '';
        }

        if (isset($node['key']) && self::hasChildKey($node, 'testLabel')) {
            return (string) ($node['default'] ?? '');
        }

        foreach ((array) ($node['children'] ?? []) as $child) {
            $text = self::extractText($child);
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    /**
     * Задание ли это: блок с формулировкой (testLabel) либо процедурный блок.
     *
     * @param mixed $block
     */
    private static function isLessonTask($block): bool
    {
        if (!is_array($block)) {
            return false;
        }

        if (!empty($block['is_proc'])) {
            return true;
        }

        return self::extractText($block['settings'] ?? null) !== '';
    }

    /**
     * Блок, которому может принадлежать ответ ученика: задание не может быть
     * статическим. Это процедурное задание (is_proc) либо обычное задание
     * (is_test) с формулировкой и эталоном. Текст в настройках сам по себе
     * заданием не делает: теория/текстовые блоки тоже содержат текст, но
     * ответа на них нет.
     *
     * @param mixed $block
     */
    private static function isAnswerTarget($block): bool
    {
        if (!is_array($block)) {
            return false;
        }

        if (!empty($block['is_proc'])) {
            return true;
        }

        if (empty($block['is_test'])) {
            return false;
        }

        $settings = $block['settings'] ?? null;

        return self::extractText($settings) !== '' && self::extractEthalon($settings) !== null;
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function hasChildKey(array $node, string $key): bool
    {
        foreach ((array) ($node['children'] ?? []) as $child) {
            if (is_array($child) && ($child['key'] ?? null) === $key) {
                return true;
            }
        }

        return false;
    }
}
