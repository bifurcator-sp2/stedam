<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="STEDAM.RU — платформа авторских программ обучения: преподаватели создают курсы, ученики осваивают материал через практические проекты.">
    <meta name="theme-color" content="#ffffff">
    <title>STEDAM.RU — авторские программы обучения</title>

    <style>
        :root {
            color-scheme: light;

            /* Палитра в стиле Nuxt UI: нейтральная база + фирменный синий */
            --bg: #ffffff;
            --bg-muted: #fafafa;
            --card: #ffffff;
            --border: #e5e5e5;
            --text-highlighted: #171717;
            --text: #404040;
            --text-muted: #737373;
            --primary: #1e7bc0;
            --primary-hover: #1868a3;
            --primary-fg: #ffffff;
            --focus: #2b9be0;

            --radius: 6px;
            --glow: rgba(43, 155, 224, 0.10);
        }

        .dark {
            color-scheme: dark;

            --bg: #0a0a0a;
            --bg-muted: #171717;
            --card: #141414;
            --border: #262626;
            --text-highlighted: #ffffff;
            --text: #e5e5e5;
            --text-muted: #a3a3a3;
            --primary: #2b9be0;
            --primary-hover: #4aa9e6;
            --focus: #4aa9e6;
            --glow: rgba(43, 155, 224, 0.14);
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            min-height: 100svh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem 1rem;
            background-color: var(--bg);
            background-image: radial-gradient(ellipse 80% 55% at 50% 0%, var(--glow), transparent 65%);
            color: var(--text);
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 16px;
            line-height: 1.5;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }

        .page {
            width: 100%;
            max-width: 28rem;
            display: flex;
            flex-direction: column;
            align-items: center;
        }

        .card {
            width: 100%;
            padding: 2.5rem 2rem;
            border: 1px solid var(--border);
            border-radius: 12px;
            background-color: var(--card);
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
            text-align: center;
        }

        /* Логотип в «плитке», чтобы он читался на любом фоне */
        .logo {
            display: inline-flex;
            padding: 0.75rem;
            border-radius: 18px;
            background-color: #ffffff;
            box-shadow:
                0 0 0 1px rgba(0, 0, 0, 0.06),
                0 1px 2px rgba(0, 0, 0, 0.06);
        }

        .logo img {
            display: block;
            width: 9.5rem;
            height: auto;
            border-radius: 8px;
        }

        .title {
            margin: 1.5rem 0 0;
            font-size: clamp(1.375rem, 1.2rem + 0.7vw, 1.5rem);
            font-weight: 600;
            line-height: 1.25;
            letter-spacing: -0.02em;
            color: var(--text-highlighted);
        }

        .description {
            margin: 0.75rem 0 0;
            font-size: 0.9375rem;
            line-height: 1.65;
            color: var(--text-muted);
        }

        .actions {
            margin-top: 2rem;
            display: flex;
            flex-direction: column;
            gap: 0.625rem;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            min-height: 2.5rem;
            padding: 0.5rem 1rem;
            border: 1px solid transparent;
            border-radius: var(--radius);
            font-size: 0.9375rem;
            font-weight: 500;
            line-height: 1.2;
            text-decoration: none;
            white-space: nowrap;
            cursor: pointer;
            transition:
                background-color 0.15s ease,
                border-color 0.15s ease,
                box-shadow 0.15s ease,
                transform 0.15s ease;
        }

        .btn svg {
            width: 1rem;
            height: 1rem;
            flex: none;
        }

        .btn-primary {
            background-color: var(--primary);
            color: var(--primary-fg);
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
        }

        .btn-primary:hover {
            background-color: var(--primary-hover);
        }

        .btn-secondary {
            background-color: var(--card);
            border-color: var(--border);
            color: var(--text-highlighted);
        }

        .btn-secondary:hover {
            background-color: var(--bg-muted);
        }

        .btn:active {
            transform: translateY(1px);
        }

        .btn:focus-visible {
            outline: 2px solid var(--focus);
            outline-offset: 2px;
        }

        .hint {
            margin: 1rem 0 0;
            font-size: 0.75rem;
            line-height: 1.5;
            color: var(--text-muted);
        }

        .footer {
            margin: 1.5rem 0 0;
            font-size: 0.75rem;
            color: var(--text-muted);
        }

        @media (max-width: 480px) {
            body {
                padding: 1.25rem 0.875rem;
            }

            .card {
                padding: 2rem 1.25rem;
                border-radius: 10px;
            }

            .logo {
                padding: 0.625rem;
            }

            .logo img {
                width: 8rem;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .btn {
                transition: none;
            }

            .btn:active {
                transform: none;
            }
        }
    </style>

    {{-- Тёмная тема — та же настройка, что и у Nuxt-приложения --}}
    <script>
        (function () {
            var mode = null;
            try {
                mode = window.localStorage.getItem('nuxt-color-mode');
            } catch (e) {
                mode = null;
            }
            var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
            if (mode === 'dark' || (mode !== 'light' && prefersDark)) {
                document.documentElement.classList.add('dark');
            }
        })();
    </script>
</head>
<body>
<main class="page">
    <div class="card">
        <span class="logo">
            <img src="{{ asset('images/stedam560.jpg') }}" alt="STEDAM.RU" width="560" height="560">
        </span>

        <h1 class="title">Авторские программы обучения</h1>

        <p class="description">
            STEDAM.RU — платформа, где преподаватели создают собственные авторские
            программы обучения, а ученики осваивают материал через практические
            проекты. Преподаватели делятся экспертизой, ученики получают реальный
            опыт — и всё это в одном пространстве.
        </p>

        <div class="actions">
            <a href="{{ url('/app') }}" class="btn btn-primary">
                <span>Перейти в приложение</span>
                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path d="M7.2 4.3a.75.75 0 0 1 1.06 0l5 5a.75.75 0 0 1 0 1.06l-5 5a.75.75 0 1 1-1.06-1.06L11.64 10 7.2 5.36a.75.75 0 0 1 0-1.06Z"/>
                </svg>
            </a>

            <a href="{{ asset('stedam.apk') }}"
               class="btn btn-secondary"
               type="application/vnd.android.package-archive"
               download="stedam.apk">
                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path d="M10.75 2.75a.75.75 0 0 0-1.5 0v8.614L6.295 8.235a.75.75 0 1 0-1.09 1.03l4.25 4.5a.75.75 0 0 0 1.09 0l4.25-4.5a.75.75 0 0 0-1.09-1.03l-2.955 3.129V2.75Z"/>
                    <path d="M3.5 12.75a.75.75 0 0 0-1.5 0v2.5A2.75 2.75 0 0 0 4.75 18h10.5A2.75 2.75 0 0 0 18 15.25v-2.5a.75.75 0 0 0-1.5 0v2.5c0 .69-.56 1.25-1.25 1.25H4.75c-.69 0-1.25-.56-1.25-1.25v-2.5Z"/>
                </svg>
                <span>Скачать APK</span>
            </a>
        </div>

        <p class="hint">Приложение для Android</p>
    </div>

    <p class="footer">© {{ date('Y') }} STEDAM.RU</p>
</main>
</body>
</html>
