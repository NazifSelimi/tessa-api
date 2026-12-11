<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\StylistInvitationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StylistActivationAndGoogleLinkTest extends TestCase
{
    use DatabaseTransactions;

    private function invitationToken(): string
    {
        [, $token] = app(StylistInvitationService::class)->create([
            'display_name' => 'Salon Test',
            'phone' => '070 123 456',
            'business_name' => 'Salon Test',
            'business_city' => 'Skopje',
        ]);

        return $token;
    }

    private function activationData(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Ana',
            'last_name' => 'Test',
            'email' => 'ana.' . Str::random(8) . '@example.test',
            'phone' => '070 123 456',
            'address' => 'Ulica 1',
            'city' => 'Skopje',
            'postal_code' => '1000',
            'business_name' => 'Salon Test',
            'business_address' => 'Ulica 1',
            'business_city' => 'Skopje',
            'business_phone' => '070 123 456',
            'password' => 'secret-pass-1',
            'password_confirmation' => 'secret-pass-1',
        ], $overrides);
    }

    public function test_activation_needs_an_email(): void
    {
        $token = $this->invitationToken();

        $this->postJson("/api/v1/stylist-invitations/{$token}/activate", $this->activationData(['email' => '']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_activation_with_all_fields_makes_a_stylist_with_that_email(): void
    {
        $token = $this->invitationToken();
        $data = $this->activationData();

        $this->postJson("/api/v1/stylist-invitations/{$token}/activate", $data)->assertCreated();

        $user = User::where('email', $data['email'])->firstOrFail();
        $this->assertTrue($user->isStylist());
    }

    public function test_link_google_attaches_the_google_account_to_the_signed_in_user_even_with_another_email(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_STYLIST, 'email' => 'salon.' . Str::random(8) . '@example.test']);
        Sanctum::actingAs($user);

        $url = $this->postJson('/api/v1/auth/social/google/link', ['redirect' => '/stylist/workspace'])
            ->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $googleId = 'g-' . Str::random(12);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'openidconnect.googleapis.com/*' => Http::response(['sub' => $googleId, 'email' => 'different@gmail.com', 'email_verified' => true]),
        ]);

        $before = User::count();
        $redirect = $this->get('/api/v1/auth/oauth/google/callback?state=' . $query['state'] . '&code=abc');

        $this->assertStringContainsString('#token=', $redirect->headers->get('Location'));
        $this->assertSame($googleId, $user->fresh()->google_id);
        $this->assertSame($before, User::count(), 'Linking must not create a new account');
    }

    public function test_link_google_refuses_a_google_account_used_by_someone_else(): void
    {
        $googleId = 'g-' . Str::random(12);
        User::factory()->create(['google_id' => $googleId, 'email' => 'other.' . Str::random(8) . '@example.test']);
        $user = User::factory()->create(['role' => User::ROLE_STYLIST, 'email' => 'salon.' . Str::random(8) . '@example.test']);
        Sanctum::actingAs($user);

        $url = $this->postJson('/api/v1/auth/social/google/link')->assertOk()->json('data.url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'openidconnect.googleapis.com/*' => Http::response(['sub' => $googleId, 'email' => 'x@gmail.com', 'email_verified' => true]),
        ]);

        $redirect = $this->get('/api/v1/auth/oauth/google/callback?state=' . $query['state'] . '&code=abc');

        $this->assertStringContainsString('#error=', $redirect->headers->get('Location'));
        $this->assertNull($user->fresh()->google_id);
    }
}
