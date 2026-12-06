<?php

namespace Tests\Feature;

use App\Events\StylistRequestApproved;
use App\Events\StylistRequestRejected;
use App\Events\StylistRequestSubmitted;
use App\Models\RequestStylist;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A customer asks to become a salon stylist; an admin approves or rejects. */
class StylistRequestFlowTest extends TestCase
{
    use DatabaseTransactions;

    private function salon(array $overrides = []): array
    {
        return $overrides + [
            'saloon_name' => 'Studio Lux', 'saloon_city' => 'Skopje',
            'saloon_address' => 'Partizanska 1', 'saloon_phone' => '+38970123123',
            'message' => 'Please',
        ];
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function submit(User $user, array $overrides = [])
    {
        return $this->as($user)->postJson('/api/v1/stylist-requests', $this->salon($overrides));
    }

    #[Test]
    public function a_customer_sends_a_request_and_sees_it_pending(): void
    {
        Event::fake([StylistRequestSubmitted::class]);
        $user = User::factory()->create();

        $this->as($user)->getJson('/api/v1/stylist-requests/status')->assertOk()->assertJsonPath('data.hasRequest', false);
        $this->submit($user)->assertCreated()->assertJsonPath('data.status', 'pending');

        $this->as($user)->getJson('/api/v1/stylist-requests/status')
            ->assertOk()
            ->assertJsonPath('data.hasRequest', true)
            ->assertJsonPath('data.saloonName', 'Studio Lux');
        $this->assertTrue((bool) $user->fresh()->request_submitted);
        Event::assertDispatched(StylistRequestSubmitted::class);
    }

    #[Test]
    public function a_second_request_while_one_is_open_is_refused(): void
    {
        $user = User::factory()->create();
        $this->submit($user)->assertCreated();

        $this->submit($user, ['saloon_name' => 'Other'])->assertStatus(422);
        $this->assertSame(1, RequestStylist::where('user_id', $user->id)->count());
    }

    #[Test]
    public function after_a_rejection_the_customer_can_try_again(): void
    {
        $user = User::factory()->create();
        $id = $this->submit($user)->json('data.id');
        $this->as($this->admin())->postJson("/api/v1/admin/stylist-requests/{$id}/reject", ['reason' => 'No salon photo'])->assertOk();

        $this->as($user)->getJson('/api/v1/stylist-requests/status')
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejectionReason', 'No salon photo');

        $this->submit($user, ['saloon_name' => 'Studio Lux 2'])->assertCreated();
        $this->assertSame(1, RequestStylist::where('user_id', $user->id)->count(), 'the old request is reused');
        $this->as($user)->getJson('/api/v1/stylist-requests/status')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.rejectionReason', null);
    }

    #[Test]
    public function the_request_needs_the_salon_details(): void
    {
        $this->as(User::factory()->create())->postJson('/api/v1/stylist-requests', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['saloon_name', 'saloon_city', 'saloon_address', 'saloon_phone']);

        $this->submit(User::factory()->create(), ['message' => str_repeat('x', 1001)])->assertStatus(422);
    }

    #[Test]
    public function guests_cannot_send_or_read_requests(): void
    {
        $this->postJson('/api/v1/stylist-requests', $this->salon())->assertStatus(401);
        $this->getJson('/api/v1/stylist-requests/status')->assertStatus(401);
    }

    #[Test]
    public function approving_makes_a_stylist_with_the_salon_profile(): void
    {
        Event::fake([StylistRequestApproved::class]);
        $user = User::factory()->create();
        $id = $this->submit($user)->json('data.id');

        $this->as($this->admin())->postJson("/api/v1/admin/stylist-requests/{$id}/approve")->assertOk();

        $this->assertTrue($user->fresh()->isStylist());
        $this->assertDatabaseHas('stylist_profiles', ['user_id' => $user->id, 'saloon_name' => 'Studio Lux']);
        $this->assertSame('approved', RequestStylist::findOrFail($id)->status);
        Event::assertDispatched(StylistRequestApproved::class);
    }

    #[Test]
    public function approving_twice_is_refused(): void
    {
        $user = User::factory()->create();
        $id = $this->submit($user)->json('data.id');
        $admin = $this->admin();

        $this->as($admin)->postJson("/api/v1/admin/stylist-requests/{$id}/approve")->assertOk();
        $this->as($admin)->postJson("/api/v1/admin/stylist-requests/{$id}/approve")->assertStatus(422);
    }

    #[Test]
    public function approving_never_takes_admin_rights_away(): void
    {
        $otherAdmin = $this->admin();
        $id = $this->submit($otherAdmin)->json('data.id');

        $this->as($this->admin())->postJson("/api/v1/admin/stylist-requests/{$id}/approve")->assertStatus(422);

        $this->assertTrue($otherAdmin->fresh()->isAdmin(), 'an admin must stay admin');
    }

    #[Test]
    public function rejecting_an_approved_stylist_turns_them_back_into_a_customer(): void
    {
        Event::fake([StylistRequestRejected::class]);
        $user = User::factory()->create();
        $id = $this->submit($user)->json('data.id');
        $admin = $this->admin();
        $this->as($admin)->postJson("/api/v1/admin/stylist-requests/{$id}/approve")->assertOk();

        $this->as($admin)->postJson("/api/v1/admin/stylist-requests/{$id}/reject")->assertOk();

        $this->assertSame(User::ROLE_USER, (int) $user->fresh()->role);
        Event::assertDispatched(StylistRequestRejected::class);
    }

    #[Test]
    public function rejecting_never_touches_an_admin(): void
    {
        $otherAdmin = $this->admin();
        $id = $this->submit($otherAdmin)->json('data.id');

        $this->as($this->admin())->postJson("/api/v1/admin/stylist-requests/{$id}/reject")->assertOk();

        $this->assertTrue($otherAdmin->fresh()->isAdmin());
    }

    #[Test]
    public function an_odd_rejection_reason_is_refused_not_crashed(): void
    {
        $id = $this->submit(User::factory()->create())->json('data.id');
        $admin = $this->admin();

        $this->as($admin)->postJson("/api/v1/admin/stylist-requests/{$id}/reject", ['reason' => ['a', 'b']])->assertStatus(422);
        $this->as($admin)->postJson("/api/v1/admin/stylist-requests/{$id}/reject", ['reason' => str_repeat('r', 1001)])->assertStatus(422);
        $this->assertSame('pending', RequestStylist::findOrFail($id)->status);
    }

    #[Test]
    public function the_admin_list_filters_and_searches(): void
    {
        $pending = User::factory()->create(['first_name' => 'Petra', 'last_name' => 'Pending']);
        $rejected = User::factory()->create(['first_name' => 'Rita', 'last_name' => 'Rejected']);
        $this->submit($pending, ['saloon_name' => 'Salon Petra', 'saloon_city' => 'Bitola'])->assertCreated();
        $rid = $this->submit($rejected, ['saloon_name' => 'Salon Rita'])->json('data.id');
        $admin = $this->admin();
        $this->as($admin)->postJson("/api/v1/admin/stylist-requests/{$rid}/reject")->assertOk();

        $byStatus = $this->as($admin)->getJson('/api/v1/admin/stylist-requests?status=rejected')->assertOk()->json('data');
        $this->assertSame(['Salon Rita'], array_column($byStatus, 'saloonName'));

        foreach (['Bitola', 'Petra Pending', $pending->email] as $term) {
            $found = $this->as($admin)->getJson('/api/v1/admin/stylist-requests?search=' . urlencode($term))->json('data');
            $this->assertSame(['Salon Petra'], array_column($found, 'saloonName'), $term);
        }

        $one = $this->as($admin)->getJson("/api/v1/admin/stylist-requests/{$rid}")->assertOk();
        $one->assertJsonPath('data.userName', 'Rita Rejected')->assertJsonPath('data.isApproved', false);
        $this->as($admin)->getJson('/api/v1/admin/stylist-requests/999999999')->assertNotFound();
        $this->as($admin)->postJson('/api/v1/admin/stylist-requests/999999999/approve')->assertNotFound();
    }

    #[Test]
    public function the_admin_list_caps_its_page_size(): void
    {
        $meta = $this->as($this->admin())->getJson('/api/v1/admin/stylist-requests?per_page=999999')->assertOk()->json('meta');

        $this->assertLessThanOrEqual(100, (int) $meta['per_page']);
    }

    #[Test]
    public function a_request_whose_account_is_gone_cannot_be_approved(): void
    {
        $user = User::factory()->create();
        $id = $this->submit($user)->json('data.id');
        $user->forceDelete();

        $this->as($this->admin())->postJson("/api/v1/admin/stylist-requests/{$id}/approve")->assertNotFound();
        $this->as($this->admin())->getJson("/api/v1/admin/stylist-requests/{$id}")->assertNotFound();
    }
}
