<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderInfo;
use App\Models\Setting;
use App\Models\User;
use App\Services\FeatureService;
use App\Services\Messaging\MessagingSettings;
use App\Services\Messaging\WhatsAppSender;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Viber/WhatsApp templates, "send to a list", and the optional automatic WhatsApp. */
class AdminMessagingTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app(FeatureService::class)->update(['messaging' => true, MessagingSettings::AUTO_FEATURE => true]);
        foreach (['enabled', 'access_token', 'phone_number_id', 'test_number', 'status_templates', 'log', 'api_version'] as $key) {
            Setting::put("whatsapp.$key", '');
        }
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function asAdmin()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->admin->createToken('t')->plainTextToken);
    }

    private function connect(array $extra = []): void
    {
        $this->asAdmin()->putJson('/api/v1/admin/messaging/whatsapp', $extra + [
            'phoneNumberId' => '1234567890', 'accessToken' => 'EAAG-secret-token', 'apiVersion' => 'v23.0',
        ])->assertOk();
    }

    private function order(string $phone = '070 123 456', int $status = Order::STATUS_SHIPPED): Order
    {
        $order = Order::factory()->create(['status' => $status, 'total' => 2450]);
        OrderInfo::create([
            'order_id' => $order->id, 'first_name' => 'Ana', 'last_name' => 'K', 'email' => 'ana@example.com',
            'phone' => $phone, 'address' => 'S', 'city' => 'Skopje', 'postal_code' => '1000', 'country' => 'MK',
        ]);

        return $order->fresh();
    }

    // -------------------------------------------------------------- templates

    #[Test]
    public function templates_are_read_and_saved(): void
    {
        $this->asAdmin()->getJson('/api/v1/admin/messaging/templates')->assertOk();

        $this->asAdmin()->putJson('/api/v1/admin/messaging/templates', [
            'templates' => [['key' => 'zz_custom', 'label' => 'Zz', 'mk' => 'Здраво {name}', 'sq' => 'Përshëndetje', 'en' => 'Hello', 'custom' => true]],
            'shop' => 'Tessa', 'link' => 'https://tessa.mk',
        ])->assertOk()->assertSee('zz_custom');

        $this->asAdmin()->putJson('/api/v1/admin/messaging/templates', ['templates' => [['key' => 'Bad Key!']]])->assertStatus(422);
        $this->asAdmin()->putJson('/api/v1/admin/messaging/templates', ['templates' => [['key' => 'k', 'mk' => str_repeat('x', 1501)]]])->assertStatus(422);
    }

    // --------------------------------------------------------------- audience

    #[Test]
    public function the_send_list_merges_order_phones_and_accounts(): void
    {
        $buyer = User::factory()->create(['first_name' => 'Zzbuyer', 'last_name' => 'One', 'phone' => '070 555 101', 'preferred_locale' => 'sq']);
        $recent = $this->order('070 555 101');
        $recent->update(['user_id' => $buyer->id]);
        $old = $this->order('+389 71 555 202');
        $old->forceFill(['created_at' => now()->subDays(500)])->save();
        $this->order('071 555 303', Order::STATUS_CANCELLED);
        $this->order('not a phone');
        User::factory()->create(['first_name' => 'Zzsalon', 'role' => User::ROLE_STYLIST, 'phone' => '072 555 404']);
        User::factory()->create(['role' => User::ROLE_ADMIN, 'phone' => '072 555 999']);

        $phones = fn (string $segment, int $days = 90) => array_column(
            $this->asAdmin()->postJson('/api/v1/admin/messaging/audience', ['segment' => $segment, 'days' => $days])->assertOk()->json('data'),
            null, 'phone'
        );

        $all = $phones('all');
        $this->assertArrayHasKey('38970555101', $all);
        $this->assertSame('customer', $all['38970555101']['type']);
        $this->assertSame('sq', $all['38970555101']['locale']);
        $this->assertArrayHasKey('38971555202', $all);
        $this->assertSame('guest', $all['38971555202']['type']);
        $this->assertArrayNotHasKey('38971555303', $all, 'cancelled orders do not count');
        $this->assertArrayNotHasKey('38972555999', $all, 'admins are never on the list');
        $this->assertSame('business', $all['38972555404']['type']);

        $this->assertArrayHasKey('38972555404', $phones('business'));
        $this->assertArrayNotHasKey('38972555404', $phones('customers'));
        $this->assertArrayHasKey('38970555101', $phones('recent_buyers', 30));
        $this->assertArrayNotHasKey('38971555202', $phones('recent_buyers', 30));
        $this->assertArrayHasKey('38971555202', $phones('inactive_buyers', 30));
    }

    #[Test]
    public function pasted_numbers_keep_typed_names_and_drop_duplicates(): void
    {
        User::factory()->create(['first_name' => 'Known', 'last_name' => 'Person', 'phone' => '070 777 888']);

        $rows = $this->asAdmin()->postJson('/api/v1/admin/messaging/audience', [
            'segment' => 'numbers',
            'numbers' => "078 123 456, Ana\nBiljana 077-222-333\n070 777 888\n078123456\nno number here;075 111 222",
        ])->assertOk()->json('data');

        $byPhone = collect($rows)->keyBy('phone');
        $this->assertCount(4, $byPhone);
        $this->assertSame('Ana', $byPhone['38978123456']['name']);
        $this->assertSame('Biljana', $byPhone['38977222333']['name']);
        $this->assertSame('Known Person', $byPhone['38970777888']['name']);
        $this->assertSame('pasted', $byPhone['38975111222']['type']);

        $this->asAdmin()->postJson('/api/v1/admin/messaging/audience', ['segment' => 'pigeons'])->assertStatus(422);
    }

    // ------------------------------------------------------------- WhatsApp

    #[Test]
    public function the_token_is_stored_encrypted_and_never_sent_back(): void
    {
        $this->connect();

        $data = $this->asAdmin()->getJson('/api/v1/admin/messaging/whatsapp')->assertOk()->json('data');
        $this->assertTrue($data['connected']);
        $this->assertTrue($data['hasToken']);
        $this->assertStringNotContainsString('EAAG-secret-token', json_encode($data));
        $this->assertNotSame('EAAG-secret-token', Setting::get('whatsapp.access_token'));
        $this->assertSame('EAAG-secret-token', app(MessagingSettings::class)->accessToken());
    }

    #[Test]
    public function automatic_messages_need_a_connection_first(): void
    {
        $this->asAdmin()->putJson('/api/v1/admin/messaging/whatsapp', ['enabled' => true])->assertStatus(422);

        $this->connect(['enabled' => true]);
        $this->assertTrue(app(MessagingSettings::class)->enabled());

        $this->asAdmin()->putJson('/api/v1/admin/messaging/whatsapp', ['clearToken' => true])->assertOk()
            ->assertJsonPath('data.connected', false)->assertJsonPath('data.enabled', false);
    }

    #[Test]
    public function bad_whatsapp_settings_are_refused(): void
    {
        foreach ([['phoneNumberId' => 'abc'], ['apiVersion' => '23'], ['statusTemplates' => ['shipped' => ['name' => 'Has Spaces']]], ['statusTemplates' => ['shipped' => ['params' => 9]]]] as $bad) {
            $this->asAdmin()->putJson('/api/v1/admin/messaging/whatsapp', $bad)->assertStatus(422);
        }
    }

    #[Test]
    public function a_broken_saved_token_or_version_falls_back_safely(): void
    {
        Setting::put('whatsapp.access_token', 'not-encrypted');
        Setting::put('whatsapp.api_version', 'latest');
        Setting::put('whatsapp.status_templates', 'garbage');

        $settings = app(MessagingSettings::class);
        $this->assertNull($settings->accessToken());
        $this->assertSame(MessagingSettings::DEFAULT_API_VERSION, $settings->apiVersion());
        $this->assertSame('mk', $settings->statusTemplates()['shipped']['language']);
    }

    #[Test]
    public function a_test_message_goes_out_or_explains_why_not(): void
    {
        $this->asAdmin()->postJson('/api/v1/admin/messaging/whatsapp/test', ['to' => '070 123 456'])
            ->assertStatus(422)->assertSee('phone number ID and access token');

        $this->connect();
        $this->asAdmin()->postJson('/api/v1/admin/messaging/whatsapp/test', ['to' => 'abc'])->assertStatus(422);

        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['messages' => [['id' => 'wamid.1']]])
            ->push(['error' => ['message' => 'Template not approved', 'code' => 132001]], 400)]);
        $this->asAdmin()->postJson('/api/v1/admin/messaging/whatsapp/test', ['to' => '070 123 456'])
            ->assertOk()->assertSee('+38970123456');
        Http::assertSent(fn ($request) => $request['template']['name'] === 'hello_world' && $request['template']['language']['code'] === 'en_US');

        $this->asAdmin()->postJson('/api/v1/admin/messaging/whatsapp/test', ['to' => '070 123 456', 'template' => 'order_shipped', 'language' => ''])
            ->assertStatus(422);
    }

    #[Test]
    public function the_whatsapp_pages_close_with_their_switch(): void
    {
        app(FeatureService::class)->update([MessagingSettings::AUTO_FEATURE => false]);
        $this->asAdmin()->getJson('/api/v1/admin/messaging/whatsapp')->assertNotFound();
        $this->asAdmin()->getJson('/api/v1/admin/messaging/templates')->assertOk();

        app(FeatureService::class)->update(['messaging' => false]);
        $this->asAdmin()->getJson('/api/v1/admin/messaging/templates')->assertNotFound();
    }

    // ------------------------------------------------- automatic order message

    #[Test]
    public function the_order_message_is_skipped_until_everything_is_set(): void
    {
        $sender = app(WhatsAppSender::class);
        $order = $this->order();

        $this->assertSame('off', $sender->orderStatus($order)['skipped']);

        $this->connect(['enabled' => true]);
        $this->assertSame('no template for shipped', app(WhatsAppSender::class)->orderStatus($order)['skipped']);

        app(FeatureService::class)->update([MessagingSettings::AUTO_FEATURE => false]);
        $this->assertSame('off', app(WhatsAppSender::class)->orderStatus($order)['skipped']);
    }

    #[Test]
    public function the_order_message_needs_a_phone_and_on_staging_a_test_number(): void
    {
        $this->connect(['enabled' => true, 'statusTemplates' => ['shipped' => ['name' => 'order_shipped', 'language' => 'mk', 'params' => 3]]]);

        $guestOrder = $this->order('');
        $guestOrder->update(['user_id' => null]);
        $noPhone = app(WhatsAppSender::class)->orderStatus($guestOrder->fresh());
        $this->assertSame('No valid phone number', $noPhone['error']);

        $noTestNumber = app(WhatsAppSender::class)->orderStatus($this->order());
        $this->assertStringContainsString('test number', $noTestNumber['error']);

        $recent = $this->asAdmin()->getJson('/api/v1/admin/messaging/whatsapp')->json('data.recent');
        $this->assertCount(2, $recent);
        $this->assertFalse($recent[0]['ok']);
    }

    #[Test]
    public function on_staging_the_order_message_goes_only_to_the_test_number(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.2']]])]);
        $this->connect(['enabled' => true, 'testNumber' => '071 000 111', 'statusTemplates' => ['shipped' => ['name' => 'order_shipped', 'language' => 'mk', 'params' => 3]]]);
        $order = $this->order('070 123 456');

        $result = app(WhatsAppSender::class)->orderStatus($order);

        $this->assertTrue($result['ok']);
        $this->assertSame('38971000111', $result['to']);
        Http::assertSent(fn ($request) => $request['to'] === '38971000111'
            && $request['template']['components'][0]['parameters'][1]['text'] === (string) $order->id
            && $request['template']['components'][0]['parameters'][2]['text'] === '2.450 MKD');

        $recent = app(MessagingSettings::class)->whatsappForAdmin()['recent'][0];
        $this->assertSame('38971000***', $recent['to'], 'the log hides the end of the number');
    }

    #[Test]
    public function an_order_status_without_a_message_type_is_skipped(): void
    {
        $order = $this->order();
        $order->status = 99;

        $this->assertSame('off', app(WhatsAppSender::class)->orderStatus($order)['skipped']);
    }
}
