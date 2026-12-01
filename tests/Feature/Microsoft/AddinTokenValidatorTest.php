<?php

use App\Microsoft\AddinTokenRejected;
use App\Microsoft\AddinTokenValidator;
use App\Models\Setting;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\AddinToken;

const ADDIN_OID = '33333333-3333-3333-3333-333333333333';

beforeEach(function () {
    configureMicrosoftApp();
});

function validateAddinToken(string $token): string
{
    return app(AddinTokenValidator::class)->validate($token);
}

function rejectionReason(Closure $call): ?string
{
    try {
        $call();
    } catch (AddinTokenRejected $e) {
        return $e->reason;
    }

    return null;
}

function keyRequests(): int
{
    return Http::recorded(fn (Request $r): bool => $r->url() === AddinTokenValidator::keysUrl(TEST_TENANT_ID))->count();
}

it('accepts a valid token and returns the object id', function () {
    AddinToken::fakeKeys();

    expect(validateAddinToken(AddinToken::make(ADDIN_OID)))->toBe(ADDIN_OID);
});

it('accepts access_as_user among other scopes', function () {
    AddinToken::fakeKeys();

    expect(validateAddinToken(AddinToken::make(ADDIN_OID, ['scp' => 'openid access_as_user'])))->toBe(ADDIN_OID);
});

it('rejects tokens that are not for this app, tenant or scope', function (array $claims, string $reason) {
    AddinToken::fakeKeys();

    expect(rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID, $claims))))->toBe($reason);
})->with([
    'other audience' => [['aud' => 'other-client'], 'audience'],
    'other client' => [['azp' => 'other-client'], 'authorized_party'],
    'no azp' => [['azp' => null], 'authorized_party'],
    'Graph audience' => [['aud' => '00000003-0000-0000-c000-000000000000'], 'audience'],
    'v1 issuer' => [['iss' => 'https://sts.windows.net/'.TEST_TENANT_ID.'/'], 'issuer'],
    'other tenant issuer' => [['iss' => 'https://login.microsoftonline.com/99999999-9999-9999-9999-999999999999/v2.0'], 'issuer'],
    'other tenant' => [['tid' => '99999999-9999-9999-9999-999999999999'], 'tenant'],
    'missing scope' => [['scp' => 'User.Read'], 'scope'],
    'no scope (app token)' => [['scp' => null, 'roles' => ['access_as_user']], 'scope'],
    'scope as part of another' => [['scp' => 'access_as_user_admin'], 'scope'],
    'no object id' => [['oid' => null], 'object_id'],
    'no expiry' => [['exp' => null], 'no_expiry'],
]);

it('rejects an expired token and one not valid yet, with a small leeway', function () {
    AddinToken::fakeKeys();

    $expired = AddinToken::make(ADDIN_OID, ['exp' => now()->subMinutes(5)->getTimestamp()]);
    $future = AddinToken::make(ADDIN_OID, ['nbf' => now()->addMinutes(5)->getTimestamp(), 'iat' => now()->addMinutes(5)->getTimestamp()]);
    $justExpired = AddinToken::make(ADDIN_OID, ['exp' => now()->subSeconds(30)->getTimestamp()]);

    expect(rejectionReason(fn () => validateAddinToken($expired)))->toBe('invalid:ExpiredException')
        ->and(rejectionReason(fn () => validateAddinToken($future)))->toBe('invalid:BeforeValidException')
        ->and(validateAddinToken($justExpired))->toBe(ADDIN_OID);
});

it('rejects a token signed with another key under a known key id', function () {
    AddinToken::fakeKeys();

    $forged = AddinToken::make(ADDIN_OID, key: 'attacker');

    expect(rejectionReason(fn () => validateAddinToken($forged)))->toBe('invalid:SignatureInvalidException');
});

it('rejects other algorithms and malformed tokens', function () {
    AddinToken::fakeKeys();

    $hs256 = JWT::encode(['aud' => 'client-id'], str_repeat('k', 32), 'HS256', AddinToken::KID);

    expect(rejectionReason(fn () => validateAddinToken($hs256)))->toBe('header')
        ->and(rejectionReason(fn () => validateAddinToken('not-a-token')))->toBe('malformed')
        ->and(rejectionReason(fn () => validateAddinToken(fakeIdToken(['oid' => ADDIN_OID]))))->toBe('header')
        ->and(rejectionReason(fn () => validateAddinToken(str_repeat('a', 20000).'.b.c')))->toBe('malformed');
});

it('caches the keys of the tenant', function () {
    AddinToken::fakeKeys();

    validateAddinToken(AddinToken::make(ADDIN_OID));
    validateAddinToken(AddinToken::make(ADDIN_OID));

    expect(keyRequests())->toBe(1);
});

it('loads the keys again once for an unknown key id (key rollover), then throttles', function () {
    Http::fake([AddinTokenValidator::keysUrl(TEST_TENANT_ID) => Http::sequence()
        ->push(['keys' => [AddinToken::jwk('old-key', 'old')]])
        ->push(['keys' => [AddinToken::jwk('old-key', 'old'), AddinToken::jwk()]])
        ->push(['keys' => [AddinToken::jwk()]]),
    ]);

    // First request caches the old set, the token with the new key reloads it once.
    expect(validateAddinToken(AddinToken::make(ADDIN_OID, kid: 'old-key', key: 'old')))->toBe(ADDIN_OID)
        ->and(validateAddinToken(AddinToken::make(ADDIN_OID)))->toBe(ADDIN_OID)
        ->and(keyRequests())->toBe(2);

    // An unknown key id does not load the keys again within the throttle.
    expect(rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID, kid: 'unknown'))))->toBe('unknown_key')
        ->and(keyRequests())->toBe(2);

    $this->travel(AddinTokenValidator::REFRESH_THROTTLE_SECONDS + 1)->seconds();

    expect(rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID, kid: 'unknown'))))->toBe('unknown_key')
        ->and(keyRequests())->toBe(3);
});

it('reports unavailable keys as temporary, without retry', function (mixed $response) {
    Http::fake([AddinTokenValidator::keysUrl(TEST_TENANT_ID) => $response]);

    $reason = rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID)));

    expect($reason)->toBe(AddinTokenRejected::KEYS_UNAVAILABLE)
        ->and((new AddinTokenRejected($reason))->isTemporary())->toBeTrue()
        ->and(keyRequests())->toBe(1);
})->with([
    'server error' => fn () => Http::response(['error' => 'x'], 503),
    'no keys' => fn () => Http::response(['keys' => []]),
    'connection failed' => fn () => Http::failedConnection(),
]);

it('does not ask Entra again within 30 seconds after a failure', function () {
    Http::fake([AddinTokenValidator::keysUrl(TEST_TENANT_ID) => Http::response([], 500)]);

    expect(rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID))))->toBe(AddinTokenRejected::KEYS_UNAVAILABLE)
        ->and(rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID))))->toBe(AddinTokenRejected::KEYS_UNAVAILABLE);
    Http::assertSentCount(1);

    $this->travel(AddinTokenValidator::FAILURE_PAUSE_SECONDS + 1)->seconds();
    rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID)));

    Http::assertSentCount(2);
});

it('keeps using the last known keys while new ones cannot be loaded', function () {
    Http::fake([AddinTokenValidator::keysUrl(TEST_TENANT_ID) => Http::sequence()
        ->push(['keys' => [AddinToken::jwk()]])
        ->push([], 503),
    ]);

    validateAddinToken(AddinToken::make(ADDIN_OID));
    $this->travel(AddinTokenValidator::KEYS_CACHE_SECONDS + 1)->seconds();

    expect(validateAddinToken(AddinToken::make(ADDIN_OID)))->toBe(ADDIN_OID)
        ->and(validateAddinToken(AddinToken::make(ADDIN_OID)))->toBe(ADDIN_OID)
        ->and(keyRequests())->toBe(2);
});

it('rejects a key that was removed from the tenant after the cache expired', function () {
    Http::fake([AddinTokenValidator::keysUrl(TEST_TENANT_ID) => Http::sequence()
        ->push(['keys' => [AddinToken::jwk('old-key', 'old'), AddinToken::jwk()]])
        ->push(['keys' => [AddinToken::jwk()]])
        ->push(['keys' => [AddinToken::jwk()]]),
    ]);

    expect(validateAddinToken(AddinToken::make(ADDIN_OID, kid: 'old-key', key: 'old')))->toBe(ADDIN_OID);

    $this->travel(AddinTokenValidator::KEYS_CACHE_SECONDS + 1)->seconds();

    expect(rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID, kid: 'old-key', key: 'old'))))->toBe('unknown_key')
        ->and(validateAddinToken(AddinToken::make(ADDIN_OID)))->toBe(ADDIN_OID)
        // Reloaded after expiry, and once more for the unknown key id (throttled afterwards).
        ->and(keyRequests())->toBe(3);
});

it('reports a failed reload for an unknown key id as temporary', function () {
    Http::fake([AddinTokenValidator::keysUrl(TEST_TENANT_ID) => Http::sequence()
        ->push(['keys' => [AddinToken::jwk('old-key', 'old')]])
        ->push([], 503),
    ]);

    validateAddinToken(AddinToken::make(ADDIN_OID, kid: 'old-key', key: 'old'));

    expect(rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID))))->toBe(AddinTokenRejected::KEYS_UNAVAILABLE);
});

it('rejects every token while the app is not set up', function () {
    expect(rejectionReason(fn () => app(AddinTokenValidator::class)->validate('a.b.c')))->toBe('malformed');

    Setting::query()->delete();

    expect(rejectionReason(fn () => validateAddinToken(AddinToken::make(ADDIN_OID))))->toBe('app_not_configured');
    Http::assertNothingSent();
});

it('never puts the token into logs or exception messages', function () {
    $logs = captureLogs();
    Http::fake([AddinTokenValidator::keysUrl(TEST_TENANT_ID) => Http::response([], 500)]);
    $token = AddinToken::make(ADDIN_OID);

    try {
        validateAddinToken($token);
    } catch (AddinTokenRejected $e) {
        expect($e->getMessage())->not->toContain($token)
            ->and($e->getTraceAsString())->not->toContain(substr($token, -20));
    }

    expect(logText($logs))->not->toContain(substr($token, -20));
});
