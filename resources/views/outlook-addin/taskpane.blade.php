<!DOCTYPE html>
<html lang="de-CH">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>ClickUp-Intake</title>
    {{-- Collects early errors and CSP violations for the error message of the sidebar. --}}
    <script src="{{ asset('outlook-addin/diagnostics.js') }}"></script>
    {{-- Office.js must come from the Microsoft CDN (E12). --}}
    {{-- crossorigin: the CDN sends CORS headers, errors in Office.js then show their details. --}}
    <script src="https://appsforoffice.microsoft.com/lib/1/hosted/office.js" crossorigin="anonymous"></script>
    @vite(['resources/css/outlook-addin.css', 'resources/js/outlook-addin/taskpane.js'])
</head>
<body>
    <div id="app" data-config="{{ json_encode($config, JSON_UNESCAPED_SLASHES) }}">
        <header class="brand">
            <img src="{{ asset('images/logo-icon.svg') }}" alt="" width="20" height="20" class="brand-logo">
            <span>ClickUp-Intake</span>
        </header>
        <main id="content" aria-live="polite">
            <p class="muted">Wird geladen …</p>
        </main>
    </div>
    <noscript>Die Sidebar braucht JavaScript.</noscript>
</body>
</html>
