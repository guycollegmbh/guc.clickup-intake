<?php

namespace App\Microsoft;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * Checks the access token the Outlook sidebar gets with Nested App Authentication (E12).
 *
 * Accepted is a v2 token of this tenant for this app registration (aud = client id), issued to
 * this app itself (azp = client id), with the
 * delegated scope access_as_user, signed with RS256 by a key of the tenant, within its
 * lifetime. The token only identifies the user towards this app: Graph and ClickUp keep using
 * the stored tokens of the user (R11a, R11b).
 *
 * The signing keys (JWKS) are the fourth allowed access to an Entra endpoint (R4, E12), without
 * retry, timeout 5 s. They are reloaded after a day. A token with an unknown key id loads them
 * again, at most once per REFRESH_THROTTLE_SECONDS, because Entra rolls its keys over. After a
 * failure Entra is not asked for FAILURE_PAUSE_SECONDS and the last known keys stay in use.
 *
 * Nothing of the token is ever logged or put into an exception message (R11c).
 */
class AddinTokenValidator
{
    public const SCOPE = 'access_as_user';

    public const LEEWAY_SECONDS = 120;

    public const KEYS_CACHE_SECONDS = 86400;

    public const REFRESH_THROTTLE_SECONDS = 300;

    /** After a failed request, Entra is not asked again for this long. */
    public const FAILURE_PAUSE_SECONDS = 30;

    /** The last known keys are used while new ones cannot be loaded, at most this long. */
    public const LAST_KNOWN_SECONDS = 604800;

    private const TIMEOUT_SECONDS = 5;

    /** Entra access tokens are a few kB. Anything far larger is not one. */
    private const MAX_TOKEN_LENGTH = 16384;

    public function __construct(private MicrosoftApp $app) {}

    /**
     * Returns the object id (oid) of the user.
     *
     * @throws AddinTokenRejected
     */
    public function validate(#[SensitiveParameter] string $token): string
    {
        $tenantId = $this->app->tenantId();
        $clientId = $this->app->clientId();

        if (! Str::isUuid((string) $tenantId) || blank($clientId)) {
            throw new AddinTokenRejected('app_not_configured');
        }

        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH || substr_count($token, '.') !== 2) {
            throw new AddinTokenRejected('malformed');
        }

        $claims = $this->decode($token, (string) $tenantId);

        if (($claims['iss'] ?? null) !== self::issuer((string) $tenantId)) {
            throw new AddinTokenRejected('issuer');
        }

        if (($claims['aud'] ?? null) !== $clientId) {
            throw new AddinTokenRejected('audience');
        }

        // Issued to this app itself (NAA): another app with consent for the scope is refused.
        if (($claims['azp'] ?? null) !== $clientId) {
            throw new AddinTokenRejected('authorized_party');
        }

        if (Str::lower((string) ($claims['tid'] ?? '')) !== $tenantId) {
            throw new AddinTokenRejected('tenant');
        }

        if (! is_numeric($claims['exp'] ?? null)) {
            throw new AddinTokenRejected('no_expiry');
        }

        $scopes = explode(' ', is_string($claims['scp'] ?? null) ? $claims['scp'] : '');

        if (! in_array(self::SCOPE, $scopes, true)) {
            throw new AddinTokenRejected('scope');
        }

        $oid = $claims['oid'] ?? null;

        if (! is_string($oid) || ! Str::isUuid($oid)) {
            throw new AddinTokenRejected('object_id');
        }

        return $oid;
    }

    public static function issuer(string $tenantId): string
    {
        return "https://login.microsoftonline.com/{$tenantId}/v2.0";
    }

    public static function keysUrl(string $tenantId): string
    {
        return "https://login.microsoftonline.com/{$tenantId}/discovery/v2.0/keys";
    }

    /**
     * Signature and lifetime (exp, nbf, iat with LEEWAY_SECONDS). RS256 only: the keys are
     * parsed for RS256, and php-jwt refuses a token whose alg differs from its key's.
     *
     * @return array<string, mixed>
     */
    private function decode(#[SensitiveParameter] string $token, string $tenantId): array
    {
        $kid = $this->keyId($token);
        $jwks = $this->keys($tenantId);

        if (! $this->hasKey($jwks, $kid)) {
            $jwks = $this->refreshKeys($tenantId) ?? $jwks;

            if (! $this->hasKey($jwks, $kid)) {
                throw new AddinTokenRejected('unknown_key');
            }
        }

        [$leeway, $timestamp] = [JWT::$leeway, JWT::$timestamp];

        try {
            JWT::$leeway = self::LEEWAY_SECONDS;
            JWT::$timestamp = now()->getTimestamp();
            $keys = JWK::parseKeySet(['keys' => $this->rsaKeys($jwks)], 'RS256');

            return (array) JWT::decode($token, $keys);
        } catch (Throwable $e) {
            throw new AddinTokenRejected('invalid:'.class_basename($e));
        } finally {
            [JWT::$leeway, JWT::$timestamp] = [$leeway, $timestamp];
        }
    }

    private function keyId(#[SensitiveParameter] string $token): string
    {
        try {
            $header = JWT::jsonDecode(JWT::urlsafeB64Decode(Str::before($token, '.')));
        } catch (Throwable) {
            throw new AddinTokenRejected('malformed');
        }

        if (! is_object($header) || ($header->alg ?? null) !== 'RS256' || ! is_string($header->kid ?? null) || $header->kid === '') {
            throw new AddinTokenRejected('header');
        }

        return $header->kid;
    }

    /**
     * @param  list<array<string, mixed>>  $jwks
     */
    private function hasKey(array $jwks, string $kid): bool
    {
        return collect($this->rsaKeys($jwks))->contains(fn (array $key): bool => ($key['kid'] ?? null) === $kid);
    }

    /**
     * Signing keys of type RSA only. Entra lists no alg, RS256 is assumed when parsing.
     *
     * @param  list<array<string, mixed>>  $jwks
     * @return list<array<string, mixed>>
     */
    private function rsaKeys(array $jwks): array
    {
        return array_values(array_filter(
            $jwks,
            fn (mixed $key): bool => is_array($key)
                && ($key['kty'] ?? null) === 'RSA'
                && in_array($key['use'] ?? 'sig', ['sig'], true)
                && in_array($key['alg'] ?? 'RS256', ['RS256'], true),
        ));
    }

    /**
     * Keys younger than KEYS_CACHE_SECONDS, otherwise loaded again. If loading fails, the last
     * known keys stay in use (kept for LAST_KNOWN_SECONDS).
     *
     * @return list<array<string, mixed>>
     */
    private function keys(string $tenantId): array
    {
        $cached = Cache::get(self::cacheKey($tenantId));
        $known = is_array($cached) && is_array($cached['keys'] ?? null) ? $cached['keys'] : null;

        if ($known !== null && (int) ($cached['fetched_at'] ?? 0) > now()->getTimestamp() - self::KEYS_CACHE_SECONDS) {
            return $known;
        }

        return $this->fetchKeys($tenantId) ?? $known ?? throw new AddinTokenRejected(AddinTokenRejected::KEYS_UNAVAILABLE);
    }

    /**
     * Reload because of an unknown key id (Entra rolls its keys over), at most once per
     * REFRESH_THROTTLE_SECONDS. Null if not due yet. A failed reload is temporary (503), not a
     * bad token.
     *
     * @return list<array<string, mixed>>|null
     */
    private function refreshKeys(string $tenantId): ?array
    {
        if (! Cache::add(self::cacheKey($tenantId).':refresh', true, self::REFRESH_THROTTLE_SECONDS)) {
            return null;
        }

        return $this->fetchKeys($tenantId) ?? throw new AddinTokenRejected(AddinTokenRejected::KEYS_UNAVAILABLE);
    }

    /**
     * One request to Entra, without retry, at most every FAILURE_PAUSE_SECONDS after a failure.
     * Null if it failed or is paused.
     *
     * @return list<array<string, mixed>>|null
     */
    private function fetchKeys(string $tenantId): ?array
    {
        $failed = self::cacheKey($tenantId).':failed';

        if (Cache::has($failed)) {
            return null;
        }

        try {
            $response = Http::acceptJson()->timeout(self::TIMEOUT_SECONDS)->get(self::keysUrl($tenantId));
            $keys = $response->json('keys');
            $status = $response->status();
        } catch (ConnectionException) {
            [$keys, $status] = [null, 0];
        }

        if ($status !== 200 || ! is_array($keys) || $this->rsaKeys(array_values($keys)) === []) {
            Log::warning('Signing keys of the tenant could not be loaded.', ['status' => $status]);
            Cache::put($failed, true, self::FAILURE_PAUSE_SECONDS);

            return null;
        }

        $keys = array_values($keys);
        Cache::put(self::cacheKey($tenantId), ['keys' => $keys, 'fetched_at' => now()->getTimestamp()], self::LAST_KNOWN_SECONDS);

        return $keys;
    }

    private static function cacheKey(string $tenantId): string
    {
        return 'microsoft:jwks:'.$tenantId;
    }
}
