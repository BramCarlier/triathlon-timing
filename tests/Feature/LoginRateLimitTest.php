<?php

namespace Tests\Feature;

use App\Models\Race;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class LoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function testPublicRaceAndResultsRefreshesDoNotBlockLogin(): void
    {
        $user = User::factory()->create();
        $race = Race::create([
            'name' => 'Login regression', 'slug' => 'login-regression',
            'event_date' => today(), 'created_by' => $user->id,
            'public_results_token' => 'login-results', 'results_published_at' => now(),
        ]);
        for ($i = 0; $i < 12; ++$i) {
            $this->get('/race/'.$race->public_timing_token)->assertOk();
            $this->get('/live/login-results')->assertOk();
        }

        $this->post('/login', ['email' => $user->email, 'password' => 'password-password'])
            ->assertRedirect(route('dashboard'))
        ;
        $this->assertAuthenticatedAs($user);
    }

    public function testFailedAttemptsAreLimitedCaseInsensitivelyWithADutchRetryMessageAndExpire(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        for ($i = 0; $i < 10; ++$i) {
            $this->from('/login')->post('/login', [
                'email' => $i % 2 ? strtoupper($user->email) : $user->email,
                'password' => 'wrong-password',
            ])->assertRedirect('/login')->assertSessionHasErrors('email');
        }

        $this->withSession(['locale' => 'nl'])->from('/login')->post('/login', [
            'email' => $user->email, 'password' => 'password-password',
        ])->assertRedirect('/login')->assertSessionHasErrors([
            'email' => 'Te veel aanmeldpogingen. Probeer het over 60 seconden opnieuw.',
        ]);
        $this->assertGuest();

        $this->travel(61)->seconds();
        $this->post('/login', ['email' => $user->email, 'password' => 'password-password'])
            ->assertRedirect(route('dashboard'))
        ;
        $this->assertAuthenticatedAs($user);
    }

    public function testFailedAttemptsDoNotBlockAnotherAccountOnTheSameNetwork(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        for ($i = 0; $i < 10; ++$i) {
            $this->post('/login', ['email' => 'unknown@example.test', 'password' => 'wrong-password'])
                ->assertSessionHasErrors('email')
            ;
        }
        $this->post('/login', ['email' => $user->email, 'password' => 'password-password'])
            ->assertRedirect(route('dashboard'))
        ;
        $this->assertAuthenticatedAs($user);
    }

    public function testSuccessfulLoginClearsPreviousFailuresAndDoesNotConsumeAttempts(): void
    {
        $user = User::factory()->create();
        for ($cycle = 0; $cycle < 2; ++$cycle) {
            for ($i = 0; $i < 9; ++$i) {
                $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
                    ->assertSessionHasErrors('email')
                ;
            }
            $this->post('/login', ['email' => $user->email, 'password' => 'password-password'])
                ->assertRedirect(route('dashboard'))
            ;
            $this->assertAuthenticatedAs($user);
            $this->post('/logout')->assertRedirect('/login');
        }
    }

    public function testInactiveUsersCannotLogInWithACorrectPassword(): void
    {
        $user = User::factory()->create(['is_active' => false]);
        $this->post('/login', ['email' => $user->email, 'password' => 'password-password'])
            ->assertSessionHasErrors('email')
        ;
        $this->assertGuest();
    }
}
