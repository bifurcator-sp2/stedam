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
    /**
     * @return bool true — штрихи реально изменились и были записаны;
     *              false — на входе те же данные, запись не потребовалась.
     */
    public function replaceGraderComment(LearnId $learnId, array $comment): bool
    {
        $model = LearnModel::query()->find($learnId->value);

        if ($model === null) {
            throw new LearnNotFound("Learn {$learnId->value} not found");
        }

        // Комментарий — необязательный: пустой массив пишем как NULL.
        $next = $comment === [] ? null : $comment;

        if ($this->sameComment($model->grader_comment, $next)) {
            return false;
        }

        $model->grader_comment = $next;
        $model->save();

        return true;
    }

    /**
     * Семантическое сравнение JSONB-значений.
     *
     * PostgreSQL jsonb не сохраняет порядок ключей объектов (и вообще
     * нормализует их), поэтому наивное сравнение массивов PHP (===)
     * давало бы ложные «изменения» на каждом повторном сохранении.
     * Сравниваем канонический JSON: ключи объектов отсортированы
     * рекурсивно, порядок элементов списков сохранён.
     */
    private function sameComment(mixed $current, ?array $next): bool
    {
        $left = is_array($current) ? $current : [];
        $right = $next ?? [];

        return $this->canonicalJson($left) === $this->canonicalJson($right);
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function canonicalJson(array $value): string
    {
        return json_encode(
            $this->sortObjectKeys($value),
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private function sortObjectKeys(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortObjectKeys($item);
            }
        }

        // array_is_list: у списков порядок значим, ключи трогать нельзя.
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
