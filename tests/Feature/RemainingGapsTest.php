<?php

namespace Tests\Feature;

use App\Events\StylistRequestApproved;
use App\Events\StylistRequestRejected;
use App\Events\StylistRequestSubmitted;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\RequestStylist;
use App\Models\Setting;
use App\Models\User;
use App\Services\FeatureService;
use App\Services\Mail\MailSettings;
use App\Services\ReferralService;
use App\Services\StylistRequestService;
use App\Support\AccessTokens;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Small paths left over: provider errors, name handling, failing notifications, settings in production. */
class RemainingGapsTest extends TestCase
{
    use DatabaseTransactions;

    private function googleState(): string
    {
        $location = $this->get('/api/v1/auth/oauth/google/redirect')->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query['state'];
    }

    private function callbackError(string $provider = 'google'): string
    {
        $location = $this->get("/api/v1/auth/oauth/{$provider}/redirect")->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $back = $this->get("/api/v1/auth/oauth/{$provider}/callback?code=c&state=" . $query['state'])->headers->get('Location');
        parse_str((string) parse_url($back, PHP_URL_FRAGMENT), $fragment);

        return $fragment['error'] ?? '';
    }

    // ------------------------------------------------------- social errors

    #[Test]
    public function every_google_and_facebook_failure_is_explained(): void
    {
        $back = $this->get('/api/v1/auth/oauth/myspace/callback?code=c&state=s')->headers->get('Location');
        $this->assertStringContainsString('Unsupported', urldecode($back));

        Http::fake(['oauth2.googleapis.com/*' => Http::response(['token_type' => 'Bearer'])]);
        $this->assertSame('Google did not return an access token.', $this->callbackError());

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'a']), 'openidconnect.googleapis.com/*' => Http::response([], 500)]);
        $this->assertSame('Google profile could not be loaded.', $this->callbackError());

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'a']), 'openidconnect.googleapis.com/*' => Http::response(['email' => 'x@example.com'])]);
        $this->assertStringContainsString('valid account identifier', $this->callbackError());

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['graph.facebook.com/*/oauth/*' => Http::response([], 400)]);
        $this->assertSame('Facebook login could not be completed.', $this->callbackError('facebook'));

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['graph.facebook.com/*/oauth/*' => Http::response(['nothing' => true])]);
        $this->assertSame('Facebook did not return an access token.', $this->callbackError('facebook'));

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['graph.facebook.com/*/oauth/*' => Http::response(['access_token' => 'f']), 'graph.facebook.com/*/me*' => Http::response([], 500)]);
        $this->assertSame('Facebook profile could not be loaded.', $this->callbackError('facebook'));
    }

    #[Test]
    public function a_full_name_is_split_and_the_photo_kept_for_a_new_facebook_account(): void
    {
        Http::fake([
            'graph.facebook.com/*/oauth/*' => Http::response(['access_token' => 'f']),
            'graph.facebook.com/*/me*' => Http::response(['id' => 'fb-77', 'email' => 'fbnew@example.com', 'name' => 'Marija Ana Petrova', 'picture' => ['data' => ['url' => 'https://img.example/p.jpg']]]),
        ]);

        $this->assertSame('', $this->callbackError('facebook'));

        $user = User::where('facebook_id', 'fb-77')->firstOrFail();
        $this->assertSame('Marija', $user->first_name);
        $this->assertSame('Ana Petrova', $user->last_name);
        $this->assertSame('https://img.example/p.jpg', $user->avatar);
        $this->assertNull($user->email_verified_at, 'Facebook emails are not verified');
    }

    // --------------------------------------------------------------- profile

    #[Test]
    public function every_profile_field_can_be_changed(): void
    {
        $user = User::factory()->create();

        $this->withToken(AccessTokens::issue($user, 'api'))->putJson('/api/v1/auth/profile', [
            'email' => 'changed@example.com', 'address' => 'Nova 1', 'city' => 'Struga', 'postcode' => '6330', 'preferred_locale' => 'shq',
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertSame(['changed@example.com', 'Nova 1', 'Struga', '6330', 'shq'], [$fresh->email, $fresh->address, $fresh->city, $fresh->postcode, $fresh->preferred_locale]);
    }

    #[Test]
    public function a_reset_link_for_an_account_that_was_removed_says_not_found(): void
    {
        $user = User::factory()->create(['email' => 'removed-reset@example.com']);
        \Illuminate\Support\Facades\DB::table('password_reset_tokens')->insert(['email' => 'removed-reset@example.com', 'token' => \Illuminate\Support\Facades\Hash::make('tok'), 'created_at' => now()]);
        $user->delete();

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'removed-reset@example.com', 'token' => 'tok', 'password' => 'new-pass-123', 'password_confirmation' => 'new-pass-123',
        ])->assertNotFound();
    }

    // ------------------------------------------- notifications that fail

    #[Test]
    public function stylist_requests_still_work_when_their_notification_fails(): void
    {
        foreach ([StylistRequestSubmitted::class, StylistRequestApproved::class, StylistRequestRejected::class] as $event) {
            Event::listen($event, fn () => throw new \RuntimeException('mail down'));
        }
        $user = User::factory()->create();
        $service = app(StylistRequestService::class);

        $created = $service->submitRequest($user, ['saloon_name' => 'S', 'saloon_city' => 'C', 'saloon_address' => 'A', 'saloon_phone' => '1']);
        $this->assertTrue($created['created']);
        $this->assertTrue($service->approve($created['data']['id'])['approved']);
        $service->reject($created['data']['id'], 'r');

        $this->assertSame('rejected', RequestStylist::findOrFail($created['data']['id'])->status);
    }

    #[Test]
    public function a_request_without_its_account_cannot_be_approved(): void
    {
        $request = RequestStylist::create(['user_id' => User::factory()->create()->id, 'saloon_name' => 'S', 'saloon_city' => 'C', 'saloon_address' => 'A', 'saloon_phone' => '1', 'status' => 'pending']);
        $request->setRelation('user', null);
        \Illuminate\Support\Facades\DB::statement('SET FOREIGN_KEY_CHECKS=0');
        \Illuminate\Support\Facades\DB::table('request_stylist')->where('id', $request->id)->update(['user_id' => 999999999]);
        \Illuminate\Support\Facades\DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $result = app(StylistRequestService::class)->approve($request->id);

        $this->assertSame(404, $result['code']);
    }

    // ------------------------------------------------------------ referrals

    #[Test]
    public function two_stylists_with_the_same_name_get_different_codes(): void
    {
        Setting::put('referral.discount_percentage', 10);
        $first = app(ReferralService::class)->codeFor(User::factory()->create(['role' => User::ROLE_STYLIST, 'first_name' => 'Zzdupe']));
        $second = app(ReferralService::class)->codeFor(User::factory()->create(['role' => User::ROLE_STYLIST, 'first_name' => 'Zzdupe']));

        $this->assertSame('ZZDUPE10', $first->code);
        $this->assertMatchesRegularExpression('/^ZZDUPE10\d{2}$/', $second->code);
    }

    #[Test]
    public function a_code_must_be_4_to_20_simple_characters(): void
    {
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST]);

        foreach (['abc', str_repeat('A', 21), 'ANA SALON', 'ANA_SALON'] as $bad) {
            try {
                app(ReferralService::class)->renameCode($stylist, $bad);
                $this->fail("'$bad' was accepted");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('code', $e->errors());
            }
        }
    }

    #[Test]
    public function stylist_codes_stop_working_when_referrals_are_switched_off(): void
    {
        $coupon = app(ReferralService::class)->codeFor(User::factory()->create(['role' => User::ROLE_STYLIST]));
        app(FeatureService::class)->update(['referrals' => false]);

        $this->expectException(ValidationException::class);
        app(ReferralService::class)->assertUsable($coupon, User::factory()->create());
    }

    #[Test]
    public function the_first_order_check_needs_some_way_to_know_the_buyer(): void
    {
        $method = new \ReflectionMethod(ReferralService::class, 'hasOrderedBefore');

        $this->assertFalse($method->invoke(app(ReferralService::class), null, null, null));
    }

    #[Test]
    public function a_guest_referral_order_follows_its_status_changes(): void
    {
        app(FeatureService::class)->update(['referrals' => true]);
        Setting::put('referral.first_order_only', 0);
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST]);
        $coupon = app(ReferralService::class)->codeFor($stylist);
        $product = Product::factory()->create(['price' => 2000, 'stylist_price' => 1200, 'quantity' => 10]);
        $buyer = User::factory()->create();

        $id = $this->withToken(AccessTokens::issue($buyer, 'api'))->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'coupon_code' => $coupon->code,
            'shipping_address' => ['firstName' => 'G', 'lastName' => 'B', 'email' => 'guest-ref@example.com', 'phone' => '070999888', 'address' => 'S', 'city' => 'C', 'zip' => '1'],
        ])->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();
        $order = Order::findOrFail($id);
        $order->update(['user_id' => null]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        foreach (['shipped', 'cancelled'] as $status) {
            $this->app['auth']->forgetGuards();
            $this->withToken(AccessTokens::issue($admin, 'api'))->putJson("/api/v1/admin/orders/{$id}/status", ['status' => $status, 'force' => true])->assertOk();
        }

        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $method = new \ReflectionMethod(ReferralService::class, 'clientKey');
        $this->assertSame('eguest-ref@example.com', $method->invoke(app(ReferralService::class), $order->fresh()->load('info')));
        $order->info()->update(['email' => '']);
        $this->assertNull($method->invoke(app(ReferralService::class), $order->fresh()->load('info')));
    }

    // -------------------------------------------------------- mail settings

    #[Test]
    public function saved_secrets_can_be_cleared_and_auto_emails_switched(): void
    {
        $settings = app(MailSettings::class);
        $settings->update(['password' => 'p', 'resendKey' => 're_k', 'autoEmails' => ['order_confirmation' => false, 'made_up' => true]]);
        $this->assertSame('re_k', $settings->resendKey());
        $this->assertFalse($settings->autoEnabled('order_confirmation'));

        $settings->update(['clearPassword' => true, 'clearResendKey' => true]);
        $this->assertSame('', Setting::get('mail.password'));
        config(['services.resend.key' => null]);
        $this->assertNull($settings->resendKey());

        Setting::put('mail.resend_key', 'not-encrypted');
        Setting::put('mail.password', 'not-encrypted');
        $this->assertNull($settings->resendKey());
        $this->assertNull((new \ReflectionMethod($settings, 'password'))->invoke($settings));
    }

    #[Test]
    public function in_production_the_mode_decides_how_emails_leave(): void
    {
        $this->app['env'] = 'production';
        $settings = app(MailSettings::class);

        Setting::put('mail.mode', 'off');
        $this->assertSame('log', $settings->deliveryMode());
        $this->assertStringContainsString('Sending is off', $settings->describe());

        Setting::put('mail.mode', 'smtp');
        Setting::put('mail.host', 'smtp.zz.example');
        $this->assertSame('smtp', $settings->deliveryMode());
        $this->assertStringContainsString('smtp.zz.example', $settings->describe());

        Setting::put('mail.mode', 'resend');
        $this->assertStringContainsString('Resend', $settings->describe());

        Setting::put('mail.mode', 'env');
        config(['mail.default' => 'log']);
        $this->assertSame('log', $settings->deliveryMode());
        config(['mail.default' => 'smtp']);
        $this->assertSame('smtp', $settings->deliveryMode());
        $this->assertStringContainsString('the server mail settings', $settings->describe());

        Setting::put('mail.mode', 'resend');
        Setting::put('mail.resend_key', \Illuminate\Support\Facades\Crypt::encryptString('re_live'));
        $settings->apply();
        $this->assertSame('resend', config('mail.default'));
        $this->assertSame('re_live', config('resend.api_key'));
        $this->app['env'] = 'testing';
    }
}
