<?php

namespace Tests\Feature;

use App\Events\OrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Events\StylistRequestApproved;
use App\Jobs\SendLoggedEmail;
use App\Listeners\SendNewOrderAdminNotification;
use App\Listeners\SendOrderConfirmation;
use App\Listeners\SendOrderStatusUpdate;
use App\Mail\AdminMessageMail;
use App\Mail\NewOrderAdminMail;
use App\Models\Bundle;
use App\Models\ContentBlock;
use App\Models\Coupon;
use App\Models\EmailLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\FeatureService;
use App\Services\Mail\EmailService;
use App\Http\Controllers\Api\V1\EmailSubscriptionController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The remaining small paths: email listeners and job, unsubscribe, admin odds and ends. */
class LongTailTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('features', '{}');
        Setting::put('mail.test_recipient', '');
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function asAdmin(?User $admin = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken(($admin ?? $this->admin)->createToken('t')->plainTextToken);
    }

    // -------------------------------------------------------------- emails

    #[Test]
    public function order_emails_are_skipped_when_switched_off_or_without_an_address(): void
    {
        $order = Order::factory()->create(['user_id' => null]);
        $before = EmailLog::count();

        Setting::put('mail.auto.order_confirmation', 0);
        Setting::put('mail.auto.order_status', 0);
        Setting::put('mail.auto.admin_new_order', 0);
        (new SendOrderConfirmation())->handle(new OrderPlaced($order));
        (new SendOrderStatusUpdate())->handle(new OrderStatusUpdated($order, Order::STATUS_PAID));
        (new SendNewOrderAdminNotification())->handle(new OrderPlaced($order));

        Setting::put('mail.auto.order_confirmation', 1);
        Setting::put('mail.auto.order_status', 1);
        (new SendOrderConfirmation())->handle(new OrderPlaced($order));            // no email on the order
        (new SendOrderStatusUpdate())->handle(new OrderStatusUpdated($order, $order->status)); // nothing changed
        (new SendOrderStatusUpdate())->handle(new OrderStatusUpdated($order, Order::STATUS_PAID));

        $this->assertSame($before, EmailLog::count());
    }

    #[Test]
    public function every_shop_alert_address_gets_the_new_order_email(): void
    {
        Mail::fake();
        Setting::put('mail.auto.admin_new_order', 1);
        Setting::put('mail.admin_recipients', 'owner@example.com, staff@example.com; not-an-email owner@example.com');

        (new SendNewOrderAdminNotification())->handle(new OrderPlaced(Order::factory()->create()));

        Mail::assertSent(NewOrderAdminMail::class, 2);

        Setting::put('mail.admin_recipients', '');
        config(['tessa.admin_email' => '']);
        (new SendNewOrderAdminNotification())->handle(new OrderPlaced(Order::factory()->create()));
        Mail::assertSent(NewOrderAdminMail::class, 2);
    }

    #[Test]
    public function the_stylist_status_email_is_skipped_without_an_address_or_when_off(): void
    {
        $user = User::factory()->create();
        $request = \App\Models\RequestStylist::create(['user_id' => $user->id, 'saloon_name' => 'S', 'saloon_city' => 'C', 'saloon_address' => 'A', 'saloon_phone' => '1', 'status' => 'approved']);
        $before = EmailLog::count();

        Setting::put('mail.auto.stylist_status', 0);
        app(\App\Listeners\SendStylistRequestStatusUpdate::class)->handle(new StylistRequestApproved($request, $user));
        Setting::put('mail.auto.stylist_status', 1);
        $user->forceFill(['email' => ''])->save();
        app(\App\Listeners\SendStylistRequestStatusUpdate::class)->handle(new StylistRequestApproved($request, $user));
        Setting::put('mail.auto.admin_stylist_request', 0);
        app(\App\Listeners\SendNewStylistRequestAdminNotification::class)->handle(new \App\Events\StylistRequestSubmitted($request, $user));

        $this->assertSame($before, EmailLog::count());
    }

    #[Test]
    public function the_email_job_handles_sent_missing_and_unreadable_emails(): void
    {
        $sent = EmailLog::query()->forceCreate(['type' => 't', 'to_email' => 'a@example.com', 'subject' => 's', 'status' => EmailLog::STATUS_SENT, 'attempts' => 1]);
        (new SendLoggedEmail($sent->id))->handle(app(\App\Services\Mail\MailSettings::class));
        (new SendLoggedEmail(999999999))->handle(app(\App\Services\Mail\MailSettings::class));
        $this->assertSame(1, $sent->fresh()->attempts, 'a sent email is never sent again');

        $broken = EmailLog::query()->forceCreate(['type' => 't', 'to_email' => 'b@example.com', 'subject' => 's', 'status' => EmailLog::STATUS_QUEUED, 'attempts' => 0, 'payload' => serialize(new \stdClass())]);
        (new SendLoggedEmail($broken->id))->handle(app(\App\Services\Mail\MailSettings::class));
        $this->assertSame(EmailLog::STATUS_FAILED, $broken->fresh()->status);
        $this->assertStringContainsString('could not be read', $broken->fresh()->error);

        $retrying = EmailLog::query()->forceCreate(['type' => 't', 'to_email' => 'c@example.com', 'subject' => 's', 'status' => EmailLog::STATUS_RETRYING, 'attempts' => 2]);
        (new SendLoggedEmail($retrying->id))->failed(new \RuntimeException('gave up'));
        $this->assertSame(EmailLog::STATUS_FAILED, $retrying->fresh()->status);
    }

    #[Test]
    public function a_queued_email_that_fails_early_is_retried_later(): void
    {
        // A mail server that refuses connections; on staging only a test address is ever sent to.
        Setting::put('mail.mode', 'smtp');
        Setting::put('mail.host', '127.0.0.1');
        Setting::put('mail.port', 1);
        Setting::put('mail.test_recipient', 'qa@example.com');
        $log = EmailLog::query()->forceCreate(['type' => 't', 'to_email' => 'd@example.com', 'subject' => 's', 'status' => EmailLog::STATUS_QUEUED, 'attempts' => 0,
            'payload' => serialize(new AdminMessageMail('S', 'H', 'B'))]);
        $job = new SendLoggedEmail($log->id);
        $queueJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('getConnectionName')->andReturn('database');
        $job->setJob($queueJob);

        try {
            $job->handle(app(\App\Services\Mail\MailSettings::class));
            $this->fail('a non-final failure is thrown so the queue retries');
        } catch (\RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertSame(EmailLog::STATUS_RETRYING, $log->fresh()->status);
    }

    #[Test]
    public function an_old_email_that_can_no_longer_be_shown_says_so(): void
    {
        $service = app(EmailService::class);

        $this->assertNull($service->renderLog(EmailLog::query()->forceCreate(['type' => 't', 'to_email' => 'e@example.com', 'subject' => 's', 'status' => 'failed', 'attempts' => 1])));
        $this->assertNull($service->renderLog(EmailLog::query()->forceCreate(['type' => 't', 'to_email' => 'e@example.com', 'subject' => 's', 'status' => 'failed', 'attempts' => 1, 'payload' => serialize(new \stdClass())])));
        $html = $service->renderLog(EmailLog::query()->forceCreate(['type' => 't', 'to_email' => 'e@example.com', 'subject' => 's', 'status' => 'failed', 'attempts' => 1, 'payload' => 'garbage']));
        $this->assertStringContainsString('can no longer be shown', (string) $html);

        $plain = new class extends \Illuminate\Mail\Mailable {
            public $subject = 'Plain subject';
        };
        $this->assertSame('Plain subject', $service->subjectOf($plain));
    }

    #[Test]
    public function unsubscribe_resubscribe_and_one_click_work_with_signed_links(): void
    {
        $user = User::factory()->create();

        $this->get(EmailSubscriptionController::urlFor($user))->assertOk();
        $this->assertNotNull($user->fresh()->email_opt_out_at);

        $this->get(URL::signedRoute('email.resubscribe', ['user' => $user->id]))->assertOk();
        $this->assertNull($user->fresh()->email_opt_out_at);

        $this->post(URL::signedRoute('email.unsubscribe.one-click', ['user' => $user->id]))->assertNoContent();
        $this->assertNotNull($user->fresh()->email_opt_out_at);

        $this->get("/api/v1/email/resubscribe/{$user->id}")->assertForbidden();
    }

    // ------------------------------------------------------- admin odds and ends

    #[Test]
    public function the_last_admin_and_yourself_can_never_lose_admin_rights(): void
    {
        $this->asAdmin()->putJson("/api/v1/admin/users/{$this->admin->id}", ['role' => 'user'])->assertStatus(422);
        $this->assertTrue($this->admin->fresh()->isAdmin());

        $second = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->asAdmin()->putJson("/api/v1/admin/users/{$second->id}", ['role' => 'stylist', 'firstName' => 'Former', 'lastName' => 'Admin'])->assertOk();
        $this->assertSame(User::ROLE_STYLIST, (int) $second->fresh()->role);
        $this->assertSame('Former', $second->fresh()->first_name);

        // With one admin left, a second admin session can't demote them either.
        $other = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->asAdmin()->putJson("/api/v1/admin/users/{$other->id}", ['role' => 'user'])->assertOk();
        $lone = User::where('role', User::ROLE_ADMIN)->count();
        $this->assertSame(1, $lone);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Services\AdminUserService::class)->updateUser($this->admin->id, ['role' => 'user']);
    }

    #[Test]
    public function a_customer_with_orders_or_yourself_cannot_be_deleted(): void
    {
        $buyer = User::factory()->create();
        Order::factory()->create(['user_id' => $buyer->id]);

        $this->asAdmin()->deleteJson("/api/v1/admin/users/{$buyer->id}")->assertStatus(400);
        $this->asAdmin()->deleteJson("/api/v1/admin/users/{$this->admin->id}")->assertStatus(400);
        $this->assertNotNull(User::find($buyer->id));
    }

    #[Test]
    public function a_coupon_that_orders_used_is_kept(): void
    {
        $used = Coupon::factory()->create();
        Order::factory()->create(['coupon_id' => $used->id, 'coupon_code' => $used->code]);
        $unused = Coupon::factory()->create();

        $this->asAdmin()->deleteJson("/api/v1/admin/coupons/{$used->id}")->assertStatus(400)->assertSee('quantity to 0');
        $this->asAdmin()->deleteJson("/api/v1/admin/coupons/{$unused->id}")->assertOk();
        $this->assertNotNull(Coupon::find($used->id));
        $this->assertNull(Coupon::find($unused->id));
    }

    #[Test]
    public function offers_are_listed_featured_and_deleted(): void
    {
        app(FeatureService::class)->update(['bundles' => true]);
        $bundle = Bundle::factory()->create(['is_featured' => false]);

        $this->asAdmin()->getJson('/api/v1/admin/bundles')->assertOk();
        $this->asAdmin()->postJson('/api/v1/admin/bundles/bulk', ['ids' => [$bundle->id], 'action' => 'feature'])->assertOk();
        $this->assertTrue((bool) $bundle->fresh()->is_featured);
        $this->asAdmin()->postJson('/api/v1/admin/bundles/bulk', ['ids' => [$bundle->id], 'action' => 'unfeature'])->assertOk();
        $this->assertFalse((bool) $bundle->fresh()->is_featured);

        $this->asAdmin()->deleteJson("/api/v1/admin/bundles/{$bundle->id}")->assertOk();
        $this->assertNull(Bundle::find($bundle->id));
    }

    #[Test]
    public function content_blocks_are_listed_edited_and_deleted(): void
    {
        app(FeatureService::class)->update(['content_blocks' => true]);
        $block = ContentBlock::query()->create(['key' => 'zz.block', 'page' => 'home', 'section' => 'hero', 'title' => 'Old', 'sort_order' => 1]);

        $this->asAdmin()->getJson('/api/v1/admin/content-blocks')->assertOk()->assertSee('zz.block');
        $this->asAdmin()->putJson("/api/v1/admin/content-blocks/{$block->id}", ['title' => 'New title'])->assertOk()->assertSee('New title');
        $this->asAdmin()->deleteJson("/api/v1/admin/content-blocks/{$block->id}")->assertOk();
        $this->assertNull(ContentBlock::find($block->id));
    }

    #[Test]
    public function the_shop_profile_and_logo_are_saved(): void
    {
        Storage::fake('public');

        $this->asAdmin()->getJson('/api/v1/admin/business')->assertOk();
        $url = $this->asAdmin()->post('/api/v1/admin/business/logo', ['logo' => UploadedFile::fake()->image('logo.png', 200, 200)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.logo_url');
        $this->assertStringContainsString('/storage/branding/', $url);
        $this->asAdmin()->post('/api/v1/admin/business/logo', ['logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    #[Test]
    public function hair_options_and_pricing_settings_are_readable(): void
    {
        $this->getJson('/api/v1/hair-profile-options')->assertOk()->assertJsonStructure(['data' => ['hairTypes', 'hairConcerns', 'steps']]);
        $this->asAdmin()->getJson('/api/v1/admin/pricing-settings')->assertOk();
    }

    #[Test]
    public function saved_queries_are_limited_to_100(): void
    {
        $list = array_map(fn ($i) => ['id' => 'q' . $i, 'name' => "Q$i", 'entity' => 'products', 'filter' => null], range(1, 100));
        Setting::put('admin_saved_queries', json_encode($list));

        $this->asAdmin()->postJson('/api/v1/admin/query/saved', ['name' => 'One more', 'entity' => 'products', 'filter' => ['logic' => 'and', 'conditions' => []]])
            ->assertStatus(422)->assertSee('Too many saved queries');
    }

    #[Test]
    public function a_price_list_upload_explains_wrong_files(): void
    {
        $this->asAdmin()->post('/api/v1/admin/quick-edit/price-list', ['file' => UploadedFile::fake()->createWithContent('list.pdf', '%PDF')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertSee('Excel');
        $this->asAdmin()->post('/api/v1/admin/quick-edit/price-list', ['file' => UploadedFile::fake()->createWithContent('list.csv', "a;b\n1;2\n")], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertSee('heading row');
        $this->asAdmin()->post('/api/v1/admin/quick-edit/price-list', ['file' => UploadedFile::fake()->createWithContent('list.csv', "Шифра;Опис;Малопродажна\n")], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertSee('no rows with a price');
    }

    #[Test]
    public function a_switched_off_feature_can_answer_an_empty_list_or_not_found(): void
    {
        app(FeatureService::class)->update(['bundles' => false]);
        $middleware = app(\App\Http\Middleware\EnsureFeatureEnabled::class);
        $next = fn () => response('ran');

        $empty = $middleware->handle(\Illuminate\Http\Request::create('/x'), $next, 'bundles', 'empty');
        $this->assertSame([], json_decode($empty->getContent(), true)['data']);

        $this->assertSame(404, $middleware->handle(\Illuminate\Http\Request::create('/x'), $next, 'bundles')->getStatusCode());
        $this->assertSame('ran', $middleware->handle(\Illuminate\Http\Request::create('/x'), $next, 'some_unknown_switch')->getContent());
    }

    #[Test]
    public function the_role_check_refuses_a_request_without_a_user(): void
    {
        $response = app(\App\Http\Middleware\RoleMiddleware::class)->handle(\Illuminate\Http\Request::create('/x'), fn () => response('ran'), 'admin');

        $this->assertSame(401, $response->getStatusCode());
    }
}
