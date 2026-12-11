<?php

namespace Tests\Feature;

use App\Models\StylistInvitation;
use App\Models\User;
use App\Services\StylistInvitationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StylistInvitationCityFilterTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        StylistInvitation::query()->delete();

        $service = app(StylistInvitationService::class);
        $service->create(['display_name' => 'Salon A', 'business_city' => 'Скопје']);      // normalised to Skopje
        $service->create(['display_name' => 'Salon B', 'city' => 'Skopje']);               // own city only
        $service->create(['display_name' => 'Salon C', 'business_city' => 'Битола']);
        $service->create(['display_name' => 'Salon D', 'business_city' => '  ', 'city' => '']); // no city

        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
    }

    public function test_city_filter_uses_salon_city_else_own_city(): void
    {
        $names = $this->getJson('/api/v1/admin/stylist-invitations?city=Skopje')
            ->assertOk()->json('data.*.display_name');

        sort($names);
        $this->assertSame(['Salon A', 'Salon B'], $names);
    }

    public function test_no_city_filter_lists_invitations_without_any_city(): void
    {
        $this->getJson('/api/v1/admin/stylist-invitations?city=' . urlencode('(none)'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.display_name', 'Salon D');
    }

    public function test_list_returns_every_city_with_its_count_largest_first(): void
    {
        $cities = $this->getJson('/api/v1/admin/stylist-invitations')->assertOk()->json('meta.cities');

        $this->assertSame([
            ['name' => 'Skopje', 'count' => 2],
            ['name' => '(none)', 'count' => 1],
            ['name' => 'Bitola', 'count' => 1],
        ], $cities);
    }
}
