<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Athlete;
use App\Models\EntryChange;
use App\Models\Race;
use App\Models\User;
use App\Services\ResultsService;
use App\Services\TimingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class AthleteEditingTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin);
        $race = Race::create(['name' => 'Bib editing', 'slug' => 'bib-editing', 'event_date' => '2026-09-27', 'created_by' => $admin->id]);
        $athlete = Athlete::create(['first_name' => 'Alex', 'last_name' => '']);
        $entry = $race->entries()->create(['type' => 'solo']);
        foreach (['swim', 'bike', 'run'] as $index => $discipline) {
            $entry->members()->create(['athlete_id' => $athlete->id, 'discipline' => $discipline, 'position' => $index + 1]);
        }

        return [$admin, $race, $entry, $athlete];
    }

    public function testFirstNameOnlyAthleteCanReceiveChangeAndClearABib(): void
    {
        [$admin, $race, $entry, $athlete] = $this->fixture();
        $otherRace = Race::create(['name' => 'Other race', 'slug' => 'other-race', 'event_date' => '2026-10-01', 'created_by' => $admin->id]);
        $otherEntry = $otherRace->entries()->create(['type' => 'solo', 'bib_number' => '007']);
        $otherEntry->members()->create(['athlete_id' => $athlete->id, 'discipline' => 'swim', 'position' => 1]);
        $memberships = $entry->members()->pluck('id')->all();

        foreach (['007', '042', null] as $bib) {
            $this->put("/races/{$race->id}/participants/{$entry->id}", [
                'bib_number' => $bib,
                'status' => 'registered',
                'athletes' => [['id' => $athlete->id, 'first_name' => 'Alex', 'last_name' => '']],
            ])->assertSessionHasNoErrors();
            self::assertSame($bib, $entry->fresh()->bib_number);
            self::assertSame('', $athlete->fresh()->last_name);
        }

        self::assertSame('007', $otherEntry->fresh()->bib_number);
        self::assertSame($memberships, $entry->members()->pluck('id')->all());
        $this->assertDatabaseCount('athletes', 1);
        $this->assertDatabaseCount('entry_changes', 3);
        self::assertSame('007', EntryChange::orderBy('id')->first()->after['entry']['bib_number']);
    }

    public function testBibEditsDuringAndAfterARacePreserveRecordedTimes(): void
    {
        Event::fake();
        [$admin, $race, $entry, $athlete] = $this->fixture();
        $race->update(['started_at' => now()->subHour(), 'status' => 'running']);
        $finish = $race->checkpoints()->create(['name' => 'Finish', 'code' => 'FINISH', 'kind' => 'finish', 'sequence' => 30]);
        app(TimingService::class)->correct($race, $entry, $finish, $admin, 120000);
        $timings = $entry->timings()->get()->toArray();

        foreach ([false, true] as $finished) {
            $race->update(['finished_at' => $finished ? now() : null, 'status' => $finished ? 'finished' : 'running']);
            $bib = $finished ? '042' : '007';
            $this->put("/races/{$race->id}/participants/{$entry->id}", [
                'bib_number' => $bib, 'status' => 'registered',
                'athletes' => [['id' => $athlete->id, 'first_name' => 'Ignored']],
            ])->assertSessionHasNoErrors();
            self::assertSame($bib, $entry->fresh()->bib_number);
            self::assertSame('Alex', $athlete->fresh()->first_name);
            self::assertSame($timings, $entry->timings()->get()->toArray());
            $result = app(ResultsService::class)->rows($race)[0];
            self::assertSame($bib, $result['bib_number']);
            self::assertSame(120000, $result['total_ms']);
        }

        $change = EntryChange::latest('id')->first();
        self::assertSame('007', $change->before['entry']['bib_number']);
        self::assertSame('042', $change->after['entry']['bib_number']);
        self::assertSame('Participant details updated', $change->reason);
        self::assertSame($admin->id, $change->user_id);
    }

    public function testDuplicateBibsAreRejectedBeforeAndAfterStart(): void
    {
        [, $race, $entry, $athlete] = $this->fixture();
        $race->entries()->create(['type' => 'solo', 'bib_number' => '007']);
        foreach ([false, true] as $started) {
            $race->update(['started_at' => $started ? now() : null]);
            $this->put("/races/{$race->id}/participants/{$entry->id}", [
                'bib_number' => '007', 'status' => 'registered', 'reason' => 'Assign bib',
                'athletes' => [$athlete->only(['id', 'first_name', 'last_name'])],
            ])->assertSessionHasErrors('bib_number');
            self::assertNull($entry->fresh()->bib_number);
        }
        $this->assertDatabaseCount('entry_changes', 0);
    }

    public function testStatusOnlyCorrectionKeepsTheExistingBib(): void
    {
        [, $race, $entry] = $this->fixture();
        $race->update(['started_at' => now()]);
        $entry->update(['bib_number' => '007']);
        $this->put("/races/{$race->id}/participants/{$entry->id}", [
            'status' => 'dnf', 'reason' => 'Withdrew during bike',
        ])->assertSessionHasNoErrors();
        self::assertSame('007', $entry->fresh()->bib_number);
        self::assertSame('dnf', $entry->fresh()->status->value);
    }

    public function testAnEntryCannotBeEditedThroughAnotherRace(): void
    {
        [$admin, $race, $entry] = $this->fixture();
        $otherRace = Race::create(['name' => 'Other race', 'slug' => 'other-race', 'event_date' => '2026-10-01', 'created_by' => $admin->id]);
        $this->put("/races/{$otherRace->id}/participants/{$entry->id}", [
            'bib_number' => '007', 'status' => 'registered', 'reason' => 'Assign bib',
        ])->assertNotFound();
        self::assertNull($entry->fresh()->bib_number);
    }
}
