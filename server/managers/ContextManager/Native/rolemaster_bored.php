<?php

function synthRolemasterBoredActorKey(string $actorName): string
{
    return function_exists('mb_strtolower')
        ? mb_strtolower($actorName, 'UTF-8')
        : strtolower($actorName);
}

function synthRolemasterBoredActorManuallyDeactivated(mixed $actor): bool
{
    if (!is_array($actor)) {
        return false;
    }
    if (($actor['active'] ?? null) === false || ($actor['manual_off'] ?? null) === true) {
        return true;
    }
    $activation = $actor['activation'] ?? null;
    if (is_array($activation) && ($activation['active'] ?? null) === false && ($activation['reason'] ?? null) === 'manual_off') {
        return true;
    }
    $metadata = $actor['metadata'] ?? null;
    if (is_string($metadata)) {
        $metadata = json_decode($metadata, true);
    }
    if (is_array($metadata)) {
        $metaActivation = $metadata['activation'] ?? null;
        if (is_array($metaActivation) && ($metaActivation['active'] ?? null) === false && ($metaActivation['reason'] ?? null) === 'manual_off') {
            return true;
        }
    }

    return false;
}

function synthRolemasterBoredExcludedActorKeys(?string $playthroughId = null): array
{
    $playthroughId = $playthroughId !== null ? trim($playthroughId) : '';
    if ($playthroughId === '' || !class_exists(\Synth\Bootstrap::class) || !\Synth\Bootstrap::has('db')
        || !class_exists(\Synth\Core\DbManager\Dao\ActorActivationDao::class)) {
        return [];
    }
    try {
        $names = \Synth\Core\DbManager\Dao\ActorActivationDao::current(\Synth\Bootstrap::db())->deactivatedNpcNames($playthroughId);
        $excluded = [];
        foreach ($names as $name) {
            $trimmed = trim($name);
            if ($trimmed !== '') {
                $excluded[synthRolemasterBoredActorKey($trimmed)] = true;
            }
        }

        return $excluded;
    } catch (\Throwable) {
        return [];
    }
}

// Normalize the plugin's spatial actor snapshot into a canonical lookup map, excluding manually deactivated NPCs.
function synthRolemasterBoredActorMap(array $actors, string $playerName = '', string $seedActor = '', ?array $excludedActors = null, ?string $playthroughId = null): array
{
    $excluded = [];
    if ($excludedActors === null) {
        $resolvedPlaythrough = $playthroughId !== null ? trim($playthroughId) : '';
        if ($resolvedPlaythrough === '' && class_exists(\Synth\Bootstrap::class)) {
            $requestEvent = \Synth\Bootstrap::requestEvent()['json'] ?? null;
            if (is_array($requestEvent)) {
                $candidate = trim(strval($requestEvent['payload']['playthrough_id']
                    ?? $requestEvent['payload']['actor']['playthrough_id']
                    ?? ''));
                if ($candidate !== '') {
                    $resolvedPlaythrough = $candidate;
                }
            }
        }
        $excluded = synthRolemasterBoredExcludedActorKeys($resolvedPlaythrough !== '' ? $resolvedPlaythrough : null);
    } else {
        foreach ($excludedActors as $name) {
            $trimmed = trim((string)$name);
            if ($trimmed !== '') {
                $excluded[synthRolemasterBoredActorKey($trimmed)] = true;
            }
        }
    }

    $actorMap = [];
    foreach ($actors as $actor) {
        if (synthRolemasterBoredActorManuallyDeactivated($actor)) {
            $blockedName = trim((string)($actor['name'] ?? ''));
            if ($blockedName !== '') {
                $excluded[synthRolemasterBoredActorKey($blockedName)] = true;
            }
            continue;
        }
        $actorName = is_array($actor) ? ($actor['name'] ?? '') : $actor;
        $actorName = trim((string)$actorName);
        if ($actorName === '' || ($playerName !== '' && strcasecmp($actorName, $playerName) === 0)) {
            continue;
        }
        $key = synthRolemasterBoredActorKey($actorName);
        if (isset($excluded[$key])) {
            continue;
        }
        $actorMap[$key] = $actorName;
    }

    $seedActor = trim($seedActor);
    if ($seedActor !== '' && ($playerName === '' || strcasecmp($seedActor, $playerName) !== 0)) {
        $seedKey = synthRolemasterBoredActorKey($seedActor);
        if (!isset($excluded[$seedKey])) {
            $actorMap[$seedKey] = $seedActor;
        }
    }

    return $actorMap;
}

function synthRolemasterBoredCanonicalActor(string $actorName, array $actorMap): ?string
{
    $actorName = trim($actorName);
    if ($actorName === '') {
        return null;
    }

    return $actorMap[synthRolemasterBoredActorKey($actorName)] ?? null;
}

function synthRolemasterFilterBoredInstructions(array $instructions, array $actorMap, string $seedActor): array
{
    $valid = [];
    $seedInstruction = null;

    foreach ($instructions as $instruction) {
        if (!is_array($instruction)) {
            continue;
        }

        $canonicalActor = synthRolemasterBoredCanonicalActor(
            (string)($instruction['character'] ?? ''),
            $actorMap
        );
        if ($canonicalActor === null) {
            continue;
        }

        $instruction['character'] = $canonicalActor;
        if ($seedActor !== '' && strcasecmp($canonicalActor, $seedActor) === 0) {
            $seedInstruction = $instruction;
        } else {
            $valid[] = $instruction;
        }
    }

    if ($seedActor !== '' && $seedInstruction === null) {
        return [];
    }

    if ($seedInstruction !== null) {
        array_unshift($valid, $seedInstruction);
    }

    return $valid;
}

function synthRolemasterBoredListenerRequirement(string $target, array $actorMap): string
{
    $canonicalTarget = synthRolemasterBoredCanonicalActor($target, $actorMap);
    return $canonicalTarget === null ? '' : " The dialogue listener must be {$canonicalTarget}.";
}
