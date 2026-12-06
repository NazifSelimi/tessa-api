<?php

namespace Tests\Feature;

use App\Mcp\Servers\ShopServer;
use App\Mcp\Tools\EmailOutboxTool;
use App\Mcp\Tools\GetOrderTool;
use App\Mcp\Tools\LowStockTool;
use App\Mcp\Tools\SearchOrdersTool;
use App\Models\EmailLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The AI assistant's order, stock and email tools (admin token only). */
class McpOrderToolsTest extends TestCase
{
    use DatabaseTransactions;

    private function placeOrder(array $address = [], ?User $user = null): Order
    {
        $product = Product::factory()->create(['name' => 'Mcp Shampoo 250ml', 'price' => 640, 'quantity' => 30]);
        $request = $user ? $this->withToken($user->createToken('t')->plainTextToken) : $this;
        $this->app['auth']->forgetGuards();
        $request->postJson($user ? '/api/v1/orders' : '/api/v1/checkout', [
            'items' => [['product_id' => $product->id, 'qty' => 2]],
            'shipping_address' => $address + [
                'firstName' => 'Vesna', 'lastName' => 'Mcptest', 'email' => 'vesna-mcp@example.com',
                'phone' => '+38970616161', 'address' => 'Ilindenska 5', 'city' => 'Gostivar', 'zip' => '1230',
            ],
            'custom_message' => 'Ring twice',
        ])->assertCreated();

        return Order::latest('id')->firstOrFail();
    }

    #[Test]
    public function a_stylist_token_cannot_use_the_tools(): void
    {
        Setting::put('features', '{}');
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST]);

        $this->withToken($stylist->createToken('t')->plainTextToken)
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertForbidden();
    }

    #[Test]
    public function get_order_shows_the_full_order(): void
    {
        $order = $this->placeOrder();

        ShopServer::tool(GetOrderTool::class, ['id' => $order->id])
            ->assertOk()
            ->assertSee('Vesna Mcptest')
            ->assertSee('vesna-mcp@example.com')
            ->assertSee('Gostivar')
            ->assertSee('Mcp Shampoo 250ml')
            ->assertSee('Ring twice')
            ->assertSee('guest')
            ->assertSee('pending');
    }

    #[Test]
    public function get_order_says_registered_for_an_account_order(): void
    {
        $order = $this->placeOrder([], User::factory()->create());

        ShopServer::tool(GetOrderTool::class, ['id' => $order->id])->assertOk()->assertSee('registered');
    }

    #[Test]
    public function get_order_explains_a_missing_order_and_refuses_bad_ids(): void
    {
        ShopServer::tool(GetOrderTool::class, ['id' => 999999999])->assertHasErrors(['does not exist']);
        ShopServer::tool(GetOrderTool::class, ['id' => 'abc'])->assertHasErrors();
        ShopServer::tool(GetOrderTool::class, [])->assertHasErrors();
    }

    #[Test]
    public function search_orders_finds_by_name_phone_email_status_and_date(): void
    {
        $order = $this->placeOrder();
        $other = $this->placeOrder(['firstName' => 'Other', 'lastName' => 'Person', 'email' => 'other-mcp@example.com', 'phone' => '+38970000777']);
        $other->update(['status' => Order::STATUS_SHIPPED]);

        foreach (['Mcptest', 'Vesna', '616161', 'vesna-mcp@'] as $term) {
            ShopServer::tool(SearchOrdersTool::class, ['search' => $term])
                ->assertOk()->assertSee('"id":' . $order->id)->assertDontSee('"id":' . $other->id);
        }

        ShopServer::tool(SearchOrdersTool::class, ['status' => 'shipped'])->assertSee('"id":' . $other->id)->assertDontSee('"id":' . $order->id);
        ShopServer::tool(SearchOrdersTool::class, ['from' => now()->toDateString(), 'to' => now()->toDateString(), 'limit' => 50])
            ->assertSee('"id":' . $order->id);
        ShopServer::tool(SearchOrdersTool::class, ['to' => now()->subYear()->toDateString()])->assertDontSee('"id":' . $order->id);
        ShopServer::tool(SearchOrdersTool::class, ['from' => now()->addDay()->toDateString()])->assertDontSee('"id":' . $order->id);
    }

    #[Test]
    public function search_orders_refuses_odd_filters(): void
    {
        ShopServer::tool(SearchOrdersTool::class, ['status' => 'lost'])->assertHasErrors();
        ShopServer::tool(SearchOrdersTool::class, ['limit' => 500])->assertHasErrors();
        ShopServer::tool(SearchOrdersTool::class, ['from' => 'yesterday-ish'])->assertHasErrors();
        ShopServer::tool(SearchOrdersTool::class, ['search' => str_repeat('s', 101)])->assertHasErrors();
    }

    #[Test]
    public function low_stock_lists_products_running_out(): void
    {
        Product::factory()->create(['name' => 'Zz Almost Gone Serum', 'quantity' => 1]);
        Product::factory()->create(['name' => 'Zz Plenty Serum', 'quantity' => 80]);

        ShopServer::tool(LowStockTool::class)->assertOk()->assertSee('Zz Almost Gone Serum')->assertDontSee('Zz Plenty Serum');
        ShopServer::tool(LowStockTool::class, ['max_stock' => 100, 'limit' => 100])->assertSee('Zz Plenty Serum');
        ShopServer::tool(LowStockTool::class, ['max_stock' => -1])->assertHasErrors();
    }

    #[Test]
    public function the_email_outbox_shows_unsent_by_default_and_everything_on_request(): void
    {
        EmailLog::query()->create(['type' => 'order', 'to_email' => 'failed-mcp@example.com', 'subject' => 'Failed one', 'status' => EmailLog::NOT_SENT[2], 'error' => 'SMTP 550']);
        EmailLog::query()->create(['type' => 'order', 'to_email' => 'sent-mcp@example.com', 'subject' => 'Sent one', 'status' => 'sent']);

        ShopServer::tool(EmailOutboxTool::class)->assertOk()->assertSee('failed-mcp@example.com')->assertSee('SMTP 550')->assertDontSee('sent-mcp@example.com');
        ShopServer::tool(EmailOutboxTool::class, ['only_not_sent' => false, 'limit' => 50])->assertSee('sent-mcp@example.com');
        ShopServer::tool(EmailOutboxTool::class, ['limit' => 0])->assertHasErrors();
    }
}
