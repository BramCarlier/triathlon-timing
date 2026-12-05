<?php

namespace Tests\Feature;

use App\Enums\EntryStatus;
use App\Enums\TimingStatus;
use App\Enums\UserRole;
use App\Events\TimingRecorded;
use App\Models\Athlete;
use App\Models\Checkpoint;
use App\Models\Entry;
use App\Models\Race;
use App\Models\TimingRecord;
use App\Models\User;
use App\Services\ResultsService;
use App\Services\TimingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class RaceDayLinkResilienceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Race $race;

    private Checkpoint $swim;

    private Checkpoint $finish;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->race = Race::create([
            'name' => 'Link Race', 'slug' => 'link-race', 'event_date' => '2026-11-12',
            'started_at' => now()->subHour(), 'status' => 'running', 'created_by' => $this->admin->id,
        ]);
        $this->race->staff()->attach($this->admin);
        $this->swim = $this->race->checkpoints()->create(['name' => 'Swim Exit', 'code' => 'SWIM', 'sequence' => 10, 'kind' => 'transition', 'discipline' => 'swim', 'is_required' => true, 'is_active' => true]);
        $this->finish = $this->race->checkpoints()->create(['name' => 'Finish', 'code' => 'FINISH', 'sequence' => 50, 'kind' => 'finish', 'discipline' => 'run', 'is_required' => true, 'is_active' => true]);
    }

    private function entry(string $name, ?string $bib = null): Entry
    {
        $athlete = Athlete::create(['first_name' => $name, 'last_name' => 'Tester']);
        $entry = $this->race->entries()->create(['type' => 'solo', 'bib_number' => $bib]);
        foreach (['swim', 'bike', 'run'] as $position => $discipline) {
            $entry->members()->create(['athlete_id' => $athlete->id, 'discipline' => $discipline, 'position' => $position + 1]);
        }

        return $entry;
    }

    private function tap(Entry $entry, Checkpoint $checkpoint, array $extra = [], ?string $token = null)
    {
        return $this->postJson('/race/'.($token ?? $this->race->public_timing_token).'/timings', [
            'entry_id' => $entry->id, 'checkpoint_id' => $checkpoint->id, 'client_uuid' => (string) Str::uuid(), ...$extra,
        ]);
    }

    public function testATapSavedOnTheDeviceKeepsItsObservedTimeWhenUploadedLater(): void
    {
        $entry = $this->entry('Queued');
        $observed = now('UTC')->subMinutes(4);

        $this->tap($entry, $this->swim, ['source' => 'offline', 'observed_at' => $observed->toISOString()])->assertOk();

        $timing = TimingRecord::firstOrFail();
        self::assertSame('offline', $timing->source->value);
        self::assertNull($timing->operator_id);
        $expected = $observed->getTimestampMs() - $this->race->started_at->getTimestampMs();
        self::assertEqualsWithDelta($expected, $timing->elapsed_ms, 1);
    }

    public function testOnlineTapsStillIgnoreDeviceClocksThatAreFarOff(): void
    {
        $entry = $this->entry('Skewed');
        $this->tap($entry, $this->swim, ['observed_at' => now('UTC')->subMinutes(4)->toISOString()])->assertOk();

        $timing = TimingRecord::firstOrFail();
        self::assertGreaterThan(59 * 60 * 1000, $timing->elapsed_ms, 'A 4-minute-old online timestamp is replaced by the server time.');
    }

    public function testSavedTapsOlderThanTheUploadWindowAreRefused(): void
    {
        $entry = $this->entry('Stale');
        $this->tap($entry, $this->swim, ['source' => 'offline', 'observed_at' => now('UTC')->subMinutes(31)->toISOString()])
            ->assertStatus(409)
            ->assertJsonPath('conflict', true)
        ;
        self::assertSame(0, TimingRecord::count());
    }

    public function testTheTappingDeviceCanUndoWithinTheWindowAndOnlyWithItsIdentifier(): void
    {
        $entry = $this->entry('Undo');
        $uuid = (string) Str::uuid();
        $token = $this->race->public_timing_token;
        $this->tap($entry, $this->swim, ['client_uuid' => $uuid])->assertOk()->assertJsonStructure(['undo_until']);

        $this->postJson("/race/{$token}/timings/".Str::uuid().'/undo')->assertNotFound();
        $this->postJson("/race/{$token}/timings/{$uuid}/undo")->assertOk();
        self::assertSame(TimingStatus::Voided, TimingRecord::firstOrFail()->status);

        // A new tap is possible after the undo.
        $this->tap($entry, $this->swim)->assertOk();
    }

    public function testUndoIsRefusedAfterTheWindow(): void
    {
        $entry = $this->entry('Late');
        $uuid = (string) Str::uuid();
        $this->tap($entry, $this->swim, ['client_uuid' => $uuid])->assertOk();
        $this->travel(61)->seconds();

        $this->postJson("/race/{$this->race->public_timing_token}/timings/{$uuid}/undo")->assertStatus(409);
        self::assertSame(TimingStatus::Recorded, TimingRecord::firstOrFail()->status);
    }

    public function testUndoCannotTouchStationTimings(): void
    {
        $entry = $this->entry('Station');
        $uuid = (string) Str::uuid();
        app(TimingService::class)->record($this->race, $entry, $this->swim, $this->admin, ['client_uuid' => $uuid]);

        $this->postJson("/race/{$this->race->public_timing_token}/timings/{$uuid}/undo")->assertNotFound();
    }

    public function testPublicRecentTimingsDoNotRevealClientIdentifiers(): void
    {
        $entry = $this->entry('Private');
        $this->tap($entry, $this->swim)->assertOk();

        $this->get("/race/{$this->race->public_timing_token}")->assertInertia(static fn (Assert $page) => $page
            ->has('recentTimings', 1)
            ->missing('recentTimings.0.client_uuid')
            ->missing('recentTimings.0.operator'));
    }

    public function testOrganizerCanSwitchOffAndRotateTheLink(): void
    {
        $entry = $this->entry('Rotate');
        $old = $this->race->public_timing_token;

        $this->actingAs($this->admin)->put("/races/{$this->race->id}/race-day-link", ['enabled' => false])->assertSessionHasNoErrors();
        $this->tap($entry, $this->swim, [], $old)->assertForbidden();
        $this->get("/race/{$old}")->assertOk()->assertInertia(static fn (Assert $page) => $page
            ->where('race.timing_enabled', false)
            ->has('participants', 0));

        $this->put("/races/{$this->race->id}/race-day-link", ['enabled' => true]);
        $this->post("/races/{$this->race->id}/race-day-link/rotate")->assertSessionHasNoErrors();
        $new = $this->race->fresh()->public_timing_token;

        self::assertNotSame($old, $new);
        self::assertNotNull($this->race->fresh()->public_timing_rotated_at);
        $this->get("/race/{$old}")->assertNotFound();
        $this->tap($entry, $this->swim, [], $new)->assertOk();
    }

    public function testOfficialsCannotControlTheLink(): void
    {
        $official = User::factory()->create(['role' => UserRole::Official]);
        $this->race->staff()->attach($official);

        $this->actingAs($official)->post("/races/{$this->race->id}/race-day-link/rotate")->assertForbidden();
        $this->actingAs($official)->put("/races/{$this->race->id}/race-day-link", ['enabled' => false])->assertForbidden();
    }

    public function testServerTimeEndpointReportsMilliseconds(): void
    {
        $before = (int) floor(microtime(true) * 1000);
        $now = $this->getJson('/time')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('now_ms');
        self::assertGreaterThanOrEqual($before, $now);
        self::assertLessThan($before + 5000, $now);
    }

    public function testRetryingATapDoesNotBroadcastItAgain(): void
    {
        $entry = $this->entry('Retry');
        Event::fake([TimingRecorded::class]);
        $uuid = (string) Str::uuid();

        $this->tap($entry, $this->swim, ['client_uuid' => $uuid])->assertOk();
        $this->tap($entry, $this->swim, ['client_uuid' => $uuid])->assertOk();

        Event::assertDispatchedTimes(TimingRecorded::class, 1);
    }

    public function testTheDatabaseRefusesASecondActiveTimingForTheSameCheckpoint(): void
    {
        $entry = $this->entry('Guard');
        $row = ['race_id' => $this->race->id, 'entry_id' => $entry->id, 'checkpoint_id' => $this->swim->id, 'recorded_at' => now(), 'elapsed_ms' => 1, 'source' => 'online'];
        TimingRecord::create([...$row, 'client_uuid' => (string) Str::uuid(), 'status' => 'voided']);
        TimingRecord::create([...$row, 'client_uuid' => (string) Str::uuid(), 'status' => 'voided']);
        TimingRecord::create([...$row, 'client_uuid' => (string) Str::uuid(), 'status' => 'recorded']);

        $this->expectException(QueryException::class);
        TimingRecord::create([...$row, 'client_uuid' => (string) Str::uuid(), 'status' => 'recorded']);
    }

    public function testResultsShowProvisionalPlacesWhileTheRaceRuns(): void
    {
        $leader = $this->entry('Leader', '1');
        $chaser = $this->entry('Chaser', '2');
        $resting = $this->entry('Resting', '3');
        app(TimingService::class)->correct($this->race, $chaser, $this->swim, $this->admin, 70_000);
        app(TimingService::class)->correct($this->race, $leader, $this->swim, $this->admin, 60_000);

        $rows = collect(app(ResultsService::class)->filtered($this->race->fresh()));

        self::assertSame([$leader->id, $chaser->id, $resting->id], $rows->pluck('id')->all());
        self::assertSame([1, 2, null], $rows->pluck('provisional_place')->all());
        self::assertSame([null, null, null], $rows->pluck('place')->all());

        app(TimingService::class)->correct($this->race, $chaser, $this->finish, $this->admin, 3_000_000);
        $rows = collect(app(ResultsService::class)->filtered($this->race->fresh()));
        self::assertSame($chaser->id, $rows[0]['id']);
        self::assertSame(1, $rows[0]['place']);
        self::assertSame(2, $rows[1]['provisional_place']);
    }

    public function testEntriesSortByNaturalBibOrderWithBiblessEntriesFirst(): void
    {
        foreach (['10', '2', null, '1', '100'] as $bib) {
            $this->entry('Bib'.($bib ?? 'none'), $bib);
        }

        self::assertSame([null, '1', '2', '10', '100'], $this->race->entries()->orderByBib()->pluck('bib_number')->all());
    }

    public function testEntryStatusIsAnEnum(): void
    {
        $entry = $this->entry('Enum');
        $entry->update(['status' => 'dsq']);

        self::assertSame(EntryStatus::Dsq, $entry->fresh()->status);
        self::assertSame('DSQ', $entry->fresh()->status->resultLabel());
    }
}
