<?php

namespace App\Services;

use App\Enums\CheckpointKind;
use App\Enums\EntryStatus;
use App\Enums\TimingSource;
use App\Enums\TimingStatus;
use App\Models\Checkpoint;
use App\Models\Entry;
use App\Models\Race;
use App\Models\TimingRecord;
use App\Support\ResultsCache;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class ResultsService
{
    /**
     * Final results for the selected group. Finishers get competition places
     * (equal totals share a place: 1, 1, 3). While the race runs, the remaining
     * registered entries are ordered by course progress and get a provisional place.
     */
    public function filtered(Race $race, array $filters = []): array
    {
        $running = $race->started_at && !$race->finished_at;

        $rows = collect($this->rows($race))->filter(static fn ($row) => (empty($filters['type']) || $row['type'] === $filters['type'])
            && (empty($filters['category']) || $row['category'] === $filters['category'])
            && (empty($filters['status']) || $row['result_status'] === $filters['status'])
        );

        if ($running) {
            $rows = $rows->sort(fn ($a, $b) => ($this->progressKey($a) <=> $this->progressKey($b)) ?: ($a['id'] <=> $b['id']));
        }
        $rows = $rows->values()->all();

        $previous = null;
        $place = null;
        $leader = null;
        $previousProgress = null;
        $provisional = null;
        foreach ($rows as $index => &$row) {
            $row['provisional_place'] = null;
            if ($row['finished']) {
                $leader ??= $row['total_ms'];
                $row['gap_ms'] = $row['total_ms'] - $leader;
                if ($row['total_ms'] !== $previous) {
                    $place = $index + 1;
                }
                $row['place'] = $place;
                $previous = $row['total_ms'];

                continue;
            }

            $row['place'] = null;
            $row['gap_ms'] = null;
            if ($running && $row['status'] === EntryStatus::Registered->value && null !== $this->latestIndex($row)) {
                $key = $this->progressKey($row);
                if ($key !== $previousProgress) {
                    $provisional = $index + 1;
                }
                $row['provisional_place'] = $provisional;
                $previousProgress = $key;
            }
        }
        unset($row);

        return $this->withCheckpointPlaces($rows);
    }

    /** Provisional places use course progress first, then elapsed time at that checkpoint. */
    public function live(Race $race): array
    {
        return Cache::remember(ResultsCache::key($race, 'live'), now()->addMinutes(10), function () use ($race) {
            $rows = collect($this->rows($race, activeOnly: true))->map(function ($row) use ($race) {
                $latestIndex = $this->latestIndex($row);
                $latest = null !== $latestIndex ? $row['splits'][$latestIndex] : null;
                $row['latest_checkpoint'] = $latest['checkpoint'] ?? null;
                $row['latest_elapsed_ms'] = $latest['elapsed_ms'] ?? null;
                $row['place'] = null;
                $row['result_status'] = $row['status'] !== EntryStatus::Registered->value
                    ? strtoupper($row['status'])
                    : ($row['finished'] ? 'FINISHED' : ($race->started_at ? 'IN PROGRESS' : 'Awaiting start'));
                $row['_rankable'] = $row['status'] === EntryStatus::Registered->value && null !== $latest;
                $row['_sort'] = $this->progressKey($row);

                return $row;
            })->sort(static fn ($a, $b) => ($a['_sort'] <=> $b['_sort']) ?: ($a['id'] <=> $b['id']))->values();

            $previous = null;
            $place = null;

            return $this->withCheckpointPlaces($rows->map(static function ($row, $index) use (&$previous, &$place) {
                if ($row['_rankable']) {
                    if ($row['_sort'] !== $previous) {
                        $place = $index + 1;
                    }
                    $row['place'] = $place;
                    $previous = $row['_sort'];
                }
                unset($row['_rankable'], $row['_sort']);

                return $row;
            })->all());
        });
    }

    public function rows(Race $race, bool $activeOnly = false): array
    {
        $checkpoints = $race->checkpoints()
            ->where('kind', '!=', CheckpointKind::Start->value)
            ->when($activeOnly, static fn ($q) => $q->where('is_active', true))
            ->get()
        ;

        $entries = $race->entries()->with([
            'members.athlete',
            'timings' => static fn ($q) => $q->where('status', TimingStatus::Recorded->value)
                ->when($activeOnly, static fn ($q) => $q->whereHas('checkpoint', static fn ($q) => $q->where('is_active', true)))
                ->with('checkpoint'),
        ])->get();

        return $entries->map(static function ($entry) use ($checkpoints) {
            $byCheckpoint = $entry->timings->keyBy('checkpoint_id');
            $previous = 0;
            $splits = [];
            foreach ($checkpoints as $checkpoint) {
                $timing = $byCheckpoint->get($checkpoint->id);
                if (!$timing) {
                    $splits[] = ['checkpoint_id' => $checkpoint->id, 'checkpoint' => $checkpoint->name, 'elapsed_ms' => null, 'split_ms' => null];

                    continue;
                }
                $splits[] = ['checkpoint_id' => $checkpoint->id, 'checkpoint' => $checkpoint->name, 'elapsed_ms' => $timing->elapsed_ms, 'split_ms' => $timing->elapsed_ms - $previous];
                $previous = $timing->elapsed_ms;
            }

            $finish = $entry->timings
                ->filter(static fn ($t) => CheckpointKind::Finish === $t->checkpoint?->kind)
                ->sortByDesc('elapsed_ms')
                ->first()
            ;
            $registered = EntryStatus::Registered === $entry->status;

            return [
                'id' => $entry->id,
                'status' => $entry->status->value,
                'result_status' => !$registered ? $entry->status->resultLabel() : ($finish ? 'FINISHED' : 'IN PROGRESS'),
                'bib_number' => $entry->bib_number,
                'type' => $entry->type->value,
                'name' => $entry->displayName(),
                'category' => $entry->category,
                'members' => $entry->members->map(static fn ($member) => ['discipline' => $member->discipline->value, 'name' => $member->athlete->full_name])->values()->all(),
                'splits' => $splits,
                'total_ms' => $finish?->elapsed_ms,
                'finished' => (bool) $finish && $registered,
            ];
        })->sortBy(static fn ($row) => $row['finished'] ? ($row['total_ms'] ?? \PHP_INT_MAX) : \PHP_INT_MAX)->values()->all();
    }

    /** Organizer-only review; independent of public result filters and rankings. */
    public function publicationReview(Race $race): array
    {
        $checkpoints = Checkpoint::query()
            ->where('race_id', $race->id)
            ->where('is_active', true)
            ->where('kind', '!=', CheckpointKind::Start->value)
            ->orderBy('sequence')
            ->get()
        ;
        $entries = Entry::query()->where('race_id', $race->id)->orderBy('id')->with(['members.athlete', 'timings'])->get();

        return $entries->map(static function (Entry $entry) use ($checkpoints) {
            /** @var Collection<int, TimingRecord> $timings */
            $timings = $entry->timings;
            $active = $timings->filter(static fn (TimingRecord $timing) => $timing->getRawOriginal('status') === TimingStatus::Recorded->value)->keyBy('checkpoint_id');
            $finished = $checkpoints->contains(static fn (Checkpoint $checkpoint) => $checkpoint->getRawOriginal('kind') === CheckpointKind::Finish->value
                && $active->has($checkpoint->id));
            $missing = [];
            $outOfOrder = [];
            $previous = null;
            foreach ($checkpoints as $checkpoint) {
                $timing = $active->get($checkpoint->id);
                if (!$timing) {
                    if ($finished && $entry->isRegistered() && $checkpoint->is_required && $checkpoint->getRawOriginal('kind') !== CheckpointKind::Finish->value) {
                        $missing[] = $checkpoint->name;
                    }

                    continue;
                }

                if (null !== $previous && $timing->elapsed_ms < $previous) {
                    $outOfOrder[] = $checkpoint->name;
                }
                $previous = max($previous ?? 0, $timing->elapsed_ms);
            }

            $corrections = $timings->filter(static fn (TimingRecord $timing) => $timing->getRawOriginal('source') === TimingSource::Manual->value
                || $timing->getRawOriginal('status') === TimingStatus::Voided->value)->count();

            return [
                'entry_id' => $entry->id,
                'bib' => $entry->bib_number,
                'name' => $entry->displayName(),
                'automatic_dnf' => $entry->isAutomaticDnf(),
                'missing' => $missing,
                'out_of_order' => $outOfOrder,
                'corrections' => $corrections,
            ];
        })->filter(static fn ($row) => $row['automatic_dnf'] || $row['missing'] || $row['out_of_order'] || $row['corrections'])
            ->values()
            ->all()
        ;
    }

    private function latestIndex(array $row): ?int
    {
        $latest = null;
        foreach ($row['splits'] as $index => $split) {
            if (null !== $split['elapsed_ms']) {
                $latest = $index;
            }
        }

        return $latest;
    }

    /** Sort key: finished first by total, then furthest checkpoint, then fastest there. */
    private function progressKey(array $row): array
    {
        $latestIndex = $this->latestIndex($row);
        $latestElapsed = null !== $latestIndex ? $row['splits'][$latestIndex]['elapsed_ms'] : null;

        return [
            $row['status'] !== EntryStatus::Registered->value ? 3 : ($row['finished'] ? 0 : (null !== $latestIndex ? 1 : 2)),
            $row['finished'] ? 0 : -($latestIndex ?? -1),
            $row['finished'] ? $row['total_ms'] : ($latestElapsed ?? \PHP_INT_MAX),
        ];
    }

    /** Rank each checkpoint independently within the displayed result group. */
    private function withCheckpointPlaces(array $rows): array
    {
        $times = [];
        foreach ($rows as $row) {
            if ($row['status'] !== EntryStatus::Registered->value) {
                continue;
            }
            foreach ($row['splits'] as $split) {
                if (null !== $split['elapsed_ms']) {
                    $times[$split['checkpoint_id']][$row['id']] = $split['elapsed_ms'];
                }
            }
        }

        $places = [];
        foreach ($times as $checkpointId => $checkpointTimes) {
            asort($checkpointTimes, \SORT_NUMERIC);
            $position = 0;
            $previous = null;
            $place = null;
            foreach ($checkpointTimes as $entryId => $elapsedMs) {
                ++$position;
                if ($elapsedMs !== $previous) {
                    $place = $position;
                }
                $places[$checkpointId][$entryId] = $place;
                $previous = $elapsedMs;
            }
        }

        foreach ($rows as &$row) {
            foreach ($row['splits'] as &$split) {
                $split['place'] = $places[$split['checkpoint_id']][$row['id']] ?? null;
            }
            unset($split);
        }
        unset($row);

        return $rows;
    }
}
