<!doctype html>
<html lang="es" class="light-style">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $report->title ?? 'Informe de reunión' }} · Growhit</title>
    <link rel="stylesheet" href="/assets/vendor/css/core.css">
    <link rel="stylesheet" href="/assets/vendor/css/theme-default.css">
    <link rel="stylesheet" href="/assets/vendor/fonts/tabler-icons.css">
</head>
<body @class(['bg-white' => $print ?? false])>
    <main class="container py-4 text-break">
        <header class="d-flex flex-wrap align-items-center justify-content-between gap-3 pb-3 mb-4 border-bottom">
            <img src="/assets/logo-growhit.svg" width="130" height="26" alt="Growhit">
            @yield('actions')
        </header>
        @yield('content')
    </main>
    @yield('scripts')
</body>
</html>
