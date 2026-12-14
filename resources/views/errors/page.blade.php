{{-- A página de todos os erros. Autónoma de propósito: ver App\Support\Errors\ErrorPage. --}}
@php
    $error = \App\Support\Errors\ErrorPage::for($status, $exception ?? null);
    $theme = request()->cookie('appearance');
@endphp
<!DOCTYPE html>
<html lang="pt-PT" @if (in_array($theme, ['light', 'dark'], true)) data-theme="{{ $theme }}" @endif>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>{{ $error->title }} - Lapispro</title>
        <style>
            :root { color-scheme: light; --fundo: #faf8f2; --tinta: #1b2a46; --texto: #5c6577; --fio: #e8e4da; --acao: hsl(221 78% 50%); --sobre-acao: #fff; --ambar: #f4bb57; }
            :root[data-theme="dark"] { color-scheme: dark; --fundo: #0f1626; --tinta: #eae7de; --texto: #a8b1c2; --fio: #29364d; --acao: #eae7de; --sobre-acao: #16202f; }
            @media (prefers-color-scheme: dark) {
                :root:not([data-theme]) { color-scheme: dark; --fundo: #0f1626; --tinta: #eae7de; --texto: #a8b1c2; --fio: #29364d; --acao: #eae7de; --sobre-acao: #16202f; }
            }
            * { box-sizing: border-box; margin: 0; }
            body { background: var(--fundo); color: var(--texto); font: 450 15px/1.5 "Instrument Sans", ui-sans-serif, system-ui, sans-serif; }
            main { display: flex; flex-direction: column; justify-content: center; min-height: 100vh; max-width: 34rem; margin: 0 auto; padding: 48px 24px; }
            .marca { display: flex; align-items: center; gap: 10px; margin-bottom: 32px; color: var(--tinta); font-size: 17px; font-weight: 600; }
            .codigo { margin-bottom: 8px; font-size: 13px; font-weight: 600; }
            h1 { margin-bottom: 12px; color: var(--tinta); font-size: 26px; font-weight: 650; line-height: 1.25; }
            p { overflow-wrap: anywhere; }
            nav { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 32px; }
            nav a { display: inline-flex; align-items: center; min-height: 44px; padding: 8px 18px; border: 1px solid var(--fio); border-radius: 6px; color: var(--tinta); font-weight: 600; text-decoration: none; }
            nav a:first-child { border-color: var(--acao); background: var(--acao); color: var(--sobre-acao); }
            a:focus-visible { outline: 3px solid var(--ambar); outline-offset: 2px; }
        </style>
    </head>
    <body>
        <main data-lapispro-error="{{ $error->status }}">
            <div class="marca">
                <svg width="28" height="28" viewBox="0 0 66.66 67.17" aria-hidden="true">
                    <path fill="currentColor" d="M62.79 67.2H3.86V50.76h58.93zM41.6 15.52 33.33 1.77 23.3 18.44l22.18 3.54z"/>
                    <path fill="#f9b04e" d="M23.3 18.44 3.86 50.76h58.93L45.48 21.98z"/>
                </svg>
                Lapispro
            </div>
            <p class="codigo">Erro {{ $error->status }}</p>
            <h1>{{ $error->title }}</h1>
            <p data-error-message>{{ $error->message }}</p>
            <nav aria-label="Continuar">
                @foreach ($error->links as $link)
                    <a href="{{ $link['href'] }}">{{ $link['label'] }}</a>
                @endforeach
            </nav>
        </main>
    </body>
</html>
