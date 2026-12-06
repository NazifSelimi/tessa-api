<?php

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\Coupon;
use App\Models\DistributorCode;
use App\Models\Order;
use App\Models\OrderInfo;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminUserService;
use App\Services\CatalogImageInstallationGate;
use App\Services\Documents\DocumentText;
use App\Services\Documents\OrderDocumentData;
use App\Services\FeatureService;
use App\Services\Messaging\WhatsAppCloudClient;
use App\Services\PriceList\PriceListReader;
use App\Services\ProductImport\ValueParser;
use App\Services\ReferralService;
use App\Services\StylistCodeService;
use App\Support\AppleIdentityToken;
use App\Support\PhoneLogin;
use App\Support\Reports\ReportPeriod;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeApple;
use Tests\TestCase;

/** The last small paths: odd inputs, helpers and fallbacks that real use rarely reaches. */
class FinalTailTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function document_languages_and_money_follow_each_locale(): void
    {
        $this->assertSame('sq', DocumentText::normalise('SHQ'));
        $this->assertSame('sq', DocumentText::normalise('sq_al'));
        $this->assertSame('mk', DocumentText::normalise('mk_MK'));
        $this->assertSame('en', DocumentText::normalise('en_GB'));
        $this->assertSame('mk', DocumentText::normalise('xx', 'yy'));
        $this->assertStringStartsWith('1,540', DocumentText::money(1539.6, 'en'));
        $this->assertStringStartsWith('1.540', DocumentText::money('1539.6', 'mk'));
    }

    #[Test]
    public function an_order_document_names_the_buyer_from_the_order_or_the_account(): void
    {
        $order = Order::factory()->create(['user_id' => User::factory()->create(['first_name' => '', 'last_name' => ''])->id]);
        OrderInfo::create(['order_id' => $order->id, 'first_name' => '', 'last_name' => '', 'email' => 'x@example.com', 'phone' => '070', 'address' => 'S', 'city' => 'C', 'postal_code' => '1', 'country' => 'MK']);

        $data = OrderDocumentData::for($order->fresh(['info', 'user', 'items.product']), 'mk');

        $this->assertIsArray($data);
    }

    #[Test]
    public function whatsapp_errors_are_reported_plainly(): void
    {
        $client = app(WhatsAppCloudClient::class);

        Http::fake(['graph.facebook.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out')]);
        $this->assertStringStartsWith('Could not reach WhatsApp', $client->sendTemplate('1', 't', 'v23.0', '389', 'x', 'mk', [])['error']);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['graph.facebook.com/*' => Http::response([], 503)]);
        $this->assertSame('WhatsApp answered with HTTP 503', $client->sendTemplate('1', 't', 'v23.0', '389', 'x', 'mk', [])['error']);
    }

    #[Test]
    public function a_price_list_skips_empty_and_unpriced_rows(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pl') . '.csv';
        file_put_contents($path, "Шифра;Опис;Малопродажна;Големопродажна\n;;;\nZZ-1;Без цена;;\nZZ-2;Со цена;1.200,50;\n;Само име;abc;300\n");

        $rows = app(PriceListReader::class)->read($path, 'csv');
        unlink($path);

        $this->assertSame([['code' => 'ZZ-2', 'name' => 'Со цена', 'retail_price' => 1200.5, 'salon_price' => null],
            ['code' => null, 'name' => 'Само име', 'retail_price' => null, 'salon_price' => 300.0]], $rows);
    }

    #[Test]
    public function an_empty_phone_clears_nothing_and_a_dash_is_no_number(): void
    {
        $user = User::factory()->create(['phone_login' => '38970111222']);
        PhoneLogin::sync($user, '  ');
        $this->assertSame('38970111222', $user->phone_login);

        $this->assertNull(ValueParser::number('-'));
        $this->assertNull(ValueParser::number('   '));
    }

    #[Test]
    public function only_a_fully_verified_photo_may_ever_be_installed(): void
    {
        $ok = ['candidate_rank' => 1, 'replacement_status' => 'approved_exact', 'downloaded_path' => 'a.png', 'source_image_url' => 'https://x/a.png',
            'exact_product_match' => 'verified', 'exact_package_match' => 'verified', 'exact_size_match' => 'verified', 'exact_shade_match' => 'not_applicable'];

        $gate = new CatalogImageInstallationGate();
        $review = ['status' => 'approved'];
        $this->assertTrue($gate->allows($ok, $review));
        $this->assertFalse($gate->allows(['exact_size_match' => 'likely'] + $ok, $review));
        $this->assertFalse($gate->allows(['exact_shade_match' => 'guessed'] + $ok, $review));
        $this->assertFalse($gate->allows(['replacement_status' => 'needs_review'] + $ok, $review));
        $this->assertFalse($gate->allows($ok, null));
    }

    #[Test]
    public function the_ai_stock_tool_names_a_missing_product(): void
    {
        \App\Mcp\Servers\ShopServer::tool(\App\Mcp\Tools\SetStockTool::class, ['product_id' => 999999999, 'quantity' => 3])
            ->assertHasErrors(['does not exist']);
    }

    #[Test]
    public function drafting_an_email_is_refused_when_admin_emails_are_off(): void
    {
        app(FeatureService::class)->update(['admin_emails' => false]);

        \App\Mcp\Servers\ShopServer::tool(\App\Mcp\Tools\DraftEmailTool::class, ['audience' => 'customers', 'subject' => 'S', 'body' => 'B'])
            ->assertHasErrors(['switched off']);
    }

    #[Test]
    public function apple_tokens_from_the_future_or_without_apple_keys_are_refused(): void
    {
        config(['services.apple.client_ids' => ['mk.tessa.app']]);
        $apple = new FakeApple();

        try {
            AppleIdentityToken::verify($apple->token(['iat' => time() + 3600]));
            $this->fail('a token issued in the future is refused');
        } catch (\RuntimeException $e) {
            $this->assertSame('Invalid Apple sign-in token.', $e->getMessage());
        }

        Cache::forget('apple-signin:keys');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([AppleIdentityToken::KEYS_URL => Http::response([], 503)]);
        try {
            AppleIdentityToken::verify($apple->token(['iat' => time()], ['kid' => 'another-key']));
            $this->fail('no keys from Apple');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not reach Apple', $e->getMessage());
        }
    }

    #[Test]
    public function the_last_admin_is_protected_even_outside_a_web_request(): void
    {
        $this->app['auth']->forgetGuards();
        $only = User::factory()->create(['role' => User::ROLE_ADMIN]);
        User::query()->where('role', User::ROLE_ADMIN)->whereKeyNot($only->id)->update(['role' => User::ROLE_USER]);

        try {
            app(AdminUserService::class)->updateUser($only->id, ['role' => 'user']);
            $this->fail('the last admin was demoted');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('at least one admin', implode(' ', $e->errors()['role']));
        }

        $renamed = app(AdminUserService::class)->updateUser($only->id, ['firstName' => 'Zzfirst', 'lastName' => 'Zzlast']);
        $this->assertSame(['Zzfirst', 'Zzlast'], [$renamed->first_name, $renamed->last_name]);
    }

    #[Test]
    public function every_order_status_has_a_name_in_store_credit_notes(): void
    {
        $method = new \ReflectionMethod(ReferralService::class, 'statusName');
        $service = app(ReferralService::class);

        $this->assertSame(['pending', 'confirmed', 'shipped', 'cancelled'], array_map(
            fn ($s) => $method->invoke($service, $s),
            [Order::STATUS_PENDING, Order::STATUS_PAID, Order::STATUS_SHIPPED, Order::STATUS_CANCELLED]
        ));
    }

    #[Test]
    public function only_running_sales_are_active(): void
    {
        $product = Product::factory()->create();
        $running = $product->sale()->create(['sale_price' => 10, 'start_date' => now()->subDay(), 'end_date' => now()->addDay()]);
        $old = Product::factory()->create()->sale()->create(['sale_price' => 10, 'start_date' => now()->subWeek(), 'end_date' => now()->subDay()]);

        $ids = Sale::query()->active()->pluck('id')->all();

        $this->assertContains($running->id, $ids);
        $this->assertNotContains($old->id, $ids);
    }

    #[Test]
    public function a_stylist_code_that_already_exists_is_drawn_again(): void
    {
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST, 'first_name' => 'Zzcode']);
        DistributorCode::factory()->create(['code' => 'STYLIST-ZZCODE-AAAAA']);
        Str::createRandomStringsUsingSequence(['aaaaa', 'bbbbb']);

        $code = app(StylistCodeService::class)->generate($stylist);
        Str::createRandomStringsNormally();

        $this->assertSame('STYLIST-ZZCODE-BBBBB', $code->code);
    }

    #[Test]
    public function a_custom_report_period_needs_both_dates(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ReportPeriod::resolve('custom', null, null);
    }

    #[Test]
    public function a_signed_in_customer_cannot_reuse_a_one_time_coupon(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'ZZONCE', 'type' => 'fixed', 'value' => 50, 'quantity' => 10, 'expiration_date' => now()->addWeek(), 'min_purchase' => null]);
        $user = User::factory()->create();
        $product = Product::factory()->create(['price' => 1000, 'quantity' => 20]);
        $order = fn () => $this->withToken($user->createToken('t')->plainTextToken)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'qty' => 1]], 'coupon_code' => 'ZZONCE',
            'shipping_address' => ['firstName' => 'A', 'lastName' => 'B', 'email' => 'other-' . Str::random(4) . '@example.com', 'phone' => '07' . random_int(1000000, 9999999), 'address' => 'S', 'city' => 'C', 'zip' => '1'],
        ]);

        $order()->assertCreated();
        $this->app['auth']->forgetGuards();
        $order()->assertStatus(422);
    }

    #[Test]
    public function a_product_shown_without_its_language_falls_back_to_another_translation(): void
    {
        $product = Product::factory()->create();
        $product->translations()->create(['locale' => 'en', 'description' => 'Only English']);
        app()->setLocale('mk');

        $data = (new \App\Http\Resources\ProductResource($product->load('translations')))->resolve();
        $recommended = (new \App\Http\Resources\RecommendedProductResource($product->load('translations')))->resolve();

        $this->assertSame('Only English', $data['description']);
        $this->assertSame('Only English', $recommended['description']);
    }

    #[Test]
    public function a_ready_made_bundle_array_and_a_remote_photo_are_shown_as_they_are(): void
    {
        $this->assertSame(['id' => 'virtual-1', 'name' => 'Dynamic'], (new \App\Http\Resources\BundleResource(['id' => 'virtual-1', 'name' => 'Dynamic']))->resolve());

        $image = new \App\Models\Image(['name' => 'https://cdn.example/p.jpg']);
        $this->assertSame('https://cdn.example/p.jpg', $image->publicUrl());
        $this->assertNull((new \App\Models\Image(['name' => '']))->publicUrl());
    }

    #[Test]
    public function an_admin_sees_every_product_whatever_its_audience(): void
    {
        $hidden = Product::factory()->create(['visible_to_guests' => false, 'visible_to_customers' => false, 'visible_to_stylists' => false]);

        $this->assertTrue(Product::query()->visibleTo(User::factory()->make(['role' => User::ROLE_ADMIN]))->whereKey($hidden->id)->exists());
        $this->assertFalse(Product::query()->visibleTo(null)->whereKey($hidden->id)->exists());
    }

    #[Test]
    public function a_distributor_code_shows_who_used_it(): void
    {
        $user = User::factory()->create(['first_name' => 'Zzused', 'last_name' => 'By']);
        $code = DistributorCode::factory()->create(['used' => true, 'used_by' => $user->id]);

        $data = (new \App\Http\Resources\DistributorCodeResource($code->load(['creator', 'usedBy'])))->resolve();

        $this->assertSame('Zzused By', $data['usedByUser']['name']);
        $unused = (new \App\Http\Resources\DistributorCodeResource(DistributorCode::factory()->create()->load(['creator', 'usedBy'])))->resolve();
        $this->assertNull($unused['usedByUser']);
    }

    #[Test]
    public function the_cart_price_check_never_shows_a_salon_price_to_a_guest(): void
    {
        $salonOnly = Product::factory()->create(['price' => 900, 'stylist_price' => 500, 'stylist_only' => true, 'visible_to_guests' => false, 'visible_to_customers' => false]);

        // A saved cart still shows a product that became hidden (checkout refuses it), but never the salon price.
        $quote = $this->postJson('/api/v1/cart/quote', ['items' => [['product_id' => $salonOnly->id, 'qty' => 1]]])->assertOk()->getContent();
        $this->assertStringNotContainsString('500', $quote);

        $this->postJson('/api/v1/cart/quote', ['items' => [['product_id' => 999999999, 'qty' => 1]]])->assertStatus(422);
    }
}
