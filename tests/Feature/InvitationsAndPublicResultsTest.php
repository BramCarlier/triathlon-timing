<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Race;
use App\Models\User;
use App\Notifications\AccountInvitation;
use App\Services\ResultsService;
use App\Services\TimingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class InvitationsAndPublicResultsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    public function testInvitedUserSetsPasswordOnceAndCanThenSignIn(): void
    {
        Notification::fake();
        config(['mail.default' => 'smtp']);
        $admin = $this->admin();
        $this->actingAs($admin)->post('/users', ['name' => 'Invited', 'email' => 'INVITED@example.test', 'role' => 'official', 'delivery' => 'email'])->assertSessionHasNoErrors();
        $user = User::where('email', 'invited@example.test')->firstOrFail();
        $token = null;
        Notification::assertSentTo($user, AccountInvitation::class, function ($notice) use (&$token, $user) {
            $token = $notice->token;
            $this->assertStringContainsString('welcome=1', $notice->toMail($user)->actionUrl);

            return true;
        });
        self::assertTrue($user->force_password_change);
        self::assertNotNull($user->invitation_sent_at);
        $this->post('/logout');
        $payload = ['token' => $token, 'email' => $user->email, 'password' => 'my-chosen-password-123', 'password_confirmation' => 'my-chosen-password-123'];
        $this->post('/reset-password', $payload)->assertRedirect('/login')->assertSessionHasNoErrors();
        self::assertFalse($user->fresh()->force_password_change);
        self::assertTrue(Hash::check($payload['password'], $user->fresh()->password));
        $this->post('/reset-password', $payload)->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $user->email, 'password' => $payload['password']])->assertRedirect('/dashboard');
        $this->get('/races')->assertOk();
    }

    public function testResendingInvalidatesOldLinkAndCannotInviteDisabledUsers(): void
    {
        Notification::fake();
        config(['mail.default' => 'smtp']);
        $admin = $this->admin();
        $user = User::factory()->create(['role' => 'official', 'force_password_change' => true]);
        $old = Password::createToken($user);
        $this->actingAs($admin)->post("/users/{$user->id}/invitation")->assertSessionHas('success');
        self::assertFalse(Password::tokenExists($user, $old));
        $user->update(['is_active' => false]);
        $this->post("/users/{$user->id}/invitation")->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => 'official']))->post("/users/{$user->id}/invitation")->assertForbidden();
    }

    public function testInvitationsExpireAndLogMailIsNotClaimedAsDelivery(): void
    {
        config(['mail.default' => 'log']);
        $admin = $this->admin();
        $this->actingAs($admin)->post('/users', ['name' => 'Invite', 'email' => 'invite@example.test', 'role' => 'official', 'delivery' => 'email'])->assertSessionHasErrors('delivery');
        $this->assertDatabaseMissing('users', ['email' => 'invite@example.test']);
        $user = User::factory()->create(['force_password_change' => true]);
        $token = Password::createToken($user);
        $this->travel(61)->minutes();
        self::assertFalse(Password::tokenExists($user, $token));
    }

    public function testPasswordResetDoesNotClaimLogDelivery(): void
    {
        config(['mail.default' => 'log']);
        $this->post('/forgot-password', ['email' => 'someone@example.test'])->assertSessionHasErrors('email');
    }

    public function testFailedInvitationKeepsAccountForRetryWithoutClaimingSent(): void
    {
        config(['mail.default' => 'smtp']);
        Notification::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP transport failed'));
        $this->actingAs($this->admin())->post('/users', ['name' => 'Retry', 'email' => 'retry@example.test', 'role' => 'official', 'delivery' => 'email'])->assertSessionHas('error');
        $user = User::where('email', 'retry@example.test')->firstOrFail();
        self::assertNull($user->invitation_sent_at);
        self::assertTrue($user->force_password_change);
    }

    public function testTemporaryPasswordMustBeChangedAndCannotBeReused(): void
    {
        $user = User::factory()->create(['role' => 'official', 'password' => Hash::make('temporary-password-123'), 'force_password_change' => true]);
        $this->actingAs($user)->get('/races')->assertRedirect('/account/password');
        $this->put('/account/password', ['current_password' => 'temporary-password-123', 'password' => 'temporary-password-123', 'password_confirmation' => 'temporary-password-123'])->assertSessionHasErrors('password');
        $this->put('/account/password', ['current_password' => 'temporary-password-123', 'password' => 'replacement-password-456', 'password_confirmation' => 'replacement-password-456'])->assertRedirect('/dashboard');
        self::assertFalse($user->fresh()->force_password_change);
    }

    public function testPublicationIsOptInScopedAndRevocableWithoutPrivateData(): void
    {
        $admin = $this->admin();
        $race = Race::create(['name' => 'Public race', 'slug' => 'public-race', 'event_date' => '2026-09-23', 'created_by' => $admin->id]);
        $organizer = User::factory()->create(['role' => 'official']);
        $this->actingAs($organizer)->post("/races/{$race->id}/publication", ['published' => true])->assertForbidden();
        $organizer->races()->attach($race);
        $this->post("/races/{$race->id}/publication", ['published' => true])->assertForbidden();
        $this->actingAs($admin)->post("/races/{$race->id}/publication", ['published' => true])->assertSessionHasNoErrors();
        $token = $race->fresh()->public_results_token;
        self::assertNotNull($token);
        $this->post('/logout');
        $this->get("/live/{$token}")->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertInertia(static fn (Assert $page) => $page->component('Results/Index')->where('publicMode', true)->missing('race.created_by')->missing('race.organizers')->missing('race.public_results_token')->where('auth.user', null));
        $this->get("/races/{$race->id}/results.csv")->assertRedirect('/login');
        $this->actingAs($admin)->post("/races/{$race->id}/publication", ['published' => false]);
        $this->post('/logout');
        $this->get("/live/{$token}")->assertNotFound();
        $this->actingAs($admin)->post("/races/{$race->id}/publication", ['published' => true]);
        self::assertNotSame($token, $race->fresh()->public_results_token);
        $newToken = $race->fresh()->public_results_token;
        $race->delete();
        $this->post('/logout');
        $this->get("/live/{$newToken}")->assertNotFound();
    }

    public function testGapsRespectFilteredLeaderTiesAndNonfinishers(): void
    {
        Event::fake();
        $admin = $this->admin();
        $race = Race::create(['name' => 'Gaps', 'slug' => 'gaps', 'event_date' => '2026-09-23', 'started_at' => now()->subHour(), 'created_by' => $admin->id]);
        $finish = $race->checkpoints()->create(['name' => 'Finish', 'code' => 'FINISH', 'kind' => 'finish', 'sequence' => 50]);
        foreach ([[10000, 'Open', 'registered'], [10001, 'Masters', 'registered'], [10001, 'Masters', 'registered'], [9000, 'Masters', 'dsq']] as [$time,$category,$status]) {
            $entry = $race->entries()->create(['type' => 'solo', 'category' => $category, 'status' => $status]);
            app(TimingService::class)->correct($race, $entry, $finish, $admin, $time);
        }
        $rows = app(ResultsService::class)->filtered($race);
        self::assertSame([0, 1, 1, null], array_column($rows, 'gap_ms'));
        self::assertSame([1, 2, 2, null], array_column($rows, 'place'));
        $masters = app(ResultsService::class)->filtered($race, ['category' => 'Masters']);
        self::assertSame([0, 0, null], array_column($masters, 'gap_ms'));
        self::assertSame([1, 1, null], array_column($masters, 'place'));
    }

    public function testDistanceEditsUpdateStandardCheckpointsAndLockAfterStart(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/races', ['name' => 'Distance', 'event_date' => '2026-09-23', 'timezone' => 'Europe/Brussels', 'swim_km' => 1, 'bike_km' => 35, 'run_km' => 8]);
        $race = Race::firstOrFail();
        $data = ['name' => $race->name, 'event_date' => '2026-09-23', 'timezone' => 'Europe/Brussels', 'status' => 'draft', 'swim_km' => 1.5, 'bike_km' => 40, 'run_km' => 10];
        $this->put("/races/{$race->id}", $data)->assertSessionHasNoErrors();
        self::assertSame(40, $race->fresh()->settings['bike_km']);
        self::assertSame('40.000', $race->checkpoints()->where('code', 'BIKE_FINISH')->first()->distance_km);
        $race->update(['started_at' => now(), 'status' => 'running']);
        $data['status'] = 'running';
        $data['bike_km'] = 41;
        $this->put("/races/{$race->id}", $data)->assertSessionHasErrors('race');
        self::assertSame(40, $race->fresh()->settings['bike_km']);
    }
}
