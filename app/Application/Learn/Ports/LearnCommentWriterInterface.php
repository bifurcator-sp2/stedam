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
     * @param list<array<string, mixed>> $comment
     */
    public function replaceGraderComment(LearnId $learnId, array $comment): void;
}
