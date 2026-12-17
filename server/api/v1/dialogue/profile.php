<?php

declare(strict_types=1);

use Synth\Api\V1\LegacyEntry;
use Synth\Lib\LocalAccess;
use Synth\Managers\CharacterManager\ChatProfile;

header('Cache-Control: no-store');
if (!LocalAccess::allowsNativePanel($_SERVER)) {
    synthApiRefuse(403, 'Direct local game request required', 'invalid_origin');
    return;
}
try {
    // A roleplay save carries four texts of up to 4,000 bytes each.
    [$input] = LegacyEntry::readSmallRequest(ChatProfile::TYPES, 20480);
    synthApiSend(200, ['ok' => true] + ChatProfile::handle($input));
} catch (\InvalidArgumentException | \JsonException) {
    synthApiRefuse(400, 'Invalid profile request', 'invalid_request');
} catch (\DomainException) {
    synthApiRefuse(409, 'Refresh the scene and profile', 'profile_conflict');
} catch (\Throwable) {
    synthApiRefuse(503, 'Profile unavailable', 'unavailable');
}
