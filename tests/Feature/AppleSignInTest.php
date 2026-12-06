<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\FakeApple;
use Tests\TestCase;

class AppleSignInTest extends TestCase
{
    use DatabaseTransactions;

    private FakeApple $apple;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.apple.client_ids' => ['mk.tessa.app']]);
        $this->apple = new FakeApple();
    }

    public function test_first_apple_sign_in_creates_a_customer_with_the_name_from_the_phone(): void
    {
        $response = $this->postJson('/api/v1/auth/apple', [
            'identity_token' => $this->apple->token(['nonce' => hash('sha256', 'abc')]),
            'nonce' => 'abc',
            'first_name' => 'Ana',
            'last_name' => 'Petrova',
        ])->assertOk();

        $response->assertJsonPath('data.mode', 'register');
        $this->assertNotEmpty($response->json('data.token'));

        $user = User::where('apple_id', '001234.abcdef.0001')->firstOrFail();
        $this->assertSame('Ana', $user->first_name);
        $this->assertSame('Petrova', $user->last_name);
        $this->assertSame('apple.user@privaterelay.appleid.com', $user->email);
        $this->assertSame(User::ROLE_USER, $user->role);
    }

    public function test_next_sign_in_finds_the_same_account_even_without_email(): void
    {
        $this->postJson('/api/v1/auth/apple', ['identity_token' => $this->apple->token(), 'first_name' => 'Ana'])->assertOk();

        $this->postJson('/api/v1/auth/apple', ['identity_token' => $this->apple->token(['email' => null])])
            ->assertOk()
            ->assertJsonPath('data.mode', 'login')
            ->assertJsonPath('data.user.firstName', 'Ana');

        $this->assertSame(1, User::where('apple_id', '001234.abcdef.0001')->count());
    }

    public function test_verified_apple_email_links_to_an_existing_customer(): void
    {
        $existing = User::factory()->create(['email' => 'ana@example.com', 'role' => User::ROLE_USER]);

        $this->postJson('/api/v1/auth/apple', ['identity_token' => $this->apple->token(['email' => 'ana@example.com'])])
            ->assertOk()
            ->assertJsonPath('data.mode', 'login');

        $this->assertSame('001234.abcdef.0001', $existing->fresh()->apple_id);
    }

    public function test_apple_cannot_take_over_an_admin_by_email(): void
    {
        User::factory()->create(['email' => 'boss@example.com', 'role' => User::ROLE_ADMIN]);

        $this->postJson('/api/v1/auth/apple', ['identity_token' => $this->apple->token(['email' => 'boss@example.com'])])
            ->assertStatus(422);
    }

    public function test_a_deleted_account_stays_deleted(): void
    {
        $this->postJson('/api/v1/auth/apple', ['identity_token' => $this->apple->token()])->assertOk();
        $user = User::where('apple_id', '001234.abcdef.0001')->firstOrFail();
        $token = $user->createToken('t')->plainTextToken;

        $this->withToken($token)->deleteJson('/api/v1/auth/account', ['confirm' => true])->assertOk();
        $this->assertNull(User::withTrashed()->find($user->id)->apple_id);

        // Signing in with Apple again makes a fresh account, it doesn't bring the old one back.
        // (The app drops the old token when the account is deleted.)
        $this->app['auth']->forgetGuards();
        $this->withoutHeader('Authorization')->postJson('/api/v1/auth/apple', ['identity_token' => $this->apple->token()])
            ->assertOk()->assertJsonPath('data.mode', 'register');
        $this->assertTrue(User::withTrashed()->find($user->id)->trashed());
    }

    public function test_a_token_for_another_app_is_refused(): void
    {
        $this->postJson('/api/v1/auth/apple', ['identity_token' => $this->apple->token(['aud' => 'com.other.app'])])
            ->assertStatus(422);
        $this->assertSame(0, User::whereNotNull('apple_id')->count());
    }
}
