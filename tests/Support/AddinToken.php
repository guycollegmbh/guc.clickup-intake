<?php

namespace Tests\Support;

use App\Microsoft\AddinTokenValidator;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Access tokens of the Outlook sidebar (E12) signed with a test key, and the matching key set
 * of the tenant for Http::fake(). No real tokens or keys.
 */
class AddinToken
{
    public const KID = 'test-key-1';

    /** @var array<string, array{private: string, n: string, e: string}> */
    private static array $keys = [];

    /**
     * Answer of the key endpoint after fakeKeys(), replaceable within a test (the first
     * Http::fake() stub that matches wins, so a second fake would not apply).
     */
    public static mixed $keysResponse = null;

    /**
     * @return array{private: string, n: string, e: string}
     */
    public static function key(string $name = 'default'): array
    {
        if (! isset(self::$keys[$name])) {
            $resource = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA])
                ?: throw new RuntimeException('Test key could not be created.');
            openssl_pkey_export($resource, $private);
            $details = openssl_pkey_get_details($resource);

            self::$keys[$name] = ['private' => $private, 'n' => $details['rsa']['n'], 'e' => $details['rsa']['e']];
        }

        return self::$keys[$name];
    }

    /**
     * @return array<string, mixed>
     */
    public static function jwk(string $kid = self::KID, string $key = 'default'): array
    {
        $material = self::key($key);

        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'kid' => $kid,
            'n' => self::base64Url($material['n']),
            'e' => self::base64Url($material['e']),
        ];
    }

    /**
     * @param  array<string, mixed>  $claims  overrides, null removes a claim
     */
    public static function make(string $oid, array $claims = [], string $kid = self::KID, string $key = 'default', string $alg = 'RS256'): string
    {
        $payload = array_filter([
            'aud' => 'client-id',
            'azp' => 'client-id',
            'iss' => AddinTokenValidator::issuer(TEST_TENANT_ID),
            'tid' => TEST_TENANT_ID,
            'oid' => $oid,
            'scp' => 'access_as_user',
            'ver' => '2.0',
            'iat' => now()->getTimestamp(),
            'nbf' => now()->getTimestamp(),
            'exp' => now()->addHour()->getTimestamp(),
            ...$claims,
        ], fn (mixed $value): bool => $value !== null);

        return JWT::encode($payload, self::key($key)['private'], $alg, $kid);
    }

    /**
     * @param  list<array<string, mixed>>|null  $keys
     */
    public static function fakeKeys(?array $keys = null): void
    {
        self::$keysResponse = null;
        $default = ['keys' => $keys ?? [self::jwk()]];

        Http::fake([AddinTokenValidator::keysUrl(TEST_TENANT_ID) => fn () => self::$keysResponse ?? Http::response($default)]);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
