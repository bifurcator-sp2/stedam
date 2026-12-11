<?php

declare(strict_types=1);

namespace App\Application\Learn\Ports;

use App\Domain\Learn\ValueObjects\LearnId;

/**
 * Порт записи штрихов-комментариев преподавателя к ответам ученика
 * в learns.grader_comment.
 *
 * Формат — фронтенд-структура штрихов: [{version, strokes: [...]}, ...].
 * Application не знает, какая колонка/тип хранит это в БД;
 * физическая запись — в Infrastructure.
 */
interface LearnCommentWriterInterface
{
    /**
     * Полная замена learns.grader_comment указанному прохождению.
     *
     * $comment передаётся как есть, без интерпретации структуры.
     *
     * Возвращает true, только если сохранённое значение действительно
     * изменилось (семантическое сравнение JSON: порядок ключей объектов
     * не важен, пустой массив эквивалентен NULL). Повторное сохранение
     * тех же штрихов возвращает false — на этом основана отправка push
     * ученику только при реальном изменении комментариев.
     *
     * @param list<array<string, mixed>> $comment
     */
    public function replaceGraderComment(LearnId $learnId, array $comment): bool;
}
