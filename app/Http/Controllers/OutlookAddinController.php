<?php

namespace App\Http\Controllers;

use App\Microsoft\AddinTokenValidator;
use App\Microsoft\MicrosoftApp;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;

/**
 * The page of the Outlook sidebar (E12). Runs without session and cookie, the sidebar signs in
 * with Nested App Authentication and calls /api/outlook/* with a Bearer token.
 *
 * Outlook on the web shows the sidebar in a frame: frame-ancestors lists the Outlook pages
 * (intake.outlook_addin.frame_ancestors), the server must not add X-Frame-Options for
 * /outlook-addin/* (deploy/Caddyfile.snippet).
 */
class OutlookAddinController extends Controller
{
    /**
     * Office.js and the scripts it loads come from appsforoffice.microsoft.com, everything else
     * from the app (/build/). In Outlook for iOS and Mac, Office.js also loads MicrosoftAjax.js
     * from ajax.aspnetcdn.com (seen 2026-12-02), allowed for that folder only. MSAL with NAA asks Outlook for the token, connect-src for
     * login.microsoftonline.com only covers its metadata calls. No inline script, no eval.
     * Checked with the real Office.js in Chrome (outside Outlook): it sets inline styles and
     * frames its telemetry service, both allowed, scripts stay strict. While `npm run dev`
     * runs, the Vite server is allowed as well.
     */
    public static function csp(): string
    {
        $office = 'https://appsforoffice.microsoft.com';
        $msAjax = 'https://ajax.aspnetcdn.com/ajax/3.5/';
        $hot = Vite::isRunningHot() ? self::origin((string) file_get_contents(Vite::hotFile())) : null;
        $dev = $hot === null ? '' : ' '.$hot.' '.preg_replace('#^http#', 'ws', $hot);

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' {$office} {$msAjax}".$dev,
            "connect-src 'self' https://login.microsoftonline.com {$office}".$dev,
            "img-src 'self' data:",
            "style-src 'self' 'unsafe-inline'".$dev,
            "frame-src 'self' https://telemetryservice.firstpartyapps.oaspapps.com",
            "font-src 'self'".$dev,
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'none'",
            'frame-ancestors '.implode(' ', (array) config('intake.outlook_addin.frame_ancestors')),
        ]);
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url(trim($url));

        return isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')
            : null;
    }

    public function taskpane(MicrosoftApp $app): Response
    {
        $clientId = $app->clientId();
        $configured = $app->tenantId() !== null && filled($clientId);

        return response()->view('outlook-addin.taskpane', [
            'config' => $configured ? [
                'clientId' => $clientId,
                'authority' => 'https://login.microsoftonline.com/'.$app->tenantId(),
                'scope' => "api://{$clientId}/".AddinTokenValidator::SCOPE,
                'apiBase' => url('/api/outlook'),
                'appUrl' => url('/'),
            ] : null,
        ])->withHeaders([
            'Content-Security-Policy' => self::csp(),
            'Cache-Control' => 'no-cache, private',
        ]);
    }
}
