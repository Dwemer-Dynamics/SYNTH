<?php

/**
 * Lists the entities the edit API exposes, under the names its routes use.
 *
 * Only entities listed here can be reached through /api/v1/edit. Each entry says which mapped class holds the data,
 * whether records can be changed, which columns are never returned, which only the server sets, and which point at a
 * record of another entity, so a UI can offer a choice instead of a raw ID.
 *
 * Two entities are not generic and are listed in SPECIAL instead: `config` (ConfigManager settings, served as before
 * by api/v1/editing/index.php) and `api-badge` (API keys through ApiBadgeDao, the shared dwemer key store and the
 * SYNTH-only core_api_badge table; see ApiBadgeEditor).
 *
 * Not in SYNTH yet (no table): book, save-point and server. Reply ratings (core_reply_rating) have their own guarded
 * route, edit/reply-ratings (managers/DialogueManager/ReplyReview).
 *
 * Left out on purpose (internal records, never registered): protocol events, runtime sessions, contexts and
 * activations, request executions and dialogue routes, narrator state and transcripts, rechat chains, social task
 * claims, worker jobs, memory batch/summary/control internals, diary and middle-term inputs/results, relationship
 * evaluations, queues and revisions, actor identities and runtime actors, audit and log tables, speech, media and
 * visual results, character generation jobs, catalog versions, config settings and presets (config is its own
 * entity), prompts and pronunciations. The bundled (stock) biography templates and item descriptions are listed read-only,
 * so the library pages can show them beside your own. Each has a
 * dedicated owner or guarded route; a later package adds an entity here only with its own review.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

use Synth\Core\Entities\Base\AbstractChatMode;
use Synth\Core\Entities\Base\AbstractContextEvent;
use Synth\Core\Entities\Base\AbstractFaction;
use Synth\Core\Entities\Base\AbstractItemDescription;
use Synth\Core\Entities\Base\AbstractItemDescriptionCustom;
use Synth\Core\Entities\Base\AbstractIttConnector;
use Synth\Core\Entities\Base\AbstractLlmConnector;
use Synth\Core\Entities\Base\AbstractLlmRequestLog;
use Synth\Core\Entities\Base\AbstractLocation;
use Synth\Core\Entities\Base\AbstractLocationMarker;
use Synth\Core\Entities\Base\AbstractLocationState;
use Synth\Core\Entities\Base\AbstractMediaRequestLog;
use Synth\Core\Entities\Base\AbstractMemory;
use Synth\Core\Entities\Base\AbstractMusicConnector;
use Synth\Core\Entities\Base\AbstractMessageQueueEntry;
use Synth\Core\Entities\Base\AbstractNpc;
use Synth\Core\Entities\Base\AbstractNpcActor;
use Synth\Core\Entities\Base\AbstractNpcBiographyTemplate;
use Synth\Core\Entities\Base\AbstractNpcBiographyTemplateCustom;
use Synth\Core\Entities\Base\AbstractNpcHistory;
use Synth\Core\Entities\Base\AbstractNpcProfileRule;
use Synth\Core\Entities\Base\AbstractPlaythroughProfile;
use Synth\Core\Entities\Base\AbstractPlugins;
use Synth\Core\Entities\Base\AbstractProfile;
use Synth\Core\Entities\Base\AbstractQuest;
use Synth\Core\Entities\Base\AbstractSavePoint;
use Synth\Core\Entities\Base\AbstractSttConnector;
use Synth\Core\Entities\Base\AbstractTtsConnector;
use Synth\Core\Entities\Base\AbstractWorldknowledgeArticle;
use Synth\Core\Entities\Base\AbstractWorldspace;

final class EntityCatalog
{
    /** The entity served by ConfigManager, not by EntityEditor. */
    public const CONFIG = 'config';

    /** The entity served by ApiBadgeEditor (both key stores), not by EntityEditor. */
    public const API_BADGE = 'api-badge';

    /**
     * Entities whose records are connectors. P09b's connector setup and readiness routes
     * (/edit/{entity}/_setup and /edit/{entity}/{id}/readiness) attach to these names only.
     */
    public const CONNECTORS = ['llm-connector', 'tts-connector', 'itt-connector', 'stt-connector'];

    /** Entities with their own handler, by name, with the label and description `GET /edit` shows. */
    private const SPECIAL = [
        self::CONFIG => [
            'label' => 'Configuration',
            'description' => 'Declared settings. Each has a fixed key; only its value can change.',
        ],
        self::API_BADGE => [
            'label' => 'API keys',
            'description' => 'Global keys (shared by every Dwemer mod) and SYNTH-only keys. The key itself can be set but is '
                . 'never returned; "configured" says whether one is saved. A key a connector uses cannot be deleted.',
        ],
    ];

    /**
     * Every generic entity by route name.
     *
     * - class: the mapped Doctrine class (read for columns, types and key only; writes go through DBAL).
     * - writable: true when records can be created, changed and deleted.
     * - generated: key columns the database fills in on create (a sequence); never written by a client.
     * - write_only: columns that can be written but are never returned, searched, filtered or ordered on.
     * - server_set: columns only the server sets; they are returned but never written by a client.
     * - touch: timestamp columns the editor sets to now on create and on every change.
     * - references: column => entity name of the record the column points at.
     * - undeletable_when: a record holding any of these column => value pairs is refused on delete (409 with this code
     *   and message), checked in the DELETE statement itself.
     *
     * Every JSON column also has its secret-named keys redacted on read and kept on write (EntityEditor::SECRET_KEY).
     *
     * @var array<string, array{
     *     class: class-string,
     *     label: string,
     *     description: string,
     *     writable: bool,
     *     generated?: list<string>,
     *     write_only?: list<string>,
     *     server_set?: list<string>,
     *     touch?: list<string>,
     *     references?: array<string, string>,
     *     undeletable_when?: array{columns: array<string, string>, code: string, message: string}
     * }>
     */
    private const ENTITIES = [
        'npc' => [
            'class' => AbstractNpc::class,
            'label' => 'NPCs',
            'description' => 'Characters the AI voices: biography, personality, voice and profile. '
                . 'Deleting an NPC also deletes its actors.',
            'writable' => true,
            'generated' => ['id'],
            // Identity, scope, change detection and biography sentiment seeds are kept by the server.
            'server_set' => ['md5', 'actor_identity_id', 'scope_playthrough_id', 'gamets_last_updated', 'sentiments'],
            'references' => ['profile_id' => 'profile'],
        ],
        'npc-actor' => [
            'class' => AbstractNpcActor::class,
            'label' => 'NPC actors',
            'description' => 'In-game actor references (refid within a plugin) that belong to an NPC. '
                . 'The key is refid (lowercase hex, up to 8 digits) then plugin (lowercase file name).',
            'writable' => true,
            'references' => [
                'character_id' => 'npc',
                'replaced_character_id' => 'npc',
                'plugin' => 'plugin',
            ],
        ],
        'npc-history' => [
            'class' => AbstractNpcHistory::class,
            'label' => 'NPC history',
            'description' => 'Snapshots of an NPC taken at each save, used to restore it on load.',
            'writable' => false,
            'references' => ['npc_id' => 'npc', 'profile_id' => 'profile'],
        ],
        'chat-mode' => [
            'class' => AbstractChatMode::class,
            'label' => 'Chat modes',
            'description' => 'Named global models for NPC replies. An empty connector uses Standard.',
            'writable' => true,
            'generated' => ['id'],
            'server_set' => ['mode_key'],
            'undeletable_when' => [
                'columns' => ['mode_key' => 'standard'],
                'code' => 'standard_mode',
                'message' => 'Standard cannot be deleted.',
            ],
            'references' => ['connector_id' => 'llm-connector'],
        ],
        'profile' => [
            'class' => AbstractProfile::class,
            'label' => 'Profiles',
            'description' => 'Sets of connectors (LLM, TTS) and the prompt used by the NPCs that pick the profile. '
                . 'The default NPC and Narrator profiles cannot be deleted; PUT /edit/profile/{id}/default moves a default.',
            'writable' => true,
            'generated' => ['id'],
            // The defaults move only through PUT /edit/profile/{id}/default (ProfileDefaults), so exactly one stays flagged.
            'server_set' => ['default_npc', 'default_narrator'],
            'undeletable_when' => [
                'columns' => ['default_npc' => '1', 'default_narrator' => '1'],
                'code' => 'default_profile',
                'message' => 'The default NPC profile and the default Narrator profile cannot be deleted. Make another profile the default first.',
            ],
            'references' => [
                'tts_connector_id' => 'tts-connector',
                'llm_primary_id' => 'llm-connector',
                'llm_secondary_id' => 'llm-connector',
                'llm_tertiary_id' => 'llm-connector',
                'llm_quaternary_id' => 'llm-connector',
                'llm_formatter_id' => 'llm-connector',
                'llm_fallback_id' => 'llm-connector',
                'diary_connector_id' => 'llm-connector',
            ],
        ],
        'npc-profile-rule' => [
            'class' => AbstractNpcProfileRule::class,
            'label' => 'NPC profile rules',
            'description' => 'Choose profiles for newly registered NPCs. All filled conditions must match. '
                . 'Highest priority wins, then lowest rule ID. Existing NPCs keep their profiles.',
            'writable' => true,
            'generated' => ['id'],
            'references' => ['profile' => 'profile'],
        ],
        'llm-connector' => [
            'class' => AbstractLlmConnector::class,
            'label' => 'LLM connectors',
            'description' => 'Language model endpoints with their model and sampling settings. '
                . 'The API key binding (api_key_id or local_api_key_id) is set through connector setup.',
            'writable' => true,
            'generated' => ['id'],
            // The key binding takes the shared store's lock (ApiBadgeDao::bindUnderLock); only connector setup writes it.
            'server_set' => ['api_key_id', 'local_api_key_id'],
        ],
        'tts-connector' => [
            'class' => AbstractTtsConnector::class,
            'label' => 'TTS connectors',
            'description' => 'Text-to-speech services that voice dialogue. '
                . 'The API key binding (api_key_id or local_api_key_id) is set through connector setup.',
            'writable' => true,
            'generated' => ['id'],
            'server_set' => ['api_key_id', 'local_api_key_id'],
        ],
        'itt-connector' => [
            'class' => AbstractIttConnector::class,
            'label' => 'ITT connectors',
            'description' => 'Image-to-text services that describe what the player sees. '
                . 'The API key binding (api_key_id or local_api_key_id) is set through connector setup.',
            'writable' => true,
            'generated' => ['id'],
            'server_set' => ['api_key_id', 'local_api_key_id'],
        ],
        'music-connector' => [
            'class' => AbstractMusicConnector::class,
            'label' => 'Music connectors',
            'description' => 'Saved music arrangements. Select one in Global Settings. Credentials come from Global API Keys.',
            'writable' => true,
            'generated' => ['id'],
        ],
        'stt-connector' => [
            'class' => AbstractSttConnector::class,
            'label' => 'STT connectors',
            'description' => 'Speech-to-text services that turn push-to-talk recordings into text. '
                . 'The API key binding (api_key_id or local_api_key_id) is set through connector setup.',
            'writable' => true,
            'generated' => ['id'],
            'server_set' => ['api_key_id', 'local_api_key_id'],
        ],
        'plugin' => [
            'class' => AbstractPlugins::class,
            'label' => 'Plugins',
            'description' => 'Game plugins (esm/esp/esl) with their load order and FormID prefix.',
            'writable' => true,
            'touch' => ['updated_at'],
        ],
        'item-description' => [
            'class' => AbstractItemDescription::class,
            'label' => 'Item descriptions (stock)',
            'description' => 'The item names and descriptions shipped with SYNTH. Read only: your own description of the same '
                . 'item (item-description-custom) is used instead. The key is baseid then plugin.',
            'writable' => false,
        ],
        'item-description-custom' => [
            'class' => AbstractItemDescriptionCustom::class,
            'label' => 'Item descriptions (yours)',
            'description' => 'Your own name and description for an item, used instead of the bundled one. '
                . 'The key is baseid then plugin.',
            'writable' => true,
        ],
        'npc-biography-template' => [
            'class' => AbstractNpcBiographyTemplate::class,
            'label' => 'Biography templates (stock)',
            'description' => 'The biography templates shipped with SYNTH. Read only: your own template with the same NPC name '
                . '(npc-biography-template-custom) is used instead. The key is the NPC name.',
            'writable' => false,
        ],
        'npc-biography-template-custom' => [
            'class' => AbstractNpcBiographyTemplateCustom::class,
            'label' => 'Biography templates (yours)',
            'description' => 'Your own biography template for an NPC name, used instead of the bundled one when the NPC '
                . 'is first registered. The key is the NPC name.',
            'writable' => true,
        ],
        'worldknowledge-article' => [
            'class' => AbstractWorldknowledgeArticle::class,
            'label' => 'World knowledge articles',
            'description' => 'Fallout knowledge topics NPCs may know. Records you create are custom; bundled (factory) '
                . 'records keep their catalog provenance, which only the catalog import sets. Search vectors are '
                . 'refreshed by the world knowledge tools, not by an edit here.',
            'writable' => true,
            'generated' => ['entry_id'],
            'server_set' => ['source_kind', 'catalog_id', 'catalog_version', 'content_hash', 'created_at'],
            'touch' => ['updated_at'],
        ],
        'faction' => [
            'class' => AbstractFaction::class,
            'label' => 'Factions',
            'description' => 'Factions the game reported, with player rank and vendor data. The key is the FormID.',
            'writable' => true,
        ],
        'quest' => [
            'class' => AbstractQuest::class,
            'label' => 'Quests',
            'description' => 'Quest stages and briefings the game reported.',
            'writable' => true,
            'generated' => ['rowid'],
        ],
        'memory' => [
            'class' => AbstractMemory::class,
            'label' => 'Memories',
            'description' => 'Long-term memories created from context windows. Read only here: forget, restore '
                . 'and edit them through /edit/memory-edits, which keeps the edit audit and re-embeds edited text.',
            'writable' => false,
        ],
        'context-event' => [
            'class' => AbstractContextEvent::class,
            'label' => 'Context events',
            'description' => 'Everything that happened in the game, as recorded for dialogue context.',
            'writable' => false,
        ],
        'location' => [
            'class' => AbstractLocation::class,
            'label' => 'Locations',
            'description' => 'Places of the Commonwealth sent by the game, with their parent, region, tags and map position. '
                . 'Read only: a new export refreshes them.',
            'writable' => false,
            'references' => [
                'parent_location_id' => 'location',
                'region_location_id' => 'location',
                'map_worldspace_id' => 'worldspace',
            ],
        ],
        'location-marker' => [
            'class' => AbstractLocationMarker::class,
            'label' => 'Location markers',
            'description' => 'The references that place each location (map marker, center, entrances) with cell, '
                . 'worldspace and position.',
            'writable' => false,
            'references' => ['location_id' => 'location', 'worldspace_id' => 'worldspace'],
        ],
        'worldspace' => [
            'class' => AbstractWorldspace::class,
            'label' => 'Worldspaces',
            'description' => 'Worldspaces seen in location markers, and the world map each one is drawn on.',
            'writable' => false,
            'references' => ['parent_worldspace_id' => 'worldspace', 'map_worldspace_id' => 'worldspace'],
        ],
        'location-state' => [
            'class' => AbstractLocationState::class,
            'label' => 'Location states',
            'description' => 'Whether each location is discovered or cleared in a playthrough. '
                . 'The key is playthrough_id then location_id.',
            'writable' => false,
            'references' => ['location_id' => 'location'],
        ],
        'playthrough-profile' => [
            'class' => AbstractPlaythroughProfile::class,
            'label' => 'Playthrough profiles',
            'description' => 'Saved playthroughs and which one is active. Read only here.',
            'writable' => false,
        ],
        'save-point' => [
            'class' => AbstractSavePoint::class,
            'label' => 'Save points',
            'description' => 'Moments of a playthrough at which the game was saved.',
            'writable' => false,
        ],
        'message-queue' => [
            'class' => AbstractMessageQueueEntry::class,
            'label' => 'Message queue',
            'description' => 'Responses waiting for, or already delivered to, the game.',
            'writable' => false,
        ],
        'llm-request-log' => [
            'class' => AbstractLlmRequestLog::class,
            'label' => 'LLM request log',
            'description' => 'Every request sent to a language model, with its (redacted) request, response and usage.',
            'writable' => false,
            'references' => ['connector_id' => 'llm-connector', 'replay_of_id' => 'llm-request-log'],
        ],
        'media-request-log' => [
            'class' => AbstractMediaRequestLog::class,
            'label' => 'Media request log',
            'description' => 'Every request sent to a speech, transcription or vision service, with its (redacted) text, timing and outcome.',
            'writable' => false,
        ],
    ];

    /**
     * Returns the route names of every exposed entity, special ones first, in a stable order.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return [...array_keys(self::SPECIAL), ...array_keys(self::ENTITIES)];
    }

    /**
     * Returns the route names of the generic entities EntityEditor serves.
     *
     * @return list<string>
     */
    public static function genericNames(): array
    {
        return array_keys(self::ENTITIES);
    }

    /**
     * Returns whether an entity has its own handler rather than EntityEditor.
     */
    public static function isSpecial(string $name): bool
    {
        return isset(self::SPECIAL[$name]);
    }

    /**
     * Returns whether any entity has this name.
     */
    public static function has(string $name): bool
    {
        return isset(self::SPECIAL[$name]) || isset(self::ENTITIES[$name]);
    }

    /**
     * Returns the label and description of a special entity.
     *
     * @return array{label: string, description: string}
     * @throws EditError When no special entity has this name.
     */
    public static function special(string $name): array
    {
        return self::SPECIAL[$name] ?? throw EditError::notFound('Unknown entity.', 'unknown_entity');
    }

    /**
     * Returns the settings of one generic entity.
     *
     * @return array{class: class-string, label: string, description: string, writable: bool, generated?: list<string>, write_only?: list<string>, server_set?: list<string>, touch?: list<string>, references?: array<string, string>, undeletable_when?: array{columns: array<string, string>, code: string, message: string}}
     * @throws EditError When no generic entity has this name.
     */
    public static function get(string $name): array
    {
        return self::ENTITIES[$name] ?? throw EditError::notFound('Unknown entity.', 'unknown_entity');
    }
}
