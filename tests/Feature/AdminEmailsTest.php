<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Admin\AdminEmailController;
use App\Mail\AdminMessageMail;
use App\Models\EmailCampaign;
use App\Models\EmailLog;
use App\Models\Order;
use App\Models\OrderInfo;
use App\Models\Product;
use App\Models\RequestStylist;
use App\Models\Setting;
use App\Models\User;
use App\Services\Mail\DeliverabilityCheck;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The admin's email area: mailbox settings, outbox, writing to groups, automatic email previews. */
class AdminEmailsTest extends TestCase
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

    private function asAdmin()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->admin->createToken('t')->plainTextToken);
    }

    private function log(array $attrs = []): EmailLog
    {
        return EmailLog::query()->forceCreate($attrs + [
            'type' => 'admin-message', 'to_email' => 'log-' . Str::random(6) . '@example.com',
            'subject' => 'Subject', 'status' => EmailLog::STATUS_FAILED, 'attempts' => 1,
            'payload' => serialize(new AdminMessageMail('Hello', 'Hi', 'Body')),
        ]);
    }

    // ------------------------------------------------------------- settings

    #[Test]
    public function smtp_needs_a_host_and_resend_needs_a_key(): void
    {
        $this->asAdmin()->putJson('/api/v1/admin/email-settings', ['mode' => 'smtp'])->assertStatus(422);
        $this->asAdmin()->putJson('/api/v1/admin/email-settings', ['mode' => 'resend'])->assertStatus(422);
        $this->asAdmin()->putJson('/api/v1/admin/email-settings', ['mode' => 'resend', 'resendKey' => 'sk_wrong'])->assertStatus(422);
        $this->asAdmin()->putJson('/api/v1/admin/email-settings', ['mode' => 'resend', 'resendKey' => 're_test_123'])->assertOk();
        $this->asAdmin()->putJson('/api/v1/admin/email-settings', ['mode' => 'carrier-pigeon'])->assertStatus(422);
        $this->asAdmin()->putJson('/api/v1/admin/email-settings', ['port' => 70000])->assertStatus(422);
        $this->asAdmin()->getJson('/api/v1/admin/email-settings')->assertOk();
    }

    #[Test]
    public function deliverability_checks_the_send_as_domain(): void
    {
        $this->app->instance(DeliverabilityCheck::class, new class extends DeliverabilityCheck {
            protected function records(string $host, int $type): array
            {
                return match (true) {
                    $host === 'good.example' && $type === DNS_TXT => [['txt' => 'v=spf1 include:_spf.mail.hostinger.com ~all']],
                    $host === 'resend._domainkey.good.example' && $type === DNS_TXT => [['txt' => 'p=MIGf']],
                    $host === '_dmarc.good.example' && $type === DNS_TXT => [['entries' => ['v=DMARC1; p=none']]],
                    $host === 'good.example' && $type === DNS_MX => [['target' => 'mx1.good.example']],
                    $host === 'google._domainkey.shop.cname.example' && $type === DNS_CNAME => [['target' => 'dkim.google.com']],
                    $host === 'send.shop.cname.example' && $type === DNS_TXT => [['txt' => 'v=spf1 include:amazonses.com ~all']],
                    $host === '_dmarc.cname.example' && $type === DNS_TXT => [['txt' => 'v=DMARC1; p=reject']],
                    default => [],
                };
            }
        });

        $good = collect($this->asAdmin()->getJson('/api/v1/admin/email-settings/deliverability?from=shop@good.example')->assertOk()->json('data.checks'))->pluck('status', 'key');
        $this->assertSame(['spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'ok', 'mx' => 'ok'], $good->all());

        $sub = collect($this->asAdmin()->getJson('/api/v1/admin/email-settings/deliverability?from=a@shop.cname.example')->json('data.checks'))->pluck('status', 'key');
        $this->assertSame(['spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'ok', 'mx' => 'warn'], $sub->all());

        $bad = collect($this->asAdmin()->getJson('/api/v1/admin/email-settings/deliverability?from=nothing.example')->json('data.checks'))->pluck('status', 'key');
        $this->assertSame(['spf' => 'bad', 'dkim' => 'bad', 'dmarc' => 'warn', 'mx' => 'warn'], $bad->all());

        $this->asAdmin()->getJson('/api/v1/admin/email-settings/deliverability?from=not-a-domain')->assertStatus(422);
    }

    #[Test]
    public function a_test_email_is_sent_and_logged(): void
    {
        Mail::fake();

        $this->asAdmin()->postJson('/api/v1/admin/email-settings/test', ['to' => 'owner@example.com'])
            ->assertOk()->assertJsonPath('data.sent', true);

        $this->assertDatabaseHas('email_logs', ['type' => 'test', 'to_email' => 'owner@example.com', 'status' => EmailLog::STATUS_SENT]);
        $this->asAdmin()->postJson('/api/v1/admin/email-settings/test', ['to' => 'nope'])->assertStatus(422);
    }

    #[Test]
    public function a_failing_test_email_explains_what_to_fix(): void
    {
        $cases = [
            '535 5.7.8 Username and Password not accepted' => 'App Password',
            'Connection could not be established with host smtp.x' => 'server name and port',
            'SSL certificate problem' => 'other encryption',
            '553 Sender address rejected' => '"From" address',
            'Something odd' => 'Something odd',
        ];

        $explain = new \ReflectionMethod(AdminEmailController::class, 'explain');
        foreach ($cases as $error => $advice) {
            $this->assertStringContainsString($advice, $explain->invoke(null, $error), $error);
        }

        $this->asAdmin()->putJson('/api/v1/admin/email-settings', [
            'mode' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'encryption' => 'none', 'username' => 'u', 'password' => 'p', 'testRecipient' => 'qa@example.com',
        ])->assertOk();
        $this->asAdmin()->postJson('/api/v1/admin/email-settings/test', ['to' => 'owner@example.com'])
            ->assertStatus(422)->assertSee('server name and port');
        $this->assertDatabaseHas('email_logs', ['type' => 'test', 'status' => EmailLog::STATUS_FAILED]);
    }

    #[Test]
    public function errors_shown_to_the_owner_never_contain_code_details(): void
    {
        $this->assertNull(AdminEmailController::safeError(null));
        $this->assertNull(AdminEmailController::safeError('   '));
        $this->assertStringContainsString('could not be built', AdminEmailController::safeError('Attempt to read property "email" on null'));
        $this->assertStringContainsString('could not be built', AdminEmailController::safeError('Error in /var/www/app/Mail/X.php:12'));
        $this->assertSame('Mailbox full', AdminEmailController::safeError("  Mailbox   full \n#0 stack line"));
        $this->assertStringNotContainsString('/var/www', AdminEmailController::safeError('Failed in /var/www/app/Mail/Order.php:40'));
        $this->assertSame(300, mb_strlen(AdminEmailController::safeError(str_repeat('a ', 400))));
    }

    // --------------------------------------------------------------- outbox

    #[Test]
    public function the_outbox_filters_searches_and_counts(): void
    {
        $failed = $this->log(['to_email' => 'zz-failed@example.com', 'subject' => 'Zz failed subject', 'type' => 'order-confirmation-mail']);
        $sent = $this->log(['to_email' => 'zz-sent@example.com', 'status' => EmailLog::STATUS_SENT, 'delivery' => 'smtp', 'sent_at' => now()]);
        $campaign = EmailCampaign::create(['subject' => 'Camp', 'audience' => 'all', 'recipients_count' => 1]);
        $inCampaign = $this->log(['campaign_id' => $campaign->id]);

        $ids = fn (string $q) => array_column($this->asAdmin()->getJson('/api/v1/admin/emails/logs?per_page=100&' . $q)->assertOk()->json('data'), 'id');

        $this->assertContains((string) $failed->id, $ids('status=failed'));
        $this->assertNotContains((string) $sent->id, $ids('status=not_sent'));
        $this->assertContains((string) $sent->id, $ids('status=sent'));
        $this->assertSame([(string) $failed->id], $ids('search=zz-failed'));
        $this->assertSame([(string) $failed->id], $ids('search=Zz failed subject'));
        $this->assertSame([(string) $failed->id], $ids('type=order-confirmation-mail'));
        $this->assertSame([(string) $inCampaign->id], $ids('campaign_id=' . $campaign->id));
        $this->asAdmin()->getJson('/api/v1/admin/emails/logs?per_page=500')->assertStatus(422);
        $this->asAdmin()->getJson('/api/v1/admin/emails/logs?status=lost')->assertStatus(422);

        $overview = $this->asAdmin()->getJson('/api/v1/admin/emails/overview')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(1, $overview['sentToday']);
        $this->assertGreaterThanOrEqual(2, $overview['notSent']);
    }

    #[Test]
    public function one_email_opens_retries_and_is_removed(): void
    {
        Mail::fake();
        $log = $this->log();

        $this->asAdmin()->getJson("/api/v1/admin/emails/logs/{$log->id}")->assertOk()->assertJsonPath('data.id', (string) $log->id);
        $this->asAdmin()->postJson("/api/v1/admin/emails/logs/{$log->id}/retry")->assertOk();
        $this->assertSame(EmailLog::STATUS_SENT, $log->fresh()->status);
        $this->asAdmin()->postJson("/api/v1/admin/emails/logs/{$log->id}/retry")->assertStatus(422); // already sent

        $empty = $this->log(['payload' => null]);
        $this->asAdmin()->postJson("/api/v1/admin/emails/logs/{$empty->id}/retry")->assertStatus(422);

        $this->asAdmin()->deleteJson("/api/v1/admin/emails/logs/{$empty->id}")->assertOk();
        $this->assertDatabaseMissing('email_logs', ['id' => $empty->id]);
        $this->asAdmin()->getJson('/api/v1/admin/emails/logs/999999999')->assertNotFound();
    }

    #[Test]
    public function retry_all_resends_every_failed_email_with_content(): void
    {
        Mail::fake();
        $a = $this->log();
        $b = $this->log();
        $this->log(['payload' => null]);

        $queued = $this->asAdmin()->postJson('/api/v1/admin/emails/retry-failed')->assertOk()->json('data.queued');

        $this->assertGreaterThanOrEqual(2, $queued);
        $this->assertSame(EmailLog::STATUS_SENT, $a->fresh()->status);
        $this->assertSame(EmailLog::STATUS_SENT, $b->fresh()->status);
    }

    private function failedJob(string $payload, string $exception = "Swift error\n#0 /var/www/x.php"): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => $payload, 'exception' => $exception, 'failed_at' => now()->subDays(3),
        ]);
    }

    #[Test]
    public function older_failed_emails_move_into_the_outbox(): void
    {
        $mail = (new AdminMessageMail('Old news', 'Hi', 'Body'))->to('legacy@example.com');
        $this->failedJob(json_encode(['displayName' => 'Illuminate\\Mail\\SendQueuedMailable', 'data' => ['command' => serialize(new SendQueuedMailable($mail))]]));
        $this->failedJob(json_encode(['displayName' => 'Illuminate\\Mail\\SendQueuedMailable', 'data' => ['command' => serialize(new SendQueuedMailable(new AdminMessageMail('No one', 'Hi', 'B')))]]));
        $this->failedJob(json_encode(['displayName' => 'App\\Listeners\\SendSomething', 'data' => ['command' => serialize(new \stdClass())]]));
        $this->failedJob(json_encode(['displayName' => 'SendQueuedMailable broken', 'data' => ['command' => ['not' => 'a string']]]));
        $this->failedJob(json_encode(['displayName' => 'App\\Jobs\\Unrelated', 'data' => ['command' => 'x']]));

        $this->asAdmin()->getJson('/api/v1/admin/emails/overview')->assertJsonPath('data.legacyFailed', 4);

        $result = $this->asAdmin()->postJson('/api/v1/admin/emails/import-legacy')->assertOk()->json('data');

        $this->assertSame(1, $result['imported']);
        $reasons = array_column($result['skipped'], 'reason');
        $this->assertContains('No recipient', $reasons);
        $this->assertTrue(collect($reasons)->contains(fn ($r) => str_starts_with($r, 'Not an email')));
        $this->assertCount(3, $reasons);
        $log = EmailLog::where('to_email', 'legacy@example.com')->firstOrFail();
        $this->assertSame(EmailLog::STATUS_FAILED, $log->status);
        $this->assertStringStartsWith('Before the outbox:', $log->error);
        $this->assertStringNotContainsString('/var/www', $log->error);
        $this->assertSame(4, DB::table('failed_jobs')->count(), 'only the imported job leaves failed_jobs');
    }

    // ------------------------------------------------------------- compose

    private function people(): array
    {
        $buyer = User::factory()->create(['email' => 'zz-recent@example.com', 'role' => User::ROLE_USER]);
        Order::factory()->create(['user_id' => $buyer->id]);
        $old = User::factory()->create(['email' => 'zz-inactive@example.com', 'role' => User::ROLE_USER]);
        $oldOrder = Order::factory()->create(['user_id' => $old->id]);
        $oldOrder->forceFill(['created_at' => now()->subDays(400)])->save();
        $stylist = User::factory()->create(['email' => 'zz-stylist@example.com', 'role' => User::ROLE_STYLIST]);
        $quiet = User::factory()->create(['email' => 'zz-quiet@example.com', 'email_opt_out_at' => now()]);

        return compact('buyer', 'old', 'stylist', 'quiet');
    }

    private function audience(array $payload): array
    {
        return $this->asAdmin()->postJson('/api/v1/admin/emails/audience', $payload)->assertOk()->json('data');
    }

    #[Test]
    public function each_group_reaches_the_right_people(): void
    {
        $p = $this->people();
        $sample = fn (array $data) => implode(' ', $data['sample']->all ?? $data['sample']);

        $recent = $this->audience(['segment' => 'recent_buyers', 'days' => 30]);
        $this->assertStringContainsString('Bought in the last 30 days', $recent['label']);

        $all = fn (string $segment, array $extra = []) => collect(
            $this->asAdmin()->postJson('/api/v1/admin/emails/preview', ['segment' => $segment] + $extra)->assertOk()->json('data.sampleRecipient')
        );

        foreach (['customers', 'business', 'all', 'recent_buyers', 'inactive_buyers'] as $segment) {
            $data = $this->audience(['segment' => $segment, 'days' => 30]);
            $this->assertNotEmpty($data['label']);
            $this->assertStringNotContainsString('zz-quiet@', implode(' ', $data['sample']), "$segment skips unsubscribed");
            $this->assertStringNotContainsString($this->admin->email, implode(' ', $data['sample']), "$segment skips admins");
        }

        $chosen = $this->audience(['segment' => 'users', 'user_ids' => [$p['quiet']->id, $this->admin->id]]);
        $this->assertSame(1, $chosen['count'], 'a direct message reaches an unsubscribed person but never an admin');
        $this->assertSame('Chosen people', $chosen['label']);

        $typed = $this->audience(['segment' => 'emails', 'emails' => "ZZ-recent@example.com, new@example.com;\nnot-an-email new@example.com"]);
        $this->assertSame(2, $typed['count']);
        $this->assertSame('Typed addresses', $typed['label']);
        $this->assertStringContainsString('<zz-recent@example.com>', implode(' ', $typed['sample']), 'a known address shows the name');

        $this->asAdmin()->postJson('/api/v1/admin/emails/audience', ['segment' => 'everyone'])->assertStatus(422);
    }

    #[Test]
    public function the_preview_shows_product_cards_with_the_right_price(): void
    {
        $this->people();
        $product = Product::factory()->create(['name' => 'Zz Card Mask', 'price' => 1200, 'stylist_price' => 800]);
        $free = Product::factory()->create(['name' => 'Zz Free Thing', 'price' => 0, 'stylist_price' => 0]);

        $shop = $this->asAdmin()->postJson('/api/v1/admin/emails/preview', ['segment' => 'customers', 'product_ids' => [$product->id, 999999999, $free->id]])
            ->assertOk()->json('data.html');
        $this->assertStringContainsString('Zz Card Mask', $shop);
        $this->assertStringContainsString('1.200 MKD', $shop);
        $this->assertStringContainsString('Zz Free Thing', $shop);

        $salon = $this->asAdmin()->postJson('/api/v1/admin/emails/preview', ['segment' => 'business', 'product_ids' => [$product->id]])->json('data.html');
        $this->assertStringContainsString('800 MKD', $salon);
    }

    #[Test]
    public function sending_to_an_empty_group_is_refused(): void
    {
        $this->asAdmin()->postJson('/api/v1/admin/emails/send', ['segment' => 'emails', 'emails' => 'nonsense', 'subject' => 'S', 'body' => 'B'])
            ->assertStatus(422);
        $this->asAdmin()->postJson('/api/v1/admin/emails/send', ['segment' => 'customers'])->assertStatus(422)->assertJsonValidationErrors(['subject', 'body']);
        $this->asAdmin()->postJson('/api/v1/admin/emails/send', ['segment' => 'customers', 'subject' => 'S', 'body' => 'B', 'button_url' => 'javascript:alert(1)'])
            ->assertStatus(422);
    }

    #[Test]
    public function a_big_send_is_spread_over_days_within_the_daily_limit(): void
    {
        Mail::fake();
        Setting::put('mail.daily_limit', 2);
        $emails = implode(',', array_map(fn ($i) => "spread{$i}@example.com", range(1, 5)));

        $data = $this->asAdmin()->postJson('/api/v1/admin/emails/send', ['segment' => 'emails', 'emails' => $emails, 'subject' => 'Spread', 'body' => 'B'])
            ->assertCreated()->json('data');

        $this->assertSame(5, $data['recipients']);
        $this->assertSame(2, $data['spreadDays']);
        $campaign = EmailCampaign::findOrFail($data['campaignId']);
        $this->assertSame('Typed addresses', $campaign->audience_label);

        $list = collect($this->asAdmin()->getJson('/api/v1/admin/emails/campaigns')->assertOk()->json('data'))->firstWhere('id', (string) $campaign->id);
        $this->assertSame(5, $list['recipients']);
        $this->assertSame(5, $list['sent'] + $list['pending'] + $list['failed']);
    }

    #[Test]
    public function a_direct_message_to_one_person_has_no_unsubscribe_link(): void
    {
        Mail::fake();
        $person = User::factory()->create(['email' => 'zz-direct@example.com']);

        $this->asAdmin()->postJson('/api/v1/admin/emails/send', ['segment' => 'users', 'user_ids' => [$person->id], 'subject' => 'Your order', 'body' => 'Hi'])
            ->assertCreated();

        Mail::assertSent(AdminMessageMail::class, fn (AdminMessageMail $mail) => $mail->hasTo('zz-direct@example.com') && $mail->unsubscribeUrl === null);
    }

    // ------------------------------------------------------- auto emails

    #[Test]
    public function every_automatic_email_can_be_previewed(): void
    {
        $customer = User::factory()->create(['first_name' => 'Zzpreview']);
        $order = Order::factory()->create(['user_id' => $customer->id, 'total' => 1500, 'shipping' => 150]);
        OrderInfo::create([
            'order_id' => $order->id, 'first_name' => 'Zzpreview', 'last_name' => 'Buyer', 'email' => 'p@example.com',
            'phone' => '070', 'address' => 'S', 'city' => 'Skopje', 'postal_code' => '1000', 'country' => 'MK',
        ]);
        $stylist = User::factory()->create(['first_name' => 'Zzsalon']);
        RequestStylist::create(['user_id' => $stylist->id, 'saloon_name' => 'Zz Salon', 'saloon_city' => 'Ohrid', 'saloon_address' => 'A', 'saloon_phone' => '1', 'status' => 'pending']);

        $keys = array_column($this->asAdmin()->getJson('/api/v1/admin/email-templates')->assertOk()->json('data'), 'key');
        $this->assertContains('password_reset', $keys);

        foreach ($keys as $key) {
            foreach (['mk', 'sq', 'en', 'xx'] as $locale) {
                $data = $this->asAdmin()->getJson("/api/v1/admin/email-templates/{$key}/preview?locale={$locale}")->assertOk()->json('data');
                $this->assertNotEmpty($data['html'], "$key/$locale");
                $this->assertNotEmpty($data['subject'], "$key/$locale");
            }
        }

        $this->asAdmin()->getJson('/api/v1/admin/email-templates/made_up/preview')->assertNotFound();
    }
}
