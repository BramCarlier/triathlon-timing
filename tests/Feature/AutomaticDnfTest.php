<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\RaceFinished;
use App\Events\TimingRecorded;
use App\Events\TimingVoided;
use App\Exceptions\TimingConflictException;
use App\Models\EntryChange;
use App\Models\Race;
use App\Models\User;
use App\Services\RaceClockService;
use App\Services\ResultsService;
use App\Services\TimingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class AutomaticDnfTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Event::fake([RaceFinished::class, TimingRecorded::class, TimingVoided::class]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $race = Race::create(['name' => 'Automatic DNF', 'slug' => 'automatic-dnf', 'event_date' => '2026-09-27', 'status' => 'running', 'started_at' => now()->subHour(), 'created_by' => $admin->id]);
        $swim = $race->checkpoints()->create(['name' => 'Swim', 'code' => 'SWIM', 'kind' => 'transition', 'sequence' => 10]);
        $finish = $race->checkpoints()->create(['name' => 'Finish', 'code' => 'FINISH', 'kind' => 'finish', 'sequence' => 20]);
        $entry = $race->entries()->create(['type' => 'solo', 'metadata' => ['custom' => 'preserved']]);

        return compact('admin', 'race', 'swim', 'finish', 'entry');
    }

    public function testFinishingMarksOnlyCompetingEntriesWithoutAnActiveFinishAndKeepsTheirTimes(): void
    {
        extract($this->fixture());
        $service = app(TimingService::class);
        $swimTime = $service->correct($race, $entry, $swim, $admin, 10000);
        $finisher = $race->entries()->create(['type' => 'relay', 'team_name' => 'Finished trio']);
        $service->correct($race, $finisher, $finish, $admin, 20000);
        $untimed = $race->entries()->create(['type' => 'solo']);
        $voided = $race->entries()->create(['type' => 'solo']);
        $oldFinish = $service->correct($race, $voided, $finish, $admin, 21000);
        $service->void($oldFinish, $admin);
        $excluded = [];
        foreach (['dns', 'dnf', 'dsq'] as $status) {
            $excluded[$status] = $race->entries()->create(['type' => 'solo', 'status' => $status]);
        }
        $otherRace = Race::create(['name' => 'Other', 'slug' => 'other', 'event_date' => '2026-09-28', 'created_by' => $admin->id]);
        $otherEntry = $otherRace->entries()->create(['type' => 'solo']);

        $this->actingAs($admin)->post("/races/{$race->id}/finish")->assertSessionHasNoErrors();
        foreach ([$entry, $untimed, $voided] as $unfinished) {
            self::assertTrue($unfinished->fresh()->isAutomaticDnf());
            $this->assertDatabaseHas('entry_changes', ['entry_id' => $unfinished->id, 'user_id' => $admin->id, 'reason' => 'Marked DNF automatically: race finished without a finish time.']);
        }
        self::assertSame('preserved', $entry->fresh()->metadata['custom']);
        self::assertSame('registered', $finisher->fresh()->status->value);
        foreach ($excluded as $status => $unchanged) {
            self::assertSame($status, $unchanged->fresh()->status->value);
            self::assertFalse($unchanged->fresh()->isAutomaticDnf());
        }
        self::assertSame('registered', $otherEntry->fresh()->status->value);
        self::assertSame('recorded', $swimTime->fresh()->status->value);
        $row = collect(app(ResultsService::class)->filtered($race->fresh()))->firstWhere('id', $entry->id);
        self::assertSame('DNF', $row['result_status']);
        self::assertSame(10000, $row['splits'][0]['elapsed_ms']);
        self::assertNull($row['total_ms']);
        $finishedAt = $race->fresh()->finished_at;
        self::assertNotNull($finishedAt);
        $this->post("/races/{$race->id}/finish")->assertSessionHasNoErrors();
        self::assertSame(3, EntryChange::count());
        self::assertSame($finishedAt->format('U.u'), $race->fresh()->finished_at?->format('U.u'));
    }

    public function testAFinishCapturedOfflineBeforeClosingRestoresOnlyAutomaticDnf(): void
    {
        extract($this->fixture());
        $capturedAt = now()->subSeconds(2);
        app(RaceClockService::class)->finish($race, $admin);
        $finishedAt = $race->fresh()->finished_at;
        self::assertNotNull($finishedAt);
        $this->travel(10)->seconds();
        $timing = app(TimingService::class)->record($race, $entry, $finish, $admin, [
            'client_uuid' => (string) Str::uuid(), 'source' => 'offline', 'observed_at' => $capturedAt->toISOString(),
        ]);
        self::assertSame('recorded', $timing->status->value);
        self::assertSame('registered', $entry->fresh()->status->value);
        self::assertArrayNotHasKey('automatic_dnf', $entry->fresh()->metadata);
        self::assertSame('FINISHED', app(ResultsService::class)->filtered($race->fresh())[0]['result_status']);
        self::assertSame($finishedAt->format('U.u'), $race->fresh()->finished_at?->format('U.u'));
        self::assertSame(2, EntryChange::count());
    }

    public function testLateOfflineSplitKeepsDnfAndAPostFinishObservationIsRejected(): void
    {
        extract($this->fixture());
        $capturedAt = now()->subSeconds(2);
        app(RaceClockService::class)->finish($race, $admin);
        $this->travel(10)->seconds();
        app(TimingService::class)->record($race, $entry, $swim, $admin, ['client_uuid' => (string) Str::uuid(), 'source' => 'offline', 'observed_at' => $capturedAt->toISOString()]);
        self::assertTrue($entry->fresh()->isAutomaticDnf());
        $this->expectException(TimingConflictException::class);
        app(TimingService::class)->record($race, $entry, $finish, $admin, ['client_uuid' => (string) Str::uuid(), 'source' => 'offline', 'observed_at' => now()->toISOString()]);
    }

    public function testFinishCorrectionRestoresAutomaticDnfButPreservesExplicitDnf(): void
    {
        extract($this->fixture());
        $manualDnf = $race->entries()->create(['type' => 'solo', 'status' => 'dnf']);
        app(RaceClockService::class)->finish($race, $admin);
        app(TimingService::class)->correct($race, $entry, $finish, $admin, 20000);
        app(TimingService::class)->correct($race, $manualDnf, $finish, $admin, 21000);
        self::assertSame('registered', $entry->fresh()->status->value);
        self::assertSame('dnf', $manualDnf->fresh()->status->value);
    }

    public function testExplicitStatusChangesCancelAutomaticRecovery(): void
    {
        extract($this->fixture());
        $capturedAt = now()->subSeconds(2);
        app(RaceClockService::class)->finish($race, $admin);
        $this->actingAs($admin)->put("/races/{$race->id}/participants/{$entry->id}", ['status' => 'registered'])->assertSessionHasNoErrors();
        $this->put("/races/{$race->id}/participants/{$entry->id}", ['status' => 'dnf'])->assertSessionHasNoErrors();
        self::assertFalse($entry->fresh()->isAutomaticDnf());
        $this->expectException(TimingConflictException::class);
        app(TimingService::class)->record($race, $entry, $finish, $admin, ['client_uuid' => (string) Str::uuid(), 'source' => 'offline', 'observed_at' => $capturedAt->toISOString()]);
    }
}
