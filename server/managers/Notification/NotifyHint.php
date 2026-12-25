<?php

declare(strict_types=1);

namespace Synth\Managers\Notification;

/** The closed frames of protocol/v2/schemas/notify-hint.schema.json. They never carry message content: a message is only named by its id. */
final class NotifyHint
{
    public const SCHEMA = 'synth.notify.hint.v1';
    // speech: stored speech changed; location_catalog.sync_requested: the location catalog wants a fresh export from the game;
    // narrator.offer: the Narration page queued a private narrator update for the player to accept or decline;
    // profile.refresh_requested: the NPC editor asked for a dynamic profile update now (CharacterManager/ProfileRefresh);
    // object_npc.settings_changed: the NPC editor changed an object NPC's private or talk_while_carried setting;
    // extensions.settings_changed: an extension was enabled, disabled, or had its settings saved.
    public const TOPICS = [
        'speech',
        'location_catalog.sync_requested',
        'narrator.offer',
        'profile.refresh_requested',
        'object_npc.settings_changed',
        'extensions.settings_changed',
    ];

    public static function welcome(): string
    {
        return json_encode(['schema' => self::SCHEMA, 'type' => 'welcome'], JSON_THROW_ON_ERROR);
    }

    public static function wake(string $topic): string
    {
        if (!in_array($topic, self::TOPICS, true)) {
            throw new \InvalidArgumentException('Unknown wake topic.');
        }
        return json_encode(['schema' => self::SCHEMA, 'type' => 'wake', 'topic' => $topic], JSON_THROW_ON_ERROR);
    }

    /** Tells the client that the queued message with this id is complete and can be fetched with GET /api/v1/messages/<id>. */
    public static function messageAvailable(int $messageId): string
    {
        if ($messageId < 1) {
            throw new \InvalidArgumentException('Unknown message id.');
        }
        return json_encode(['schema' => self::SCHEMA, 'type' => 'message_available', 'message_id' => $messageId], JSON_THROW_ON_ERROR);
    }
}
