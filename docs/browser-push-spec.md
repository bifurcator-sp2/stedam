# Браузерные push‑уведомления (Web Push / VAPID)

Документ описывает, как в проекте stedam устроен канал браузерных push‑уведомлений:
что уже реализовано на бэкенде, что должен сделать фронтенд (SPA в `public/app`),
и что нужно настроить в окружении, чтобы push заработал end‑to‑end.

Канал используется для двух видов push:

1. **Пользовательские уведомления** — фиксированный текст **`NewNotifications`**
   (title, body и type). Push отправляется при **каждом** уведомлении,
   доставленном пользователю в канал `database`, независимо от класса
   `Notification` (см. §2.5).
2. **Служебный сигнал `LessonCommentsChanged:<lesson_id>`** — ученику, когда
   учитель реально изменил штрихи-комментарии к доскам заданий его прохождения.
   Это не пользовательское уведомление: записи в `notifications` нет, текст не
   показывается, SPA сам решает, что обновить (см. §2.7 и §4.5).
3. **Служебные сигналы учителю `learnSaved:<learn_id>` и `learnDone:<learn_id>`** —
   когда ученик сохраняет ответы (`PATCH /learn/save`) или отправляет
   прохождение на проверку (`POST /learns/{learn}/done`). Получатель — автор
   урока, если он является учителем этого ученика (см. §2.8 и §4.6).
   `learnDone` дополнительно создаёт database-уведомление
   `studentDoneLearn` (§2.9), на которое штатно уходит push
   `NewNotifications`.
4. **DB-уведомление `studentGradedLearn`** — ученику, когда преподаватель
   выставил итоговую оценку (`POST /learns/{learn}/grade`); на него также
   автоматически уходит push `NewNotifications` (см. §2.10).
5. **Уведомление `CourseDone`** — ученику, когда он перевёл в `done`
   последний урок курса (все уроки курса в `done`/`graded`): database,
   mail и браузерный push с типом `CourseDone` (см. §2.11).

---

## 1. Общая схема

```
Notification::send()
      │
      ▼
 Illuminate NotificationSender
      │  диспатчит канал 'database' (запись в таблицу notifications)
      ▼
 Event NotificationSent(channel = 'database')
      │
      ▼
 App\Listeners\Notifications\SendBrowserPushForDatabaseNotifications
      │  берёт все push_subscriptions пользователя
      ▼
 App\Infrastructure\WebPush\WebPushSender
      │  шифрует payload (aes128gcm), подписывает VAPID
      ▼
 GuzzleWebPushTransport ──HTTP POST──▶ push-сервис браузера
                                             │
                                             ▼
                              Service Worker (клиент) → showNotification('NewNotifications')
```

Ключевые свойства:

- слушатель реагирует **только** на `channel === 'database'` и только если
  получатель — `App\Models\User`; мультиканальная нотификация даст ровно один push;
- push идёт «после факта»: запись в `notifications` уже создана, поэтому клик по
  уведомлению ведёт на реально существующую запись;
- трафик push‑сервиса не блокирует HTTP‑ответ, если сама `Notification`
  реализует `ShouldQueue` (наш `RequestedActionNotification` — реализует);
  иначе отправка синхронная внутри слушателя.

Второй поток — специальный push об изменении комментариев учителя:

```
POST /api/learns/{learn}/save-comments
      │  штрихи реально изменились (семантическое сравнение learns.grader_comment)
      ▼
Event LearnCommentsChanged(learnId, lessonId, studentId)
      │
      ▼
App\Listeners\Learn\SendBrowserPushForLearnCommentsChanged  (ShouldQueue)
      │  берёт все push_subscriptions ученика
      ▼
App\Infrastructure\WebPush\WebPushSender
      │
      ▼
push-сервис браузера → Service Worker
      │  payload целиком уходит в открытые вкладки: postMessage({type:'push', payload})
      ▼
SPA: type = "LessonCommentsChanged:<lesson_id>" → обновляет нужную страницу урока
```

Отличия от пользовательских уведомлений:

- не создаётся запись в `notifications` и не показывается текст уведомления;
- push не отправляется, если учитель пересохранил те же штрихи;
- слушатель всегда в очереди — ответ `save-comments` не ждёт push-сервисы.

Третий поток — служебные push учителю о действиях ученика:

```
PATCH /api/learn/save                POST /api/learns/{learn}/done
      │  ответы записаны                    │  in_progress → done
      ▼                                      ▼
Event LearnSaved(learnId, lessonId, studentId)   Event LearnDone(...)
      └──────────────────┬───────────────────┘
                         ▼
App\Listeners\Learn\SendBrowserPushForLearnStudentActivity  (ShouldQueue)
      │  автор урока = lessons.user_id
      │  и он учитель ученика (user_relations: teacher → student)?
      ▼
push-сервис → SW → SPA учителя:
  learnSaved:<learn_id>  /  learnDone:<learn_id>
```

Если автор урока не является учителем владельца прохождения, push не уходит.
Подробности контракта — §2.8.

---

## 2. Бэкенд: что уже сделано

### 2.1 Хранилище подписок

Миграция `database/migrations/2026_12_10_100000_create_push_subscriptions_table.php`:

| колонка | тип | назначение |
|---|---|---|
| `id` | bigint PK | |
| `user_id` | FK → `users.id`, cascade delete | владелец подписки |
| `endpoint` | text, **unique** | URL push‑сервиса, одно устройство/браузер = одна строка |
| `public_key` | string | `keys.p256dh` из `PushSubscription.toJSON()` |
| `auth_token` | string | `keys.auth` |
| `content_encoding` | string(16), default `aes128gcm` | |
| `user_agent` | string, nullable | аналитика |
| `created_at` / `updated_at` | timestamps | |

Индекс по `user_id` — выборка всех подписок пользователя при рассылке.

Модель `App\Models\PushSubscription` скрывает `endpoint`, `public_key`,
`auth_token` от сериализации. Связь — `User::pushSubscriptions()` (HasMany).

### 2.2 API подписок

| Метод | Путь | Авторизация | Назначение |
|---|---|---|---|
| `GET` | `/api/push/vapid-public-key` | нет | `{ "publicKey": "<base64url>" }` |
| `POST` | `/api/push/subscriptions` | `auth:sanctum`, `throttle:30,1` | создать/обновить подписку → `201 {"message":"Subscribed"}` |
| `DELETE` | `/api/push/subscriptions` | `auth:sanctum` | удалить по `endpoint` → `200 {"message":"Unsubscribed"}` |

`POST /api/push/subscriptions` — тело:

```json
{
  "endpoint": "https://fcm.googleapis.com/fcm/send/...",
  "keys": { "p256dh": "<base64url>", "auth": "<base64url>" },
  "content_encoding": "aes128gcm"
}
```

- `endpoint` — обязателен, `url`, ≤ 2048;
- `keys.p256dh`, `keys.auth` — обязательны, ≤ 255;
- `content_encoding` — опционально, `aes128gcm` (по умолчанию) или `aesgcm`;
- подписка идентифицируется по `endpoint`: повторный POST обновляет ключи и
  перепривязывает подписку к текущему пользователю (сменился аккаунт — подписка
  уходит новому владельцу).

`DELETE` идемпотентен: отсутствующая подписка — тоже `200`.

Реализация: `App\Http\Controllers\Api\PushSubscriptionsController` +
экшены в `App\Http\Controllers\Api\PushSubscriptionsController/`
(`VapidPublicKeyAction`, `StorePushSubscriptionAction`, `DestroyPushSubscriptionAction`).
Маршруты — в `routes/api.php`, секция «Браузерные push».

### 2.3 Отправка

- `App\Infrastructure\WebPush\WebPushTransportInterface::send(array $subscription, array $payload): WebPushResult`
- `App\Infrastructure\WebPush\Aes128GcmWebPushEncoder` — шифрование payload
  по RFC 8188 (`aes128gcm`), ECDH P‑256 + HKDF‑SHA256 + AES‑128‑GCM, VAPID JWT
  ES256 по RFC 8292. Только `ext-openssl`, без сторонних Composer‑пакетов.
- `App\Infrastructure\WebPush\GuzzleWebPushTransport` — HTTP POST на `endpoint`
  с заголовками `Content-Encoding: aes128gcm`, `TTL`, `Urgency`,
  `Authorization: vapid t=<jwt>, k=<publicKey>`.
- `App\Infrastructure\WebPush\WebPushSender` — рассылка по всем подпискам
  пользователя. Политика сбоев:
  - `404`/`410` → подписка удаляется из БД;
  - прочие ошибки → `Log::warning`, подписка остаётся;
  - исключения наружу не пробрасываются (push не должен ломать доставку).
- `App\Providers\WebPushServiceProvider` — биндинг транспорта и регистрация
  двух слушателей: `NotificationSent` (пользовательские уведомления) и
  `LearnCommentsChanged` (служебный push об изменении комментариев, §2.7).

### 2.4 Конфиг `config/webpush.php`

| ключ | env | default | |
|---|---|---|---|
| `enabled` | `PUSH_ENABLED` | `true` | глобальный выключатель |
| `vapid.public_key` | `PUSH_VAPID_PUBLIC_KEY` | — | base64url |
| `vapid.private_key` | `PUSH_VAPID_PRIVATE_KEY` | — | base64url |
| `vapid.subject` | `PUSH_VAPID_SUBJECT` | `mailto:admin@example.com` | `mailto:` или URL |
| `ttl` | `PUSH_TTL` | `86400` | секунды «жизни» push в сервисе |
| `urgency` | `PUSH_URGENCY` | `normal` | `very-low`\|`low`\|`normal`\|`high` |
| `defaults.url` | — | `/app/notifications` | куда вести клик |
| `defaults.title` / `icon` / `badge` | — | — | запасные значения для клиента |

### 2.5 Payload пользовательского уведомления

Так выглядит payload push для database-уведомлений (`NewNotifications`):

```json
{
  "type": "NewNotifications",
  "title": "NewNotifications",
  "body": "NewNotifications",
  "url": "/app/notifications",
  "data": { "...": "содержимое toDatabase()/toArray() уведомления" }
}
```

`url` формируется так: если в данных уведомления есть строковый `approve_url`
(requested actions), то `/app/<approve_url>`; иначе `config('webpush.defaults.url')`.

Служебный push `LessonCommentsChanged` имеет другой payload — см. §2.7.

### 2.6 Тесты

- `tests/Unit/Infrastructure/WebPush/WebPushTransportTest.php` — расшифровка
  aes128gcm на стороне подписчика, проверка подписи VAPID JWT, классификация
  ответов push‑сервиса (`201`/`404`/`410`/`500`).
- `tests/Feature/Notifications/WebPushNotificationTest.php` — push при
  database‑канале, отсутствие push на других каналах, авторизация и валидация
  эндпоинтов, публичный VAPID‑ключ.
- `tests/Feature/Notifications/WebPushSenderTest.php` — payload `NewNotifications`,
  игнор других каналов, удаление подписки при `410`.
- `tests/Feature/Notifications/WebPushLearnCommentsChangedTest.php` — служебный
  push `LessonCommentsChanged:<lesson_id>`: уходит только при реальном
  изменении штрихов, не уходит при повторном сохранении того же JSON
  (в другом порядке ключей) и при отсутствии подписок, `[]` эквивалентен `NULL`.
- `tests/Feature/Notifications/WebPushLearnStudentActivityTest.php` — служебные
  push учителю `learnSaved:<learn_id>` и `learnDone:<learn_id>`: payload,
  критерий «автор урока + действующая связь teacher → student», отсутствие
  push без связи и без подписок; DB-уведомление `studentDoneLearn`
  (тип, токены `$user`/`$lesson`, `learn_id`) и автоматический push по нему.
- `tests/Feature/Notifications/StudentGradedLearnNotificationTest.php` —
  DB-уведомление `studentGradedLearn` ученику при выставлении оценки:
  токены `$learn`/`$user`, оценка в шкале 0–5 и raw 0–1, авто-push
  `NewNotifications`, уведомление создаётся и без push-подписок.

Запуск (внутри Sail):

```bash
docker exec stedam-laravel.test-1 php artisan test tests/Feature/Notifications tests/Unit/Infrastructure/WebPush
```

### 2.7 Служебный push `LessonCommentsChanged:<lesson_id>`

#### Когда отправляется

Источник события — `POST /api/learns/{learn}/save-comments` (учитель сохраняет
штрихи-комментарии к доскам заданий, не выставляя оценку). Push уходит
**ученику-владельцу прохождения** (`learns.user_id`), но только если штрихи
реально изменились.

Права проверяет `SaveLearnCommentsAction` (до записи и, соответственно, до push):

- смотрящий обладает правом оценки (`canGrade`);
- это **прямой** учитель владельца прохождения (`user_relations`, действующая
  связь `teacher → student`);
- прохождение уже начато: `in_progress` (комментарии по ходу работы),
  `done` (проверка работы) или `graded` (правка комментариев после оценки).

#### Что считается изменением

Штрихи лежат в `learns.grader_comment` (JSONB) — фронтенд-структура вида
`[{version, strokes: [...]}, ...]`. Сравнение выполняет
`EloquentLearnCommentWriter::replaceGraderComment()`, который возвращает
`bool`:

- сравнение **семантическое** (канонический JSON), а не побайтовое;
- порядок ключей объектов не важен — PostgreSQL `jsonb` всё равно его
  нормализует;
- `[]` и `NULL` — одно и то же состояние («комментариев нет»);
- порядок элементов списков (сами штрихи, точки) значим.

Если данные те же, writer возвращает `false`: запись в БД не выполняется,
событие не диспатчится, push не уходит. Это важно, потому что фронт может
вызывать `save-comments` автосохранением на каждое движение.

#### Событие

`SaveLearnCommentsAction` при `true` диспатчит
`App\Domain\Learn\Events\LearnCommentsChanged`:

```php
new LearnCommentsChanged(
    learnId: $learn->id(),
    lessonId: $learn->lessonId(),
    studentId: $learn->userId(),
)
```

#### Слушатель и payload

`App\Listeners\Learn\SendBrowserPushForLearnCommentsChanged`:

- `implements ShouldQueue`, `$tries = 3`, `$backoff = 10` — ответ
  `save-comments` не ждёт push-сервисы браузеров;
- берёт все `push_subscriptions` ученика; если подписок нет — молча выходит;
- отправляет через `WebPushSender` (та же политика сбоев, что в §2.3:
  `404/410` → подписка удаляется, прочие ошибки → `Log::warning`).

Payload:

```json
{
  "type": "LessonCommentsChanged:<lesson_id>",
  "title": "LessonCommentsChanged:<lesson_id>",
  "body": "LessonCommentsChanged:<lesson_id>",
  "data": {
    "lesson_id": 42,
    "learn_id": 777
  }
}
```

| поле | значение |
|---|---|
| `type` | `LessonCommentsChanged:<lesson_id>` — главный идентификатор для SPA |
| `title`, `body` | дублируют `type` для единообразия с `NewNotifications`; SW из этого проекта уведомление не показывает |
| `data.lesson_id` | id урока — тот же, что в URL страницы `/app/learn/<lesson_id>` |
| `data.learn_id` | id конкретного прохождения (на случай нескольких прохождений одного урока) |
| `url` | **не задаётся**: клиент сам решает, что обновить, по `type`/`data` |

Важные отличия от пользовательского уведомления:

- запись в таблицу `notifications` **не создаётся**;
- push не показывается как текст уведомления — это сигнал «перезапроси данные»;
- повторное сохранение тех же штрихов push не порождает.

#### Файлы реализации

| файл | роль |
|---|---|
| `app/Application/Learn/Actions/SaveLearnCommentsAction.php` | проверки прав, запись, диспатч `LearnCommentsChanged` при реальном изменении |
| `app/Application/Learn/Ports/LearnCommentWriterInterface.php` | контракт writer'а: `replaceGraderComment(): bool` |
| `app/Infrastructure/Persistence/Repositories/EloquentLearnCommentWriter.php` | семантическое сравнение JSONB и запись |
| `app/Domain/Learn/Events/LearnCommentsChanged.php` | доменное событие |
| `app/Listeners/Learn/SendBrowserPushForLearnCommentsChanged.php` | queued-слушатель, payload, рассылка |
| `app/Providers/WebPushServiceProvider.php` | регистрация слушателя события |
| `tests/Feature/Notifications/WebPushLearnCommentsChangedTest.php` | тесты контракта |

#### Крайние случаи

- `grader_comment` меняют через `POST /learns/{learn}/grade` — этот push
  не отправляется: он привязан только к `save-comments`;
- если очередь недоступна, push задержится/потеряется (до 3 попыток), но сам
  `save-comments` не упадёт — запись комментариев уже выполнена;
- два почти одновременных сохранения могут дать два push — для клиента сигнал
  идемпотентен (он просто перезапрашивает актуальные комментарии).

### 2.8 Служебные push учителю: `learnSaved` и `learnDone`

#### Когда отправляются

| действие ученика | HTTP | тип push | когда |
|---|---|---|---|
| сохранил ответы | `PATCH /api/learn/save` | `learnSaved:<learn_id>` | после успешной записи `learns.answers` |
| отправил на проверку | `POST /api/learns/{learn}/done` | `learnDone:<learn_id>` | после перехода `in_progress → done` |

Push всегда адресован **учителю**, а не ученику.

#### Кто получатель

Правило ровно одно:

1. берём `learns.lesson_id → lessons.user_id` — автора урока;
2. проверяем, что этот автор является **прямым учителем** владельца прохождения
   (`user_relations`: `parent_user_id = lessons.user_id`,
   `child_user_id = learns.user_id`, `relation = 'teacher'`, действующая связь);
3. если проверка не прошла — push не отправляется (и это нормальный сценарий:
   урок мог быть скопирован/назначен другим учителем).

Автор урока, не являющийся учителем ученика, push не получает. Методист/завуч
по цепочке здесь не раскручиваются — нужен именно прямой учитель.

#### События и слушатель

- `App\Domain\Learn\Events\LearnSaved` — диспатчится из `LearnSaveAction`
  после `replaceRawAnswers()`;
- `App\Domain\Learn\Events\LearnDone` — диспатчится из `MarkDoneAction`
  после смены статуса и записи ответов;
- оба события несёт `learnId`, `lessonId`, `studentId`;
- `App\Listeners\Learn\SendBrowserPushForLearnStudentActivity` —
  `ShouldQueue`, `$tries = 3`, `$backoff = 10`; резолвит учителя, как описано
  выше, и отправляет через `WebPushSender` по всем его подпискам.

`learnDone` не заменяет `LearnStatusChanged`: последний по-прежнему отвечает
за аудит (`learn_statuses`) и пересчёт курсов, а `LearnDone` — только сигнал
для push.

#### Payload

```json
{
  "type": "learnSaved:<learn_id>",
  "title": "learnSaved:<learn_id>",
  "body": "learnSaved:<learn_id>",
  "data": {
    "learn_id": 777,
    "lesson_id": 42,
    "student_id": 5
  }
}
```

Для `learnDone` — то же самое, но `type/title/body = "learnDone:<learn_id>"`.

| поле | значение |
|---|---|
| `type` | `learnSaved:<learn_id>` или `learnDone:<learn_id>` |
| `title`, `body` | дублируют `type`; видимое уведомление не показывается |
| `data.learn_id` | id прохождения — то, что нужно для `/grade/{learn_id}` |
| `data.lesson_id` | id урока |
| `data.student_id` | id ученика, выполнившего действие |

Записи в `notifications` нет; push — только сигнал «обнови данные на экране
проверки».

#### Файлы реализации

| файл | роль |
|---|---|
| `app/Application/Learn/Actions/LearnSaveAction.php` | запись ответов + диспатч `LearnSaved` |
| `app/Application/Learn/Actions/MarkDoneAction.php` | переход в `done` + диспатч `LearnDone` |
| `app/Domain/Learn/Events/LearnSaved.php` | событие сохранения |
| `app/Domain/Learn/Events/LearnDone.php` | событие отправки на проверку |
| `app/Listeners/Learn/SendBrowserPushForLearnStudentActivity.php` | резолв учителя (автор урока + связь) и рассылка |
| `app/Providers/WebPushServiceProvider.php` | регистрация слушателя на оба события |
| `tests/Feature/Notifications/WebPushLearnStudentActivityTest.php` | тесты контракта |

#### Крайние случаи

- `learnSaved` уходит на **каждое** серверное сохранение (это может быть часто);
  слушатель в очереди, поэтому HTTP-ответ ученику не блокируется;
- если у учителя нет `push_subscriptions`, push просто не отправляется;
- если автор урока не учитель ученика — push не отправляется;
- если очередь недоступна, сигнал задержится/потеряется (до 3 попыток), само
  действие ученика не упадёт.

### 2.9 DB-уведомление `studentDoneLearn` при `learnDone`

Дополнительно к push `learnDone:<learn_id>` действие ученика
`POST /api/learns/{learn}/done` создаёт учителю обычное database-уведомление.
Его подхватывает стандартный `NotificationSent`-слушатель и автоматически
отправляет push `NewNotifications` (см. §1 и §2.5). То есть учитель получает:

1. служебный сигнал `learnDone:<learn_id>` (быстрый триггер обновить экран);
2. пользовательское уведомление `studentDoneLearn` в списке `/app/notifications`
   и его push `NewNotifications`.

#### Получатель

Тот же критерий, что в §2.8: автор урока (`lessons.user_id`) и действующий
прямой учитель владельца прохождения. Если условие не выполнено — уведомление
не создаётся.

#### Тип и данные

DB-колонка `notifications.type` хранит FQCN
`App\Notifications\Learn\StudentDoneLearnNotification`. API нормализует его
в короткое имя **`studentDoneLearn`** (`App\Enums\NotificationType`), по
которому фронт выбирает шаблон.

Payload (`data` уведомления):

```json
{
  "title": "Ученик завершил урок",
  "text": "Ваш ученик $user завершил работу над заданием по уроку $lesson",
  "user": { "id": 5, "name": "Иванов Иван" },
  "lesson": { "id": 42, "title": "Название урока" },
  "learn_id": 777
}
```

| поле | значение |
|---|---|
| `title` | заголовок уведомления для списка |
| `text` | текст с токенами `$user` (ученик) и `$lesson` (урок) |
| `user` | расшифровка `$user`: `{id, name}` |
| `lesson` | расшифровка `$lesson`: `{id, title}` (`Lesson::token()`) |
| `learn_id` | id прохождения (= `learns.id`), для перехода на `/grade/{learn_id}` |

#### Файлы реализации

| файл | роль |
|---|---|
| `app/Notifications/Learn/StudentDoneLearnNotification.php` | payload с токенами, канал `database` |
| `app/Listeners/Learn/SendStudentDoneLearnNotification.php` | резолв учителя и `notify()` |
| `app/Enums/NotificationType.php` | FQCN → короткое имя `studentDoneLearn` + перевод |
| `app/Models/Lesson.php` | `Lesson::token()` → `{id, title}` |
| `lang/ru/notifications.php`, `lang/en/notifications.php` | подпись типа |
| `tests/Feature/Notifications/WebPushLearnStudentActivityTest.php` | тесты уведомления и авто-push |

### 2.10 DB-уведомление `studentGradedLearn` при выставлении оценки

Действие `POST /api/learns/{learn}/grade` (преподаватель оценивает прохождение)
создаёт ученику database-уведомление. Его подхватывает стандартный
`NotificationSent`-слушатель и автоматически отправляет push
`NewNotifications`.

#### Получатель

Ученик-владелец прохождения (`learns.user_id`). Уведомление создаётся после
успешной записи оценки в `learn_grades`; права преподавателя уже проверил
`GradeLearnAction`.

#### Тип и данные

DB-колонка `notifications.type` хранит FQCN
`App\Notifications\Learn\StudentGradedLearnNotification`. API нормализует его
в короткое имя **`studentGradedLearn`** (`App\Enums\NotificationType`).

Payload (`data` уведомления):

```json
{
  "title": "Вы получили отметку",
  "text": "Вы получили отметку $grade за $learn от преподавателя $user",
  "learn": {
    "id": 777,
    "lesson_id": 42,
    "title": "Контрольная работа"
  },
  "user": { "id": 3, "name": "Петров Пётр" },
  "grade": 0.85,
  "learn_id": 777
}
```

| поле | значение |
|---|---|
| `text` | текст с токенами `$grade`, `$learn` (прохождение/урок) и `$user` (учитель) |
| `learn` | расшифровка `$learn`: `{id, lesson_id, title}` |
| `user` | расшифровка `$user`: `{id, name}` |
| `grade` | оценка как хранится: 0.0…1.0 |
| `learn_id` | id прохождения (= `learns.id`) |

> Бэкенд **не форматирует** оценку: в `text` стоит токен `$grade`, а фронт
> сам подставляет `data.grade` в нужной шкале (например, 0.0…5.0 через
> `normalizeGradeToRuScale`).

#### Файлы реализации

| файл | роль |
|---|---|
| `app/Application/Learn/Actions/GradeLearnAction.php` | после записи оценки диспатчит `LearnGraded` |
| `app/Domain/Learn/Events/LearnGraded.php` | событие с `learnId`, `lessonId`, `studentId`, `teacherId`, `grade` |
| `app/Listeners/Learn/SendStudentGradedLearnNotification.php` | загружает ученика/урок/учителя и вызывает `notify()` |
| `app/Notifications/Learn/StudentGradedLearnNotification.php` | payload с токенами, канал `database` |
| `app/Enums/NotificationType.php` | FQCN → `studentGradedLearn` + перевод |
| `lang/ru/notifications.php`, `lang/en/notifications.php` | подпись типа |
| `tests/Feature/Notifications/StudentGradedLearnNotificationTest.php` | тесты уведомления и авто-push |

### 2.11 Уведомление `CourseDone` при прохождении последнего урока курса

Событие `LearnDone` (переход прохождения в `done`) запускает
`App\Listeners\Course\SendCourseDoneNotification`. Если у ученика есть
прохождения в `done`/`graded` по всем урокам курса, ему отправляется
`App\Notifications\Courses\CourseDoneNotification`:

- каналы `database` и `mail`; браузерный push уходит автоматически через
  `NotificationSent`;
- собственный push-тип **`CourseDone`** (метод `toWebPush()`) вместо
  стандартного `NewNotifications`;
- payload (`data`) содержит расшифровки токенов:

```json
{
  "title": "Курс пройден",
  "text": "Вы прошли курс $course в домене $domain",
  "course": { "id": 3, "title": "Основы Python" },
  "domain": { "id": 1, "title": "Школа" }
}
```

API отдаёт короткое имя типа **`CourseDone`**; фронт по `course` и
`domain` строит ссылку на достижение.

| файл | роль |
|---|---|
| `app/Notifications/Courses/CourseDoneNotification.php` | payload с токенами, каналы database+mail, push-тип CourseDone |
| `app/Listeners/Course/SendCourseDoneNotification.php` | проверка «все уроки курса в done/graded» и отправка |
| `app/Models/LearnDomain.php` | `LearnDomain::token()` → `{id, title}` для `$domain` |
| `app/Listeners/Notifications/SendBrowserPushForDatabaseNotifications.php` | поддержка `toWebPush()` у уведомлений |
| `tests/Feature/Notifications/CourseDoneNotificationTest.php` | тесты уведомления и push |

---

## 3. Что нужно сделать, чтобы заработало

### 3.1 Сгенерировать VAPID‑ключи

```bash
php artisan webpush:vapid --subject="mailto:admin@stedam.ru"
```

Команда печатает три строки — добавить их в `.env`:

```dotenv
PUSH_ENABLED=true
PUSH_VAPID_PUBLIC_KEY=<base64url>
PUSH_VAPID_PRIVATE_KEY=<base64url>
PUSH_VAPID_SUBJECT=mailto:admin@stedam.ru
```

> `sub` должен быть `mailto:` или `https:`-адресом с **реальным доменом**.
> Apple APNs отвергает `mailto:*@localhost` и `mailto:*@*.localhost`
> (`403 BadJwtToken`), хотя Chrome/Firefox такие значения принимают.
> Поэтому даже для локальной разработки на `http://stedam.localhost`
> указывайте реальный домен (или `https://stedam.ru`).

Затем:

```bash
php artisan config:clear
```

**Ключи обязаны совпадать с публичным ключом, который отдаёт
`GET /api/push/vapid-public-key`**, и не должны меняться после того, как
пользователи подписались: при смене ключей все существующие подписки станут
невалидными (push‑сервис ответит `403`), их надо переоформить на клиенте.
Приватный ключ — секрет, в git не коммитить.

### 3.2 HTTPS / origin

Service Worker и Push API работают только в **secure context**: `https://`
или `http://localhost`. Для локальной разработки `http://stedam.localhost`
в Chromium/Firefox считается безопасным origin (`.localhost` — secure), но
другие хосты вроде `http://stedam.192.168.0.10.nip.io` без TLS — нет.
В продакшене — обязателен HTTPS.

Origin, на котором работает SPA, должен совпадать с origin, где регистрируется
Service Worker и делаются запросы к API (иначе CORS/credentials настраивать
отдельно — сейчас SPA и API живут на одном хосте).

### 3.3 Каналы: уведомление должно попадать в `database`

Слушатель смотрит на событие `NotificationSent` с `channel === 'database'`.
Значит, у класса `Notification` в `via()` должен быть `'database'`
(у `RequestedActionNotification` он есть, `getNotificationChannels()` в хэндлерах
возвращает `['database']`). Если уведомление отправляется только по `mail` —
push не будет.

> Это правило относится только к пользовательским уведомлениям. Служебный
> push `LessonCommentsChanged` (§2.7) не идёт через `notifications` и канал
> `database` ему не нужен.

---

## 4. Фронтенд (SPA) — что реализовать

Бэкенд отдаёт контракт, но push заработает только после реализации на клиенте.
SPA лежит в `public/app` (Nuxt, собранный в `public/app/_nuxt`).

### 4.1 Service Worker `public/app/sw.js`

В этом проекте SW лежит в `public/app/sw.js` и регистрируется как
`/app/sw.js` со scope `/app/` (SPA живёт под `/app`). Это допустимо: для
показа push scope не важен, важно лишь, чтобы браузер мог загрузить скрипт
и в нём был обработчик `push`. Если вынести файл в корень (`public/sw.js`),
регистрируйте его как `/sw.js` со scope `/`.

```js
// public/app/sw.js
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

// Обязательный обработчик: без showNotification() браузер не покажет push
// (Chrome — служебное «сайт обновился», Firefox — вообще ничего).
self.addEventListener('push', (event) => {
  let payload = {};
  try { payload = event.data ? event.data.json() : {}; } catch (_) {}

  const title = payload.title || 'NewNotifications';
  event.waitUntil(
    self.registration.showNotification(title, {
      body: payload.body || 'NewNotifications',
      icon: payload.icon || '/app/favicon.ico',
      badge: payload.badge || undefined,
      data: { url: payload.url || '/app/notifications', raw: payload },
    }),
  );
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const url = event.notification.data?.url || '/app/notifications';

  event.waitUntil((async () => {
    const clientsList = await clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of clientsList) {
      if ('focus' in c) { c.navigate?.(url); return c.focus(); }
    }
    return clients.openWindow(url);
  })());
});

// Браузер может сам инвалидировать подписку — переоформляем молча,
// если пользователь уже дал разрешение.
self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    const res = await fetch('/api/push/vapid-public-key', { credentials: 'include' });
    const { publicKey } = await res.json();
    const sub = await self.registration.pushManager.subscribe({
      userVisibleOnly: true,
      applicationServerKey: urlBase64ToUint8Array(publicKey),
    });
    await fetch('/api/push/subscriptions', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(sub.toJSON()),
    });
  })());
});

function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const raw = atob(base64);
  const out = new Uint8Array(raw.length);
  for (let i = 0; i < raw.length; ++i) out[i] = raw.charCodeAt(i);
  return out;
}
```

> Vite/Nuxt собирает `_nuxt`, но `sw.js` должен быть статическим файлом в
> `public/` — не хешировать, не прогонять через бандлер. Если файл лежит в
> подкаталоге (например, `/app/sw.js`), передайте `{ scope: '/app/' }` в
> `register`: SW будет управлять страницами под этим scope, а push и
> `pushsubscriptionchange` продолжат работать.
>
> Запросы к `/api/*` из stateful SPA Sanctum требуют `X-XSRF-TOKEN`. В
> Service Worker нет `document.cookie`, поэтому токен читается через
> `self.cookieStore.get('XSRF-TOKEN')` (Chromium); в остальных браузерах
> подписка переотправится при следующем входе через `syncOnLogin`.

### 4.2 Регистрация SW и подписка

Показывать запрос разрешения только по явному действию пользователя (кнопка
«Включить уведомления» в профиле) — браузеры игнорируют запрос без user gesture.

```ts
// composables/useBrowserPush.ts
export async function enablePush(): Promise<'granted' | 'denied' | 'unsupported'> {
  if (!('serviceWorker' in navigator) || !('PushManager' in window)) return 'unsupported';

  const permission = await Notification.requestPermission();
  if (permission !== 'granted') return 'denied';

  const reg = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
  await navigator.serviceWorker.ready;

  const { publicKey } = await $fetch<{ publicKey: string }>('/api/push/vapid-public-key');

  const sub = await reg.pushManager.subscribe({
    userVisibleOnly: true,
    applicationServerKey: urlBase64ToUint8Array(publicKey),
  });

  await $fetch('/api/push/subscriptions', {
    method: 'POST',
    body: sub.toJSON(),
  });

  return 'granted';
}

export async function disablePush(): Promise<void> {
  const reg = await navigator.serviceWorker.getRegistration('/');
  const sub = await reg?.pushManager.getSubscription();
  if (!sub) return;
  const endpoint = sub.endpoint;
  await sub.unsubscribe();
  await $fetch('/api/push/subscriptions', { method: 'DELETE', body: { endpoint } });
}
```

`sub.toJSON()` уже возвращает `{ endpoint, expirationTime, keys: { p256dh, auth } }`
в требуемом формате — отправлять как есть.

### 4.3 Триггеры клиента

- **вход в систему**: если `Notification.permission === 'granted'` и подписки
  нет (`getSubscription() === null`), вызвать подписку автоматически;
- **выход из системы**: `disablePush()` (или явная отписка в настройках) —
  иначе push‑и придут на чужое устройство; при смене пользователя
  повторный POST перепривяжет `endpoint` к новому `user_id` (см. §2.2);
- **кнопка в профиле**: переключатель `enabled/disabled`;
- **страница уведомлений**: по клику на push открывается `payload.url`
  (обычно `/app/notifications` или `/app/approve-action/form?...`).

### 4.4 Тонкости

- iOS Safari: push работают только в PWA, установленном на домашний экран
  (iOS 16.4+), в обычной вкладке — `PushManager` отсутствует;
- если браузер вернул `403`/`410` — подписка протухла; бэкенд уже удалит её на
  `410`, клиенту достаточно вызвать `pushManager.unsubscribe()` и подписаться снова;
- проверка поддержки: `'PushManager' in window` и `'serviceWorker' in navigator`.

### 4.5 Обработка служебного push `LessonCommentsChanged`

Этот push не про уведомления, а про обновление данных. Контракт бэкенда —
§2.7; на клиенте достаточно разобрать `payload.type`.

**Service Worker.** Он должен передать payload открытым вкладкам. В текущем
`public/app/sw.js` это уже сделано:

```js
const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
for (const client of windows) {
  client.postMessage({ type: 'push', payload })
}
```

Системное уведомление для этого типа показывать не нужно (текущий SW показывает
служебное `showNotification` и сразу закрывает его — только чтобы выполнить
контракт браузера с `userVisibleOnly: true`).

**SPA.** Слушатель сообщений SW может выглядеть так:

```ts
// app/plugins/browser-push.client.ts (фрагмент)
const LESSON_COMMENTS_PREFIX = 'LessonCommentsChanged:'

navigator.serviceWorker.addEventListener('message', (event) => {
  if (event.data?.type !== 'push') return

  const payload = event.data.payload as { type?: unknown; data?: { lesson_id?: unknown; learn_id?: unknown } } | undefined
  const type = typeof payload?.type === 'string' ? payload.type : ''

  if (!type.startsWith(LESSON_COMMENTS_PREFIX)) {
    // обычный NewNotifications — обновляем счётчик непрочитанных
    void refreshUnreadCount()
    return
  }

  const lessonId = Number(type.slice(LESSON_COMMENTS_PREFIX.length))
  const learnId = Number(payload?.data?.learn_id)

  // Обновить комментарии, если открыта страница этого урока/прохождения.
  // Например: попросить LearnProcessor перезапросить GET /learns/{learn}
  // и положить grader_comment в IndexedDB (useLearnDBcache) и на доски.
  void onLessonCommentsChanged({ lessonId, learnId })
})
```

Что важно знать клиенту:

- `type` содержит **id урока**, а `data.learn_id` — **id прохождения**;
  страница `/app/learn/<lesson_id>` берёт из URL именно lesson id;
- источник правды — `GET /api/learns/{learn}`: в корне ответа есть
  `grader_comment` (актуальные штрихи). После обновления их нужно положить в
  IndexedDB (`useLearnDBcache.updateLearnGraderComment`) и отрисовать;
- если вкладок нет, сигнал нигде не сохраняется: SW не создаёт уведомление.
  Это нормально — комментарии уже лежат в БД, страница увидит их при
  следующем открытии/загрузке;
- сигнал идемпотентен: повторный push или два push подряд означают лишь
  «перезапроси актуальное состояние».

### 4.6 Обработка служебных push учителю `learnSaved` / `learnDone`

Контракт — §2.8. Оба push приходят в SW так же, как остальные, и пересылаются
в открытые вкладки через `postMessage({ type: 'push', payload })`.

Отличия для клиента:

- получатель — **учитель**, поэтому обрабатывать их нужно в teacher-контексте;
- `data.learn_id` — id прохождения, `data.lesson_id` — id урока,
  `data.student_id` — ученик;
- `learnSaved` может приходить часто (автосохранение), `learnDone` — один раз
  при отправке на проверку.

Пример расширения обработчика из §4.5:

```ts
const LEARN_SAVED_PREFIX = 'learnSaved:'
const LEARN_DONE_PREFIX = 'learnDone:'

navigator.serviceWorker.addEventListener('message', (event) => {
  if (event.data?.type !== 'push') return

  const payload = event.data.payload as {
    type?: unknown
    data?: { learn_id?: unknown; lesson_id?: unknown; student_id?: unknown }
  } | undefined

  const type = typeof payload?.type === 'string' ? payload.type : ''
  const learnId = Number(payload?.data?.learn_id)

  if (type.startsWith(LEARN_SAVED_PREFIX) || type.startsWith(LEARN_DONE_PREFIX)) {
    const isDone = type.startsWith(LEARN_DONE_PREFIX)

    // Если открыта страница проверки этого прохождения — перезапросить
    // GET /learns/{learn_id} и обновить ответы/статус.
    // Если открыт список прохождений — обновить список (GET /teacher/learns).
    void onTeacherLearnActivity({ learnId, isDone })
    return
  }

  // остальные push — как раньше (счётчик уведомлений и т.п.)
})
```

Рекомендации:

- не показывать системное уведомление на каждый `learnSaved` — это шум;
  достаточно тихо обновить открытый экран;
- `learnDone` можно использовать как триггер «появилась работа на проверку»
  (обновить бейдж/список), не создавая запись в `notifications`;
- если вкладок учителя нет, сигнал не сохраняется: актуальные данные он увидит
  при следующем открытии страницы.

---

## 5. Проверка end‑to‑end

1. `php artisan webpush:vapid` → ключи в `.env` → `php artisan config:clear`.
2. Открыть `http://stedam.localhost/app`, войти, включить уведомления в профиле.
3. DevTools → Application → Service Workers: `/app/sw.js` активен, scope `/app/`.
4. В БД появится запись в `push_subscriptions`.
5. Триггернуть database‑уведомление, например через RequestedAction
   (создать запрос и дождаться перехода в `approved`/`rejected`) или вручную:

   ```bash
   docker exec stedam-laravel.test-1 php artisan tinker --execute="\
     \App\Models\User::first()->notify(new class extends \Illuminate\Notifications\Notification { \
       public function via(\$n): array { return ['database']; } \
       public function toArray(\$n): array { return ['title' => 'Test']; } \
     });"
   ```

6. Ожидаемо: в `storage/logs/laravel.log` нет `WebPush send failed`,
   в браузере показывается notification с текстом `NewNotifications`,
   клик открывает указанный `url`.
7. Негативный кейс: удалить подписку в настройках браузера и отправить push —
   бэкенд получит `410` и удалит строку из `push_subscriptions`.
8. Служебный push об изменении комментариев:
   - ученик открывает страницу `/app/learn/<lesson_id>` и включает push;
   - учитель-владелец связи меняет штрихи-комментарии и сохраняет их
     (`POST /api/learns/{learn}/save-comments`);
   - в DevTools → Application → Service Workers сообщение `push` содержит
     `payload.type = "LessonCommentsChanged:<lesson_id>"`;
   - повторное сохранение тех же штрихов (без изменений) нового push не даёт;
   - если ученик не подписан на push, запрос `save-comments` всё равно
     успешен, а push просто не отправляется.

   Быстрая проверка бэкенда без UI (нужна подписка ученика с известным id):

   ```bash
   docker exec stedam-laravel.test-1 php artisan tinker --execute="\
     \Illuminate\Support\Facades\Event::dispatch(new \App\Domain\Learn\Events\LearnCommentsChanged(\
       new \App\Domain\Learn\ValueObjects\LearnId(1),\
       new \App\Domain\Learn\ValueObjects\LessonId(2),\
       new \App\Domain\Learn\ValueObjects\UserId(3),\
     ));"
   ```

   > При `QUEUE_CONNECTION=redis` событие попадёт в очередь — проверь, что
   > `queue-worker` запущен.
9. Служебные push учителю:
   - учитель — автор урока и прямой учитель ученика — включает push;
   - ученик сохраняет ответы (`PATCH /api/learn/save`) → учителю приходит
     `learnSaved:<learn_id>`;
   - ученик отправляет прохождение (`POST /api/learns/{learn}/done`) → учителю
     приходит `learnDone:<learn_id>`;
   - в `GET /api/notifications` у учителя появляется уведомление с
     `type = "studentDoneLearn"`, `data.learn_id`, `data.user`, `data.lesson`;
     на него автоматом уходит push `NewNotifications`;
   - если урок принадлежит другому автору или связь teacher → student
     отсутствует/завершена, ни push, ни уведомления нет;
   - у ученика push при этом не появляется (адресат — учитель).

   Быстрая проверка бэкенда без UI (id взять из тестовой БД):

   ```bash
   docker exec stedam-laravel.test-1 php artisan tinker --execute="\
     \Illuminate\Support\Facades\Event::dispatch(new \App\Domain\Learn\Events\LearnSaved(\
       new \App\Domain\Learn\ValueObjects\LearnId(1),\
       new \App\Domain\Learn\ValueObjects\LessonId(2),\
       new \App\Domain\Learn\ValueObjects\UserId(3),\
     ));"
   ```
10. Уведомление об оценке:
    - преподаватель оценивает `done`-прохождение
      (`POST /api/learns/{learn}/grade`, `grade` 0..1);
    - у ученика в `GET /api/notifications` появляется элемент с
      `type = "studentGradedLearn"`, `data.learn`, `data.user`,
      `data.grade`, `data.learn_id`;
    - в тексте — токены `$grade`, `$learn`, `$user`; оценку фронт
      форматирует сам из `data.grade`;
    - на уведомление автоматом уходит push `NewNotifications`
      (если у ученика есть подписка).

---

## 6. Диагностика

| Симптом | Причина / решение |
|---|---|
| `WebPush send failed ... status: 401/403` | `PUSH_VAPID_*` не совпадают или ключи сменены после подписки — перегенерировать и переподписать клиентов |
| push‑ы не приходят, в логе `WebPush send failed ... 410` | подписка протухла, клиент должен подписаться заново |
| `endpoint` сохранён, но push нет | проверь `PUSH_ENABLED` и что уведомление реально в канале `database` |
| `ServiceWorker registration failed` | `sw.js` не в корне origin или отдан не с `Content-Type: application/javascript` |
| `applicationServerKey` невалиден | `publicKey` из API не base64url‑декодирован перед subscribe |
| `PERMISSION_DENIED` | запрос разрешения без user gesture |
| не приходит `LessonCommentsChanged` | проверь: у ученика есть `push_subscriptions`; штрихи реально изменились (не пересохранены те же); `PUSH_ENABLED=true`; при `QUEUE_CONNECTION=redis` запущен queue-worker; слушатель зарегистрирован в `WebPushServiceProvider` |
| `LessonCommentsChanged` приходит на каждое сохранение | writer не видит изменения: проверь, что сравнивается канонический JSON (порядок ключей объектов не должен считаться изменением), и что фронт не добавляет в штрихи меняющиеся служебные поля |
| не приходит `learnSaved` / `learnDone` | проверь: у **автора урока** есть `push_subscriptions`; автор урока — действующий прямой учитель владельца прохождения (`user_relations`); `PUSH_ENABLED=true`; при `QUEUE_CONNECTION=redis` запущен queue-worker; слушатель зарегистрирован на оба события в `WebPushServiceProvider` |
| `learnSaved` приходит слишком часто | так и задумано: push уходит на каждое серверное сохранение. Если автосохранение не должно беспокоить учителя, фронт ученика должен использовать локальный `silent`-режим `saveLearn`, не отправляя запрос на сервер |
| не появляется `studentDoneLearn` | проверь: `learnDone` реально произошёл; автор урока — действующий прямой учитель ученика; слушатель `SendStudentDoneLearnNotification` зарегистрирован в `AppServiceProvider`; при `QUEUE_CONNECTION=redis` запущен queue-worker |
| `studentDoneLearn` есть в БД, но push `NewNotifications` нет | проверь `push_subscriptions` у учителя и регистрацию слушателя `NotificationSent` в `WebPushServiceProvider` |
| не появляется `studentGradedLearn` | проверь: оценка действительно выставлена через `POST /learns/{learn}/grade`; слушатель `SendStudentGradedLearnNotification` зарегистрирован в `AppServiceProvider`; при `QUEUE_CONNECTION=redis` запущен queue-worker |
| у `studentGradedLearn` странная отметка в тексте | бэкенд оценку не форматирует: в тексте токен `$grade`, значение — `data.grade` (0–1); фронт должен подставить его в нужной шкале |

---

## 7. Возможные улучшения (не обязательны)

- группировка push по `tag` в `showNotification` (`tag: 'notifications'`) —
  чтобы несколько уведомлений не плодили стопку;
- подпись `data.notifications_count`/дайджест вместо фиксированного текста;
- вынести VAPID ключи в secrets‑хранилище прод‑окружения.
