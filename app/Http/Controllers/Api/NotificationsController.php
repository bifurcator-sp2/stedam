<?php

namespace App\Http\Controllers\Api;

use App\Application\Notifications\Actions\DeleteAllNotificationsAction;
use App\Application\Notifications\Actions\DeleteNotificationAction;
use App\Application\Notifications\Actions\ListNotificationsAction;
use App\Application\Notifications\Actions\MarkAllNotificationsReadAction;
use App\Application\Notifications\Actions\MarkNotificationsReadAction;
use App\Enums\ActionNotificationType;
use App\Enums\NotificationType;
use App\Http\Resources\NotificationListResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class NotificationsController
{
    /**
     * Список уведомлений текущего пользователя: поиск по data.title + пагинация.
     *
     * GET /notifications?search=<...>&status=unread|read&page=1&per_page=20
     *
     *   — получатель ограничен моделью текущего пользователя;
     *   — search: вхождения (без учёта регистра) в data.title;
     *   — status: `unread` — только непрочитанные, `read` — только
     *             прочитанные, не задан — все.
     *
     * Ответ:
     *   data[]       — элементы; в каждом `type` — КОРОТКОЕ имя типа
     *                  уведомления (кейс `NotificationType`, напр.
     *                  `RequestedAction`), а не внутренний FQCN;
     *                  `date` — относительное время, `read` — флаг
     *                  прочтения; `data.status` у RequestedAction — АКТУАЛЬНЫЙ
     *                  статус записи из `requested_actions` (не снимок на момент
     *                  отправки уведомления), `data.decision` — итоговое
     *                  решение кворума (`accepted`/`declined`, `null`);
     *   types        — справочник «короткое имя класса → локализованное
     *                  название» (реестр NotificationType), плюс «заглушки»
     *                  для встреченных, но не зарегистрированных классов;
     *   action_types — справочник по `data.type` (смысл сообщения:
     *                  request/approved/…), старый `types`.
     *
     * Внимание: `type` в элементе описывает КЛАСС уведомления, а
     * `data.type` — его семантику (ActionNotificationType). Это разные оси.
     */
    public function index(Request $request, ListNotificationsAction $listNotifications): JsonResponse
    {
        $user = $request->user();

        $page = max(1, (int) $request->integer('page', 1));
        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $result = $listNotifications->paginate(
            notifiableType: $user->getMorphClass(),
            notifiableId: (int) $user->getKey(),
            input: $request->query(),
            page: $page,
            perPage: $perPage,
        );

        // Нормализуем FQCN из БД в короткие имена + собираем справочник
        // покрывающий все встреченные на странице типы.
        $fqcns = array_map(
            static fn (array $item): ?string => $item['type'] ?? null,
            $result->items,
        );
        $items = array_map(
            static fn (array $item): array => [
                'id' => $item['id'],
                'type' => NotificationType::shortNameOf($item['type'] ?? null),
                'data' => $item['data'],
                'created_at' => $item['created_at'],
                'read_at' => $item['read_at'] ?? null,
            ],
            $result->items,
        );

        return response()->json([
            'data' => NotificationListResource::collection(collect($items))->resolve($request),
            'meta' => [
                'current_page' => $result->page,
                'per_page' => $result->perPage,
                'has_more_pages' => $result->hasMorePages(),
                'from' => $result->items === [] ? null : ($result->page - 1) * $result->perPage + 1,
                'to' => $result->items === [] ? null : ($result->page - 1) * $result->perPage + count($result->items),
            ],
            // Справочник типов-классов уведомлений (короткое имя → название).
            'types' => NotificationType::labelsCovering($fqcns),
            // Справочник по data.type (смысл сообщения) — старый `types`.
            'action_types' => ActionNotificationType::labels(),
        ]);
    }

    /**
     * Пометить уведомления текущего пользователя прочитанными.
     *
     * PATCH /notifications
     *   notifications_ids[] = <uuid>, …
     *
     * Чужие и несуществующие id игнорируются (отметка ставится только
     * получателю из `auth:sanctum`), уже прочитанные не перезаписываются.
     */
    public function setRead(Request $request, MarkNotificationsReadAction $markAsRead): JsonResponse
    {
        $validated = $request->validate([
            'notifications_ids' => ['sometimes', 'array'],
            // id — UUID (string-колонка `notifications.id`).
            'notifications_ids.*' => ['string', 'uuid', Rule::distinct()],
        ]);

        $user = $request->user();

        $updated = $markAsRead->markAsRead(
            notifiableType: $user->getMorphClass(),
            notifiableId: (int) $user->getKey(),
            rawIds: $validated['notifications_ids'] ?? [],
        );

        return response()->json(['updated' => $updated]);
    }

    /**
     * Пометить все уведомления текущего пользователя прочитанными.
     *
     * PATCH /notifications/read-all
     *
     * Уведомления других получателей не затрагиваются; уже прочитанные
     * не перезаписываются. Возвращает число реально обновлённых.
     */
    public function markAllRead(Request $request, MarkAllNotificationsReadAction $markAllAsRead): JsonResponse
    {
        $user = $request->user();

        $updated = $markAllAsRead->markAllAsRead(
            notifiableType: $user->getMorphClass(),
            notifiableId: (int) $user->getKey(),
        );

        return response()->json(['updated' => $updated]);
    }

    /**
     * Удалить одно уведомление текущего пользователя.
     *
     * DELETE /notifications/{notificationId}
     *
     * id — UUID. Чужие и несуществующие id игнорируются (уведомления
     * других получателей не затрагиваются). Возвращает число реально
     * удалённых: 1 или 0.
     */
    public function destroy(Request $request, string $notificationId, DeleteNotificationAction $deleteNotification): JsonResponse
    {
        $validated = validator(
            ['notification_id' => $notificationId],
            ['notification_id' => ['required', 'string', 'uuid']],
        )->validate();

        $user = $request->user();

        $deleted = $deleteNotification->delete(
            notifiableType: $user->getMorphClass(),
            notifiableId: (int) $user->getKey(),
            notificationId: $validated['notification_id'],
        );

        return response()->json(['deleted' => $deleted]);
    }

    /**
     * Удалить все уведомления текущего пользователя.
     *
     * DELETE /notifications
     *
     * Уведомления других получателей не затрагиваются. Возвращает число
     * реально удалённых.
     */
    public function destroyAll(Request $request, DeleteAllNotificationsAction $deleteAll): JsonResponse
    {
        $user = $request->user();

        $deleted = $deleteAll->deleteAll(
            notifiableType: $user->getMorphClass(),
            notifiableId: (int) $user->getKey(),
        );

        return response()->json(['deleted' => $deleted]);
    }
}
