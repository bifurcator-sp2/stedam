<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repositories;

use App\Application\Learn\Ports\LearnCommentWriterInterface;
use App\Domain\Learn\Exceptions\LearnNotFound;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Models\Learn as LearnModel;

/**
 * Eloquent-реализация записи штрихов-комментариев в learns.grader_comment (jsonb).
 *
 * Отдельно от EloquentLearnRepository: комментарии — фронтенд-структура
 * штрихов, которую доменная сущность Learn не интерпретирует.
 */
final class EloquentLearnCommentWriter implements LearnCommentWriterInterface
{
    public function replaceGraderComment(LearnId $learnId, array $comment): void
    {
        $model = LearnModel::query()->find($learnId->value);

        if ($model === null) {
            throw new LearnNotFound("Learn {$learnId->value} not found");
        }

        // Комментарий — необязательный: пустой массив пишем как NULL.
        $model->grader_comment = $comment === [] ? null : $comment;
        $model->save();
    }
}
