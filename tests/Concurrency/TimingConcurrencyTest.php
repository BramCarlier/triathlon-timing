<?php

namespace Tests\Concurrency;

use App\Models\Entry;
use App\Models\Race;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class TimingConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private function contend(bool $sameId): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $race = Race::create(['name' => 'Concurrent', 'slug' => 'concurrent', 'event_date' => '2026-09-22', 'started_at' => now()->subMinute(), 'created_by' => $user->id]);
        $entry = $race->entries()->create(['type' => 'solo', 'bib_number' => '101']);
        $cp = $race->checkpoints()->create(['name' => 'Swim', 'code' => 'SWIM', 'sequence' => 10, 'kind' => 'transition']);
        $uuid = (string) Str::uuid();
        // Hold the entry lock until both child processes are running. They must
        // serialize on the same row after release, as two checkpoint devices do.
        DB::beginTransaction();
        Entry::lockForUpdate()->findOrFail($entry->id);
        $workers = [];
        for ($i = 0; $i < 2; ++$i) {
            $process = new Process([\PHP_BINARY, base_path('tests/Concurrency/record.php'), (string) $race->id, (string) $entry->id, (string) $cp->id, (string) $user->id, $sameId ? $uuid : (string) Str::uuid()], base_path());
            $process->setTimeout(20);
            $process->start();
            $workers[] = $process;
        }
        usleep(300000);
        DB::commit();
        $outputs = [];
        foreach ($workers as $worker) {
            $worker->wait();
            self::assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            $outputs[] = trim($worker->getOutput());
        }
        $this->assertDatabaseCount('timing_records', 1);

        return $outputs;
    }

    public function testConcurrentRetriesReturnTheSameSavedTiming(): void
    {
        $out = $this->contend(true);
        self::assertSame($out[0], $out[1]);
        self::assertStringStartsWith('saved:', $out[0]);
    }

    public function testTwoDistinctTapsCreateOneTimingAndOneConflict(): void
    {
        $out = $this->contend(false);
        self::assertCount(1, array_filter($out, static fn ($s) => 'conflict' === $s));
        self::assertCount(1, array_filter($out, static fn ($s) => str_starts_with($s, 'saved:')));
    }
}
