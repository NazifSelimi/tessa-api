<?php

namespace Tests\Feature;

use App\Mail\PasswordResetMail;
use App\Models\User;
use App\Support\AccessTokens;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Edge cases for signing in, accounts and passwords: the paths where a mistake
 * would let someone into another person's account or leave a session open.
 */
class AuthEdgeCasesTest extends TestCase
{
    use DatabaseTransactions;

    private function user(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['password' => Hash::make('secret-pass-1')]);
    }

    private function frontendCallback(): string
    {
        return rtrim((string) config('tessa.frontend_url'), '/') . (string) config('tessa.social_auth_callback_path');
    }

    /** Fragment parameters of a redirect to the shop's social callback page. */
    private function fragment(string $location): array
    {
        parse_str((string) parse_url($location, PHP_URL_FRAGMENT), $params);

        return $params;
    }

    // ---------------------------------------------------------------- login

    #[Test]
    public function login_works_with_the_email_in_capitals_and_spaces_trimmed_case(): void
    {
        $this->user(['email' => 'mixed@example.com']);

        $this->postJson('/api/v1/auth/login', ['identifier' => 'MIXED@Example.com', 'password' => 'secret-pass-1'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'user']]);
    }

    #[Test]
    public function login_works_with_the_phone_number_written_differently(): void
    {
        $this->user(['phone' => '+389 70 123 456', 'phone_login' => '38970123456']);

        $this->postJson('/api/v1/auth/login', ['identifier' => '389-70-123-456', 'password' => 'secret-pass-1'])
            ->assertOk();
    }

    #[Test]
    public function a_deleted_account_cannot_sign_in(): void
    {
        $user = $this->user(['email' => 'gone@example.com']);
        $user->delete();

        $this->postJson('/api/v1/auth/login', ['identifier' => 'gone@example.com', 'password' => 'secret-pass-1'])
            ->assertStatus(422);
    }

    #[Test]
    public function login_needs_an_identifier_and_a_password(): void
    {
        $this->postJson('/api/v1/auth/login', [])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['identifier' => 'a@example.com'])->assertStatus(422);
    }

    #[Test]
    public function the_login_answer_never_contains_the_password_hash(): void
    {
        $this->user(['email' => 'nohash@example.com']);

        $body = $this->postJson('/api/v1/auth/login', ['identifier' => 'nohash@example.com', 'password' => 'secret-pass-1'])
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('$2y$', $body);
        $this->assertStringNotContainsStringIgnoringCase('remember_token', $body);
    }

    #[Test]
    public function a_wrong_password_and_an_unknown_email_get_the_same_answer(): void
    {
        $this->user(['email' => 'known@example.com']);

        $wrong = $this->postJson('/api/v1/auth/login', ['identifier' => 'known@example.com', 'password' => 'nope-nope-1']);
        $unknown = $this->postJson('/api/v1/auth/login', ['identifier' => 'unknown@example.com', 'password' => 'nope-nope-1']);

        $wrong->assertStatus(422);
        $unknown->assertStatus(422);
        $this->assertSame($wrong->json('message'), $unknown->json('message'));
    }

    // ---------------------------------------------------------- protected routes

    #[Test]
    public function account_routes_refuse_requests_without_a_token(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->postJson('/api/v1/auth/logout')->assertStatus(401);
        $this->putJson('/api/v1/auth/profile', ['first_name' => 'X'])->assertStatus(401);
        $this->putJson('/api/v1/auth/password', [])->assertStatus(401);
        $this->deleteJson('/api/v1/auth/account', ['confirm' => true])->assertStatus(401);
    }

    #[Test]
    public function a_made_up_token_is_refused(): void
    {
        $this->withToken('1|not-a-real-token')->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    #[Test]
    public function a_token_stops_working_after_logout(): void
    {
        $user = $this->user();
        $token = AccessTokens::issue($user, 'api');

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    // ------------------------------------------------------------------ register

    #[Test]
    public function register_refuses_an_email_that_is_already_used_in_other_capitals(): void
    {
        $this->user(['email' => 'taken@example.com']);

        $this->postJson('/api/v1/auth/register', [
            'first_name' => 'A', 'last_name' => 'B',
            'email' => 'TAKEN@example.com',
            'phone' => '+38970999111',
            'address' => 'Street 1', 'city' => 'Skopje', 'postcode' => '1000',
            'password' => 'password123',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    #[Test]
    public function register_cannot_make_an_admin_even_if_asked(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'first_name' => 'Sneaky', 'last_name' => 'User',
            'email' => 'sneaky@example.com',
            'phone' => '+38970999222',
            'address' => 'Street 1', 'city' => 'Skopje', 'postcode' => '1000',
            'password' => 'password123',
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
        ])->assertOk();

        $this->assertFalse(User::where('email', 'sneaky@example.com')->firstOrFail()->isAdmin());
    }

    #[Test]
    public function the_token_from_register_signs_the_new_customer_in(): void
    {
        $token = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'New', 'last_name' => 'Customer',
            'email' => 'newcust@example.com',
            'phone' => '+38970999333',
            'address' => 'Street 1', 'city' => 'Skopje', 'postcode' => '1000',
            'password' => 'password123',
        ])->assertOk()->json('data.token');

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'newcust@example.com');
    }

    // ------------------------------------------------------------------- profile

    #[Test]
    public function the_profile_cannot_take_another_customers_email_or_phone(): void
    {
        $this->user(['email' => 'other@example.com', 'phone' => '+38970555666']);
        $me = $this->user();
        $token = AccessTokens::issue($me, 'api');

        $this->withToken($token)->putJson('/api/v1/auth/profile', ['email' => 'other@example.com'])
            ->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->withToken($token)->putJson('/api/v1/auth/profile', ['phone' => '+38970555666'])
            ->assertStatus(422)->assertJsonValidationErrors(['phone']);
    }

    #[Test]
    public function the_profile_cannot_change_the_role(): void
    {
        $me = $this->user();
        $token = AccessTokens::issue($me, 'api');

        $this->withToken($token)->putJson('/api/v1/auth/profile', ['role' => User::ROLE_ADMIN, 'first_name' => 'Still'])
            ->assertOk();

        $this->assertFalse($me->fresh()->isAdmin());
        $this->assertSame('Still', $me->fresh()->first_name);
    }

    #[Test]
    public function the_profile_saves_only_the_fields_that_were_sent(): void
    {
        $me = $this->user(['first_name' => 'Keep', 'city' => 'Tetovo']);
        $token = AccessTokens::issue($me, 'api');

        $this->withToken($token)->putJson('/api/v1/auth/profile', ['last_name' => 'Changed'])->assertOk();

        $fresh = $me->fresh();
        $this->assertSame('Keep', $fresh->first_name);
        $this->assertSame('Tetovo', $fresh->city);
        $this->assertSame('Changed', $fresh->last_name);
    }

    // ------------------------------------------------------------ sign-outs

    #[Test]
    public function sign_out_everywhere_else_keeps_this_device_and_ai_keys(): void
    {
        $me = $this->user();
        $current = AccessTokens::issue($me, 'api');
        AccessTokens::issue($me, 'api');
        AccessTokens::issue($me, 'api');
        $me->createToken(AccessTokens::AI_PREFIX . 'Claude');

        $this->withToken($current)->postJson('/api/v1/auth/logout-others')
            ->assertOk()
            ->assertJsonPath('data.signed_out', 2);

        $names = $me->tokens()->pluck('name')->all();
        $this->assertCount(2, $names);
        $this->assertContains(AccessTokens::AI_PREFIX . 'Claude', $names);
    }

    #[Test]
    public function changing_the_password_signs_out_other_devices_and_ai_keys_but_not_this_one(): void
    {
        $me = $this->user();
        $current = AccessTokens::issue($me, 'api');
        $other = AccessTokens::issue($me, 'api');
        $me->createToken(AccessTokens::AI_PREFIX . 'Claude');

        $this->withToken($current)->putJson('/api/v1/auth/password', [
            'current_password' => 'secret-pass-1',
            'password' => 'brand-new-pass-2',
            'password_confirmation' => 'brand-new-pass-2',
        ])->assertOk();

        $this->assertSame(1, $me->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($current)->getJson('/api/v1/auth/me')->assertOk();
    }

    #[Test]
    public function the_new_password_must_be_confirmed(): void
    {
        $me = $this->user();

        $this->withToken(AccessTokens::issue($me, 'api'))->putJson('/api/v1/auth/password', [
            'current_password' => 'secret-pass-1',
            'password' => 'brand-new-pass-2',
            'password_confirmation' => 'something-else',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('secret-pass-1', $me->fresh()->password));
    }

    // --------------------------------------------------------- forgot / reset

    #[Test]
    public function forgot_password_gives_the_same_answer_for_unknown_emails_and_sends_nothing(): void
    {
        Mail::fake();
        $this->user(['email' => 'real@example.com']);

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'real@example.com'])->assertOk();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody-here@example.com'])->assertOk();

        $this->assertSame($known->json('message'), $unknown->json('message'));
        Mail::assertSent(PasswordResetMail::class, 1);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'nobody-here@example.com']);
    }

    #[Test]
    public function the_reset_token_is_stored_hashed_never_in_plain_text(): void
    {
        Mail::fake();
        $this->user(['email' => 'hashme@example.com']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'hashme@example.com'])->assertOk();

        $plain = null;
        Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) use (&$plain) {
            $plain = $mail->token;

            return true;
        });

        $stored = DB::table('password_reset_tokens')->where('email', 'hashme@example.com')->value('token');
        $this->assertNotSame($plain, $stored);
        $this->assertTrue(Hash::check($plain, $stored));
    }

    private function resetToken(string $email, ?\DateTimeInterface $createdAt = null): string
    {
        $plain = 'reset-token-' . bin2hex(random_bytes(8));
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            ['token' => Hash::make($plain), 'created_at' => $createdAt ?? now()]
        );

        return $plain;
    }

    #[Test]
    public function a_reset_sets_the_password_signs_out_every_session_and_cannot_be_used_twice(): void
    {
        $me = $this->user(['email' => 'reset@example.com']);
        $session = AccessTokens::issue($me, 'api');
        $me->createToken(AccessTokens::AI_PREFIX . 'Claude');
        $token = $this->resetToken('reset@example.com');

        $payload = [
            'email' => 'reset@example.com',
            'token' => $token,
            'password' => 'after-reset-3',
            'password_confirmation' => 'after-reset-3',
        ];

        $this->postJson('/api/v1/auth/reset-password', $payload)->assertOk();

        $this->assertTrue(Hash::check('after-reset-3', $me->fresh()->password));
        $this->assertSame(0, $me->tokens()->count());
        $this->withToken($session)->getJson('/api/v1/auth/me')->assertStatus(401);

        // Second use of the same link fails.
        $this->postJson('/api/v1/auth/reset-password', ['password' => 'again-again-4', 'password_confirmation' => 'again-again-4'] + $payload)
            ->assertStatus(422);
        $this->assertTrue(Hash::check('after-reset-3', $me->fresh()->password));
    }

    #[Test]
    public function a_wrong_reset_token_changes_nothing(): void
    {
        $me = $this->user(['email' => 'wrongtoken@example.com']);
        $this->resetToken('wrongtoken@example.com');

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'wrongtoken@example.com',
            'token' => 'guessed-token',
            'password' => 'hacked-pass-1',
            'password_confirmation' => 'hacked-pass-1',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('secret-pass-1', $me->fresh()->password));
    }

    #[Test]
    public function a_reset_token_older_than_an_hour_is_refused(): void
    {
        $me = $this->user(['email' => 'old@example.com']);
        $token = $this->resetToken('old@example.com', now()->subMinutes(61));

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'old@example.com',
            'token' => $token,
            'password' => 'late-pass-11',
            'password_confirmation' => 'late-pass-11',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('secret-pass-1', $me->fresh()->password));
    }

    #[Test]
    public function a_reset_token_for_one_email_cannot_reset_another_account(): void
    {
        $this->user(['email' => 'mine@example.com']);
        $victim = $this->user(['email' => 'victim@example.com']);
        $mine = $this->resetToken('mine@example.com');
        $this->resetToken('victim@example.com');

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'victim@example.com',
            'token' => $mine,
            'password' => 'taken-over-1',
            'password_confirmation' => 'taken-over-1',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('secret-pass-1', $victim->fresh()->password));
    }

    // ------------------------------------------------------------ delete account

    #[Test]
    public function deleting_the_account_wipes_personal_details_and_ends_every_session(): void
    {
        $me = $this->user(['email' => 'leaving@example.com', 'phone' => '+38970777888', 'address' => 'Home 5', 'google_id' => 'g-1']);
        $token = AccessTokens::issue($me, 'api');
        AccessTokens::issue($me, 'api');

        $this->withToken($token)->deleteJson('/api/v1/auth/account', ['confirm' => true])
            ->assertOk()->assertJsonPath('data.deleted', true);

        $row = User::withTrashed()->findOrFail($me->id);
        $this->assertTrue($row->trashed());
        $this->assertNotSame('leaving@example.com', $row->email);
        $this->assertSame('', (string) $row->phone);
        $this->assertSame('', (string) $row->address);
        $this->assertNull($row->google_id);
        $this->assertSame(0, $row->tokens()->count());

        // A new request on the live server starts with a fresh app; mimic that here.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->setDefaultDriver('web');
        $this->withoutHeader('Authorization')
            ->postJson('/api/v1/auth/login', ['identifier' => 'leaving@example.com', 'password' => 'secret-pass-1'])
            ->assertStatus(422);
    }

    #[Test]
    public function deleting_the_account_needs_a_confirmation(): void
    {
        $me = $this->user();

        $this->withToken(AccessTokens::issue($me, 'api'))->deleteJson('/api/v1/auth/account', [])
            ->assertStatus(422);
        $this->assertFalse($me->fresh()->trashed());
    }

    #[Test]
    public function an_admin_cannot_delete_their_own_account_from_the_shop(): void
    {
        $admin = $this->user(['role' => User::ROLE_ADMIN]);

        $this->withToken(AccessTokens::issue($admin, 'api'))->deleteJson('/api/v1/auth/account', ['confirm' => true])
            ->assertStatus(403);
        $this->assertFalse($admin->fresh()->trashed());
    }

    #[Test]
    public function after_deleting_the_email_can_be_used_for_a_new_account(): void
    {
        $me = $this->user(['email' => 'comeback@example.com', 'phone' => '+38970111999']);
        $this->withToken(AccessTokens::issue($me, 'api'))->deleteJson('/api/v1/auth/account', ['confirm' => true])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/register', [
            'first_name' => 'Back', 'last_name' => 'Again',
            'email' => 'comeback@example.com',
            'phone' => '+38970111999',
            'address' => 'Street 1', 'city' => 'Skopje', 'postcode' => '1000',
            'password' => 'password123',
        ])->assertOk();
    }

    // ------------------------------------------------------------- social unlink

    #[Test]
    public function unlinking_google_removes_only_google_and_only_for_me(): void
    {
        $me = $this->user(['google_id' => 'g-me', 'facebook_id' => 'f-me']);
        $other = $this->user(['google_id' => 'g-other']);

        $this->withToken(AccessTokens::issue($me, 'api'))->deleteJson('/api/v1/auth/social/google')->assertOk();

        $this->assertNull($me->fresh()->google_id);
        $this->assertSame('f-me', $me->fresh()->facebook_id);
        $this->assertSame('g-other', $other->fresh()->google_id);
    }

    #[Test]
    public function unlinking_accepts_only_known_providers(): void
    {
        $me = $this->user();
        $token = AccessTokens::issue($me, 'api');

        foreach (['role', 'password', 'stylist', 'referrer'] as $column) {
            $this->withToken($token)->deleteJson('/api/v1/auth/social/' . $column)->assertStatus(404);
        }
        $this->assertFalse($me->fresh()->isAdmin());
    }

    // ------------------------------------------------------------- social login

    #[Test]
    public function an_unknown_social_provider_goes_back_with_an_error(): void
    {
        $response = $this->get('/api/v1/auth/oauth/myspace/redirect');

        $response->assertRedirect();
        $this->assertStringStartsWith($this->frontendCallback(), $response->headers->get('Location'));
        $this->assertArrayHasKey('error', $this->fragment($response->headers->get('Location')));
    }

    #[Test]
    public function the_google_redirect_carries_a_fresh_state_that_is_remembered(): void
    {
        $response = $this->get('/api/v1/auth/oauth/google/redirect?redirect=/cart');

        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(64, strlen($query['state']));
        $this->assertSame('/cart', Cache::get('social-auth:google:' . $query['state'])['redirect']);
    }

    #[Test]
    public function the_social_return_link_always_stays_on_the_shop(): void
    {
        foreach (['//evil.example', '/\\evil.example', 'https://evil.example/x', 'javascript:alert(1)'] as $bad) {
            $location = $this->get('/api/v1/auth/oauth/google/redirect?redirect=' . urlencode($bad))->headers->get('Location');
            parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
            $saved = Cache::get('social-auth:google:' . $query['state'])['redirect'];

            $this->assertStringStartsWith('/', $saved, $bad);
            $this->assertStringStartsNotWith('//', $saved, "'{$bad}' became '{$saved}'");
            $this->assertStringStartsNotWith('/\\', $saved, "'{$bad}' became '{$saved}'");
        }
    }

    #[Test]
    public function the_callback_refuses_missing_unknown_or_reused_state(): void
    {
        $missing = $this->get('/api/v1/auth/oauth/google/callback?code=abc');
        $this->assertArrayHasKey('error', $this->fragment($missing->headers->get('Location')));

        $unknown = $this->get('/api/v1/auth/oauth/google/callback?code=abc&state=' . str_repeat('x', 64));
        $this->assertArrayHasKey('error', $this->fragment($unknown->headers->get('Location')));

        $providerError = $this->get('/api/v1/auth/oauth/google/callback?error=access_denied');
        $this->assertSame('access_denied', $this->fragment($providerError->headers->get('Location'))['error']);
    }

    private function fakeGoogle(array $profile): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-access']),
            'openidconnect.googleapis.com/*' => Http::response($profile + [
                'sub' => 'google-sub-1',
                'given_name' => 'Gina',
                'family_name' => 'Google',
                'email_verified' => true,
            ]),
        ]);
    }

    private function googleCallback(string $redirect = '/'): \Illuminate\Testing\TestResponse
    {
        $location = $this->get('/api/v1/auth/oauth/google/redirect?redirect=' . urlencode($redirect))->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $this->get('/api/v1/auth/oauth/google/callback?code=the-code&state=' . $query['state']);
    }

    #[Test]
    public function google_sign_in_creates_a_customer_and_puts_the_token_in_the_fragment_only(): void
    {
        $this->fakeGoogle(['email' => 'NewGoogle@Example.com']);

        $location = $this->googleCallback('/checkout')->headers->get('Location');

        $this->assertNull(parse_url($location, PHP_URL_QUERY), 'token must not be in the query string');
        $params = $this->fragment($location);
        $this->assertNotEmpty($params['token']);
        $this->assertSame('register', $params['mode']);
        $this->assertSame('/checkout', $params['redirect']);

        $user = User::where('email', 'newgoogle@example.com')->firstOrFail();
        $this->assertSame('google-sub-1', $user->google_id);
        $this->assertFalse($user->isAdmin());
    }

    #[Test]
    public function a_state_can_be_used_only_once(): void
    {
        $this->fakeGoogle(['email' => 'once@example.com']);
        $location = $this->get('/api/v1/auth/oauth/google/redirect')->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $first = $this->get('/api/v1/auth/oauth/google/callback?code=c&state=' . $query['state']);
        $second = $this->get('/api/v1/auth/oauth/google/callback?code=c&state=' . $query['state']);

        $this->assertArrayHasKey('token', $this->fragment($first->headers->get('Location')));
        $this->assertArrayHasKey('error', $this->fragment($second->headers->get('Location')));
    }

    #[Test]
    public function google_with_a_verified_email_links_to_the_existing_customer(): void
    {
        $existing = $this->user(['email' => 'linkme@example.com', 'first_name' => 'Original']);
        $this->fakeGoogle(['email' => 'linkme@example.com']);

        $params = $this->fragment($this->googleCallback()->headers->get('Location'));

        $this->assertSame('login', $params['mode']);
        $this->assertSame('google-sub-1', $existing->fresh()->google_id);
        $this->assertSame('Original', $existing->fresh()->first_name, 'an existing name is not overwritten');
        $this->assertSame(1, User::where('email', 'linkme@example.com')->count());
    }

    #[Test]
    public function google_with_an_unverified_email_does_not_take_over_an_account(): void
    {
        $existing = $this->user(['email' => 'unverified@example.com']);
        $this->fakeGoogle(['email' => 'unverified@example.com', 'email_verified' => false]);

        $params = $this->fragment($this->googleCallback()->headers->get('Location'));

        $this->assertArrayHasKey('error', $params);
        $this->assertArrayNotHasKey('token', $params);
        $this->assertNull($existing->fresh()->google_id);
    }

    #[Test]
    public function google_never_links_to_an_admin_account(): void
    {
        $admin = $this->user(['email' => 'boss@example.com', 'role' => User::ROLE_ADMIN]);
        $this->fakeGoogle(['email' => 'boss@example.com']);

        $params = $this->fragment($this->googleCallback()->headers->get('Location'));

        $this->assertArrayHasKey('error', $params);
        $this->assertNull($admin->fresh()->google_id);
    }

    #[Test]
    public function google_cannot_bring_back_a_deleted_account(): void
    {
        $gone = $this->user(['email' => 'removed@example.com', 'google_id' => 'google-sub-1']);
        $gone->delete();
        $this->fakeGoogle(['email' => 'removed@example.com']);

        $params = $this->fragment($this->googleCallback()->headers->get('Location'));

        $this->assertArrayHasKey('error', $params);
        $this->assertTrue(User::withTrashed()->findOrFail($gone->id)->trashed());
    }

    #[Test]
    public function an_email_already_linked_to_another_google_account_is_refused(): void
    {
        $this->user(['email' => 'twice@example.com', 'google_id' => 'some-other-google']);
        $this->fakeGoogle(['email' => 'twice@example.com']);

        $this->assertArrayHasKey('error', $this->fragment($this->googleCallback()->headers->get('Location')));
    }

    #[Test]
    public function google_failing_goes_back_with_an_error_and_no_account(): void
    {
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $params = $this->fragment($this->googleCallback()->headers->get('Location'));

        $this->assertArrayHasKey('error', $params);
        $this->assertArrayNotHasKey('token', $params);
    }

    #[Test]
    public function google_without_an_email_is_refused_for_a_new_account(): void
    {
        $this->fakeGoogle(['email' => '']);

        $this->assertArrayHasKey('error', $this->fragment($this->googleCallback()->headers->get('Location')));
        $this->assertDatabaseMissing('users', ['google_id' => 'google-sub-1']);
    }

    #[Test]
    public function facebook_never_links_by_email_because_facebook_does_not_verify_it(): void
    {
        $existing = $this->user(['email' => 'fb@example.com']);
        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response(['access_token' => 'fb-access']),
            'graph.facebook.com/*/me*' => Http::response(['id' => 'fb-1', 'email' => 'fb@example.com', 'name' => 'Fb User']),
        ]);
        $location = $this->get('/api/v1/auth/oauth/facebook/redirect')->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $params = $this->fragment($this->get('/api/v1/auth/oauth/facebook/callback?code=c&state=' . $query['state'])->headers->get('Location'));

        $this->assertArrayHasKey('error', $params);
        $this->assertNull($existing->fresh()->facebook_id);
    }

    #[Test]
    public function the_app_sign_in_returns_to_the_app_not_the_website(): void
    {
        $this->fakeGoogle(['email' => 'appuser@example.com']);
        $location = $this->get('/api/v1/auth/oauth/google/redirect?client=app')->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $back = $this->get('/api/v1/auth/oauth/google/callback?code=c&state=' . $query['state'])->headers->get('Location');

        $this->assertStringStartsWith((string) config('tessa.app_social_auth_callback_url'), $back);
    }

    #[Test]
    public function apple_sign_in_with_a_fake_identity_token_is_refused(): void
    {
        $this->postJson('/api/v1/auth/apple', ['identity_token' => 'not.a.jwt'])->assertStatus(422);
        $this->postJson('/api/v1/auth/apple', [])->assertStatus(422);
    }
}
