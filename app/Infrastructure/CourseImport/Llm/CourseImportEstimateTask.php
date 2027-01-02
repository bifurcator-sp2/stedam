<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Llm;

use App\Application\AI\DTO\UsageCollector;
use App\Application\AI\Ports\ChatDriverInterface;
use App\Application\CourseImport\DTO\CourseImportEstimateRequest;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;

/**
 * Задача оценки объёма: модель получает статистику и три вырезки, а не
 * весь документ. Возвращает числа, которые затем нормализует
 * CourseImportEstimateCalculator.
 */
final class CourseImportEstimateTask extends CourseImportChatTask
{
    /**
     * @return array<string, mixed>
     */
    public function run(
        ChatDriverInterface $client,
        UsageCollector $usage,
        CourseImportEstimateRequest $request,
        int $maxTokens,
        float $temperature,
        int $repairAttempts,
    ): array {
        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => $this->userPrompt($request)],
        ];

        $lastFailure = null;

        for ($attempt = 0; $attempt <= $repairAttempts; $attempt++) {
            try {
                $data = $this->askJson($client, $usage, $messages, $maxTokens, $temperature);

                if ($this->hasRequiredFields($data)) {
                    return $data;
                }

                $problem = 'в ответе нет обязательных полей';
            } catch (CourseImportFailure $e) {
                $lastFailure = $e;
                $problem = $e->getMessage();

                if ($attempt >= $repairAttempts) {
                    throw $e;
                }
            }

            if ($attempt >= $repairAttempts) {
                break;
            }

            $messages[] = [
                'role' => 'user',
                'content' => "Предыдущий ответ не подошёл: {$problem}. Верни только JSON-объект строго по схеме.",
            ];
        }

        throw $lastFailure ?? new CourseImportFailure(
            'invalid_llm_response',
            'Модель вернула неполную оценку.',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function hasRequiredFields(array $data): bool
    {
        foreach ([
            'difficulty',
            'difficulty_score',
            'lessons_estimate',
            'blocks_estimate',
            'output_tokens_estimate',
            'minutes_estimate',
        ] as $key) {
            if (! array_key_exists($key, $data) || $data[$key] === null) {
                return false;
            }
        }

        return true;
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
Ты — методист и эксперт по разработке образовательных курсов. Нужно предварительно оценить предстоящую обработку учебного файла: система разобьёт материал на уроки и блоки, а затем LLM оформит их в HTML с формулами LaTeX.

Ты получаешь статистику файла и три вырезки текста (начало, середина, конец). Полный документ не передаётся.

Оцени:
- difficulty — "easy", "medium" или "hard";
- difficulty_score — целое от 1 до 5;
- lessons_estimate — сколько уроков получится;
- blocks_estimate — сколько всего блоков получится;
- output_tokens_estimate — сколько токенов займёт итоговый JSON по всему документу;
- minutes_estimate — ориентировочное время обработки в минутах (включая вызовы LLM);
- notes — 1-2 коротких предложения о сложности и объёме.

Правила:
- Урок — логическая часть курса; задание (assignment) может быть отдельным уроком.
- Блок — смысловой кусок текста; задание внутри блока имеет условие и, возможно, эталонный ответ/решение.
- Оценка приблизительная. Не занижай её сильно для больших и технически сложных материалов с формулами и картинками.
- Если текста нет (скан), оценивай по числу страниц и картинок.
- В оценку входит только сохраняемый результат: титульный лист (если есть), теория, объяснения, примеры, задания и проверочные материалы. Издательские, выходные и типографские данные, оглавление/содержание, служебные страницы, реклама и организационные разделы не учитывай.
- Титульный лист сохраняется блоком в первом уроке и учитывается в blocks_estimate, а не как отдельный урок.

Формат ответа — строго JSON, без markdown и пояснений:
{"difficulty":"medium","difficulty_score":3,"lessons_estimate":5,"blocks_estimate":18,"output_tokens_estimate":6000,"minutes_estimate":4,"notes":"..."}
PROMPT;
    }

    private function userPrompt(CourseImportEstimateRequest $request): string
    {
        $stats = $request->stats;

        $snippets = '';

        foreach ($request->snippets as $snippet) {
            $snippets .= "\n--- {$snippet['label']} ---\n".$snippet['text']."\n";
        }

        if ($snippets === '') {
            $snippets = "\n(Текстовых вырезок нет: документ, вероятно, скан или набор изображений.)\n";
        }

        return "Файл: {$request->originalName}\n"
            ."Формат: {$request->format}\n"
            ."Статистика: страниц={$stats->pages}, символов={$stats->characters}, изображений={$stats->images}, "
            ."рендеров_страниц={$stats->pageImages}, фрагментов_для_LLM={$stats->chunks}.\n"
            .'Вырезки исходного текста:'
            .$snippets;
    }
}
