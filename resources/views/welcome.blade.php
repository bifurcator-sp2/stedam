<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="STEDAM.RU — платформа авторских программ обучения: преподаватели создают курсы, ученики осваивают материал через практические проекты.">
    <meta name="theme-color" content="#eef5fc">
    <title>STEDAM.RU — авторские программы обучения</title>

    <style>
        :root {
            color-scheme: light;

            --primary: #1e7bc0;
            --primary-hover: #1868a3;
            --focus: #2b9be0;
            --text-highlighted: #0f2438;
            --text: #263c51;
            --text-muted: #4b6074;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        html {
            -webkit-text-size-adjust: 100%;
        }

        body {
            margin: 0;
            min-height: 100vh;
            min-height: 100svh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem 1rem;
            position: relative;
            overflow-x: hidden;
            background-color: #eef5fc;
            background-image: linear-gradient(170deg, #f7fbff 0%, #e8f1fb 55%, #eef5fc 100%);
            color: var(--text);
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 16px;
            line-height: 1.5;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }

        /* ---------- Фоновая SVG-сцена ---------- */

        .scene {
            position: fixed;
            inset: 0;
            /* Ниже стекла окошка, но выше фона страницы */
            z-index: -1;
            width: 100%;
            height: 100%;
            pointer-events: none;
        }

        .scene [data-depth] {
            will-change: transform;
        }

        @keyframes drift {
            from {
                transform: translate(0, 0);
            }
            to {
                transform: translate(38px, -24px);
            }
        }

        .blob {
            animation: drift 26s ease-in-out infinite alternate;
        }

        .blob-b {
            animation-duration: 34s;
            animation-direction: alternate-reverse;
        }

        .blob-c {
            animation-duration: 42s;
            animation-delay: -8s;
        }

        @keyframes dash {
            to {
                stroke-dashoffset: -340;
            }
        }

        .stream {
            fill: none;
            stroke: #1e7bc0;
            stroke-width: 1.6;
            stroke-linecap: round;
            stroke-dasharray: 0.5 12;
            opacity: 0.24;
            animation: dash 28s linear infinite;
        }

        .stream-warm {
            stroke: #f58220;
            opacity: 0.22;
            animation-duration: 34s;
            animation-direction: reverse;
        }

        .edges line {
            stroke: #1e7bc0;
            stroke-width: 1.3;
            stroke-opacity: 0.24;
            stroke-linecap: round;
        }

        @keyframes twinkle {
            0%,
            100% {
                opacity: 0.5;
            }
            50% {
                opacity: 1;
            }
        }

        .node {
            animation: twinkle 5.5s ease-in-out infinite;
        }

        .halo {
            fill: url(#nodeHalo);
            animation: twinkle 8s ease-in-out infinite;
            animation-delay: -2.5s;
        }

        @keyframes floaty {
            0% {
                transform: translate(0, 0);
                opacity: 0.12;
            }
            50% {
                opacity: 0.5;
            }
            100% {
                transform: translate(5px, -8px);
                opacity: 0.12;
            }
        }

        .spark {
            fill: #2b9be0;
            animation: floaty 12s ease-in-out infinite alternate;
        }

        .infinity {
            fill: none;
            stroke: url(#ink);
            stroke-width: 2.8;
            stroke-linecap: round;
            stroke-linejoin: round;
            opacity: 0.75;
        }

        @keyframes flow {
            to {
                stroke-dashoffset: -540;
            }
        }

        .infinity-flow {
            fill: none;
            stroke: #2b9be0;
            stroke-width: 3.2;
            stroke-linecap: round;
            stroke-linejoin: round;
            stroke-dasharray: 2 25;
            opacity: 0.6;
            animation: flow 9s linear infinite;
        }

        @keyframes sway {
            from {
                transform: translate(0, 0);
            }
            to {
                transform: translate(3px, -6px);
            }
        }

        .icon {
            fill: none;
            stroke: currentColor;
            stroke-width: 1.35;
            stroke-linecap: round;
            stroke-linejoin: round;
            animation: sway 17s ease-in-out infinite alternate;
        }

        .icon-soft {
            color: #1e7bc0;
            opacity: 0.19;
        }

        .icon-warm {
            color: #f58220;
            opacity: 0.22;
        }

        /* ---------- Контент ---------- */

        .page {
            position: relative;
            width: 100%;
            max-width: 28rem;
            display: flex;
            flex-direction: column;
            align-items: center;
        }

        .card {
            --radius: 16px;
            position: relative;
            width: 100%;
            padding: 2.5rem 2rem;
            text-align: center;
        }

        /* Стекло вынесено в отдельный слой: так логотип может
           смешиваться с ним через mix-blend-mode: multiply */
        .card::before {
            content: "";
            position: absolute;
            inset: 0;
            z-index: -1;
            border: 1px solid rgba(255, 255, 255, 0.85);
            border-radius: var(--radius);
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.72), rgba(255, 255, 255, 0.42));
            -webkit-backdrop-filter: blur(6px) saturate(160%);
            backdrop-filter: blur(6px) saturate(160%);
            box-shadow:
                0 1px 2px rgba(15, 36, 56, 0.06),
                0 18px 50px -12px rgba(30, 123, 192, 0.24),
                inset 0 1px 0 rgba(255, 255, 255, 0.9);
        }

        .logo {
            display: block;
            width: 9.5rem;
            height: auto;
            margin: 0 auto;
            mix-blend-mode: multiply;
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
            font-size: 1rem;
            line-height: 1.62;
            color: var(--text);
            text-wrap: pretty;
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
            border-radius: 6px;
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
            color: #ffffff;
            box-shadow:
                0 1px 2px rgba(15, 36, 56, 0.12),
                0 8px 22px -8px rgba(30, 123, 192, 0.55);
        }

        .btn-primary:hover {
            background-color: var(--primary-hover);
        }

        .btn-secondary {
            background-color: rgba(255, 255, 255, 0.55);
            border-color: rgba(15, 36, 56, 0.12);
            color: var(--text-highlighted);
        }

        .btn-secondary:hover {
            background-color: rgba(255, 255, 255, 0.85);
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

        @supports not ((backdrop-filter: blur(1px)) or (-webkit-backdrop-filter: blur(1px))) {
            .card::before {
                background: rgba(255, 255, 255, 0.92);
            }
        }

        @media (max-width: 480px) {
            body {
                padding: 1.25rem 0.875rem;
            }

            .card {
                --radius: 14px;
                padding: 2rem 1.25rem;
            }

            .logo {
                width: 8rem;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .scene * {
                animation: none !important;
            }

            .btn {
                transition: none;
            }

            .btn:active {
                transform: none;
            }
        }
    </style>
</head>
<body>
<svg class="scene" id="scene" viewBox="0 0 1200 1000" preserveAspectRatio="xMidYMid slice" aria-hidden="true" focusable="false" role="presentation">
    <defs>
        <linearGradient id="ink" x1="0" y1="0" x2="1" y2="0">
            <stop offset="0" stop-color="#2b9be0"/>
            <stop offset="0.55" stop-color="#1e7bc0"/>
            <stop offset="1" stop-color="#f58220"/>
        </linearGradient>
        <radialGradient id="blobBlue">
            <stop offset="0" stop-color="#2b9be0" stop-opacity="0.2"/>
            <stop offset="0.55" stop-color="#2b9be0" stop-opacity="0.07"/>
            <stop offset="1" stop-color="#2b9be0" stop-opacity="0"/>
        </radialGradient>
        <radialGradient id="blobOrange">
            <stop offset="0" stop-color="#f58220" stop-opacity="0.16"/>
            <stop offset="0.6" stop-color="#f58220" stop-opacity="0.05"/>
            <stop offset="1" stop-color="#f58220" stop-opacity="0"/>
        </radialGradient>
        <radialGradient id="nodeHalo">
            <stop offset="0" stop-color="#2b9be0" stop-opacity="0.3"/>
            <stop offset="1" stop-color="#2b9be0" stop-opacity="0"/>
        </radialGradient>
        <radialGradient id="glow">
            <stop offset="0" stop-color="#2b9be0" stop-opacity="0.16"/>
            <stop offset="0.5" stop-color="#2b9be0" stop-opacity="0.06"/>
            <stop offset="1" stop-color="#2b9be0" stop-opacity="0"/>
        </radialGradient>
    </defs>

    <!-- мягкие световые пятна -->
    <g data-depth="5">
        <circle class="blob blob-a" cx="230" cy="180" r="330" fill="url(#blobBlue)"/>
        <circle class="blob blob-b" cx="1010" cy="830" r="360" fill="url(#blobOrange)"/>
        <circle class="blob blob-c" cx="620" cy="520" r="430" fill="url(#blobBlue)"/>
    </g>

    <!-- пунктирные «ручейки» знаний -->
    <g data-depth="10">
        <path class="stream" d="M-40 240 C 180 130 400 380 620 260 S 1010 150 1240 250"/>
        <path class="stream stream-warm" d="M-40 610 C 220 700 420 470 640 560 S 1020 690 1240 600"/>
        <path class="stream" d="M-40 860 C 240 800 460 930 700 860 S 1040 780 1240 870"/>
    </g>

    <!-- созвездие идей: узлы-понятия и связи между ними -->
    <g data-depth="16">
        <g class="halos">
            <circle class="halo" cx="556" cy="83" r="21"/>
            <circle class="halo" cx="1016" cy="779" r="21"/>
            <circle class="halo" cx="248" cy="564" r="19"/>
            <circle class="halo" cx="616" cy="357" r="21"/>
            <circle class="halo" cx="307" cy="264" r="21"/>
            <circle class="halo" cx="454" cy="511" r="20"/>
        </g>
        <g class="edges">
            <line x1="620" y1="647" x2="487" y2="769"/>
            <line x1="620" y1="647" x2="831" y2="673"/>
            <line x1="1084" y1="100" x2="1010" y2="261"/>
            <line x1="1084" y1="100" x2="895" y2="137"/>
            <line x1="82" y1="132" x2="107" y2="346"/>
            <line x1="82" y1="132" x2="307" y2="264"/>
            <line x1="93" y1="841" x2="83" y2="624"/>
            <line x1="93" y1="841" x2="344" y2="872"/>
            <line x1="556" y1="83" x2="721" y2="107"/>
            <line x1="1016" y1="779" x2="1105" y2="603"/>
            <line x1="1016" y1="779" x2="831" y2="673"/>
            <line x1="950" y1="419" x2="1010" y2="261"/>
            <line x1="950" y1="419" x2="821" y2="286"/>
            <line x1="248" y1="564" x2="83" y2="624"/>
            <line x1="248" y1="564" x2="454" y2="511"/>
            <line x1="616" y1="357" x2="764" y2="471"/>
            <line x1="616" y1="357" x2="821" y2="286"/>
            <line x1="307" y1="264" x2="107" y2="346"/>
            <line x1="597" y1="890" x2="487" y2="769"/>
            <line x1="597" y1="890" x2="815" y2="915"/>
            <line x1="815" y1="915" x2="1016" y2="779"/>
            <line x1="454" y1="511" x2="620" y2="647"/>
            <line x1="344" y1="872" x2="487" y2="769"/>
            <line x1="831" y1="673" x2="764" y2="471"/>
            <line x1="821" y1="286" x2="895" y2="137"/>
            <line x1="764" y1="471" x2="950" y2="419"/>
            <line x1="721" y1="107" x2="895" y2="137"/>
            <line x1="1010" y1="261" x2="895" y2="137"/>
            <line x1="1105" y1="603" x2="950" y2="419"/>
        </g>
        <g class="nodes">
            <circle class="node" style="animation-delay:-0.96s" cx="620" cy="647" r="2.3" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-2.26s" cx="1084" cy="100" r="2.3" fill="#F58220"/>
            <circle class="node" style="animation-delay:-4.03s" cx="82" cy="132" r="2.4" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-3.59s" cx="93" cy="841" r="2.1" fill="#F58220"/>
            <circle class="node" style="animation-delay:-6.12s" cx="556" cy="83" r="4.3" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-0.52s" cx="1016" cy="779" r="4.2" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-4.52s" cx="950" cy="419" r="2.2" fill="#F58220"/>
            <circle class="node" style="animation-delay:-4.98s" cx="248" cy="564" r="3.8" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-6.91s" cx="616" cy="357" r="4.1" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-6.68s" cx="307" cy="264" r="4.2" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-4.05s" cx="597" cy="890" r="2.8" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-1.75s" cx="815" cy="915" r="3.7" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-4.93s" cx="454" cy="511" r="4.1" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-0.08s" cx="344" cy="872" r="2.9" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-2.13s" cx="831" cy="673" r="3.4" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-0.99s" cx="821" cy="286" r="3.1" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-2.45s" cx="764" cy="471" r="2.0" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-0.66s" cx="107" cy="346" r="2.0" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-5.05s" cx="721" cy="107" r="2.7" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-5.06s" cx="1010" cy="261" r="3.4" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-2.94s" cx="83" cy="624" r="3.0" fill="#F58220"/>
            <circle class="node" style="animation-delay:-3.05s" cx="1105" cy="603" r="2.0" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-0.18s" cx="895" cy="137" r="2.2" fill="#1E7BC0"/>
            <circle class="node" style="animation-delay:-1.12s" cx="487" cy="769" r="2.3" fill="#1E7BC0"/>
        </g>
        <g class="sparks">
            <circle class="spark" style="animation-delay:-4.22s;animation-duration:15.8s" cx="865" cy="827" r="1.5"/>
            <circle class="spark" style="animation-delay:-0.48s;animation-duration:15.0s" cx="157" cy="195" r="1.0"/>
            <circle class="spark" style="animation-delay:-6.42s;animation-duration:11.1s" cx="1112" cy="150" r="0.8"/>
            <circle class="spark" style="animation-delay:-1.75s;animation-duration:13.0s" cx="907" cy="255" r="1.3"/>
            <circle class="spark" style="animation-delay:-1.61s;animation-duration:12.2s" cx="1140" cy="322" r="0.9"/>
            <circle class="spark" style="animation-delay:-4.57s;animation-duration:9.2s" cx="909" cy="84" r="0.9"/>
            <circle class="spark" style="animation-delay:-0.37s;animation-duration:15.3s" cx="631" cy="351" r="1.7"/>
            <circle class="spark" style="animation-delay:-2.38s;animation-duration:13.4s" cx="200" cy="831" r="1.7"/>
            <circle class="spark" style="animation-delay:-9.81s;animation-duration:11.7s" cx="248" cy="485" r="1.3"/>
            <circle class="spark" style="animation-delay:-9.88s;animation-duration:13.7s" cx="768" cy="290" r="1.4"/>
            <circle class="spark" style="animation-delay:-9.58s;animation-duration:14.9s" cx="266" cy="230" r="1.8"/>
            <circle class="spark" style="animation-delay:-1.17s;animation-duration:10.9s" cx="1039" cy="763" r="1.2"/>
            <circle class="spark" style="animation-delay:-3.00s;animation-duration:14.3s" cx="918" cy="522" r="1.4"/>
            <circle class="spark" style="animation-delay:-3.43s;animation-duration:14.8s" cx="183" cy="822" r="0.9"/>
            <circle class="spark" style="animation-delay:-1.75s;animation-duration:10.3s" cx="74" cy="434" r="1.1"/>
            <circle class="spark" style="animation-delay:-3.97s;animation-duration:13.1s" cx="1117" cy="92" r="0.7"/>
            <circle class="spark" style="animation-delay:-7.85s;animation-duration:11.7s" cx="498" cy="860" r="0.9"/>
            <circle class="spark" style="animation-delay:-9.70s;animation-duration:13.9s" cx="296" cy="510" r="1.5"/>
            <circle class="spark" style="animation-delay:-1.09s;animation-duration:15.8s" cx="416" cy="183" r="1.4"/>
            <circle class="spark" style="animation-delay:-9.65s;animation-duration:13.8s" cx="258" cy="443" r="1.3"/>
            <circle class="spark" style="animation-delay:-1.75s;animation-duration:12.1s" cx="415" cy="699" r="1.5"/>
            <circle class="spark" style="animation-delay:-7.95s;animation-duration:14.1s" cx="879" cy="292" r="1.6"/>
            <circle class="spark" style="animation-delay:-0.50s;animation-duration:14.6s" cx="668" cy="143" r="1.0"/>
            <circle class="spark" style="animation-delay:-8.56s;animation-duration:14.5s" cx="505" cy="834" r="1.7"/>
            <circle class="spark" style="animation-delay:-8.09s;animation-duration:14.4s" cx="872" cy="123" r="1.6"/>
            <circle class="spark" style="animation-delay:-8.08s;animation-duration:9.4s" cx="122" cy="192" r="1.1"/>
        </g>
    </g>

    <!-- бесконечность: лента и бегущие по ней частицы -->
    <g data-depth="13">
        <path id="infinityPath" class="infinity" d="M1030.0 500.0L1029.5 512.8L1027.9 525.6L1025.3 538.1L1021.7 550.3L1017.2 562.1L1011.7 573.5L1005.4 584.3L998.4 594.4L990.6 603.9L982.2 612.7L973.3 620.7L963.9 628.0L954.1 634.4L944.0 640.1L933.6 645.0L923.0 649.1L912.3 652.5L901.5 655.2L890.7 657.1L879.9 658.4L869.2 659.0L858.6 659.0L848.0 658.5L837.7 657.4L827.4 655.9L817.4 653.8L807.6 651.4L797.9 648.5L788.5 645.3L779.2 641.7L770.2 637.9L761.4 633.7L752.8 629.3L744.3 624.7L736.1 619.8L728.1 614.8L720.3 609.6L712.6 604.2L705.1 598.7L697.7 593.1L690.6 587.3L683.5 581.4L676.6 575.5L669.8 569.4L663.1 563.3L656.5 557.2L650.0 550.9L643.6 544.7L637.2 538.4L630.9 532.0L624.7 525.6L618.5 519.3L612.3 512.8L606.1 506.4L600.0 500.0L593.9 493.6L587.7 487.2L581.5 480.7L575.3 474.4L569.1 468.0L562.8 461.6L556.4 455.3L550.0 449.1L543.5 442.8L536.9 436.7L530.2 430.6L523.4 424.5L516.5 418.6L509.4 412.7L502.3 406.9L494.9 401.3L487.4 395.8L479.7 390.4L471.9 385.2L463.9 380.2L455.7 375.3L447.2 370.7L438.6 366.3L429.8 362.1L420.8 358.3L411.5 354.7L402.1 351.5L392.4 348.6L382.6 346.2L372.6 344.1L362.3 342.6L352.0 341.5L341.4 341.0L330.8 341.0L320.1 341.6L309.3 342.9L298.5 344.8L287.7 347.5L277.0 350.9L266.4 355.0L256.0 359.9L245.9 365.6L236.1 372.0L226.7 379.3L217.8 387.3L209.4 396.1L201.6 405.6L194.6 415.7L188.3 426.5L182.8 437.9L178.3 449.7L174.7 461.9L172.1 474.4L170.5 487.2L170.0 500.0L170.5 512.8L172.1 525.6L174.7 538.1L178.3 550.3L182.8 562.1L188.3 573.5L194.6 584.3L201.6 594.4L209.4 603.9L217.8 612.7L226.7 620.7L236.1 628.0L245.9 634.4L256.0 640.1L266.4 645.0L277.0 649.1L287.7 652.5L298.5 655.2L309.3 657.1L320.1 658.4L330.8 659.0L341.4 659.0L352.0 658.5L362.3 657.4L372.6 655.9L382.6 653.8L392.4 651.4L402.1 648.5L411.5 645.3L420.8 641.7L429.8 637.9L438.6 633.7L447.2 629.3L455.7 624.7L463.9 619.8L471.9 614.8L479.7 609.6L487.4 604.2L494.9 598.7L502.3 593.1L509.4 587.3L516.5 581.4L523.4 575.5L530.2 569.4L536.9 563.3L543.5 557.2L550.0 550.9L556.4 544.7L562.8 538.4L569.1 532.0L575.3 525.6L581.5 519.3L587.7 512.8L593.9 506.4L600.0 500.0L606.1 493.6L612.3 487.2L618.5 480.7L624.7 474.4L630.9 468.0L637.2 461.6L643.6 455.3L650.0 449.1L656.5 442.8L663.1 436.7L669.8 430.6L676.6 424.5L683.5 418.6L690.6 412.7L697.7 406.9L705.1 401.3L712.6 395.8L720.3 390.4L728.1 385.2L736.1 380.2L744.3 375.3L752.8 370.7L761.4 366.3L770.2 362.1L779.2 358.3L788.5 354.7L797.9 351.5L807.6 348.6L817.4 346.2L827.4 344.1L837.7 342.6L848.0 341.5L858.6 341.0L869.2 341.0L879.9 341.6L890.7 342.9L901.5 344.8L912.3 347.5L923.0 350.9L933.6 355.0L944.0 359.9L954.1 365.6L963.9 372.0L973.3 379.3L982.2 387.3L990.6 396.1L998.4 405.6L1005.4 415.7L1011.7 426.5L1017.2 437.9L1021.7 449.7L1025.3 461.9L1027.9 474.4L1029.5 487.2L1030.0 500.0Z"/>
        <path class="infinity-flow" d="M1030.0 500.0L1029.5 512.8L1027.9 525.6L1025.3 538.1L1021.7 550.3L1017.2 562.1L1011.7 573.5L1005.4 584.3L998.4 594.4L990.6 603.9L982.2 612.7L973.3 620.7L963.9 628.0L954.1 634.4L944.0 640.1L933.6 645.0L923.0 649.1L912.3 652.5L901.5 655.2L890.7 657.1L879.9 658.4L869.2 659.0L858.6 659.0L848.0 658.5L837.7 657.4L827.4 655.9L817.4 653.8L807.6 651.4L797.9 648.5L788.5 645.3L779.2 641.7L770.2 637.9L761.4 633.7L752.8 629.3L744.3 624.7L736.1 619.8L728.1 614.8L720.3 609.6L712.6 604.2L705.1 598.7L697.7 593.1L690.6 587.3L683.5 581.4L676.6 575.5L669.8 569.4L663.1 563.3L656.5 557.2L650.0 550.9L643.6 544.7L637.2 538.4L630.9 532.0L624.7 525.6L618.5 519.3L612.3 512.8L606.1 506.4L600.0 500.0L593.9 493.6L587.7 487.2L581.5 480.7L575.3 474.4L569.1 468.0L562.8 461.6L556.4 455.3L550.0 449.1L543.5 442.8L536.9 436.7L530.2 430.6L523.4 424.5L516.5 418.6L509.4 412.7L502.3 406.9L494.9 401.3L487.4 395.8L479.7 390.4L471.9 385.2L463.9 380.2L455.7 375.3L447.2 370.7L438.6 366.3L429.8 362.1L420.8 358.3L411.5 354.7L402.1 351.5L392.4 348.6L382.6 346.2L372.6 344.1L362.3 342.6L352.0 341.5L341.4 341.0L330.8 341.0L320.1 341.6L309.3 342.9L298.5 344.8L287.7 347.5L277.0 350.9L266.4 355.0L256.0 359.9L245.9 365.6L236.1 372.0L226.7 379.3L217.8 387.3L209.4 396.1L201.6 405.6L194.6 415.7L188.3 426.5L182.8 437.9L178.3 449.7L174.7 461.9L172.1 474.4L170.5 487.2L170.0 500.0L170.5 512.8L172.1 525.6L174.7 538.1L178.3 550.3L182.8 562.1L188.3 573.5L194.6 584.3L201.6 594.4L209.4 603.9L217.8 612.7L226.7 620.7L236.1 628.0L245.9 634.4L256.0 640.1L266.4 645.0L277.0 649.1L287.7 652.5L298.5 655.2L309.3 657.1L320.1 658.4L330.8 659.0L341.4 659.0L352.0 658.5L362.3 657.4L372.6 655.9L382.6 653.8L392.4 651.4L402.1 648.5L411.5 645.3L420.8 641.7L429.8 637.9L438.6 633.7L447.2 629.3L455.7 624.7L463.9 619.8L471.9 614.8L479.7 609.6L487.4 604.2L494.9 598.7L502.3 593.1L509.4 587.3L516.5 581.4L523.4 575.5L530.2 569.4L536.9 563.3L543.5 557.2L550.0 550.9L556.4 544.7L562.8 538.4L569.1 532.0L575.3 525.6L581.5 519.3L587.7 512.8L593.9 506.4L600.0 500.0L606.1 493.6L612.3 487.2L618.5 480.7L624.7 474.4L630.9 468.0L637.2 461.6L643.6 455.3L650.0 449.1L656.5 442.8L663.1 436.7L669.8 430.6L676.6 424.5L683.5 418.6L690.6 412.7L697.7 406.9L705.1 401.3L712.6 395.8L720.3 390.4L728.1 385.2L736.1 380.2L744.3 375.3L752.8 370.7L761.4 366.3L770.2 362.1L779.2 358.3L788.5 354.7L797.9 351.5L807.6 348.6L817.4 346.2L827.4 344.1L837.7 342.6L848.0 341.5L858.6 341.0L869.2 341.0L879.9 341.6L890.7 342.9L901.5 344.8L912.3 347.5L923.0 350.9L933.6 355.0L944.0 359.9L954.1 365.6L963.9 372.0L973.3 379.3L982.2 387.3L990.6 396.1L998.4 405.6L1005.4 415.7L1011.7 426.5L1017.2 437.9L1021.7 449.7L1025.3 461.9L1027.9 474.4L1029.5 487.2L1030.0 500.0Z"/>
        <g class="orbits">
            <circle r="3.3" fill="#1E7BC0" opacity="0.8"><animateMotion dur="28.1s" begin="-10.2s" repeatCount="indefinite"><mpath href="#infinityPath"/></animateMotion></circle>
            <circle r="2.3" fill="#2B9BE0" opacity="0.8"><animateMotion dur="29.2s" begin="-57.6s" repeatCount="indefinite"><mpath href="#infinityPath"/></animateMotion></circle>
            <circle r="2.4" fill="#F58220" opacity="0.8"><animateMotion dur="24.1s" begin="-40.8s" repeatCount="indefinite"><mpath href="#infinityPath"/></animateMotion></circle>
            <circle r="3.6" fill="#1E7BC0" opacity="0.8"><animateMotion dur="21.2s" begin="-31.4s" repeatCount="indefinite"><mpath href="#infinityPath"/></animateMotion></circle>
            <circle r="3.8" fill="#2B9BE0" opacity="0.8"><animateMotion dur="25.0s" begin="-44.4s" repeatCount="indefinite"><mpath href="#infinityPath"/></animateMotion></circle>
            <circle r="3.2" fill="#F58220" opacity="0.8"><animateMotion dur="19.9s" begin="-6.2s" repeatCount="indefinite"><mpath href="#infinityPath"/></animateMotion></circle>
            <circle r="2.3" fill="#1E7BC0" opacity="0.8"><animateMotion dur="29.2s" begin="-29.1s" repeatCount="indefinite"><mpath href="#infinityPath"/></animateMotion></circle>

        </g>
    </g>

    <!-- значки, связанные с обучением -->
    <g data-depth="24">
        <g transform="translate(150 175) rotate(-8) scale(2.6)">
            <g class="icon icon-soft" style="animation-delay:-4s">
                <path d="M3.5 5.5C6.5 4.3 9.5 4.4 12 6c2.5-1.6 5.5-1.7 8.5-.5v12.7c-3-1.2-6-1.1-8.5.5-2.5-1.6-5.5-1.7-8.5-.5V5.5Z"/>
                <path d="M12 6v12.7"/>
            </g>
        </g>
        <g transform="translate(1010 160) rotate(7) scale(2.4)">
            <g class="icon icon-warm" style="animation-delay:-9s">
                <path d="M2.2 9.2 12 4.5l9.8 4.7L12 13.9 2.2 9.2Z"/>
                <path d="M6.2 11.4v4.2c0 1.6 2.6 2.9 5.8 2.9s5.8-1.3 5.8-2.9v-4.2"/>
                <path d="M21.8 9.2v5.2"/>
            </g>
        </g>
        <g transform="translate(1000 810) scale(2.2)">
            <g class="icon icon-soft" style="animation-delay:-6s">
                <circle cx="12" cy="12" r="1.6"/>
                <ellipse cx="12" cy="12" rx="9.2" ry="3.8"/>
                <ellipse cx="12" cy="12" rx="9.2" ry="3.8" transform="rotate(60 12 12)"/>
                <ellipse cx="12" cy="12" rx="9.2" ry="3.8" transform="rotate(120 12 12)"/>
            </g>
        </g>
        <g transform="translate(210 790) scale(2)">
            <g class="icon icon-soft" style="animation-delay:-13s">
                <path d="M12 3a5.8 5.8 0 0 0-3.4 10.5c.6.5 1 1.2 1 2h4.8c0-.8.4-1.5 1-2A5.8 5.8 0 0 0 12 3Z"/>
                <path d="M9.6 18.3h4.8M10.4 21h3.2"/>
            </g>
        </g>
        <g transform="translate(600 150) rotate(12) scale(1.5)">
            <g class="icon icon-soft" style="animation-delay:-2s">
                <circle cx="12" cy="12" r="1.6"/>
                <ellipse cx="12" cy="12" rx="9.2" ry="3.8"/>
                <ellipse cx="12" cy="12" rx="9.2" ry="3.8" transform="rotate(60 12 12)"/>
                <ellipse cx="12" cy="12" rx="9.2" ry="3.8" transform="rotate(120 12 12)"/>
            </g>
        </g>
        <g transform="translate(720 860) scale(1.6)">
            <g class="icon icon-warm" style="animation-delay:-11s">
                <path d="M12 3a5.8 5.8 0 0 0-3.4 10.5c.6.5 1 1.2 1 2h4.8c0-.8.4-1.5 1-2A5.8 5.8 0 0 0 12 3Z"/>
                <path d="M9.6 18.3h4.8M10.4 21h3.2"/>
            </g>
        </g>
    </g>

    <!-- мягкий блик, следующий за указателем -->
    <g id="scene-glow" transform="translate(600 500)">
        <circle r="300" fill="url(#glow)"/>
    </g>
</svg>

<main class="page">
    <div class="card">
        <img class="logo" src="{{ asset('images/stedam560.jpg') }}" alt="STEDAM.RU" width="560" height="560">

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

<script>
    (function () {
        var scene = document.getElementById('scene');

        if (!scene) {
            return;
        }

        var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        if (reduceMotion) {
            if (scene.pauseAnimations) {
                scene.pauseAnimations();
            }

            return;
        }

        var layers = Array.prototype.slice.call(scene.querySelectorAll('[data-depth]'));
        var glow = document.getElementById('scene-glow');
        var pointer = { x: 0, y: 0 };
        var eased = { x: 0, y: 0 };
        var glowPosition = { x: 600, y: 500 };
        var glowTarget = { x: 600, y: 500 };
        var point = scene.createSVGPoint ? scene.createSVGPoint() : null;

        function handlePointer(event) {
            pointer.x = (event.clientX / window.innerWidth - 0.5) * 2;
            pointer.y = (event.clientY / window.innerHeight - 0.5) * 2;

            if (!point) {
                return;
            }

            point.x = event.clientX;
            point.y = event.clientY;

            var matrix = scene.getScreenCTM();

            if (matrix) {
                var local = point.matrixTransform(matrix.inverse());
                glowTarget.x = local.x;
                glowTarget.y = local.y;
            }
        }

        window.addEventListener('pointermove', handlePointer, { passive: true });
        window.addEventListener('touchmove', handlePointer, { passive: true });

        function render(time) {
            var swayX = Math.sin(time / 5200);
            var swayY = Math.cos(time / 6700);

            eased.x += (pointer.x - eased.x) * 0.06;
            eased.y += (pointer.y - eased.y) * 0.06;

            var offsetX = eased.x + swayX * 0.18;
            var offsetY = eased.y + swayY * 0.18;

            for (var i = 0; i < layers.length; i++) {
                var depth = parseFloat(layers[i].getAttribute('data-depth')) || 0;
                layers[i].style.transform = 'translate(' + (offsetX * depth).toFixed(2) + 'px, ' + (offsetY * depth).toFixed(2) + 'px)';
            }

            if (glow) {
                glowPosition.x += (glowTarget.x - glowPosition.x) * 0.08;
                glowPosition.y += (glowTarget.y - glowPosition.y) * 0.08;
                glow.setAttribute('transform', 'translate(' + glowPosition.x.toFixed(1) + ' ' + glowPosition.y.toFixed(1) + ')');
            }

            window.requestAnimationFrame(render);
        }

        window.requestAnimationFrame(render);
    })();
</script>
</body>
</html>
