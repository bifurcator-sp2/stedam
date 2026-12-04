<?php

declare(strict_types=1);

namespace App\Application\Course\Strategies;

use App\Application\Course\DTOs\LessonPreGrade;
use App\Application\Course\DTOs\PreGradeEstimate;
use App\Domain\Course\Entities\Course;
use App\Domain\Course\ValueObjects\CourseCompletion;

/**
 * Стратегия пройденности курса (§7.2).
 *
 * Дефолт: gradedLessons / totalLessons. Альтернатива — с учётом допуска
 * (нельзя пройти курс, пока есть заблокированные уроки). Подключается через
 * config('course.strategies.completion').
 */
interface CompletionStrategyInterface
{
    /**
     * @param array<int, bool> $gradedLessons ключ — lesson_id, значение — оценён ли
     */
    public function completion(Course $course, array $gradedLessons): CourseCompletion;

    /**
     * Предварительная оценка урока по алгоритму GradeRender.vue (stateless).
     *
     *  — берутся только записи без ошибки проверки (score !== null);
     *  — вес задания w = complexity, если она > 0, иначе 1;
     *  — score   = Σ(score × w) / Σw, округление до сотых (null без записей),
     *    в шкале (0..1] — готов к записи в learn_grades.pre_grade;
     *  — confidence = Σ(confidence × w) / Σw по той же методике (null, если
     *    уверенности нет) — для learn_grades.pre_grade_confidence;
     *  — rows    — строки таблицы «Методика предварительного оценивания».
     *
     * Метод не пишет в БД и ничего не хранит: всё приходит в $preGrade.
     * Реализация — LessonPreGradeEstimator::estimate() (одна точка правды
     * с фронтом); стратегия может делегировать или переопределить.
     */
    public function preGradeEstimate(LessonPreGrade $preGrade): PreGradeEstimate;
}
