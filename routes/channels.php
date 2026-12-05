<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('race.{raceId}', static function ($user, int $raceId) {
    if ($user->isAdmin()) {
        return true;
    }

    if ('athlete' === $user->role->value) {
        return $user->athlete?->memberships()
            ->whereHas('entry', static fn ($query) => $query->where('race_id', $raceId))
            ->exists() ?? false
        ;
    }

    return $user->races()->whereKey($raceId)->exists();
});
