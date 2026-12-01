<?php

namespace App\Http\Middleware;

use App\Microsoft\AddinTokenRejected;
use App\Microsoft\AddinTokenValidator;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in of the Outlook sidebar (E12): a Bearer token from Nested App Authentication, checked
 * by AddinTokenValidator. The user is found by object id (R11), only active users pass. No
 * session, no cookie: the user is set on the guard for this request only.
 *
 * Answers 401 (token missing or not accepted, the sidebar gets a new one), 403 (user unknown or
 * deactivated) and 503 (keys of the tenant not available), each with a German message.
 */
class AuthenticateOutlookAddin
{
    /** Requests per minute and user (limiter "outlook-addin", after sign-in). */
    public const REQUESTS_PER_MINUTE = 60;

    /** Requests per minute and address before sign-in (limiter "outlook-addin-ip"). The whole office may share one address. */
    public const REQUESTS_PER_MINUTE_PER_ADDRESS = 600;

    public function __construct(private AddinTokenValidator $validator) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (blank($token)) {
            return self::error(401, 'Anmeldung fehlt. Bitte die Sidebar neu öffnen.');
        }

        try {
            $objectId = $this->validator->validate($token);
        } catch (AddinTokenRejected $e) {
            if ($e->isTemporary()) {
                return self::error(503, 'Die Anmeldung kann gerade nicht geprüft werden. Bitte später erneut versuchen.');
            }

            Log::notice('Outlook add-in token rejected.', ['reason' => $e->reason]);

            return self::error(401, 'Die Anmeldung wurde nicht akzeptiert. Bitte die Sidebar neu öffnen.');
        }

        $user = User::query()->where('entra_object_id', $objectId)->first();

        if ($user === null) {
            return self::error(403, 'Du hast dich noch nie in ClickUp-Intake angemeldet. Bitte zuerst in der App anmelden.', withAppLink: true);
        }

        if (! $user->active) {
            return self::error(403, 'Dein Benutzer ist in ClickUp-Intake deaktiviert.');
        }

        Auth::setUser($user);

        return $next($request);
    }

    private static function error(int $status, string $message, bool $withAppLink = false): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $message,
            'app_url' => $withAppLink ? url('/') : null,
        ]), $status);
    }
}
