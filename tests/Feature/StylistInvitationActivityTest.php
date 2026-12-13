<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\StylistInvitation;
use App\Models\User;
use App\Services\StylistInvitationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StylistInvitationActivityTest extends TestCase
{
    use DatabaseTransactions;

    private User $salonUser;

    protected function setUp(): void
    {
        parent::setUp();
        StylistInvitation::query()->delete();

        $service = app(StylistInvitationService::class);
        $service->create(['display_name' => 'Waiting salon', 'business_city' => 'Skopje']);
        $service->create(['display_name' => 'Removed salon']);
        $service->create(['display_name' => 'Active salon']);

        StylistInvitation::where('display_name', 'Removed salon')->update(['revoked_at' => now()]);

        $this->salonUser = User::factory()->create(['role' => User::ROLE_STYLIST, 'google_id' => 'g-123']);
        StylistInvitation::where('display_name', 'Active salon')->update([
            'activated_at' => now(), 'activated_user_id' => $this->salonUser->id,
        ]);

        Order::factory()->create(['user_id' => $this->salonUser->id, 'total' => 1500, 'status' => Order::STATUS_PENDING]);
        Order::factory()->create(['user_id' => $this->salonUser->id, 'total' => 900, 'status' => Order::STATUS_CANCELLED]);
        $this->salonUser->createToken('app');

        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
    }

    public function test_activated_filter_lists_only_activated_salons_with_their_activity(): void
    {
        $response = $this->getJson('/api/v1/admin/stylist-invitations?status=activated')->assertOk();

        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.display_name', 'Active salon')
            ->assertJsonPath('data.0.activity.google', true)
            ->assertJsonPath('data.0.activity.orders', 1)          // the cancelled order does not count
            ->assertJsonPath('data.0.activity.orders_total', 1500)
            ->assertJsonPath('data.0.activity.user_id', $this->salonUser->id);
        $this->assertNotNull($response->json('data.0.activity.last_seen_at'));
        $this->assertNotNull($response->json('data.0.activity.last_order_at'));
    }

    public function test_other_statuses_filter_and_counts(): void
    {
        $this->getJson('/api/v1/admin/stylist-invitations?status=pending')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.display_name', 'Waiting salon')
            ->assertJsonPath('data.0.activity', null);

        $this->getJson('/api/v1/admin/stylist-invitations?status=revoked')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.display_name', 'Removed salon');

        $this->getJson('/api/v1/admin/stylist-invitations')
            ->assertOk()
            ->assertJsonPath('meta.status_counts', ['activated' => 1, 'pending' => 1, 'expired' => 0, 'revoked' => 1]);
    }

    public function test_unknown_status_is_rejected(): void
    {
        $this->getJson('/api/v1/admin/stylist-invitations?status=whatever')->assertStatus(422);
    }
}
