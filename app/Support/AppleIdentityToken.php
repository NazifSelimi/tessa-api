<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Checks the identity token that "Sign in with Apple" gives the app.
 *
 * The token is a JWT signed by Apple (RS256). We check the signature against
 * Apple's published keys, then that it was made by Apple, for our app, has not
 * expired and (when the app sent one) carries our nonce.
 */
class AppleIdentityToken
{
    public const ISSUER = 'https://appleid.apple.com';
    public const KEYS_URL = 'https://appleid.apple.com/auth/keys';
    private const KEYS_CACHE = 'apple-signin:keys';

    /** @return array<string, mixed> the token's claims */
    public static function verify(string $jwt, ?string $rawNonce = null): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new RuntimeException('Invalid Apple sign-in token.');
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;
        $header = json_decode(self::b64urlDecode($headerB64), true);
        $claims = json_decode(self::b64urlDecode($payloadB64), true);

        if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            throw new RuntimeException('Invalid Apple sign-in token.');
        }

        $key = self::publicKey((string) $header['kid']);
        $ok = openssl_verify($headerB64 . '.' . $payloadB64, self::b64urlDecode($signatureB64), $key, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new RuntimeException('Apple sign-in token signature is not valid.');
        }

        if (($claims['iss'] ?? '') !== self::ISSUER) {
            throw new RuntimeException('Apple sign-in token was not issued by Apple.');
        }

        $audiences = (array) config('services.apple.client_ids', []);
        $aud = (array) ($claims['aud'] ?? []);
        if (array_intersect($aud, $audiences) === []) {
            throw new RuntimeException('Apple sign-in token is for another app.');
        }

        $now = time();
        if ((int) ($claims['exp'] ?? 0) < $now - 60) {
            throw new RuntimeException('Apple sign-in expired. Please try again.');
        }
        if ((int) ($claims['iat'] ?? 0) > $now + 300) {
            throw new RuntimeException('Invalid Apple sign-in token.');
        }

        if ($rawNonce !== null && $rawNonce !== '') {
            // The app gives Apple sha256(nonce) and sends us the raw nonce.
            $expected = hash('sha256', $rawNonce);
            if (!hash_equals($expected, (string) ($claims['nonce'] ?? ''))) {
                throw new RuntimeException('Apple sign-in token does not match this sign-in. Please try again.');
            }
        }

        if (trim((string) ($claims['sub'] ?? '')) === '') {
            throw new RuntimeException('Apple did not return an account identifier.');
        }

        return $claims;
    }

    /** Apple's key with this id, as a PEM public key. Keys are cached; an unknown id refreshes them once. */
    private static function publicKey(string $kid): string
    {
        $keys = Cache::get(self::KEYS_CACHE);
        $jwk = is_array($keys) ? self::findKey($keys, $kid) : null;

        if ($jwk === null) {
            $response = Http::timeout(10)->get(self::KEYS_URL);
            if (!$response->successful()) {
                throw new RuntimeException('Could not reach Apple to check the sign-in. Please try again.');
            }
            $keys = (array) $response->json('keys', []);
            Cache::put(self::KEYS_CACHE, $keys, now()->addHours(12));
            $jwk = self::findKey($keys, $kid);
        }

        if ($jwk === null || ($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['n']) || empty($jwk['e'])) {
            throw new RuntimeException('Apple sign-in token uses an unknown key.');
        }

        return self::rsaPem(self::b64urlDecode($jwk['n']), self::b64urlDecode($jwk['e']));
    }

    private static function findKey(array $keys, string $kid): ?array
    {
        foreach ($keys as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid) {
                return $key;
            }
        }

        return null;
    }

    /** Builds a SubjectPublicKeyInfo PEM from an RSA modulus and exponent. */
    private static function rsaPem(string $modulus, string $exponent): string
    {
        $rsaKey = self::der(0x30, self::derInteger($modulus) . self::derInteger($exponent));
        $algorithm = self::der(0x30, self::der(0x06, "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01") . "\x05\x00");
        $spki = self::der(0x30, $algorithm . self::der(0x03, "\x00" . $rsaKey));

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || ord($bytes[0]) > 0x7f) {
            $bytes = "\x00" . $bytes;
        }

        return self::der(0x02, $bytes);
    }

    private static function der(int $tag, string $value): string
    {
        $length = strlen($value);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $value;
        }
        $lengthBytes = ltrim(pack('N', $length), "\x00");

        return chr($tag) . chr(0x80 | strlen($lengthBytes)) . $lengthBytes . $value;
    }

    private static function b64urlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded === false ? '' : $decoded;
    }
}
