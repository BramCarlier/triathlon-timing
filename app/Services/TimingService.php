<?php

namespace App\Services;

use App\Enums\CheckpointKind;
use App\Enums\EntryStatus;
use App\Enums\TimingSource;
use App\Enums\TimingStatus;
use App\Events\TimingRecorded;
use App\Events\TimingVoided;
use App\Exceptions\TimingConflictException;
use App\Models\Checkpoint;
use App\Models\Entry;
use App\Models\Race;
use App\Models\TimingRecord;
use App\Models\User;
use App\Support\RaceBroadcast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TimingService
{
    /** Online taps may carry a device timestamp at most this far from the server clock. */
    public const ONLINE_TOLERANCE_MS = 10_000;

    public function __construct(private readonly RaceClockService $clock)
    {
    }

    /**
     * Record a checkpoint crossing.
     *
     * $data keys: client_uuid, observed_at?, source?, override_warning?, notes?,
     * max_offline_age_ms? (set by trusted callers only, never from request input).
     *
     * Retrying with the same client UUID returns the original record, so devices
     * can resend safely after a lost response.
     */
    public function record(Race $race, Entry $entry, Checkpoint $checkpoint, ?User $operator, array $data): TimingRecord
    {
        if ($entry->race_id !== $race->id || $checkpoint->race_id !== $race->id) {
            abort(404);
        }
        if (!$race->started_at) {
            throw new TimingConflictException(__('The race clock has not started.'));
        }
        if (!$checkpoint->is_active || CheckpointKind::Start === $checkpoint->kind) {
            throw new TimingConflictException(__('This checkpoint cannot record timings.'));
        }

        $source = TimingSource::tryFrom((string) ($data['source'] ?? 'online')) ?? TimingSource::Online;
        $uuid = (string) $data['client_uuid'];
        $created = false;

        $timing = DB::transaction(static function () use ($race, $entry, $checkpoint, $operator, $data, $uuid, $source, &$created) {
            $lockedEntry = Entry::query()->lockForUpdate()->findOrFail($entry->id);

            if ($existing = TimingRecord::where('client_uuid', $uuid)->first()) {
                if ($existing->race_id !== $race->id || $existing->entry_id !== $entry->id || $existing->checkpoint_id !== $checkpoint->id || $existing->operator_id !== $operator?->id) {
                    throw new TimingConflictException(__('This timing request identifier is already in use.'));
                }
                if (TimingStatus::Voided === $existing->status) {
                    throw new TimingConflictException(__('This time registration has been deleted. Record a new time if needed.'));
                }

                return $existing;
            }

            $race = $race->fresh();
            $recoveringOffline = TimingSource::Offline === $source && $lockedEntry->isAutomaticDnf();
            if (!$lockedEntry->isRegistered() && !$recoveringOffline) {
                throw new TimingConflictException(__('This participant is marked :status. Review their status before recording.', ['status' => $lockedEntry->status->resultLabel()]));
            }

            $active = TimingRecord::query()
                ->where('entry_id', $entry->id)
                ->where('checkpoint_id', $checkpoint->id)
                ->where('status', TimingStatus::Recorded->value)
                ->exists()
            ;
            if ($active) {
                throw new TimingConflictException(__('This participant is already recorded at this checkpoint.'));
            }

            $serverNow = CarbonImmutable::now('UTC');
            $observed = !empty($data['observed_at']) ? CarbonImmutable::parse($data['observed_at'])->utc() : $serverNow;
            $started = CarbonImmutable::instance($race->started_at)->utc();
            $finished = $race->finished_at ? CarbonImmutable::instance($race->finished_at)->utc() : null;

            if ($recoveringOffline && (empty($data['observed_at']) || !$finished || $observed->greaterThan($finished))) {
                throw new TimingConflictException(__('The race has already been finished.'));
            }
            if ($observed->greaterThan($serverNow->addSeconds(10)) && TimingSource::Manual !== $source) {
                throw new TimingConflictException(__('The device clock is too far ahead of the server clock.'));
            }
            if (isset($data['max_offline_age_ms']) && TimingSource::Offline === $source
                && $serverNow->diffInMilliseconds($observed, false) < -(int) $data['max_offline_age_ms']) {
                throw new TimingConflictException(__('This saved tap is too old to upload from the race-day link. Ask the Organizer to add it as a correction.'));
            }
            if ($observed->lessThan($started)) {
                throw new TimingConflictException(__('The recorded time is before the race start.'));
            }
            if ($finished && TimingSource::Manual !== $source && $observed->greaterThan($finished->addSeconds(5))) {
                throw new TimingConflictException(__('The race has already been finished.'));
            }
            if (TimingSource::Online === $source && abs($observed->diffInMilliseconds($serverNow, false)) > self::ONLINE_TOLERANCE_MS) {
                $observed = $serverNow;
            }

            $member = $checkpoint->discipline
                ? $lockedEntry->members()->where('discipline', $checkpoint->discipline->value)->first()
                : null;

            if (CheckpointKind::Finish === $checkpoint->kind) {
                $lockedEntry->restoreAfterFinishTiming($operator);
            }

            $created = true;

            return TimingRecord::create([
                'client_uuid' => $uuid,
                'race_id' => $race->id,
                'entry_id' => $entry->id,
                'checkpoint_id' => $checkpoint->id,
                'athlete_id' => $member?->athlete_id,
                'operator_id' => $operator?->id,
                'recorded_at' => $observed,
                'elapsed_ms' => max(0, $observed->getTimestampMs() - $started->getTimestampMs()),
                'source' => $source,
                'status' => TimingStatus::Recorded,
                'warning_acknowledged' => !empty($data['override_warning']),
                'notes' => $data['notes'] ?? null,
            ]);
        });

        if ($created) {
            RaceBroadcast::dispatch(new TimingRecorded($timing));
        }

        return $timing;
    }

    /**
     * Finish the race when every registered entry has a finish time.
     * Returns true when this call finished it.
     */
    public function finishIfComplete(Race $race, TimingRecord $timing, ?User $operator): bool
    {
        $timing->loadMissing('checkpoint');
        if (CheckpointKind::Finish !== $timing->checkpoint->kind) {
            return false;
        }

        $race = $race->fresh();
        if (!$race || $race->finished_at) {
            return false;
        }

        $unfinished = $race->entries()
            ->where('status', EntryStatus::Registered->value)
            ->whereDoesntHave('timings', static fn ($query) => $query
                ->where('status', TimingStatus::Recorded->value)
                ->whereHas('checkpoint', static fn ($checkpoint) => $checkpoint->where('kind', CheckpointKind::Finish->value)))
            ->exists()
        ;

        if ($unfinished) {
            return false;
        }

        $this->clock->finish($race, $operator);

        return true;
    }

    public function correct(Race $race, Entry $entry, Checkpoint $checkpoint, User $operator, int $elapsedMs, ?string $notes = null): TimingRecord
    {
        if ($entry->race_id !== $race->id || $checkpoint->race_id !== $race->id) {
            abort(404);
        }
        if (!$race->started_at || CheckpointKind::Start === $checkpoint->kind) {
            throw new TimingConflictException(__('This checkpoint cannot be corrected.'));
        }

        $voided = null;
        $timing = DB::transaction(static function () use ($race, $entry, $checkpoint, $operator, $elapsedMs, $notes, &$voided) {
            $lockedEntry = Entry::query()->lockForUpdate()->findOrFail($entry->id);
            if (EntryStatus::Dns === $lockedEntry->status) {
                throw ValidationException::withMessages(['entry_id' => __('Change the participant status from DNS before adding a timing.')]);
            }

            $voided = TimingRecord::query()
                ->where('entry_id', $entry->id)
                ->where('checkpoint_id', $checkpoint->id)
                ->where('status', TimingStatus::Recorded->value)
                ->first()
            ;
            if ($voided) {
                $voided->forceFill([
                    'status' => TimingStatus::Voided,
                    'voided_at' => now('UTC'),
                    'voided_by' => $operator->id,
                    'notes' => trim(($voided->notes ? $voided->notes."\n" : '').'Replaced by manual correction.'),
                ])->save();
            }

            $started = CarbonImmutable::instance($race->started_at)->utc();
            $member = $checkpoint->discipline
                ? $lockedEntry->members()->where('discipline', $checkpoint->discipline->value)->first()
                : null;

            if (CheckpointKind::Finish === $checkpoint->kind) {
                $lockedEntry->restoreAfterFinishTiming($operator);
            }

            return TimingRecord::create([
                'client_uuid' => (string) Str::uuid(),
                'race_id' => $race->id,
                'entry_id' => $entry->id,
                'checkpoint_id' => $checkpoint->id,
                'athlete_id' => $member?->athlete_id,
                'operator_id' => $operator->id,
                'recorded_at' => $started->addMilliseconds($elapsedMs),
                'elapsed_ms' => $elapsedMs,
                'source' => TimingSource::Manual,
                'status' => TimingStatus::Recorded,
                'warning_acknowledged' => true,
                'notes' => $notes ?: 'Manual correction',
            ]);
        });

        if ($voided) {
            RaceBroadcast::dispatch(new TimingVoided($voided));
        }
        RaceBroadcast::dispatch(new TimingRecorded($timing));

        return $timing;
    }

    public function void(TimingRecord $timing, ?User $user, ?string $reason = null): TimingRecord
    {
        return DB::transaction(static function () use ($timing, $user, $reason) {
            // Use the same lock as recording, corrections and participant status edits.
            Entry::query()->lockForUpdate()->findOrFail($timing->entry_id);
            $timing = TimingRecord::query()->findOrFail($timing->id);
            if (TimingStatus::Voided === $timing->status) {
                return $timing;
            }

            $timing->forceFill([
                'status' => TimingStatus::Voided,
                'voided_at' => now('UTC'),
                'voided_by' => $user?->id,
                'notes' => trim(($timing->notes ? $timing->notes."\n" : '').($reason ?: 'Voided by operator')),
            ])->save();
            DB::afterCommit(static fn () => RaceBroadcast::dispatch(new TimingVoided($timing)));

            return $timing;
        });
    }

    public function clearForDns(Entry $entry, User $user): void
    {
        DB::transaction(function () use ($entry, $user) {
            $entry = Entry::query()->lockForUpdate()->findOrFail($entry->id);
            foreach ($entry->timings()->where('status', TimingStatus::Recorded->value)->get() as $timing) {
                $this->void($timing, $user, 'Removed because participant was marked DNS.');
            }
        });
    }
}
