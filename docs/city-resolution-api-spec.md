# Города: резолв, хранение и универсальный API

> Статус: реализовано (v1).
> Контракт для фронтенда и бэкенда. При расхождении с кодом — править оба.
>
> Базовый префикс: /api. Все ответы — JSON, даты — ISO-8601 (UTC).
> Маршруты городов публичные (без auth:sanctum), с throttle 60 запросов
> в минуту на IP. GET /api/countries по-прежнему публичный.
>
> Связанные файлы:
> - config/geo.php — реестр провайдеров и настройки поиска;
> - app/Application/Cities/ — DTO, интерфейс, фабрика, исключения;
> - app/Infrastructure/Cities/Resolvers/ — реализации провайдеров;
> - app/Http/Controllers/Api/CityController.php — HTTP-слой;
> - app/Http/Controllers/Api/UserDataController.php — запись user_data.city;
> - app/Models/Country.php, app/Models/UserData.php;
> - миграции 2026_12_28_120000_add_city_provider_to_countries_table,
>   2026_12_28_120001_change_user_data_city_to_jsonb.

---

## 1. Задача и границы

Пользователь хранит город в user_data.city. Для российских пользователей
источник — ФИАС Public API (ФНС), для остальных стран — GeoNames. Провайдер
выбирается **на бэкенде по стране**, фронтенд не знает, какой провайдер
используется, и получает города в одной универсальной схеме.

В границы входят:

1. колонка countries.city_provider — ключ провайдера для страны;
2. JSONB-колонка user_data.city с единой схемой;
3. поиск городов по стране и получение города по идентификатору провайдера;
4. фабрика резолверов и контракт CityResolverInterface;
5. валидация города при сохранении профиля.

Вне границ v1:

- геокодирование координат (reverse geocoding) и определение города по IP;
- единый канонический ID города между провайдерами и дедупликация городов
  из разных источников;
- автоопределение города по языку/локали пользователя;
- локальная база городов (self-hosted);
- интеграция DaData, Nominatim и национальных реестров (рассмотрены в §3.3,
  но не подключены).

---

## 2. Данные

### 2.1. Страна: countries.city_provider

Колонка:

    city_provider varchar(32) null

- Значение — ключ из config/geo.php -> providers: fias, geonames (v1).
- null или пустая строка означает config('geo.default_provider')
  (по умолчанию geonames).
- Поле не является внешним ключом: реестр провайдеров — конфиг.
- GET /api/countries и GET /api/countries/{country} отдают city_provider;
  фронтенд может показывать его только для отладки.
  **Выбирать API по этому полю на фронте нельзя** — выбор делает бэкенд.

Миграция проставляет существующим странам: RU -> fias,
остальные -> geonames. CountrySeeder добавляет страны СНГ и Грузию
и задаёт то же соответствие.

### 2.2. Город: user_data.city (JSONB)

Единая схема города — и для хранения, и для ответа API. Поля:

| Поле | Тип | Обязательность | Описание |
|---|---|---|---|
| name | string(255) | да | Название города для отображения: «Казань», «Алматы». |
| region | string(255) или null | нет | Регион/область/штат: «Республика Татарстан (Татарстан)», «Алматы». У федеральных городов РФ — null. |
| country_code | string(2) | да у провайдерского города | ISO 3166-1 alpha-2, верхний регистр: RU, KZ. |
| source | string | да | Ключ провайдера: fias, geonames, либо user для ручного ввода/старых данных. |
| source_id | string или null | да для провайдерского города | ID города у провайдера. FIAS — GUID, GeoNames — числовой geonameId. |
| source_id_type | string или null | да для провайдерского города | object_guid, geoname_id; для ручного города — manual. |
| lat | number (-90..90) или null | нет | Широта. ФИАС её не отдаёт -> null. |
| lon | number (-180..180) или null | нет | Долгота. ФИАС её не отдаёт -> null. |
| status | enum | нет | verified (из провайдера), unverified (ручной/старый), manual. По умолчанию: провайдер -> verified, user -> unverified. |
| raw | string(255) или null | нет | Исходная строка поиска/ввода. |
| resolved_at | ISO-8601 или null | нет | Когда город был получен от провайдера. Для провайдерского города при отсутствии бэкенд ставит текущее время. |

Пример:

    {
      "name": "Казань",
      "region": "Республика Татарстан (Татарстан)",
      "country_code": "RU",
      "source": "fias",
      "source_id": "93b3df57-4c89-44df-ac42-96f05e9cd3b9",
      "source_id_type": "object_guid",
      "lat": null,
      "lon": null,
      "status": "verified",
      "raw": "Казань",
      "resolved_at": "2026-12-28T09:00:00.000000Z"
    }

Правила:

- Идентичность города в вашей системе — пара source + source_id
  (плюс страна для контекста). name никогда не используется как ключ.
- source_id всегда строка, даже если у провайдера это число.
- При смене провайдера страны старые записи не переписываются: у них остаётся
  свой source/source_id, имя для отображения доступно без провайдера.
  Перепроверить/обновить город можно через GET /api/cities/{provider}/{id}.
- Название для UI — city.name, при наличии city.region добавляется
  для различения тёзок: «Казань, Республика Татарстан (Татарстан)».

### 2.3. Переход со строкового city

Раньше user_data.city был varchar(255). Миграция
2026_12_28_120001_change_user_data_city_to_jsonb переводит колонку в
jsonb и конвертирует старые строки:

    {
      "name": "Пекин",
      "country_code": "CN",
      "source": "user",
      "source_id": null,
      "source_id_type": "manual",
      "lat": null,
      "lon": null,
      "status": "unverified",
      "raw": "Пекин",
      "resolved_at": null
    }

country_code подставляется из user_data.country_id, если он заполнен.
Строковый город в API больше не принимается: клиент должен присылать объект.
Для старых записей это будет source: "user", которые валидация принимает.

---

## 3. Провайдеры

### 3.1. Реестр и выбор

config/geo.php:

    'default_provider' => env('CITY_DEFAULT_PROVIDER', 'geonames'),

    'providers' => [
        'fias' => [
            'label' => 'ФИАС (ФНС России)',
            'class' => FiasCityResolver::class,
            'base_url' => ..., 'token_url' => ..., 'token_request_url' => ...,
            'token_cache_ttl' => 1800, 'timeout' => 10,
        ],
        'geonames' => [
            'label' => 'GeoNames',
            'class' => GeoNamesCityResolver::class,
            'base_url' => ..., 'username' => env('GEONAMES_USERNAME'),
            'timeout' => 10,
        ],
    ],

Алгоритм выбора:

1. Country.city_provider;
2. если пусто — geo.default_provider;
3. CityResolverFactory::make(provider) создаёт класс из
   providers[provider].class, передавая ему массив конфига;
4. если провайдер не зарегистрирован или не настроен
   (isConfigured() === false) — CityProviderNotConfiguredException.

ФИАС при запросе не-РФ страны возвращает пустой список (защита от
неверной конфигурации).

### 3.2. Выбранное соответствие стран

| Страны | ISO2 | city_provider |
|---|---|---|
| Россия | RU | fias |
| Армения, Азербайджан, Беларусь, Грузия, Казахстан, Киргизия, Молдова, Таджикистан, Туркменистан, Украина, Узбекистан | AM, AZ, BY, GE, KG, KZ, MD, TJ, TM, UA, UZ | geonames |
| Все остальные (включая страны вне списка) | — | geonames по умолчанию |

Грузия добавлена в сидер как соседняя страна, хотя формально не входит в СНГ.
Для остальных стран мира GeoNames тоже работает как глобальный провайдер.

### 3.3. Рассмотренные провайдеры для СНГ

| Провайдер | Покрытие | Доступ и лимиты | Идентификатор / данные | Решение |
|---|---|---|---|---|
| **ФИАС Public API (ФНС)** | RU | Бесплатно, без регистрации и ключа; токен — GET fias.nalog.ru/Home/GetSpasSettings?url=..., затем заголовок master-token. Публичного SLA и документированной квоты нет. | object_guid; иерархия до города, регион, коды ФИАС/КЛАДР; координат нет. | Используется для RU. |
| **GeoNames** | Весь мир, включая СНГ | Бесплатно, нужен username; 30 000 кредитов/сутки и 2 000/час на username; данные CC BY 4.0, коммерческое использование разрешено. | geonameId, name, adminName1, страна, координаты, население. | Используется для всех стран, кроме RU (в т. ч. СНГ). |
| **DaData** | Весь мир; РФ до квартиры, BY/KZ/UZ до дома, остальные — до города | API-ключ; бесплатно до 10 000 запросов/сутки, далее подписка. | Для России — ФИАС/КЛАДР, для BY/KZ/UZ — OpenStreetMap, для остальных — GeoNames (geoname_id). | Не подключён в v1: для городов достаточно прямого GeoNames; ценен, если позже понадобятся адреса BY/KZ/UZ до дома. |
| **Nominatim (OSM)** | Весь мир | Бесплатно, без ключа; не более 1 запроса/сек, обязателен User-Agent, **автодополнение запрещено** политикой, результаты надо кэшировать, атрибуция ODbL. | place_id (+ osm_type/osm_id), координаты, адрес. | Не подключён: поиск в UI обычно автодополнение. Допустим только как fallback для явного поиска/self-hosted. |
| **Национальные реестры адресов** | BY, KZ, UZ, UA и др. | Единого публичного бесплатного API для СНГ нет: Беларусь — регламентированный доступ к реестру адресов НКА; Казахстан — государственный адресный регистр и сторонние платные API (Qaida); Узбекистан — открытые наборы данных/неофициальные API; Украина — разрозненные открытые данные городов (например, Киева), не единый сервис. | Разные, часто без публичного поиска по названию. | В v1 не интегрируем: высокая стоимость подключения и неоднородность. При необходимости — отдельные резолверы по стране. |

Вывод: для **поиска городов** в СНГ без договоров и лишних зависимостей
используется GeoNames. DaData оставлен как очевидный апгрейд для
BY/KZ/UZ, Nominatim — только для сценариев без автодополнения.

### 3.4. Настройки окружения

    GEONAMES_USERNAME=your_geonames_login   # обязателен для geonames
    CITY_DEFAULT_PROVIDER=geonames
    # опционально:
    # FIAS_BASE_URL=https://fias-public-service.nalog.ru/api/spas/v2.0
    # FIAS_TOKEN_URL=https://fias.nalog.ru/Home/GetSpasSettings
    # FIAS_TOKEN_REQUEST_URL=https://fias.nalog.ru/
    # FIAS_TIMEOUT=10
    # FIAS_TOKEN_CACHE_TTL=1800
    # GEONAMES_BASE_URL=https://secure.geonames.org
    # GEONAMES_TIMEOUT=10
    # CITY_SEARCH_MIN_LENGTH=2
    # CITY_SEARCH_MAX_LENGTH=100
    # CITY_SEARCH_DEFAULT_LIMIT=10
    # CITY_SEARCH_MAX_LIMIT=20
    # CITY_SEARCH_CACHE_TTL=900

Без GEONAMES_USERNAME поиск для не-РФ стран вернёт 503
city_provider_not_configured. Это осознанное состояние: лучше явная ошибка
настройки, чем поиск без провайдера.

---

## 4. Архитектура

    GET /api/cities/search?country=KZ&q=Алматы
            |
            v
    CityController::search
      |- валидация country/q/limit
      |- Country::where('iso2', ...)->where('is_active', true)
      |- CityResolverFactory::forCountry($country)
      |    |- providerFor(Country) -> city_provider ?? default_provider
      |    |- make(provider) -> config('geo.providers.<provider>.class')
      |          |- GeoNamesCityResolver (или FiasCityResolver)
      |- Cache::remember(key, ttl, resolver->search(...))
      |- JSON { data: CityData[], meta }

### 4.1. Компоненты

- App/Application/Cities/DTOs/CityData — readonly DTO, toArray().
- App/Application/Cities/Ports/CityResolverInterface:
  provider(): string, isConfigured(): bool,
  search(string $query, string $countryCode, int $limit): CityData[],
  find(string $sourceId): ?CityData.
- App/Application/Cities/CityResolverFactory — выбирает и создаёт резолвер.
- CityProviderException — провайдер недоступен/вернул ошибку (HTTP 502).
- CityProviderNotConfiguredException — неизвестный провайдер или нет
  настроек (HTTP 503).
- FiasCityResolver — ФИАС: кэш токена (30 мин), до 2 попыток при 5xx/сетевой
  ошибке, повтор запроса при 401/403 с обновлённым токеном, фильтр городов
  (уровень 5, а Москва/СПб/Севастополь/Байконур — уровень региона с full_name,
  начинающимся на «город »). ФИАС периодически отвечает 500 на поисковые
  запросы; после повторов это станет 502 city_provider_error.
- GeoNamesCityResolver — поиск featureClass=P, сортировка по населению,
  lang по локали приложения (ru/en); find через getJSON; до 2 попыток при
  5xx/сетевой ошибке.
- CityController — валидация, HTTP-ошибки, кэш поиска.

### 4.2. Кэширование

- Результат поиска: geo.search.cache_ttl (900 с), ключ включает
  провайдера, страну, локаль, lower(query), лимит. Поэтому одинаковые
  поисковые запросы не тратят квоту провайдера.
- Токен ФИАС: geo.providers.fias.token_cache_ttl (1800 с).
- find по провайдеру не кэшируется (в v1).
- При изменении провайдера у страны старые результаты поиска остаются в кэше
  до истечения TTL; это допустимо, ключ содержит provider.

### 4.3. Ошибки провайдеров

CityController ловит CityProviderNotConfiguredException (503) и
CityProviderException (502), пишет их в лог через report() и возвращает JSON:

    {
      "message": "Не удалось получить данные о городах. Попробуйте позже.",
      "code": "city_provider_error",
      "provider": "geonames"
    }

Тексты сообщений провайдера (включая сетевые) не отдаются наружу.

### 4.4. Как добавить провайдера

1. Создать класс в app/Infrastructure/Cities/Resolvers/, реализующий
   CityResolverInterface.
2. Добавить запись в config/geo.php -> providers:
   label, class, настройки и timeout.
3. Убедиться, что provider() возвращает тот же ключ, что и source в
   CityData (fias, geonames, ...).
4. Прописать ключ в countries.city_provider нужным странам (через сидер,
   миграцию или Filament).
5. Добавить тест с Http::fake() для маппинга ответа и ошибок.
6. Обновить §3–§6 этой спеки.

Фабрика и контроллер при этом не меняются.

---

## 5. HTTP-контракт

### 5.1. Общий формат города (City)

Совпадает с user_data.city (§2.2). Во всех ответах города присутствуют
все поля; отсутствующие значения — null. status у результатов из
провайдера — verified.

### 5.2. Поиск городов

GET /api/cities/search

Query:

| Параметр | Тип | Обязателен | Описание |
|---|---|---|---|
| country | string(2) | да | ISO 3166-1 alpha-2, регистр не важен. Страна должна существовать и быть активной. |
| q | string | да | Строка поиска, после trim 2..100 символов. |
| limit | int | нет | 1..20, по умолчанию 10. |

Пример:

    curl 'https://api.example.ru/api/cities/search?country=RU&q=Казань'
    curl 'https://api.example.ru/api/cities/search?country=KZ&q=Алматы&limit=5'

Ответ 200:

    {
      "data": [
        {
          "name": "Казань",
          "region": "Республика Татарстан (Татарстан)",
          "country_code": "RU",
          "source": "fias",
          "source_id": "93b3df57-4c89-44df-ac42-96f05e9cd3b9",
          "source_id_type": "object_guid",
          "lat": null,
          "lon": null,
          "status": "verified",
          "raw": "Казань",
          "resolved_at": "2026-12-28T09:00:00.000000Z"
        }
      ],
      "meta": {
        "country_code": "RU",
        "provider": "fias",
        "query": "Казань",
        "limit": 10,
        "count": 1
      }
    }

meta.provider — фактически выбранный провайдер (для отладки и аналитики).
meta.count — число полученных городов. Пустой data — нормальный ответ.

Ошибки:

| HTTP | code | Когда |
|---|---|---|
| 422 | — | country / q / limit не прошли валидацию |
| 404 | country_not_found | страна не найдена или is_active = false |
| 429 | — | превышен throttle 60/мин на IP |
| 502 | city_provider_error | провайдер недоступен / вернул ошибку / сеть |
| 503 | city_provider_not_configured | провайдер не зарегистрирован или не настроен |

### 5.3. Получение города по идентификатору

GET /api/cities/{provider}/{cityId}

- provider — ключ из config/geo.php (fias, geonames).
- cityId — source_id города: GUID для FIAS, числовой geonameId для GeoNames.
- Используется для обновления отображаемого названия по сохранённому
  city.source + city.source_id и для ссылок на город.

Ответ 200:

    {
      "data": {
        "name": "Алматы",
        "region": "Алматы",
        "country_code": "KZ",
        "source": "geonames",
        "source_id": "1526384",
        "source_id_type": "geoname_id",
        "lat": 43.25667,
        "lon": 76.92861,
        "status": "verified",
        "raw": null,
        "resolved_at": "2026-12-28T09:00:00.000000Z"
      }
    }

Ошибки: 404 city_provider_not_found, 404 city_not_found,
502 city_provider_error, 503 city_provider_not_configured,
429 (throttle).

У find поле raw всегда null: исходной строки поиска нет.

### 5.4. Ответы /api/countries

GET /api/countries и GET /api/countries/{country} дополнительно отдают
city_provider (строку или null). Это справочная информация; фронт не
должен сам использовать её для выбора внешнего API.

---

## 6. Сохранение города в user_data

POST /api/user-data, PUT/PATCH /api/user-data принимают поле city
как объект §2.2. Остальные поля профиля не меняются.

Правила валидации:

- city — только массив/объект (строка теперь 422);
- city.name и city.source обязательны при наличии city;
- city.source ∈ ключи config('geo.providers') + user;
- для источника-провайдера обязательны country_code, source_id,
  source_id_type (проверяется после основных правил);
- city.country_code — 2 буквы, приводится к верхнему регистру;
- city.lat ∈ [-90, 90], city.lon ∈ [-180, 180];
- city.status ∈ verified | unverified | manual;
- city.resolved_at — дата (ISO-8601);
- лишние ключи внутри city отбрасываются валидатором.

Нормализация перед записью:

- source = user: source_id = null, source_id_type = manual,
  status = unverified (если не передан); country_code может быть null
  (для старых ручных записей);
- источник-провайдер: status = verified и resolved_at = now(), если не
  переданы;
- country_code верхним регистром.

Пример запроса:

    curl -X PUT 'https://api.example.ru/api/user-data'       -H 'Authorization: Bearer <token>'       -H 'Content-Type: application/json'       -d '{
        "city": {
          "name": "Казань",
          "region": "Республика Татарстан (Татарстан)",
          "country_code": "RU",
          "source": "fias",
          "source_id": "93b3df57-4c89-44df-ac42-96f05e9cd3b9",
          "source_id_type": "object_guid",
          "lat": null,
          "lon": null,
          "status": "verified",
          "raw": "Казань",
          "resolved_at": "2026-12-28T09:00:00Z"
        }
      }'

Ответ /api/user-data теперь содержит "city": { ... } (объект), а не
строку. Для отображения использовать city.name (+ city.region).

Сервер **не перепроверяет** source_id у провайдера при сохранении: он
доверяет выбору фронта и валидирует только схему и допустимый источник.
Если нужна строгая проверка — предварительно вызвать
GET /api/cities/{provider}/{id} и сохранять только успешный ответ.

---

## 7. Сценарий фронтенда

1. Пользователь выбирает страну (или страна уже есть в профиле).
2. В поле «Город» — debounce ≥ 250–300 мс, минимум 2 символа; запрос:
   GET /api/cities/search?country=<ISO2>&q=<text>&limit=10.
   Запросы лучше кэшировать на фронте по country + q.
3. Показать data[].name и (если есть) data[].region; при выборе сохранить
   весь объект City из data[i].
4. Отправить выбранный объект в PUT/PATCH /api/user-data как city.
5. При отображении профиля брать city.name (и region), не делая
   дополнительных запросов. Если название могло устареть — при желании
   вызвать GET /api/cities/{source}/{source_id} и обновить кэш.
6. Если source = user и source_id = null — город введён вручную;
   для повторного выбора предложить поиск.

Не выбирайте провайдера на фронте по countries.city_provider: это
исключительно серверная настройка. Всегда используйте /api/cities/search.

---

## 8. Тестирование и проверка

- tests/Feature/Api/CityResolutionApiTest.php — 11 сценариев: поиск FIAS,
  федеральный город, кэш, GeoNames, fallback провайдера, find для обоих
  провайдеров, валидация, 404/503.
- tests/Feature/Api/UserDataCityTest.php — сохранение/чтение JSON-города,
  ручной город, обязательные поля провайдера, валидация.
- tests/Feature/Api/UserDomainsApiTest.php — отображение города в title
  домена (использует city.name).
- Внешние API в тестах замоканы через Http::fake(); живые запросы
  тесты не делают.

Быстрая проверка после миграции:

    docker exec stedam-laravel.test-1 php artisan migrate --force
    docker exec stedam-laravel.test-1 php artisan db:seed --class=CountrySeeder --force
    curl '$APP_URL/api/cities/search?country=RU&q=Казань'

Для не-РФ стран перед проверкой задайте GEONAMES_USERNAME.

---

## 9. Ограничения и развитие

- FIAS не отдаёт координаты — lat/lon = null для российских городов.
  Геокодирование координат (Nominatim/DaData/Яндекс) — отдельная задача.
- GeoNames отдаёт населённые пункты (featureClass=P), включая небольшие
  города/посёлки; сортировка по населению, но без жёсткого фильтра
  «только города». При необходимости добавить фильтр по population/fcode.
- Нет единого канонического ID города: «Алматы» из GeoNames и «Алматы» из
  будущего DaData будут разными source/source_id. Дедупликация — задача
  отдельного справочника городов.
- При отзыве/переименовании провайдера старые записи остаются читаемыми:
  имя хранится в user_data.city.name. Для обновления по ID нужен живой
  провайдер.
- Публичный поиск ограничен throttle по IP и кэшем; при росте нагрузки
  добавить отдельный лимит на пользователя/сессию и/или self-hosted GeoNames.
- Смена city_provider у страны применяется к новым поискам; пользовательские
  города не мигрируют автоматически.
