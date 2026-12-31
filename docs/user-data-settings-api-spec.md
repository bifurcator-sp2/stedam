# Настройки профиля (user_data.settings): контракт для фронтенда

> Статус: реализовано.
> Контракт для фронтенда и бэкенда. При расхождении с кодом — править оба.
>
> Базовый префикс: /api. Все ответы — JSON, даты — ISO-8601 (UTC).
>
> Связанные файлы:
> - app/Http/Controllers/Api/UserDataController.php — валидация и отдача профиля;
> - app/Models/UserData.php — `DEFAULT_SETTINGS` и `getSettingsAttribute()`;
> - tests/Feature/Api/UserDataGlobalSearchSettingTest.php — тесты нового ключа;
> - tests/Feature/Api/UserDataInkSettingsTest.php — тесты рукописного ввода;
> - docs/city-resolution-api-spec.md — контракт поля `city` (не входит в `settings`);
> - docs/user-avatar-api-spec.md — аватар пользователя (ключ `avatar` в этом ответе).

---

## 1. Где хранятся настройки

Настройки пользователя лежат в таблице `user_data`, колонка `settings`
(`jsonb`, nullable). Одна строка на пользователя, связь `user_data.user_id`.

`settings` — единый JSON-объект. Его нельзя обновить частично на уровне
отдельного ключа: в API есть только `GET/PUT/PATCH /api/user-data`, а при
передаче поля `settings` оно сохраняется целиком (см. §3.2).

Миграция для новых ключей не требуется: колонка уже `jsonb`.

---

## 2. Формат settings

    {
      "use_global_search_on_desktops": true,
      "ink": {
        "penSize": 1.5
      }
    }

| Ключ | Тип | По умолчанию | Описание |
|---|---|---|---|
| `use_global_search_on_desktops` | boolean | `true` | Использовать глобальный поиск на десктопе. |
| `ink` | object | — | Настройки рукописного ввода (группа существует отдельно, см. §2.2). |

Других ключей в `settings` сейчас нет. Неизвестные ключи внутри `settings`
отбрасываются валидатором при сохранении.

### 2.1. use_global_search_on_desktops

- Тип — булев: `true` / `false`.
- Значение по умолчанию — `true`.
- Если ключа нет в строке `user_data` (старые записи), в ответе API всегда
  будет `true`.
- `null` при чтении также трактуется как `true`.
- Явно сохранённый `false` сохраняется и возвращается как `false`.
- API нормализует ответ к настоящему JSON boolean.

На бэкенде допустимы также `1` / `0` (правило Laravel `boolean`), но
фронтенду следует всегда отправлять именно `true` / `false`.

### 2.2. Группа settings.ink (для полноты контракта)

Валидируемые поля рукописного ввода. Диапазоны совпадают с фронтовым
`pen.js` / `Whiteboard.vue`:

| Поле | Тип | Допустимые значения | Описание |
|---|---|---|---|
| `penSize` | number | 0.2..20 | Толщина пера, px (фронт хранит дробную половину радиуса). |
| `eraserSize` | integer | 1..200 | Размер ластика. |
| `bg` | string | `none`, `lined`, `grid`, `dots` | Фон доски. |
| `bgOpacity` | number | 0..1 | Прозрачность фона. |
| `bgScale` | number | 0.1..5 | Масштаб фона. |
| `bgColor` | string | `#RRGGBB` или `#RGB` | Цвет фона. |
| `pressureEnabled` | boolean | — | Учитывать давление пера. |
| `minPressureWidth` | number | 0.1..1 | @deprecated, легаси-кривая давления. |
| `maxPressureWidth` | number | 1..3 | @deprecated, легаси-кривая давления. |
| `smoothingEnabled` | boolean | — | Включено сглаживание. |
| `smoothing` | number | 0..100 | Сила сглаживания. |
| `pscale` | number | 0..3 | Прибавка радиуса при полном давлении. |
| `penOnly` | boolean | — | Писать можно только пером (не пальцем/мышью). |
| `stabilizer` | integer | 0..100 | Стабилизатор штриха. |
| `focal` | number | 0..3 | Вытянутость пятна пера. |
| `penAngle` | number | 0..180 | Угол наклона пятна, градусы. |
| `hardness` | number | 0..100 | Жёсткость краёв пятна, %. |
| `tiltEnabled` | boolean | — | Учитывать наклон пера (`tiltX`/`tiltY`). |

Фронту не нужно валидировать эти значения самостоятельно — сервер вернёт
`422` с ошибкой по конкретному полю. Но не выходите за диапазоны, чтобы
не терять изменения.

---

## 3. API

### 3.1. GET /api/user-data

Требует авторизацию (`auth:sanctum`), возвращает профиль текущего
пользователя. Поле `settings` присутствует всегда и является объектом
(дефолты добираются accessor-ом модели).

Ключ `avatar` (`{url, thumbnail}` или `null`) описан в
[`docs/user-avatar-api-spec.md`](user-avatar-api-spec.md). Если аватара
ещё нет, `GET /api/user-data` автоматически создаст дефолтный
DiceBear-аватар и вернёт его в этом ключе.

Пример ответа (показаны только поля, относящиеся к настройкам):

    {
      "id": 10,
      "user_id": 42,
      "first_name": "Иван",
      "settings": {
        "use_global_search_on_desktops": true,
        "ink": {
          "penSize": 1.5
        }
      }
    }

Если у пользователя ещё нет сохранённых настроек:

    {
      "id": 10,
      "user_id": 42,
      "first_name": "Иван",
      "settings": {
        "use_global_search_on_desktops": true
      }
    }

### 3.2. PUT/PATCH /api/user-data

Обновляет профиль текущего пользователя. Достаточно передать только поля,
которые меняются; остальные поля профиля не затрагиваются. Но если передан
`settings`, он сохраняется **целиком**.

Важно: если отправить только новый ключ, остальные настройки будут потеряны:

    // Так делать нельзя, если в settings есть ink или другие ключи:
    {
      "settings": {
        "use_global_search_on_desktops": false
      }
    }

Правильно — отправить весь объект настроек, полученный из GET, с
изменённым ключом:

    {
      "settings": {
        "use_global_search_on_desktops": false,
        "ink": {
          "penSize": 1.5
        }
      }
    }

Правила валидации:

- `settings` — объект (array) или `null`;
- `settings.use_global_search_on_desktops` — boolean или `null`;
- `settings.ink` и его поля — по таблице §2.2;
- неизвестные ключи внутри `settings`/ `settings.ink` отбрасываются.

Ответ — профиль в том же формате, что в §3.1. Обычно `200`; если профиля
ещё не было и запрос его создал — `201`.

Пример успешного ответа:

    {
      "id": 10,
      "user_id": 42,
      "settings": {
        "use_global_search_on_desktops": false,
        "ink": {
          "penSize": 1.5
        }
      }
    }

Пример ошибки валидации (`422`):

    {
      "message": "...",
      "errors": {
        "settings.use_global_search_on_desktops": ["..."]
      }
    }

Ошибки — стандартные ошибки Laravel Validator (текст зависит от локали).
Для неавторизованного запроса — `401`.

---

## 4. Сценарий фронтенда

1. При загрузке профиля взять `userData.settings.use_global_search_on_desktops`.
2. Если ключа нет (старый кэш/старый ответ), показать переключатель
   включённым: `settings?.use_global_search_on_desktops ?? true`.
3. При переключении сохранить всё `settings`, а не только новый ключ:

    ```ts
    const currentSettings = userData.value?.settings ?? {};

    await api.put('/user-data', {
      settings: {
        ...currentSettings,
        use_global_search_on_desktops: nextValue,
      },
    });
    ```

4. Использовать ответ PUT как актуальное состояние (в нём все дефолты уже
   нормализованы сервером) и обновить локальный стор. Если запрос упал —
   вернуть переключатель к предыдущему значению и показать ошибку.
5. Аналогично для `ink` — менять только нужное поле, но отправлять весь
   объект `settings` вместе с `ink`.

Для формы профиля, которая уже шлёт `settings: userData.settings`, новый
ключ попадёт в запрос автоматически, как только `GET /api/user-data`
вернул его в ответе.

---

## 5. Совместимость и дефолты

- Новых миграций нет: ключ хранится внутри существующей `jsonb`-колонки.
- У старых записей ключа может не быть в БД. API всё равно вернёт
  `use_global_search_on_desktops: true`, поэтому фронт может считать
  поведение включённым по умолчанию.
- Ключ попадёт в БД при первом сохранении `settings` (в том числе при
  сохранении настроек `ink` из формы профиля — она отправляет весь
  `settings`).
- Явное `false` сохраняется как `false` и не подменяется дефолтом.

---

## 6. Тестирование

- `tests/Feature/Api/UserDataGlobalSearchSettingTest.php`:
  - GET без сохранённых настроек возвращает `true`;
  - PUT с `false` сохраняет `false` вместе с `ink`;
  - небулево значение отклоняется с `422`.
- `tests/Feature/Api/UserDataInkSettingsTest.php` — регрессия группы `ink`.

Запуск (в контейнере приложения):

    docker exec stedam-laravel.test-1 php artisan test \
      tests/Feature/Api/UserDataGlobalSearchSettingTest.php \
      tests/Feature/Api/UserDataInkSettingsTest.php
