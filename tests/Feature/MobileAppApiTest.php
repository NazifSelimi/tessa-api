<?php

namespace Tests\Feature;

use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MobileAppApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_app_origins_pass_cors(): void
    {
        foreach (['capacitor://localhost', 'https://localhost'] as $origin) {
            $this->withHeaders(['Origin' => $origin])->getJson('/api/v1/products')
                ->assertHeader('Access-Control-Allow-Origin', $origin);
        }
    }

    public function test_other_origins_do_not_pass_cors(): void
    {
        $response = $this->withHeaders(['Origin' => 'https://evil.example'])->getJson('/api/v1/products');
        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_social_sign_in_from_the_app_returns_to_the_app(): void
    {
        config(['services.google.client_id' => 'x', 'services.google.redirect' => 'https://example.test/cb']);

        \Illuminate\Support\Str::createRandomStringsUsing(fn () => 'fixed-state');

        $controller = app(\App\Http\Controllers\Api\V1\AuthController::class);
        $key = (new \ReflectionMethod($controller, 'socialStateCacheKey'))->invoke($controller, 'google', 'fixed-state');

        $this->get('/api/v1/auth/oauth/google/redirect?intent=login&client=app')->assertRedirect();
        $this->assertSame('app', Cache::get($key)['client'] ?? null);

        $this->get('/api/v1/auth/oauth/google/redirect?intent=login&client=evil')->assertRedirect();
        $this->assertSame('web', Cache::get($key)['client'] ?? null);

        \Illuminate\Support\Str::createRandomStringsNormally();
    }

    public function test_web_sign_in_still_returns_to_the_website(): void
    {
        $controller = app(\App\Http\Controllers\Api\V1\AuthController::class);
        $method = new \ReflectionMethod($controller, 'frontendSocialCallbackUrl');
        $this->assertStringStartsWith('http', $method->invoke($controller));

        (new \ReflectionProperty($controller, 'socialClient'))->setValue($controller, 'app');
        $this->assertSame('mk.tessa.app://auth/social/callback', $method->invoke($controller));
    }

    public function test_signed_in_phone_can_save_and_remove_its_push_token(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/devices', ['token' => 'abc', 'platform' => 'ios'])
            ->assertOk();
        $this->assertDatabaseHas('device_tokens', ['token' => 'abc', 'user_id' => $user->id]);

        $other = User::factory()->create();
        $this->actingAs($other, 'sanctum')
            ->postJson('/api/v1/devices', ['token' => 'abc', 'platform' => 'ios'])
            ->assertOk();
        $this->assertSame(1, DeviceToken::count());
        $this->assertDatabaseHas('device_tokens', ['token' => 'abc', 'user_id' => $other->id]);

        $this->actingAs($other, 'sanctum')->deleteJson('/api/v1/devices', ['token' => 'abc'])->assertOk();
        $this->assertSame(0, DeviceToken::count());
    }

    public function test_guests_cannot_save_push_tokens(): void
    {
        $this->postJson('/api/v1/devices', ['token' => 'abc', 'platform' => 'ios'])->assertUnauthorized();
    }

    public function test_customer_can_delete_their_own_account(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.test']);
        $token = $user->createToken('web')->plainTextToken;

        $this->withToken($token)->deleteJson('/api/v1/auth/account', [])->assertStatus(422);

        $this->withToken($token)->deleteJson('/api/v1/auth/account', ['confirm' => true])->assertOk();

        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('users', ['email' => 'ana@example.test']);
        $this->assertSame(0, $user->tokens()->count());
        $login = $this->postJson('/api/v1/auth/login', ['email' => 'ana@example.test', 'password' => 'password']);
        $this->assertGreaterThanOrEqual(400, $login->status());
    }

    public function test_admin_cannot_delete_their_account_from_the_shop(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson('/api/v1/auth/account', ['confirm' => true])
            ->assertForbidden();
        $this->assertNotSoftDeleted('users', ['id' => $admin->id]);
    }
}
