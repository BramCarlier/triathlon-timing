<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Athlete;
use App\Models\Race;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class PublicRaceTimingTest extends TestCase
{
    use RefreshDatabase;

    public function testRaceDayLinkIsAvailableWithoutAnAccountAndCanRecordATime(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $race = Race::create([
            'name' => 'Simple Race',
            'slug' => 'simple-race',
            'event_date' => '2026-09-24',
            'started_at' => now()->subMinutes(10),
            'status' => 'running',
            'created_by' => $admin->id,
        ]);
        $checkpoint = $race->checkpoints()->create([
            'name' => 'T1',
            'code' => 'T1',
            'sequence' => 10,
            'kind' => 'transition',
            'discipline' => 'bike',
            'is_required' => true,
            'is_active' => true,
        ]);
        $athlete = Athlete::create(['first_name' => 'Alex', 'last_name' => 'Runner']);
        $entry = $race->entries()->create(['type' => 'solo']);
        foreach (['swim', 'bike', 'run'] as $position => $discipline) {
            $entry->members()->create([
                'athlete_id' => $athlete->id,
                'discipline' => $discipline,
                'position' => $position + 1,
            ]);
        }

        self::assertNotNull($race->public_timing_token);

        $this->get("/race/{$race->public_timing_token}")
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(static fn (Assert $page) => $page
                ->component('Races/PublicTiming')
                ->where('race.name', 'Simple Race')
                ->where('auth.user', null)
                ->has('participants', 1)
                ->has('race.checkpoints', 1))
        ;

        $skipped = $race->checkpoints()->create([
            'name' => 'Swim Exit', 'code' => 'SWIM_EXIT', 'sequence' => 5,
            'kind' => 'transition', 'is_required' => true, 'is_active' => true,
        ]);
        $this->postJson("/race/{$race->public_timing_token}/timings", [
            'entry_id' => $entry->id,
            'checkpoint_id' => $checkpoint->id,
            'client_uuid' => (string) Str::uuid(),
            'observed_at' => now()->toISOString(),
        ])->assertOk()->assertJsonPath('timing.entry.id', $entry->id)->assertJsonMissingPath('warning');
        $this->assertDatabaseMissing('timing_records', ['checkpoint_id' => $skipped->id]);
        $this->assertDatabaseCount('timing_records', 1);

        $this->assertDatabaseHas('timing_records', [
            'race_id' => $race->id,
            'entry_id' => $entry->id,
            'checkpoint_id' => $checkpoint->id,
            'operator_id' => null,
            'status' => 'recorded',
        ]);
    }

    public function testPublicOfflineUploadWindowAndDuplicateRecovery(): void
    {
        $at = now()->startOfSecond();
        $this->travelTo($at);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $race = Race::create([
            'name' => 'Rehearsal',
            'slug' => 'rehearsal',
            'event_date' => $at->toDateString(),
            'started_at' => $at->copy()->subHour(),
            'status' => 'running',
            'created_by' => $admin->id,
        ]);
        $checkpoint = $race->checkpoints()->create([
            'name' => 'T1',
            'code' => 'T1',
            'sequence' => 10,
            'kind' => 'transition',
        ]);
        $entry = $race->entries()->create(['type' => 'solo']);
        $next = $race->entries()->create(['type' => 'solo']);
        $endpoint = "/race/{$race->public_timing_token}/timings";
        $tap = [
            'entry_id' => $entry->id,
            'checkpoint_id' => $checkpoint->id,
            'client_uuid' => (string) Str::uuid(),
            'observed_at' => $at->copy()->subMinutes(30)->toISOString(),
            'source' => 'offline',
        ];

        $this->postJson($endpoint, $tap)->assertOk()
            ->assertJsonPath('timing.client_uuid', $tap['client_uuid'])
            ->assertJsonPath('timing.elapsed_ms', 1_800_000)
        ;
        $this->postJson($endpoint, $tap)->assertOk()->assertJsonPath('timing.client_uuid', $tap['client_uuid']);
        $this->postJson($endpoint, array_replace($tap, ['client_uuid' => (string) Str::uuid()]))->assertConflict();
        $this->postJson($endpoint, array_replace($tap, [
            'entry_id' => $next->id,
            'client_uuid' => (string) Str::uuid(),
            'observed_at' => $at->copy()->subMinutes(30)->subSecond()->toISOString(),
        ]))->assertConflict()->assertJsonPath('message', 'This saved tap is too old to upload from the race-day link. Ask the Organizer to add it as a correction.');
        $this->assertDatabaseCount('timing_records', 1);
    }

    public function testPublicationReviewIsAnOrganizerOnlyUnfilteredView(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $token = (string) Str::uuid();
        $race = Race::create([
            'name' => 'Review Race',
            'slug' => 'review-race',
            'event_date' => now()->toDateString(),
            'started_at' => now()->subHour(),
            'finished_at' => now(),
            'status' => 'finished',
            'created_by' => $admin->id,
            'results_published_at' => now(),
            'public_results_token' => $token,
        ]);
        $entry = $race->entries()->create(['type' => 'solo', 'bib_number' => '023', 'status' => 'dnf', 'metadata' => ['automatic_dnf' => true]]);

        $this->get("/live/{$token}")->assertOk()
            ->assertInertia(static fn (Assert $page) => $page->component('Results/Index')->missing('publicationReview'))
        ;

        $this->actingAs($admin)->get("/races/{$race->id}/results?status=FINISHED")->assertOk()
            ->assertInertia(static fn (Assert $page) => $page
                ->component('Results/Index')
                ->has('results', 0)
                ->has('publicationReview', 1)
                ->where('publicationReview.0.entry_id', $entry->id)
                ->where('publicationReview.0.automatic_dnf', true))
        ;
    }

    public function testMinimalRaceCreationKeepsTheStandardDistances(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)->post('/races', [
            'name' => 'Quick Race',
            'timezone' => 'Europe/Brussels',
        ])->assertRedirect();

        $race = Race::where('name', 'Quick Race')->firstOrFail();

        self::assertSame(now('Europe/Brussels')->toDateString(), $race->event_date->format('Y-m-d'));
        self::assertSame(1.0, (float) $race->settings['swim_km']);
        self::assertSame(35.0, (float) $race->settings['bike_km']);
        self::assertSame(8.0, (float) $race->settings['run_km']);
        self::assertNotNull($race->public_timing_token);
        self::assertSame(1.0, (float) $race->checkpoints()->where('code', 'SWIM_FINISH')->value('distance_km'));
        self::assertSame(35.0, (float) $race->checkpoints()->where('code', 'BIKE_FINISH')->value('distance_km'));
        self::assertSame(8.0, (float) $race->checkpoints()->where('code', 'RUN_FINISH')->value('distance_km'));
    }

    public function testUnknownRaceDayLinkDoesNotExposeARace(): void
    {
        $this->get('/race/'.Str::uuid())->assertNotFound();
        $this->postJson('/race/'.Str::uuid().'/timings', [])->assertNotFound();
    }
}
