<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UnlinkSocialAccountTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function me_says_which_sign_in_services_are_linked(): void
    {
        $user = User::factory()->create(['google_id' => 'g-123', 'apple_id' => null]);

        $this->withToken($user->createToken('test')->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.linkedAccounts.google', true)
            ->assertJsonPath('data.linkedAccounts.facebook', false)
            ->assertJsonPath('data.linkedAccounts.apple', false);
    }

    #[Test]
    public function a_customer_disconnects_one_service_and_keeps_the_others(): void
    {
        $user = User::factory()->create(['google_id' => 'g-123', 'apple_id' => 'a-456']);

        $this->withToken($user->createToken('test')->plainTextToken)
            ->deleteJson('/api/v1/auth/social/google')
            ->assertOk()
            ->assertJsonPath('data.linkedAccounts.google', false)
            ->assertJsonPath('data.linkedAccounts.apple', true);

        $user->refresh();
        $this->assertNull($user->google_id);
        $this->assertSame('a-456', $user->apple_id);
    }

    #[Test]
    public function an_unknown_service_is_refused(): void
    {
        $user = User::factory()->create();

        $this->withToken($user->createToken('test')->plainTextToken)
            ->deleteJson('/api/v1/auth/social/password')
            ->assertNotFound();
    }

    #[Test]
    public function signed_out_visitors_cannot_disconnect(): void
    {
        $this->deleteJson('/api/v1/auth/social/google')->assertUnauthorized();
    }
}
