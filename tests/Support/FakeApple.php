<?php

namespace Tests\Support;

use App\Support\AppleIdentityToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** A fake Apple signing key: serves it at Apple's keys URL and signs identity tokens with it. */
class FakeApple
{
    public const KID = 'test-key-1';

    private \OpenSSLAsymmetricKey $key;

    public function __construct()
    {
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details($this->key)['rsa'];

        Cache::forget('apple-signin:keys');
        Http::fake([
            AppleIdentityToken::KEYS_URL => Http::response(['keys' => [[
                'kty' => 'RSA', 'kid' => self::KID, 'use' => 'sig', 'alg' => 'RS256',
                'n' => self::b64url($rsa['n']), 'e' => self::b64url($rsa['e']),
            ]]]),
        ]);
    }

    public function token(array $claims = [], array $header = []): string
    {
        $claims = array_merge([
            'iss' => AppleIdentityToken::ISSUER,
            'aud' => 'mk.tessa.app',
            'iat' => time(),
            'exp' => time() + 600,
            'sub' => '001234.abcdef.0001',
            'email' => 'apple.user@privaterelay.appleid.com',
            'email_verified' => 'true',
            'is_private_email' => 'true',
        ], $claims);
        $header = array_merge(['alg' => 'RS256', 'kid' => self::KID], $header);

        $signingInput = self::b64url(json_encode($header)) . '.' . self::b64url(json_encode($claims));
        openssl_sign($signingInput, $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $signingInput . '.' . self::b64url($signature);
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
