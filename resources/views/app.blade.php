<!DOCTYPE html>
@php
    /*
     * The public pages are light only. Marketing has one theme; dark mode is a
     * preference for working inside the application, not for reading the
     * landing. The lock is an attribute the client honours (useAppearance.ts)
     * and removes when the visitor moves into the app without a reload.
     */
    $publicPage = \App\Support\Seo\PublicPages::isPublicComponent($page['component']);
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ! $publicPage && ($appearance ?? 'system') == 'dark']) @if ($publicPage) data-theme-lock="light" @endif>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- Inertia's own POST/PUT/DELETE requests carry CSRF via the XSRF-TOKEN
             cookie automatically. This meta tag is only for the rare direct
             `fetch()` call (a raw file download, for instance) that Inertia's
             router can't make. --}}
        <meta name="csrf-token" content="{{ csrf_token() }}">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system' && !document.documentElement.dataset.themeLock) {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- EXPERIMENTAL (não integrar): liga uma das quatro propostas visuais com
             ?design=a|b|c|d1|d2 (d = d1; d2 = D com a barra azul-marinho);
             ?design=off volta ao actual. Fica guardado no
             localStorage deste navegador. Inexistente em produção. --}}
        @if (! app()->isProduction() && ! $publicPage)
            <script>
                (function() {
                    var chosen = new URLSearchParams(window.location.search).get('design');

                    if (chosen !== null) {
                        window.localStorage.setItem('lapis:design', chosen);
                    }

                    var design = window.localStorage.getItem('lapis:design');

                    if (design === 'd1' || design === 'd2') {
                        document.documentElement.dataset.design = 'd';

                        if (design === 'd2') {
                            document.documentElement.dataset.designBar = 'navy';
                        }
                    } else if (['a', 'b', 'c', 'd'].indexOf(design) !== -1) {
                        document.documentElement.dataset.design = design;
                    }
                })();
            </script>
        @endif

        @if (($page['component'] ?? null) === 'self-assessments/PublicAccess')
            {{-- A card's QR and personal link carry the code after the «#». It is taken off the
                 address bar HERE, before the bundle loads, and kept only in memory for the page
                 to send (PublicAccess.vue): the longer it sits in the address bar, the longer it
                 can be read over a shoulder, copied by a reload or synced with the open tab. --}}
            <script>
                (function() {
                    var code = window.location.hash.slice(1);

                    if (code !== '') {
                        window.__selfAssessmentCode = code;
                        window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
                    }
                })();
            </script>
        @endif

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: oklch(0.145 0 0);
            }
        </style>

        {{-- Stamped with the release: these names never change and the CDN
             caches them for years, so the query string is the only way a new
             icon reaches anybody. --}}
        @php($assetVersion = config('app.version'))
        <link rel="icon" href="/favicon.ico?v={{ $assetVersion }}" sizes="any">
        <link rel="icon" href="/favicon.svg?v={{ $assetVersion }}" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png?v={{ $assetVersion }}">
        <link rel="manifest" href="/site.webmanifest?v={{ $assetVersion }}" type="application/manifest+json">
        <meta name="theme-color" content="#ffffff">

        {{-- Server-rendered SEO for the public landing page.

             It lives HERE and not in the Vue <Head>. Inertia SSR is on
             (config/inertia.php) and renders the body, but the head must not
             depend on the SSR process being up: if it is down, the response
             still carries every tag a robot reads. The tab title stays in the
             component, and with SSR on it must equal the blade <title>
             (PublicPages / LandingSeo are the one source for both). --}}
        @php($component = $page['component'] ?? null)
        @php($public = $component === null ? null : \App\Support\Seo\PublicPages::current($component, request()->path()))
        @php($isLanding = $component === 'Welcome')

        @if ($public !== null)
            {{-- Every public page: its own canonical, title and description
                 from PublicPages, the shared social image, and a JSON-LD block
                 on the landing only. --}}
            <meta name="description" content="{{ $public['description'] }}">
            <link rel="canonical" href="{{ \App\Support\Seo\PublicPages::url($public['path']) }}">
            {{-- max-image-preview:large is what lets a result carry a picture;
                 max-snippet:-1 stops Google trimming the snippet shorter than
                 the description written for it. --}}
            <meta name="robots" content="index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1">
            <meta property="og:type" content="{{ $isLanding ? 'website' : 'article' }}">
            <meta property="og:site_name" content="Lapispro">
            <meta property="og:locale" content="pt_PT">
            <meta property="og:url" content="{{ \App\Support\Seo\PublicPages::url($public['path']) }}">
            <meta property="og:title" content="{{ $isLanding ? \App\Support\Seo\LandingSeo::SOCIAL_TITLE : $public['title'] }}">
            <meta property="og:description" content="{{ $isLanding ? \App\Support\Seo\LandingSeo::SOCIAL_DESCRIPTION : $public['description'] }}">
            <meta property="og:image" content="{{ \App\Support\Seo\LandingSeo::ogImage() }}">
            <meta property="og:image:width" content="1200">
            <meta property="og:image:height" content="630">
            <meta property="og:image:alt" content="{{ \App\Support\Seo\LandingSeo::SOCIAL_TITLE }}">
            <meta name="twitter:card" content="summary_large_image">
            <meta name="twitter:title" content="{{ $isLanding ? \App\Support\Seo\LandingSeo::SOCIAL_TITLE : $public['title'] }}">
            <meta name="twitter:description" content="{{ $isLanding ? \App\Support\Seo\LandingSeo::SOCIAL_DESCRIPTION : $public['description'] }}">
            <meta name="twitter:image" content="{{ \App\Support\Seo\LandingSeo::ogImage() }}">
            @if ($isLanding)
                <script type="application/ld+json">
                    {!! json_encode(\App\Support\Seo\LandingSeo::structuredData(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}
                </script>
            @else
                @foreach (\App\Support\Seo\PublicPages::structuredData($public) as $block)
                    <script type="application/ld+json">
                        {!! json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}
                    </script>
                @endforeach
            @endif
        @else
            {{-- EVERY OTHER PAGE IS OUT OF THE INDEX. The teacher-facing app is
                 behind auth and has nothing to rank for, but two public routes
                 do reach a browser without a login: the signed self-assessment
                 a student opens, and an institutional invitation. Neither
                 should ever appear in a search result, and «it needs a
                 signature» is not an answer once somebody pastes the link
                 somewhere a crawler reads. --}}
            <meta name="robots" content="noindex, nofollow">
        @endif

        @fonts

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ $public !== null ? $public['title'] : config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
