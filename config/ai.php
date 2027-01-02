<?php

declare(strict_types=1);

use App\Infrastructure\AI\Drivers\OpenAiCompatibleDriver;

/**
 * Конфигурация OpenAI-совместимых моделей.
 *
 * Провайдер — именованный набор доступа к API (deepseek, openai, локальный
 * vLLM и т.п.). Задачи выбирают провайдера через блок tasks или используют
 * default. Модель задаётся у провайдера и может быть переопределена для
 * конкретной задачи.
 *
 * Чтобы переключить все задачи на другого провайдера, достаточно
 * AI_PROVIDER=<ключ из providers>. Чтобы переключить только pregrade —
 * AI_PREGRADE_PROVIDER / AI_PREGRADE_MODEL.
 *
 * driver — ключ из блока drivers. Сейчас это один openai_compatible
 * драйвер; для нативного API (Anthropic, Gemini) достаточно добавить новый
 * класс-драйвер и строку в drivers, не меняя задачи.
 */
return [

    'default' => env('AI_PROVIDER') ?: 'deepseek',

    'providers' => [

        'deepseek' => [
            'driver' => 'openai_compatible',
            'base_url' => env('DEEPSEEK_API_URL', 'https://api.deepseek.com'),
            'api_key' => env('DEEPSEEK_API_KEY'),
            'model' => env('DEEPSEEK_VISION_MODEL', 'deepseek-v4-flash-vision-exp'),
            'max_tokens' => (int) env('DEEPSEEK_MAX_TOKENS', 2048),
            'timeout' => (int) env('DEEPSEEK_TIMEOUT', 120),

            // Некоторые reasoning-модели тратят max_tokens на размышления и
            // возвращают пустой content. Для них нужен запас max_tokens.
            'json_mode' => (bool) env('DEEPSEEK_JSON_MODE', true),
            'token_limit_param' => env('DEEPSEEK_TOKEN_LIMIT_PARAM', 'max_tokens'),
            'extra_headers' => [],
        ],

        'openai' => [
            'driver' => 'openai_compatible',
            'base_url' => env('OPENAI_API_URL', 'https://api.openai.com/v1'),
            'api_key' => env('OPENAI_API_KEY'),
            'model' => env('OPENAI_VISION_MODEL', 'gpt-4o-mini'),
            'max_tokens' => (int) env('OPENAI_MAX_TOKENS', 2048),
            'timeout' => (int) env('OPENAI_TIMEOUT', 120),
            'json_mode' => (bool) env('OPENAI_JSON_MODE', true),
            'token_limit_param' => env('OPENAI_TOKEN_LIMIT_PARAM', 'max_tokens'),
            'extra_headers' => [],
        ],

    ],

    /**
     * Точечные переопределения по задачам. Пустые provider/model означают
     * «взять из default / из выбранного провайдера».
     */
    'tasks' => [
        'learn.pre_grade' => [
            'provider' => env('AI_PREGRADE_PROVIDER'),
            'model' => env('AI_PREGRADE_MODEL'),
        ],

        // Импорт курсов: оценка объёма и генерация уроков. Если провайдер не
        // задан, используются default/provider модели из config/ai.php.
        'courses_import.estimate' => [
            'provider' => env('AI_COURSE_IMPORT_ESTIMATE_PROVIDER'),
            'model' => env('AI_COURSE_IMPORT_ESTIMATE_MODEL'),
        ],
        'courses_import.generate' => [
            'provider' => env('AI_COURSE_IMPORT_GENERATE_PROVIDER'),
            'model' => env('AI_COURSE_IMPORT_GENERATE_MODEL'),
        ],

        // Визуальный разбор страниц (course_import_harness): фото/растровые
        // иллюстрации и SVG. Если provider/model не заданы — используется
        // default-провайдер и его vision-модель.
        'courses_import.harness' => [
            'provider' => env('AI_COURSE_IMPORT_HARNESS_PROVIDER'),
            'model' => env('AI_COURSE_IMPORT_HARNESS_MODEL'),
        ],

        // Семантический фильтр дополнительных указаний пользователя.
        'courses_import.instructions' => [
            'provider' => env('AI_COURSE_IMPORT_INSTRUCTIONS_PROVIDER'),
            'model' => env('AI_COURSE_IMPORT_INSTRUCTIONS_MODEL'),
        ],
    ],

    /**
     * Тарифы LLM для оценки стоимости и учёта в llm_usages.
     *
     * Цены — за 1 млн токенов в валюте currency. Пока один общий тариф,
     * задаваемый через env; для отдельных provider/model можно добавить
     * переопределения в models['provider/model'] с теми же полями.
     */
    'pricing' => [
        'currency' => 'USD',
        'default' => [
            'input_per_million' => (float) env('AI_PRICE_INPUT_PER_MILLION', 0.15),
            'output_per_million' => (float) env('AI_PRICE_OUTPUT_PER_MILLION', 0.6),
        ],
        'models' => [],
    ],

    /**
     * Реестр драйверов: ключ из provider.driver → класс, реализующий
     * App\Application\AI\Ports\ChatDriverInterface.
     */
    'drivers' => [
        'openai_compatible' => OpenAiCompatibleDriver::class,
    ],

];
