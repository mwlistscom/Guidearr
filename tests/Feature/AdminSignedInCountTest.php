<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Status page's "Signed in" box counts distinct users with a session active within the session
 * lifetime. Expired rows stay in `sessions` until GC and a logout clears user_id, so both a stale row and
 * a guest row must be left out, and a user signed in on two devices counts once.
 */
class AdminSignedInCountTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['email_verified_at' => now()]);
        $u->forceFill(['is_admin' => true, 'status' => 'active', 'must_change_password' => false])->save();

        return $u;
    }

    private function addSession(string $id, ?int $userId, int $minutesAgo): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => now()->subMinutes($minutesAgo)->getTimestamp(),
        ]);
    }

    public function test_counts_distinct_users_with_a_live_session(): void
    {
        $this->freezeSecond();
        config(['session.driver' => 'database', 'session.lifetime' => 120]);

        $this->addSession('a1', 101, 1);     // signed in
        $this->addSession('a2', 101, 30);    // same user, second device: counts once
        $this->addSession('b1', 102, 119);   // still inside the lifetime
        $this->addSession('c1', 103, 121);   // expired, waiting for GC
        $this->addSession('g1', null, 1);    // guest or logged out

        $this->actingAs($this->admin())->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('signedIn', 2)
            ->assertSee('Signed in');
    }

    public function test_shows_a_dash_when_sessions_are_not_in_the_database(): void
    {
        config(['session.driver' => 'array']);

        $this->actingAs($this->admin())->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('signedIn', null)
            ->assertSee('Signed in');
    }
}
