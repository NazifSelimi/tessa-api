<?php

namespace Tests\Feature;

use App\Models\StylistInvitation;
use App\Models\User;
use App\Services\FeatureService;
use App\Services\StylistInvitationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Activation links for salon stylists: the admin creates one, the stylist opens it
 * and makes an account. A link works once, for 30 days, and can be revoked.
 */
class StylistInvitationFlowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        app(FeatureService::class)->update(['stylist_invitations' => true]);
    }

    private function admin(): string
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN])->createToken('t')->plainTextToken;
    }

    private function invite(array $attrs = []): array
    {
        return app(StylistInvitationService::class)->create($attrs + [
            'display_name' => 'Salon Bella',
            'email' => 'bella@example.com',
            'phone' => '+38970200300',
            'city' => 'скопје',
        ]);
    }

    private function activation(array $overrides = []): array
    {
        return $overrides + [
            'first_name' => 'Bella', 'last_name' => 'Stylist',
            'email' => 'bella-new@example.com',
            'phone' => '+389 70 200 301',
            'address' => 'Ulica 1', 'city' => 'tetovo', 'postal_code' => '1200',
            'business_name' => 'Salon Bella', 'business_address' => 'Ulica 2',
            'business_city' => 'ТЕТОВО', 'business_phone' => '+38944000000',
            'password' => 'stylist-pass-1', 'password_confirmation' => 'stylist-pass-1',
        ];
    }

    private function fresh(): void
    {
        $this->app['auth']->forgetGuards();
    }

    #[Test]
    public function the_link_shows_what_the_shop_already_knows_and_what_is_missing(): void
    {
        [, $token] = $this->invite();

        $response = $this->getJson('/api/v1/stylist-invitations/' . $token)->assertOk();

        $response->assertJsonPath('data.display_name', 'Salon Bella');
        $response->assertJsonPath('data.city', 'Skopje');
        $this->assertContains('business_name', $response->json('data.missing_fields'));
        $this->assertNotContains('phone', $response->json('data.missing_fields'));
    }

    #[Test]
    public function the_token_is_stored_hashed_only(): void
    {
        [$invitation, $token] = $this->invite();

        $this->assertSame(64, strlen($token));
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertDatabaseMissing('stylist_invitations', ['token_hash' => $token]);
    }

    #[Test]
    public function an_unknown_link_is_not_found(): void
    {
        $this->getJson('/api/v1/stylist-invitations/' . str_repeat('a', 64))->assertNotFound();
        $this->postJson('/api/v1/stylist-invitations/' . str_repeat('a', 64) . '/activate', $this->activation())->assertNotFound();
    }

    #[Test]
    public function activating_makes_a_stylist_with_a_salon_and_signs_them_in(): void
    {
        [$invitation, $token] = $this->invite();

        $response = $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation())
            ->assertCreated();

        $user = User::where('email', 'bella-new@example.com')->firstOrFail();
        $this->assertSame(User::ROLE_STYLIST, (int) $user->role);
        $this->assertTrue((bool) $user->is_stylist);
        $this->assertSame('38970200301', $user->phone_login);
        $this->assertSame('Tetovo', $user->city);
        $this->assertDatabaseHas('stylist_profiles', ['user_id' => $user->id, 'saloon_name' => 'Salon Bella', 'saloon_city' => 'Tetovo']);
        $this->assertSame($user->id, $invitation->fresh()->activated_user_id);

        $this->fresh();
        $this->withToken($response->json('data.token'))->getJson('/api/v1/auth/me')->assertOk();
    }

    #[Test]
    public function a_link_works_only_once(): void
    {
        [, $token] = $this->invite();

        $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation())->assertCreated();
        $this->fresh();

        $this->getJson('/api/v1/stylist-invitations/' . $token)->assertStatus(410);
        $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation([
            'email' => 'second@example.com', 'phone' => '+38970999000',
        ]))->assertStatus(410);
        $this->assertDatabaseMissing('users', ['email' => 'second@example.com']);
    }

    #[Test]
    public function an_expired_or_revoked_link_is_gone(): void
    {
        [$expired, $expiredToken] = $this->invite(['source_reference' => 'exp-1']);
        $expired->update(['expires_at' => now()->subMinute()]);
        [$revoked, $revokedToken] = $this->invite(['source_reference' => 'rev-1']);
        $revoked->update(['revoked_at' => now()]);

        foreach ([$expiredToken, $revokedToken] as $token) {
            $this->getJson('/api/v1/stylist-invitations/' . $token)->assertStatus(410);
            $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation())->assertStatus(410);
        }
        $this->assertDatabaseMissing('users', ['email' => 'bella-new@example.com']);
    }

    #[Test]
    public function activation_cannot_ask_to_become_an_admin(): void
    {
        [, $token] = $this->invite();

        $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation(['role' => User::ROLE_ADMIN]))
            ->assertCreated();

        $this->assertFalse(User::where('email', 'bella-new@example.com')->firstOrFail()->isAdmin());
    }

    #[Test]
    public function activation_refuses_a_phone_or_email_already_used(): void
    {
        User::factory()->create(['email' => 'used@example.com', 'phone_login' => '38970111111']);
        [, $token] = $this->invite();

        $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation(['email' => 'used@example.com']))
            ->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation(['phone' => '389-70-111-111']))
            ->assertStatus(422)->assertJsonValidationErrors(['phone']);

        $this->getJson('/api/v1/stylist-invitations/' . $token)->assertOk(); // still usable
    }

    #[Test]
    public function activation_needs_every_field_and_a_confirmed_password(): void
    {
        [, $token] = $this->invite();

        $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['first_name', 'last_name', 'phone', 'address', 'city', 'postal_code',
                'business_name', 'business_address', 'business_city', 'business_phone', 'password']);

        $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation(['password_confirmation' => 'other']))
            ->assertStatus(422)->assertJsonValidationErrors(['password']);
    }

    #[Test]
    public function a_stylist_can_activate_without_an_email(): void
    {
        [, $token] = $this->invite();

        $response = $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation(['email' => null]));

        $this->assertNotSame(500, $response->status(), 'no email must not crash');
        $response->assertCreated();
    }

    // ---------------------------------------------------------------- admin side

    #[Test]
    public function the_admin_creates_a_link_and_it_works(): void
    {
        $response = $this->withToken($this->admin())->postJson('/api/v1/admin/stylist-invitations', [
            'display_name' => 'Salon Nova', 'city' => 'OHRID', 'business_city' => 'охрид',
        ])->assertCreated();

        $url = $response->json('data.activation_url');
        $token = substr($url, strrpos($url, '/') + 1);
        $this->assertSame(64, strlen($token));
        $this->fresh();
        $this->getJson('/api/v1/stylist-invitations/' . $token)->assertOk()->assertJsonPath('data.city', 'Ohrid');
    }

    #[Test]
    public function a_new_link_for_the_same_source_replaces_the_old_one(): void
    {
        [, $old] = $this->invite(['source_reference' => 'crm-7']);
        [, $new] = $this->invite(['source_reference' => 'crm-7', 'display_name' => 'Renamed']);

        $this->assertSame(1, StylistInvitation::where('source_reference', 'crm-7')->count());
        $this->getJson('/api/v1/stylist-invitations/' . $old)->assertNotFound();
        $this->getJson('/api/v1/stylist-invitations/' . $new)->assertOk()->assertJsonPath('data.display_name', 'Renamed');
    }

    #[Test]
    public function a_source_that_already_activated_cannot_get_another_link(): void
    {
        [, $token] = $this->invite(['source_reference' => 'crm-8']);
        $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation())->assertCreated();
        $this->fresh();

        $this->withToken($this->admin())->postJson('/api/v1/admin/stylist-invitations', [
            'source_reference' => 'crm-8', 'display_name' => 'Again',
        ])->assertStatus(422)->assertJsonValidationErrors(['source_reference']);
    }

    #[Test]
    public function the_admin_list_shows_each_status_and_searches(): void
    {
        [$pending] = $this->invite(['source_reference' => 's-p', 'display_name' => 'Pending Salon']);
        [$expired] = $this->invite(['source_reference' => 's-e', 'display_name' => 'Expired Salon']);
        $expired->update(['expires_at' => now()->subDay()]);
        [$revoked] = $this->invite(['source_reference' => 's-r', 'display_name' => 'Revoked Salon']);
        $revoked->update(['revoked_at' => now()]);
        [, $activeToken] = $this->invite(['source_reference' => 's-a', 'display_name' => 'Active Salon']);
        $this->postJson('/api/v1/stylist-invitations/' . $activeToken . '/activate', $this->activation())->assertCreated();
        $this->fresh();
        $admin = $this->admin();

        $rows = collect($this->withToken($admin)->getJson('/api/v1/admin/stylist-invitations?per_page=100')->assertOk()->json('data'))
            ->keyBy('display_name');
        $this->assertSame('pending', $rows['Pending Salon']['status']);
        $this->assertSame('expired', $rows['Expired Salon']['status']);
        $this->assertSame('revoked', $rows['Revoked Salon']['status']);
        $this->assertSame('activated', $rows['Active Salon']['status']);

        $found = $this->withToken($admin)->getJson('/api/v1/admin/stylist-invitations?search=Revoked')->json('data');
        $this->assertSame(['Revoked Salon'], array_column($found, 'display_name'));

        $this->withToken($admin)->getJson('/api/v1/admin/stylist-invitations?per_page=1000')->assertStatus(422);
    }

    #[Test]
    public function reissue_gives_a_new_link_and_kills_the_old_one(): void
    {
        [$invitation, $old] = $this->invite();
        $invitation->update(['revoked_at' => now()]);
        $admin = $this->admin();

        $url = $this->withToken($admin)->postJson('/api/v1/admin/stylist-invitations/' . $invitation->id . '/reissue')
            ->assertOk()->json('data.activation_url');
        $this->fresh();

        $this->getJson('/api/v1/stylist-invitations/' . $old)->assertNotFound();
        $this->getJson('/api/v1/stylist-invitations/' . substr($url, strrpos($url, '/') + 1))->assertOk();
    }

    #[Test]
    public function revoke_stops_the_link(): void
    {
        [$invitation, $token] = $this->invite();

        $this->withToken($this->admin())->postJson('/api/v1/admin/stylist-invitations/' . $invitation->id . '/revoke')->assertOk();
        $this->fresh();

        $this->getJson('/api/v1/stylist-invitations/' . $token)->assertStatus(410);
    }

    #[Test]
    public function an_activated_invitation_cannot_be_reissued_or_revoked(): void
    {
        [$invitation, $token] = $this->invite();
        $this->postJson('/api/v1/stylist-invitations/' . $token . '/activate', $this->activation())->assertCreated();
        $this->fresh();
        $admin = $this->admin();

        $this->withToken($admin)->postJson('/api/v1/admin/stylist-invitations/' . $invitation->id . '/reissue')->assertStatus(422);
        $this->withToken($admin)->postJson('/api/v1/admin/stylist-invitations/' . $invitation->id . '/revoke')->assertStatus(422);
        $this->withToken($admin)->postJson('/api/v1/admin/stylist-invitations/999999999/revoke')->assertNotFound();
    }

    #[Test]
    public function the_admin_pages_close_when_the_feature_is_off(): void
    {
        app(FeatureService::class)->update(['stylist_invitations' => false]);

        $this->withToken($this->admin())->getJson('/api/v1/admin/stylist-invitations')->assertStatus(404);
    }

    #[Test]
    public function the_public_link_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/api/v1/stylist-invitations/guess-' . $i);
        }

        $this->getJson('/api/v1/stylist-invitations/guess-11')->assertStatus(429);
    }

    #[Test]
    public function two_activations_at_once_make_only_one_account(): void
    {
        [$invitation] = $this->invite();
        $service = app(StylistInvitationService::class);

        $service->activate($invitation, $this->activation());

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        try {
            // The second request still holds the old, unactivated copy of the invitation.
            $stale = clone $invitation;
            $stale->activated_at = null;
            $service->activate($stale, $this->activation(['email' => 'race@example.com', 'phone' => '+38970888777']));
        } finally {
            $this->assertDatabaseMissing('users', ['email' => 'race@example.com']);
            $this->assertSame(1, DB::table('stylist_profiles')->where('saloon_name', 'Salon Bella')->count());
        }
    }
}
