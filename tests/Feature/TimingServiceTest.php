<?php

namespace Tests\Feature;

use App\Enums\CheckpointKind;
use App\Enums\Discipline;
use App\Enums\EntryType;
use App\Enums\RaceStatus;
use App\Enums\UserRole;
use App\Exceptions\TimingConflictException;
use App\Models\Athlete;
use App\Models\CheckpointAssignment;
use App\Models\Entry;
use App\Models\Race;
use App\Models\User;
use App\Services\ResultsService;
use App\Services\TimingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class TimingServiceTest extends TestCase
{
    use RefreshDatabase;

    private function setupRace(): array
    {
        Event::fake();
        $operator = User::factory()->create(['role' => UserRole::Official]);
        $race = Race::create(['name' => 'Test', 'slug' => 'test', 'event_date' => '2026-10-01', 'timezone' => 'Europe/Brussels', 'status' => RaceStatus::Running, 'started_at' => now()->subHour(), 'created_by' => $operator->id]);
        $operator->races()->attach($race);
        $race->checkpoints()->create(['name' => 'Start', 'code' => 'START', 'sequence' => 0, 'kind' => CheckpointKind::Start, 'is_required' => true]);
        $swim = $race->checkpoints()->create(['name' => 'Swim Finish', 'code' => 'SWIM', 'sequence' => 10, 'kind' => CheckpointKind::Transition, 'discipline' => Discipline::Swim, 'is_required' => true]);
        $bike = $race->checkpoints()->create(['name' => 'Bike Finish', 'code' => 'BIKE', 'sequence' => 20, 'kind' => CheckpointKind::Transition, 'discipline' => Discipline::Bike, 'is_required' => true]);
        $athlete = Athlete::create(['first_name' => 'Jane', 'last_name' => 'Doe']);
        $entry = Entry::create(['race_id' => $race->id, 'bib_number' => '101', 'type' => EntryType::Solo]);
        foreach ([Discipline::Swim, Discipline::Bike, Discipline::Run] as $i => $discipline) {
            $entry->members()->create(['athlete_id' => $athlete->id, 'discipline' => $discipline, 'position' => $i + 1]);
        }

        return compact('operator', 'race', 'swim', 'bike', 'entry', 'athlete');
    }

    #[DataProvider('provideLater_checkpoint_records_immediately_and_skipped_checkpoint_stays_blankCases')]
    public function testLaterCheckpointRecordsImmediatelyAndSkippedCheckpointStaysBlank(string $source): void
    {
        $data = $this->setupRace();
        CheckpointAssignment::create(['race_id' => $data['race']->id, 'checkpoint_id' => $data['bike']->id, 'user_id' => $data['operator']->id]);
        $response = $this->actingAs($data['operator'])->postJson('/races/'.$data['race']->id.'/timings', [
            'operator_id' => $data['operator']->id,
            'entry_id' => $data['entry']->id,
            'checkpoint_id' => $data['bike']->id,
            'client_uuid' => (string) Str::uuid(),
            'source' => $source,
            'observed_at' => now()->subSeconds(5)->toISOString(),
        ])->assertOk()->assertJsonMissingPath('warning');
        $this->assertDatabaseCount('timing_records', 1);
        $this->assertDatabaseMissing('timing_records', ['checkpoint_id' => $data['swim']->id]);
        foreach ([app(ResultsService::class)->rows($data['race']), app(ResultsService::class)->live($data['race'])] as $rows) {
            $splits = collect($rows[0]['splits'])->keyBy('checkpoint_id');
            self::assertNull($splits[$data['swim']->id]['elapsed_ms']);
            self::assertNull($splits[$data['swim']->id]['split_ms']);
            self::assertSame($response->json('timing.elapsed_ms'), $splits[$data['bike']->id]['elapsed_ms']);
        }
    }

    public static function provideLater_checkpoint_records_immediately_and_skipped_checkpoint_stays_blankCases(): iterable
    {
        return [['online'], ['offline']];
    }

    public function testRecordIsIdempotentByClientUuidAndAttributesLegAthlete(): void
    {
        $data = $this->setupRace();
        $uuid = (string) Str::uuid();
        $first = app(TimingService::class)->record($data['race'], $data['entry'], $data['swim'], $data['operator'], ['client_uuid' => $uuid, 'source' => 'online', 'observed_at' => now()->toISOString()]);
        $second = app(TimingService::class)->record($data['race'], $data['entry'], $data['swim'], $data['operator'], ['client_uuid' => $uuid, 'source' => 'online', 'observed_at' => now()->toISOString()]);
        self::assertSame($first->id, $second->id);
        self::assertSame($data['athlete']->id, $first->athlete_id);
    }

    public function testSameCheckpointCannotBeRecordedTwiceWithDifferentUuid(): void
    {
        $data = $this->setupRace();
        app(TimingService::class)->record($data['race'], $data['entry'], $data['swim'], $data['operator'], ['client_uuid' => (string) Str::uuid(), 'source' => 'online', 'observed_at' => now()->toISOString()]);
        $this->expectException(TimingConflictException::class);
        app(TimingService::class)->record($data['race'], $data['entry'], $data['swim'], $data['operator'], ['client_uuid' => (string) Str::uuid(), 'source' => 'online', 'observed_at' => now()->toISOString()]);
    }

    public function testManualCorrectionVoidsPreviousTimingAndKeepsAuditHistory(): void
    {
        $data = $this->setupRace();
        $service = app(TimingService::class);
        $original = $service->record($data['race'], $data['entry'], $data['swim'], $data['operator'], [
            'client_uuid' => (string) Str::uuid(),
            'source' => 'online',
            'observed_at' => now()->toISOString(),
        ]);

        $replacement = $service->correct(
            $data['race'],
            $data['entry'],
            $data['swim'],
            $data['operator'],
            1_500_123,
            'Race director verified backup stopwatch.'
        );

        self::assertSame('voided', $original->fresh()->status->value);
        self::assertSame('recorded', $replacement->status->value);
        self::assertSame('manual', $replacement->source->value);
        self::assertSame(1_500_123, $replacement->elapsed_ms);
        $this->assertDatabaseCount('timing_records', 2);
    }

    public function testOfflineTimingCapturedBeforeFinishCanSyncAfterRaceIsFinished(): void
    {
        $data = $this->setupRace();
        $capturedAt = now()->subSeconds(10);
        $data['race']->forceFill([
            'status' => RaceStatus::Finished,
            'finished_at' => now()->subSeconds(5),
        ])->save();

        $timing = app(TimingService::class)->record($data['race'], $data['entry'], $data['swim'], $data['operator'], [
            'client_uuid' => (string) Str::uuid(),
            'source' => 'offline',
            'observed_at' => $capturedAt->toISOString(),
        ]);

        self::assertSame('offline', $timing->source->value);
        self::assertSame('recorded', $timing->status->value);
    }

    public function testARequestIdentifierCannotBeReusedForAnotherParticipant(): void
    {
        $data = $this->setupRace();
        $uuid = (string) Str::uuid();
        app(TimingService::class)->record($data['race'], $data['entry'], $data['swim'], $data['operator'], ['client_uuid' => $uuid, 'source' => 'online']);
        $other = Entry::create(['race_id' => $data['race']->id, 'bib_number' => '102', 'type' => EntryType::Solo]);
        $this->expectException(TimingConflictException::class);
        app(TimingService::class)->record($data['race'], $other, $data['swim'], $data['operator'], ['client_uuid' => $uuid, 'source' => 'online']);
    }

    public function testDisabledRequiredCheckpointsDoNotBlockProgression(): void
    {
        $data = $this->setupRace();
        $data['swim']->update(['is_active' => false]);
        $timing = app(TimingService::class)->record($data['race'], $data['entry'], $data['bike'], $data['operator'], ['client_uuid' => (string) Str::uuid(), 'source' => 'online']);
        self::assertSame($data['bike']->id, $timing->checkpoint_id);
    }

    public function testStationRequestsCannotBypassClockChecksWithManualSource(): void
    {
        $data = $this->setupRace();
        $this->actingAs($data['operator'])->postJson('/races/'.$data['race']->id.'/timings', [
            'entry_id' => $data['entry']->id, 'checkpoint_id' => $data['swim']->id,
            'client_uuid' => (string) Str::uuid(), 'source' => 'manual',
        ])->assertUnprocessable()->assertJsonValidationErrors('source');
    }
}
