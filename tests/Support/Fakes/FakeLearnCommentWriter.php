<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Learn\Ports\LearnCommentWriterInterface;
use App\Domain\Learn\ValueObjects\LearnId;

/**
 * Запоминает вызовы записи штрихов-комментариев; саму запись не эмулирует.
 */
final class FakeLearnCommentWriter implements LearnCommentWriterInterface
{
    /** @var list<array{learnId: int, comment: list<array<string, mixed>>}> */
    public array $calls = [];

    public function replaceGraderComment(LearnId $learnId, array $comment): bool
    {
        $this->calls[] = ['learnId' => $learnId->value, 'comment' => $comment];

        // Фейк не хранит состояние — считаем, что любая запись «изменила» его.
        return true;
    }
}
