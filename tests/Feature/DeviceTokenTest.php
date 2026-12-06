<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The phone app saves its push-notification token after the customer says yes. */
class DeviceTokenTest extends TestCase
{
    use DatabaseTransactions;

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    #[Test]
    public function a_phone_saves_and_removes_its_token(): void
    {
        $user = User::factory()->create();

        $this->as($user)->postJson('/api/v1/devices', ['token' => 'apns-abc', 'platform' => 'ios'])
            ->assertOk()->assertJsonPath('saved', true);
        $this->assertDatabaseHas('device_tokens', ['token' => 'apns-abc', 'user_id' => $user->id, 'platform' => 'ios']);

        $this->as($user)->deleteJson('/api/v1/devices', ['token' => 'apns-abc'])
            ->assertOk()->assertJsonPath('removed', true);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'apns-abc']);
    }

    #[Test]
    public function saving_the_same_token_twice_keeps_one_row(): void
    {
        $user = User::factory()->create();

        $this->as($user)->postJson('/api/v1/devices', ['token' => 'fcm-1', 'platform' => 'android'])->assertOk();
        $this->as($user)->postJson('/api/v1/devices', ['token' => 'fcm-1', 'platform' => 'android'])->assertOk();

        $this->assertSame(1, DB::table('device_tokens')->where('token', 'fcm-1')->count());
    }

    #[Test]
    public function a_phone_that_changes_hands_belongs_to_the_new_account(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->as($first)->postJson('/api/v1/devices', ['token' => 'shared-phone', 'platform' => 'ios'])->assertOk();
        $this->as($second)->postJson('/api/v1/devices', ['token' => 'shared-phone', 'platform' => 'ios'])->assertOk();

        $this->assertSame($second->id, DB::table('device_tokens')->where('token', 'shared-phone')->value('user_id'));
    }

    #[Test]
    public function nobody_can_remove_someone_elses_phone(): void
    {
        $owner = User::factory()->create();
        $this->as($owner)->postJson('/api/v1/devices', ['token' => 'owner-phone', 'platform' => 'ios'])->assertOk();

        $this->as(User::factory()->create())->deleteJson('/api/v1/devices', ['token' => 'owner-phone'])->assertOk();

        $this->assertDatabaseHas('device_tokens', ['token' => 'owner-phone', 'user_id' => $owner->id]);
    }

    #[Test]
    public function only_ios_and_android_with_a_sane_token_are_accepted(): void
    {
        $user = User::factory()->create();

        $this->as($user)->postJson('/api/v1/devices', ['token' => 'x', 'platform' => 'windows'])->assertStatus(422);
        $this->as($user)->postJson('/api/v1/devices', ['platform' => 'ios'])->assertStatus(422);
        $this->as($user)->postJson('/api/v1/devices', ['token' => str_repeat('t', 513), 'platform' => 'ios'])->assertStatus(422);
        $this->as($user)->deleteJson('/api/v1/devices', [])->assertStatus(422);
    }

    #[Test]
    public function guests_cannot_save_tokens(): void
    {
        $this->postJson('/api/v1/devices', ['token' => 'g', 'platform' => 'ios'])->assertStatus(401);
        $this->deleteJson('/api/v1/devices', ['token' => 'g'])->assertStatus(401);
    }
}
