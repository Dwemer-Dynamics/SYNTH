<?php

/**
 * The read-only Action Catalog behind the configuration page (/ui/configuration?tab=actioncatalog): every built-in
 * action as the registry declares it with its Action Editor row merged over it, the custom actions the Action Editor
 * added, and one NPC's view of them: what it may be offered in a scope, which cooldowns still hold and the receipts its
 * recent actions got.
 *
 * Nothing here decides a turn. The live checks stay in ActionResolver and ActionEligibility, which use the request's
 * own game clock, history and negotiated capabilities. The NPC view is rebuilt from stored records only, so it says so.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use Closure;
use Synth\Core\Entities\System\Action;
use Synth\Core\Entities\System\ActionCustom;
use Synth\Core\Entities\System\ActionIssued;
use Synth\Core\Entities\System\ActionReceiptLog;
use Synth\Core\Entities\System\ContextEvent;
use Synth\Managers\NpcTaskManager\NpcSchedules;
use Synth\Managers\NpcTaskManager\NpcTaskActions;
use Throwable;

final class ActionCatalog
{
    /** The receipts the NPC view shows, newest first. */
    public const RECEIPT_LIMIT = 20;

    /** Receipt reasons the server writes for an action it never sent; such an action was not issued. */
    private const SERVER_REFUSALS = ['cooldown', 'confirm_unavailable'];

    /** The row fields an Action Editor row may change (ActionRegistry::merge), in the order the page lists them. */
    private const EDITABLE = [
        'action_name' => 'Prompt name',
        'description' => 'Description',
        'return_message' => 'Return message',
        'parameters_json' => 'Parameter descriptions',
        'is_activated' => 'Activation',
        'available_to_npc' => 'NPC offer',
        'available_to_followers' => 'Follower offer',
        'available_to_narrator' => 'Narrator offer',
    ];

    /** Scope => the row field that offers an action in it. */
    private const SCOPE_FIELDS = ['npc' => 'available_to_npc', 'follower' => 'available_to_followers', 'narrator' => 'available_to_narrator'];

    /** Both editors compare the same effective fields, independent of whether a custom row exists. */
    private static function withRevision(array $action): array {
        $action['revision'] = hash('sha256', json_encode([
            $action['code'], $action['prompt_name'], $action['description'], $action['return_message'],
            $action['activated'], $action['offers'],
        ], JSON_THROW_ON_ERROR));

        return $action;
    }

    /** Return the same effective row used to display and confirm an edit. */
    public static function readAction(string $code): ?array {
        $catalog = self::read();
        foreach ([...$catalog['actions'], ...$catalog['custom']] as $action) {
            if ($action['code'] === $code) {
                return $action;
            }
        }

        return null;
    }

    /**
     * The catalog from the database: ActionCustom (the Action Editor's rows) over Action (the stored base rows).
     *
     * @return array<string, mixed> See build().
     */
    public static function read(): array
    {
        return self::build(ActionCustom::catalogRows(), Action::catalogRows());
    }

    /**
     * The Action Catalog page's read (GET edit/action-catalog): read(), each built-in action's needs() and choosing().
     * Settings and connector rows are read; no connector is called and nothing is written.
     *
     * @return array<string, mixed> read() plus actions[*].needs and choosing.
     */
    public static function page(): array
    {
        $catalog = self::read();
        foreach ($catalog['actions'] as $index => $action) {
            $catalog['actions'][$index]['needs'] = self::needs($action['code']);
        }
        $catalog['choosing'] = self::choosing($catalog['actions'], $catalog['custom']);

        return $catalog;
    }

    /**
     * The settings outside the Action Editor that an action also needs before it is offered, each read with the
     * predicate the offer path uses. ready is false while the setting is off, true once it is on, and null for a game
     * setting (SYNTH.ini) the server cannot read, or a setting that cannot be read. part is '' when the setting holds
     * back the whole action, or names the part it holds back (the rest is offered without it). href is relative to the
     * UI base, '' when no page sets it.
     *
     * @return list<array{text: string, href: string, link: string, ready: ?bool, part: string}>
     */
    public static function needs(string $code): array
    {
        $settings = static fn (string $key): string => '/configuration?tab=settings#setting-global-' . $key;
        $read = static function (Closure $check): ?bool {
            try {
                return $check();
            } catch (Throwable) {
                return null;
            }
        };
        $need = static fn (string $text, string $href, string $link, ?bool $ready, string $part = ''): array =>
            ['text' => $text, 'href' => $href, 'link' => $link, 'ready' => $ready, 'part' => $part];
        // The game lists these capabilities only with [Actions] CompanionOrders=true (client order_action.hpp).
        $orders = $need('SYNTH.ini [Actions] CompanionOrders=true in the game (flat only).', '', '', null);
        $groupOrders = $need('Group Orders turned on.', $settings('GROUP_ORDER_COMMANDS'), 'Settings',
            $read(static fn (): bool => CompanionOrders::groupEnabled()), 'Group orders ("Both of you, follow me")');

        return match ($code) {
            UsePipVision::CODE => [
                $need('Use PipVision turned on.', $settings(UsePipVision::SETTING), 'Settings',
                    $read(static fn (): bool => UsePipVision::enabled())),
                $need('A PipVision connector.', '/configuration?tab=ittcfg', 'ITT',
                    $read(static fn (): bool => UsePipVision::connectorReady())),
                $need('SYNTH.ini [Actions] UsePipVision=true in the game (flat only).', '', '', null),
            ],
            'Follow', 'SetPace', 'EnterPowerArmor', 'ExitPowerArmor' => [$orders],
            'FollowPlayer', 'StopFollowing', 'TakeASeat' => [$orders, $groupOrders],
            'WaitHere', 'ReleaseWait' => [$need('Group wait orders turned on. No page sets it yet.', '', '',
                $read(static function (): bool {
                    require_once __DIR__ . '/Native/synth_wait_actions.php';

                    return \synth_wait_group_commands_enabled();
                }), 'Group orders ("Everyone, wait here")')],
            InteractRecipe::CODE => [$need('Interact, Describe Your Own Actions and NPC Reactions turned on.', $settings('INTERACT_FREETEXT'), 'Settings',
                $read(static function (): bool {
                    $on = \Synth\Managers\ConfigManager\ConfigManager::shared()->effectiveMany(['INTERACT_ENABLED', 'INTERACT_FREETEXT', 'INTERACT_NPC_REACTION']);

                    return !in_array(false, $on, true);
                }), 'Describe Your Own Actions')],
            'GoToPlace' => [$need('Discovered places turned on.', $settings(NpcTaskActions::GO_TO_DISCOVERED_SETTING),
                'Settings', $read(static fn (): bool => NpcTaskActions::goToDiscoveredEnabled()), 'Places discovered on the map')],
            \Synth\Managers\WorldManager\SettlementContext::CODE => [
                $need('A settlement the player owns, reported by the flat game (context.settlements.v1).', '', '', null),
            ],
            'SetSchedule' => [$need('Plans In Conversation turned on.', $settings(NpcSchedules::CONVERSATION_SETTING), 'Settings',
                $read(static fn (): bool => NpcSchedules::inConversation())), $need('Meetings turned on.', $settings(NpcSchedules::MEETINGS_SETTING),
                'Settings', $read(static fn (): bool => NpcSchedules::meetingsEnabled()), 'Meetings with the player')],
            PerformSongAction::ACTION => [
                $need('A music preset selected in Global Settings.', $settings('MUSIC_CONNECTOR_ID'),
                    'Settings', $read(static fn (): bool => PerformSongAction::hasMusicConnector())),
            ],
            // TravelTo is offered to any managed NPC (with or without Background Life), starts anywhere including
            // interiors and walled settlements, replaces active orders, and refuses only inside an active quest scene.
            'TravelTo' => [],
            GoThroughAction::CODE => [
                $need('Nearby load doors attested by the game client (flat only; no Background Life required).', '', '', null),
            ],
            default => [],
        };
    }

    /**
     * Whether any action can be chosen, from stored settings and connector rows only; no connector is called.
     *
     * The NPC's own dialogue model names actions in its reply, so an action can be chosen while any action is switched
     * on and offered in a scope. Decision Actions (JEV_ACTIONS_ENABLED) and Two-Step Actions (TWO_STEP_ACTIONS_ENABLED)
     * are optional choosers on top of it: switched on without a usable connector they are skipped, and skipped names
     * them. ready is false with reason switched_off when no action is on, true with reason no_connector when a
     * switched-on chooser is skipped, and null with reason unreadable when the chooser settings cannot be read.
     *
     * @param list<array<string, mixed>> $actions build()['actions'].
     * @param list<array<string, mixed>> $custom build()['custom'].
     * @return array{ready: ?bool, reason: string, skipped: list<string>}
     */
    public static function choosing(array $actions, array $custom): array
    {
        $on = array_filter([...$actions, ...$custom],
            static fn (array $action): bool => $action['activated'] && in_array(true, $action['offers'], true));
        if ($on === []) {
            return ['ready' => false, 'reason' => 'switched_off', 'skipped' => []];
        }
        try {
            require_once __DIR__ . '/Native/synth_jev_actions.php';
            $skipped = [];
            if (\synth_jev_action_enabled() && \Synth\Managers\DecisionManager\DecisionRoute::actionConnector() <= 0) {
                $skipped[] = 'decision';
            }
            // TwoStepActions refuses with not_configured on the same test.
            if (TwoStepActions::enabled() && \Synth\Managers\DecisionManager\DecisionRoute::chat('CORE_CONNECTOR_TWO_STEP') <= 0) {
                $skipped[] = 'two_step';
            }
        } catch (Throwable) {
            return ['ready' => null, 'reason' => 'unreadable', 'skipped' => []];
        }

        return ['ready' => true, 'reason' => $skipped === [] ? '' : 'no_connector', 'skipped' => $skipped];
    }

    /**
     * The catalog from the Action Editor rows and the stored base rows. Pure.
     *
     * As at runtime (synthGetActionCatalogRowsByCode), text the editor merely copied from the stored base row when it
     * saved a toggle is not an edit, and a custom row whose code no declaration owns is a custom action.
     *
     * @param list<array<string, mixed>> $customRows core_action_custom catalog columns.
     * @param list<array<string, mixed>> $baseRows core_action catalog columns.
     * @return array{families: list<array{key: string, label: string, about: string}>, actions: list<array<string, mixed>>,
     *     custom: list<array<string, mixed>>, scopes: list<string>}
     */
    public static function build(array $customRows, array $baseRows): array
    {
        $declaredByLower = [];
        foreach (ActionRegistry::codes() as $code) {
            $declaredByLower[strtolower($code)] = $code;
        }
        $baseByLower = [];
        foreach ($baseRows as $row) {
            $baseByLower[strtolower(trim((string) ($row['code_name'] ?? '')))] = $row;
        }
        $overrides = [];
        $custom = [];
        foreach ($customRows as $row) {
            $lower = strtolower(trim((string) ($row['code_name'] ?? '')));
            if ($lower === '') {
                continue;
            }
            if (isset($declaredByLower[$lower])) {
                $overrides[$declaredByLower[$lower]] = self::editedFields($row, $baseByLower[$lower] ?? null);
                continue;
            }
            $custom[] = self::withRevision([
                'code' => trim((string) $row['code_name']),
                'prompt_name' => (string) ($row['action_name'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'return_message' => (string) ($row['return_message'] ?? ''),
                'activated' => self::flag($row['is_activated'] ?? false),
                'offers' => array_map(static fn (string $field): bool => self::flag($row[$field] ?? false), self::SCOPE_FIELDS),
                'game_function' => self::flag($row['game_function'] ?? false),
            ]);
        }

        $actions = [];
        foreach (ActionRegistry::rows($overrides) as $code => $row) {
            $declaration = ActionRegistry::find($code);
            $declared = $declaration->row();
            $edited = [];
            foreach (array_keys(self::EDITABLE) as $field) {
                if ($row[$field] !== $declared[$field]) {
                    $edited[] = self::EDITABLE[$field];
                }
            }
            $actions[] = self::withRevision([
                'code' => $code,
                'family' => $declaration->family,
                'prompt_name' => (string) $row['action_name'],
                'wire' => $declaration->wireName(),
                'capability' => $declaration->capability,
                'description' => (string) $row['description'],
                'return_message' => (string) $row['return_message'],
                'parameters' => self::parameters($row['parameters_json']),
                'scopes' => $declaration->scopes,
                'activated' => (bool) $row['is_activated'],
                'offers' => array_map(static fn (string $field): bool => (bool) $row[$field], self::SCOPE_FIELDS),
                'edited' => $edited,
                'receipt' => $declaration->receipt,
                'confirmation' => $declaration->confirmation,
                'cooldown_seconds' => $declaration->cooldownSeconds,
                'dispatch' => $declaration->dispatch,
            ]);
        }

        $families = [];
        foreach (ActionDefinitions::FAMILIES as $key => $family) {
            $families[] = ['key' => $key, 'label' => $family['label'], 'about' => $family['about']];
        }

        return ['families' => $families, 'actions' => $actions, 'custom' => $custom, 'scopes' => array_keys(self::SCOPE_FIELDS)];
    }

    /**
     * One NPC's view of the catalog from the database. $actor is the NPC's name as the game reports it.
     *
     * @param 'npc'|'follower'|'narrator' $scope
     * @return array<string, mixed> See actorView().
     */
    public static function forActor(string $actor, string $scope): array
    {
        $now = ContextEvent::latestGamets();
        $lastIssued = [];
        foreach (ActionIssued::lastGametsByAction($actor) as $code => $gamets) {
            $seconds = ActionEligibility::gameSeconds($gamets);
            if ($seconds !== null) {
                $lastIssued[$code] = $seconds;
            }
        }

        return self::actorView(self::read()['actions'], $actor, $scope, $now === null ? null : ActionEligibility::gameSeconds($now),
            $lastIssued, ActionReceiptLog::newestForActor($actor, self::RECEIPT_LIMIT));
    }

    /**
     * One NPC's view of the built-in actions. Pure.
     *
     * Each action gets one state, checked in this order: off (not activated), not_offered (not offered in $scope),
     * cooldown (game seconds left, counted from the newest issue the records hold), confirm (offered, but sent only to
     * a flat v2 game that can ask the player) and offered. An action's last issue is the newer of its v1 issue and its
     * newest receipt that is not a server refusal.
     *
     * @param list<array<string, mixed>> $actions build()['actions'].
     * @param array<string, int> $lastIssuedSeconds v1 issues: action code => game seconds.
     * @param list<array{action: string, outcome: string, reason: ?string, game_seconds: int}> $receipts Newest first.
     * @return array{actor: string, scope: string, now_game_seconds: ?int, counts: array<string, int>,
     *     actions: list<array{code: string, state: string, remaining_seconds: int, last_game_seconds: ?int}>, receipts: list<array<string, mixed>>}
     */
    public static function actorView(array $actions, string $actor, string $scope, ?int $nowGameSeconds, array $lastIssuedSeconds, array $receipts): array
    {
        $last = $lastIssuedSeconds;
        foreach ($receipts as $receipt) {
            $isRefusal = $receipt['outcome'] === 'refused' && in_array($receipt['reason'], self::SERVER_REFUSALS, true);
            if (!$isRefusal && $receipt['game_seconds'] > 0) {
                $last[$receipt['action']] = max($last[$receipt['action']] ?? 0, $receipt['game_seconds']);
            }
        }
        $counts = ['offered' => 0, 'confirm' => 0, 'cooldown' => 0, 'not_offered' => 0, 'off' => 0];
        $view = [];
        foreach ($actions as $action) {
            $lastSeconds = $last[$action['code']] ?? null;
            $remaining = ActionEligibility::cooldownRemaining($action['cooldown_seconds'], $nowGameSeconds, $lastSeconds);
            $state = match (true) {
                !$action['activated'] => 'off',
                !($action['offers'][$scope] ?? false) => 'not_offered',
                $remaining > 0 => 'cooldown',
                $action['confirmation'] === ActionDeclaration::CONFIRM_PLAYER => 'confirm',
                default => 'offered',
            };
            $counts[$state]++;
            $view[] = ['code' => $action['code'], 'state' => $state, 'remaining_seconds' => $remaining, 'last_game_seconds' => $lastSeconds];
        }

        return ['actor' => $actor, 'scope' => $scope, 'now_game_seconds' => $nowGameSeconds, 'counts' => $counts,
            'actions' => $view, 'receipts' => $receipts];
    }

    /**
     * The fields of an Action Editor row that differ from the stored base row it was copied from (the runtime's
     * synthActionCatalogEditedFields(), for the page): equal text and equal parameter descriptions are not edits.
     *
     * @param array<string, mixed> $custom
     * @param array<string, mixed>|null $base
     * @return array<string, mixed>
     */
    private static function editedFields(array $custom, ?array $base): array
    {
        if ($base === null) {
            return $custom;
        }
        foreach (['action_name', 'description', 'return_message'] as $field) {
            if ((string) ($custom[$field] ?? '') === (string) ($base[$field] ?? '')) {
                unset($custom[$field]);
            }
        }
        $customProperties = self::json($custom['parameters_json'] ?? null)['properties'] ?? [];
        $customProperties = is_array($customProperties) ? $customProperties : [];
        foreach (self::json($base['parameters_json'] ?? null)['properties'] ?? [] as $name => $property) {
            if (is_array($customProperties[$name] ?? null) && is_array($property)
                && (string) ($customProperties[$name]['description'] ?? '') === (string) ($property['description'] ?? '')) {
                unset($customProperties[$name]['description']);
            }
        }
        $custom['parameters_json'] = ['properties' => $customProperties];

        return $custom;
    }

    /**
     * A parameter schema as a list the page can show.
     *
     * @param array<string, mixed> $schema
     * @return list<array{name: string, type: string, required: bool, description: string, enum: list<string>}>
     */
    private static function parameters(array $schema): array
    {
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $list = [];
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $property) {
            $property = is_array($property) ? $property : [];
            $list[] = [
                'name' => (string) $name,
                'type' => is_string($property['type'] ?? null) ? $property['type'] : '',
                'required' => in_array($name, $required, true),
                'description' => is_string($property['description'] ?? null) ? $property['description'] : '',
                'enum' => array_values(array_map('strval', is_array($property['enum'] ?? null) ? $property['enum'] : [])),
            ];
        }

        return $list;
    }

    private static function flag(mixed $value): bool
    {
        return is_bool($value) ? $value : in_array(strtolower(trim((string) $value)), ['1', 't', 'true', 'yes', 'on'], true);
    }

    /** @return array<string, mixed> */
    private static function json(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = is_string($value) && trim($value) !== '' ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
