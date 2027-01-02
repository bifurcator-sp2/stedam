<?php

declare(strict_types=1);

/**
 * Конфигурация импорта учебных курсов из файлов (docs/courses-extarctor.md).
 *
 * Импорт — временный bounded context: результат лежит файлами в приватном
 * хранилище и не связан с таблицами курсов/уроков. Меняем лимиты здесь, не
 * трогая код пайплайна.
 */
return [

    // Диск local: CourseImportStorage использует абсолютные пути для
    // извлечения документов (poppler/soffice) и атомарной записи JSON.
    'disk' => env('COURSE_IMPORT_DISK', 'local'),

    // Корень импортов внутри диска: courses_import/{user_id}/{import_id}/.
    'root' => 'courses_import',

    'retention_days' => (int) env('COURSE_IMPORT_RETENTION_DAYS', 7),

    // Дополнительный промпт пользователя, который можно передать при
    // согласовании оценки (POST /approve). Он не является частью course.json.
    'instructions' => [
        'max_chars' => (int) env('COURSE_IMPORT_INSTRUCTIONS_MAX_CHARS', 2000),
        // Семантический фильтр запускается только для достаточно длинных
        // указаний или больших курсов, где инструкции повторялись бы много раз.
        'filter' => [
            'enabled' => (bool) env('COURSE_IMPORT_INSTRUCTIONS_FILTER_ENABLED', true),
            'min_chars' => (int) env('COURSE_IMPORT_INSTRUCTIONS_FILTER_MIN_CHARS', 400),
            'min_chunks' => (int) env('COURSE_IMPORT_INSTRUCTIONS_FILTER_MIN_CHUNKS', 5),
        ],
    ],

    // Кто может пользоваться импортом. Список имён ролей Spatie через запятую.
    'allowed_roles' => env('COURSE_IMPORT_ALLOWED_ROLES', 'teacher,admin,methodologist'),

    'uploads' => [
        'max_kilobytes' => (int) env('COURSE_IMPORT_MAX_KB', 51200),
        // Изображения страниц (скан/архив) загружаются поштучно: один
        // файл — один импорт из одной страницы.
        'image_extensions' => ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp'],
        'extensions' => [
            'doc', 'docx', 'pdf', 'html', 'htm',
            'jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp',
        ],
    ],

    'limits' => [
        // Большие учебники (500+ страниц) разбиваются на логические части,
        // но итоговый курс может быть большим: лимиты подняты для одного курса.
        'max_pages' => (int) env('COURSE_IMPORT_MAX_PAGES', 1000),
        'max_images' => (int) env('COURSE_IMPORT_MAX_IMAGES', 1000),
        'max_text_characters' => (int) env('COURSE_IMPORT_MAX_CHARS', 5_000_000),
        'max_lessons' => (int) env('COURSE_IMPORT_MAX_LESSONS', 500),
        'max_total_blocks' => (int) env('COURSE_IMPORT_MAX_BLOCKS', 5000),
        'max_blocks_per_lesson' => (int) env('COURSE_IMPORT_MAX_BLOCKS_PER_LESSON', 200),
        'max_chunks' => (int) env('COURSE_IMPORT_MAX_CHUNKS', 500),
    ],

    'chunking' => [
        // Максимум символов HTML на один вызов LLM. При 12000 символов
        // вход укладывается в контекст и оставляет место на JSON-ответ.
        'max_chars' => (int) env('COURSE_IMPORT_CHUNK_CHARS', 12000),
        // Сколько символов исходника отдавать LLM на этапе оценки.
        'excerpt_chars' => 6000,
        // Даже если страницы пустые (скан), не отправляем в один вызов
        // больше этого числа рендеров страниц. 2 страницы — запас по лимиту
        // ответа модели: 4 насыщенные страницы скана уже давали >8192 токенов
        // и обрезанный JSON.
        'max_pdf_pages_per_chunk' => (int) env('COURSE_IMPORT_MAX_PDF_PAGES_PER_CHUNK', 2),
    ],

    'images' => [
        // Слишком маленькие картинки (маски, пиксели) не считаем
        // иллюстрациями и не отдаём в LLM.
        'min_width' => 32,
        'min_height' => 32,
        'max_bytes' => (int) env('COURSE_IMPORT_IMAGE_MAX_BYTES', 10485760),
        // Изображение больше этого размера остаётся в images/, но не
        // отправляется в LLM (экономия токенов).
        'llm_max_bytes' => (int) env('COURSE_IMPORT_IMAGE_LLM_MAX_BYTES', 5242880),
        'llm_max_per_chunk' => (int) env('COURSE_IMPORT_IMAGE_LLM_MAX_PER_CHUNK', 6),
        'allowed_mimes' => [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/bmp',
        ],
        'fetch' => [
            // Внешние картинки из HTML скачиваем только по http(s) и только
            // с публичных адресов (защита от SSRF).
            'enabled' => (bool) env('COURSE_IMPORT_FETCH_IMAGES', true),
            'timeout_seconds' => 10,
            'connect_timeout_seconds' => 5,
            'max_bytes' => (int) env('COURSE_IMPORT_FETCH_IMAGE_MAX_BYTES', 5242880),
        ],
    ],

    'pdf' => [
        'render_dpi' => (int) env('COURSE_IMPORT_PDF_DPI', 110),
        'jpeg_quality' => 75,
        // Рендер страниц даёт vision-модели формулы и схемы, которые
        // не восстановить из PDF-текста.
        'render_pages_to_llm' => (bool) env('COURSE_IMPORT_PDF_VISION', true),
        // Логические части больших PDF: границы берутся из
        // закладок/outline, иначе — по страницам.
        'parts' => [
            'max_pages' => (int) env('COURSE_IMPORT_PDF_MAX_PART_PAGES', 200),
        ],
        'scan' => [
            'text_chars_per_page' => (int) env('COURSE_IMPORT_PDF_SCAN_TEXT_CHARS_PER_PAGE', 200),
            'skip_embedded_images' => (bool) env('COURSE_IMPORT_PDF_SCAN_SKIP_IMAGES', true),
        ],
    ],

    'llm' => [
        'tasks' => [
            'estimate' => 'courses_import.estimate',
            'generate' => 'courses_import.generate',
            'harness' => 'courses_import.harness',
            'instructions' => 'courses_import.instructions',
        ],
        'estimate' => [
            'max_tokens' => (int) env('COURSE_IMPORT_ESTIMATE_MAX_TOKENS', 1200),
            'temperature' => 0.0,
            'repair_attempts' => (int) env('COURSE_IMPORT_REPAIR_ATTEMPTS', 1),
        ],
        'generate' => [
            // 16384 — проверено, что провайдер принимает такой лимит. Прежние
            // 8192 обрезали насыщенные фрагменты сканированного учебника.
            'max_tokens' => (int) env('COURSE_IMPORT_GENERATE_MAX_TOKENS', 16384),
            'temperature' => 0.2,
            'repair_attempts' => (int) env('COURSE_IMPORT_REPAIR_ATTEMPTS', 1),
            // Отправлять ли в LLM сами картинки (docx/html). Для PDF
            // отправляются рендеры страниц, чтобы распознать формулы.
            'send_embedded_images' => (bool) env('COURSE_IMPORT_SEND_IMAGES', true),
        ],
        'harness' => [
            // Визуальный этап для скан-страниц: фото/сложные рисунки → кроп,
            // чёрно-белые схемы → SVG. Это отдельный LLM-вызов до генерации
            // уроков; его расход попадает в llm_usages отдельной строкой.
            // 32768: провайдер принимает; на SVG-схему уходит больше токенов,
            // чем на простой raster-ответ (включая внутренние reasoning-токены).
            'max_tokens' => (int) env('COURSE_IMPORT_HARNESS_MAX_TOKENS', 32768),
            'temperature' => 0.0,
            'repair_attempts' => (int) env('COURSE_IMPORT_HARNESS_REPAIR_ATTEMPTS', 1),
            'min_svg_confidence' => (float) env('COURSE_IMPORT_HARNESS_MIN_SVG_CONFIDENCE', 0.65),
            'max_svg_bytes' => (int) env('COURSE_IMPORT_HARNESS_MAX_SVG_BYTES', 200000),
            'max_raster_bytes' => (int) env('COURSE_IMPORT_HARNESS_MAX_RASTER_BYTES', 10485760),
            'max_assets_per_page' => (int) env('COURSE_IMPORT_HARNESS_MAX_ASSETS', 12),
        ],
        'instructions' => [
            // Семантический фильтр пользовательских указаний: отбирает только
            // относящиеся к извлечению/сборке курса части. Результат — короткий
            // JSON; вызов пишется в llm_usages (stage=instructions_filter).
            'max_tokens' => (int) env('COURSE_IMPORT_INSTRUCTIONS_MAX_TOKENS', 8192),
            'temperature' => 0.0,
        ],
        'chars_per_token' => (int) env('COURSE_IMPORT_CHARS_PER_TOKEN', 3),
        'image_tokens' => (int) env('COURSE_IMPORT_IMAGE_TOKENS', 800),
        'prompt_overhead_tokens' => 500,
        'max_estimate_output_tokens' => (int) env('COURSE_IMPORT_MAX_ESTIMATE_OUTPUT_TOKENS', 500000),
        'fallback_seconds_per_chunk' => 30,
        'fallback_seconds_per_image' => 5,
    ],

    'binaries' => [
        'pdfinfo' => env('COURSE_IMPORT_BIN_PDFINFO', 'pdfinfo'),
        'pdftotext' => env('COURSE_IMPORT_BIN_PDFTOTEXT', 'pdftotext'),
        'pdftoppm' => env('COURSE_IMPORT_BIN_PDFTOPPM', 'pdftoppm'),
        'pdfimages' => env('COURSE_IMPORT_BIN_PDFIMAGES', 'pdfimages'),
        'qpdf' => env('COURSE_IMPORT_BIN_QPDF', 'qpdf'),
        'soffice' => env('COURSE_IMPORT_BIN_SOFFICE', 'soffice'),
        'antiword' => env('COURSE_IMPORT_BIN_ANTIWORD', 'antiword'),
        'timeout_seconds' => (int) env('COURSE_IMPORT_COMMAND_TIMEOUT', 180),
    ],

    // Меняем при изменении структуры course.json или работы LLM; попадает
    // в манифест и в оценку. Позволяет отличать импорты между релизами.
    // 2: дополнительные указания пользователя и комментарии модели в результате.
    // 3: промпты игнорируют нецелевые части пользовательских instructions.
    // 4: семантический фильтр дополнительных instructions.
    // 5: разбиение больших PDF на логические части (закладки/страницы).
    'pipeline_version' => 5,
];
