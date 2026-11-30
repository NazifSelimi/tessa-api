<?php

namespace Tests\Unit;

use App\Support\AppleIdentityToken;
use Tests\Support\FakeApple;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppleIdentityTokenTest extends TestCase
{
    private FakeApple $apple;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'services.apple.client_ids' => ['mk.tessa.app']]);
        $this->apple = new FakeApple();
    }

    public function test_a_real_apple_token_for_our_app_is_accepted(): void
    {
        $claims = AppleIdentityToken::verify($this->apple->token(['nonce' => hash('sha256', 'n-123')]), 'n-123');

        $this->assertSame('001234.abcdef.0001', $claims['sub']);
        $this->assertSame('apple.user@privaterelay.appleid.com', $claims['email']);
    }

    #[DataProvider('badTokens')]
    public function test_bad_tokens_are_refused(callable $make, ?string $nonce = null): void
    {
        $this->expectException(\RuntimeException::class);
        AppleIdentityToken::verify($make($this->apple), $nonce);
    }

    public static function badTokens(): array
    {
        return [
            'another app' => [fn (FakeApple $a) => $a->token(['aud' => 'com.other.app'])],
            'not from Apple' => [fn (FakeApple $a) => $a->token(['iss' => 'https://evil.example'])],
            'expired' => [fn (FakeApple $a) => $a->token(['exp' => time() - 3600])],
            'wrong nonce' => [fn (FakeApple $a) => $a->token(['nonce' => hash('sha256', 'other')]), 'n-123'],
            'no nonce in token' => [fn (FakeApple $a) => $a->token(), 'n-123'],
            'unknown key' => [fn (FakeApple $a) => $a->token([], ['kid' => 'nope'])],
            'not RS256' => [fn (FakeApple $a) => $a->token([], ['alg' => 'none'])],
            'no account id' => [fn (FakeApple $a) => $a->token(['sub' => ''])],
            'changed after signing' => [function (FakeApple $a) {
                [$h, , $s] = explode('.', $a->token());
                $p = FakeApple::b64url(json_encode(['iss' => AppleIdentityToken::ISSUER, 'aud' => 'mk.tessa.app', 'exp' => time() + 600, 'sub' => 'attacker']));

                return "$h.$p.$s";
            }],
            'garbage' => [fn () => 'not-a-jwt'],
        ];
    }
}
