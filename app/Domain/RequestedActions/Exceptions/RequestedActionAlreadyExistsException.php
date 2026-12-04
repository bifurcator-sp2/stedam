<?php

declare(strict_types=1);

namespace App\Domain\RequestedActions\Exceptions;

/**
 * По инициатору уже есть активная заявка этого же типа действия: новую форму
 * запроса открывать не нужно. Текст ошибки формирует сам тип действия
 * (инвариант handler'а), этот класс только переносит его в HTTP-ответ.
 *
 * Как и в остальных текстах RequestedAction, в `message` используется токен
 * `$user`: фронт подставляет по нему ссылку на пользователя из `user`
 * (см. AlreadyStudentOfTeacherException). Это принятая практика проекта:
 * фронт по токену вставляет правильные кнопки действий, а не текст.
 * HTTP-маппинг — 409 (bootstrap/app.php): повторная заявка — конфликт
 * с текущим состоянием, а не ошибка ввода.
 */
final class RequestedActionAlreadyExistsException extends RequestedActionDomainException
{
    public function __construct(
        public readonly int $userId,
        public readonly string $userName,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function forUser(int $userId, string $userName): self
    {
        return new self(
            userId: $userId,
            userName: $userName,
            // `$user` — токен: фронт подставляет его ссылкой по `user`
            // из ответа и рисует по нему правильные кнопки действий.
            message: 'Вы уже отправили запрос на запись к преподавателю $user. '
                .'Дождитесь ответа или отзовите его.',
        );
    }
}
