<?php

/**
 * The 54 built-in SYNTH actions, one declaration each, grouped by family.
 *
 * This file is the single source for every built-in action: synthCanonicalActionCodes(), the prompt rows, the
 * Action Editor's base rows, the resolver and the receipts all read it through ActionRegistry. Prompt names, scopes,
 * activation defaults, cooldowns, follow-ups and dispatch are the shipped catalog's (data/core_action_seed.sql, which
 * ActionRegistryTest keeps in step with this file). Descriptions, return messages and parameter schemas are the ones
 * the action handlers were written for (the former functions.php list), so Barter offers one priced item and the gift
 * and wait actions keep their wording.
 *
 * Owner decisions of 2026-12-08: SpawnCaps, SpawnItem, TeleportActor, KillTarget and DirectorCommand need the player
 * to confirm (BringNpc too, A87-3); Action Editor overrides change text, description and activation only; cooldowns count game time.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use LogicException;

final class ActionDefinitions
{
    /** The families in prompt order, with a label and one line on what they cover. */
    public const FAMILIES = [
        'movement' => ['label' => 'Movement', 'about' => 'Moving the NPC around the scene and setting its pace.'],
        'orders' => ['label' => 'Companion Orders', 'about' => 'Joining, leaving, waiting, sitting, relaxing, sleeping and going home.'],
        'observation' => ['label' => 'Observation', 'about' => 'Reading the scene, an actor, the NPC\'s own pack or the quest log. Nothing in the game changes.'],
        'gear' => ['label' => 'Gear', 'about' => 'The NPC\'s own equipment and consumables.'],
        'transfers' => ['label' => 'Transfers And Trade', 'about' => 'Items and caps moving between the NPC and someone else.'],
        'combat' => ['label' => 'Combat', 'about' => 'Starting a fight or giving one up.'],
        'conversation' => ['label' => 'Conversation', 'about' => 'Ending the conversation or reading a text aloud.'],
        'tasks' => ['label' => 'Tasks And Routine', 'about' => 'Taking on and closing tasks, remembering places, going back to one and keeping a daily routine.'],
        'cheats' => ['label' => 'Narrator And Cheat Mode', 'about' => 'Narrator-only actions that create things or change the world. The player confirms each one first.'],
    ];

    /** The actions the player confirms before the game carries them out (owner decision, 2026-12-08). */
    public const PLAYER_CONFIRM_CODES = ['DirectorCommand', 'SpawnCaps', 'SpawnItem', 'TeleportActor', 'KillTarget', 'BringNpc'];

    /** @var list<ActionDeclaration>|null */
    private static ?array $declarations = null;

    /** @var list<ActionDeclaration>|null */
    private static ?array $optInDeclarations = null;

    /**
     * Every declaration, family by family, in prompt order.
     *
     * @return list<ActionDeclaration>
     */
    public static function all(): array
    {
        if (self::$declarations === null) {
            self::$declarations = array_merge(
                self::movement(),
                self::orders(),
                self::observation(),
                self::gear(),
                self::transfers(),
                self::combat(),
                self::conversation(),
                self::tasks(),
                self::cheats()
            );
        }

        return self::$declarations;
    }

    /**
     * Opt-in dynamic closed-choice built-in actions offered only when attested by the client (such as GoThrough).
     * Kept separate from all() so the 54 seed-backed catalog rows match data/core_action_seed.sql verbatim.
     *
     * @return list<ActionDeclaration>
     */
    public static function optIn(): array
    {
        if (self::$optInDeclarations === null) {
            self::$optInDeclarations = [
                GoThroughAction::declaration(),
            ];
        }

        return self::$optInDeclarations;
    }

    /**
     * Finds a declaration by code across both seed-backed all() and optIn() declarations.
     */
    public static function forCode(string $code): ?ActionDeclaration
    {
        foreach (self::all() as $declaration) {
            if ($declaration->code === $code) {
                return $declaration;
            }
        }
        foreach (self::optIn() as $declaration) {
            if ($declaration->code === $code) {
                return $declaration;
            }
        }

        return null;
    }

    /**
     * Finds a declaration by wire name (capability suffix) across both all() and optIn().
     */
    public static function forWireName(string $wire): ?ActionDeclaration
    {
        foreach (self::all() as $declaration) {
            if ($declaration->wireName() === $wire) {
                return $declaration;
            }
        }
        foreach (self::optIn() as $declaration) {
            if ($declaration->wireName() === $wire) {
                return $declaration;
            }
        }

        return null;
    }

    /**
     * The declarations of one family.
     *
     * @return list<ActionDeclaration>
     */
    public static function family(string $family): array
    {
        return array_values(array_filter(self::all(), static fn (ActionDeclaration $d): bool => $d->family === $family));
    }

    /**
     * Checks every declaration and throws on the first mistake. Cheap: run it in tests and tools, not per request.
     *
     * @throws LogicException
     */
    public static function assertValid(): void
    {
        $seen = [];
        $wires = [];
        $confirming = [];
        foreach (self::all() as $declaration) {
            $code = $declaration->code;
            $where = "Action {$code}";
            if (preg_match('/^[A-Z][A-Za-z]{1,63}$/D', $code) !== 1) {
                throw new LogicException("{$where}: the code must be one PascalCase word.");
            }
            if (isset($seen[$code])) {
                throw new LogicException("{$where} is declared twice.");
            }
            $seen[$code] = true;
            if (!isset(self::FAMILIES[$declaration->family])) {
                throw new LogicException("{$where}: unknown family {$declaration->family}.");
            }
            if (preg_match('/^action\.[a-z][a-z0-9_]{0,62}$/D', $declaration->capability) !== 1) {
                throw new LogicException("{$where}: the capability must be action.<snake_case>.");
            }
            $wire = $declaration->wireName();
            if (isset($wires[$wire])) {
                throw new LogicException("{$where}: wire name {$wire} is already used by {$wires[$wire]}.");
            }
            $wires[$wire] = $code;
            if (trim($declaration->promptName) === '' || trim($declaration->description) === '') {
                throw new LogicException("{$where}: the prompt name and description must not be empty.");
            }
            if (!array_is_list($declaration->scopes) || array_diff($declaration->scopes, ActionDeclaration::SCOPES) !== []
                || count(array_unique($declaration->scopes)) !== count($declaration->scopes)) {
                throw new LogicException("{$where}: scopes must be a subset of npc, follower, narrator (none for an action no one is offered, like StopWalk).");
            }
            if (!in_array($declaration->receipt, ActionDeclaration::RECEIPTS, true)) {
                throw new LogicException("{$where}: unknown receipt shape {$declaration->receipt}.");
            }
            if (!in_array($declaration->confirmation, ActionDeclaration::CONFIRMATIONS, true)) {
                throw new LogicException("{$where}: unknown confirmation {$declaration->confirmation}.");
            }
            if ($declaration->needsPlayerConfirm() !== ($declaration->receipt === 'confirm_result')) {
                throw new LogicException("{$where}: a player-confirmed action, and only one, reports a confirm_result.");
            }
            if ($declaration->needsPlayerConfirm()) {
                $confirming[] = $code;
            }
            if (!in_array($declaration->dispatch, ActionDeclaration::DISPATCHES, true)) {
                throw new LogicException("{$where}: unknown dispatch {$declaration->dispatch}.");
            }
            if ($declaration->cooldownSeconds < 0 || $declaration->cooldownSeconds > ActionDeclaration::MAX_COOLDOWN_SECONDS) {
                throw new LogicException("{$where}: the cooldown must be 0 to " . ActionDeclaration::MAX_COOLDOWN_SECONDS . ' game seconds.');
            }
            self::assertSchema($where, $declaration->parameters);
        }
        $expected = self::PLAYER_CONFIRM_CODES;
        sort($expected);
        sort($confirming);
        if ($confirming !== $expected) {
            throw new LogicException('Exactly ' . implode(', ', self::PLAYER_CONFIRM_CODES) . ' need the player to confirm.');
        }
        if (count($seen) !== 54) {
            throw new LogicException('SYNTH declares 54 built-in actions, found ' . count($seen) . '.');
        }
        foreach (self::optIn() as $declaration) {
            $code = $declaration->code;
            $where = "Opt-in action {$code}";
            if (preg_match('/^[A-Z][A-Za-z]{1,63}$/D', $code) !== 1) {
                throw new LogicException("{$where}: the code must be one PascalCase word.");
            }
            if (isset($seen[$code])) {
                throw new LogicException("{$where} is declared twice.");
            }
            $seen[$code] = true;
            if (!isset(self::FAMILIES[$declaration->family])) {
                throw new LogicException("{$where}: unknown family {$declaration->family}.");
            }
            if (preg_match('/^action\.[a-z][a-z0-9_]{0,62}$/D', $declaration->capability) !== 1) {
                throw new LogicException("{$where}: the capability must be action.<snake_case>.");
            }
            $wire = $declaration->wireName();
            if (isset($wires[$wire])) {
                throw new LogicException("{$where}: wire name {$wire} is already used by {$wires[$wire]}.");
            }
            $wires[$wire] = $code;
            if (trim($declaration->promptName) === '' || trim($declaration->description) === '') {
                throw new LogicException("{$where}: the prompt name and description must not be empty.");
            }
            if (!array_is_list($declaration->scopes) || array_diff($declaration->scopes, ActionDeclaration::SCOPES) !== []
                || count(array_unique($declaration->scopes)) !== count($declaration->scopes)) {
                throw new LogicException("{$where}: scopes must be a subset of npc, follower, narrator.");
            }
            if (!in_array($declaration->receipt, ActionDeclaration::RECEIPTS, true)) {
                throw new LogicException("{$where}: unknown receipt shape {$declaration->receipt}.");
            }
            if ($declaration->needsPlayerConfirm()) {
                throw new LogicException("{$where}: opt-in actions do not declare player_confirm.");
            }
            if (!in_array($declaration->dispatch, ActionDeclaration::DISPATCHES, true)) {
                throw new LogicException("{$where}: unknown dispatch {$declaration->dispatch}.");
            }
            self::assertSchema($where, $declaration->parameters);
        }
    }

    /** @param array<string, mixed> $schema */
    private static function assertSchema(string $where, array $schema): void
    {
        if (($schema['type'] ?? null) !== 'object' || !is_array($schema['properties'] ?? null) || !is_array($schema['required'] ?? null)) {
            throw new LogicException("{$where}: the parameter schema must be an object with properties and required.");
        }
        foreach ($schema['properties'] as $name => $property) {
            if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) !== 1 || !is_array($property)
                || !in_array($property['type'] ?? null, ['string', 'integer'], true)) {
                throw new LogicException("{$where}: parameter {$name} must be a snake_case string or integer.");
            }
            if (isset($property['enum']) && (!is_array($property['enum']) || $property['enum'] === []
                || array_filter($property['enum'], static fn ($value): bool => !is_string($value)) !== [])) {
                throw new LogicException("{$where}: parameter {$name} has an invalid enum.");
            }
        }
        foreach ($schema['required'] as $name) {
            if (!is_string($name) || !array_key_exists($name, $schema['properties'])) {
                throw new LogicException("{$where}: required parameter {$name} is not declared.");
            }
        }
    }

    /**
     * Movement: Moving the NPC around the scene and setting its pace.
     *
     * @return list<ActionDeclaration>
     */
    private static function movement(): array
    {
        return [
            new ActionDeclaration(
                code: 'MoveTo',
                family: 'movement',
                capability: 'action.move_to',
                promptName: 'Move_To',
                description: 'Move to a visible nearby actor or NPC. Use TravelTo for places, buildings, cities, doors, or locations.',
                returnMessage: '#SYNTH_NAME# moves to #TARGET#.',
                scopes: ['npc'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Visible nearby target NPC, actor, or being. Do not use this for places, buildings, cities, doors, or locations.',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'Follow',
                family: 'movement',
                capability: 'action.follow',
                promptName: 'Follow',
                description: 'Move to and follow the specified target actor',
                returnMessage: '#SYNTH_NAME# follows #TARGET#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Target NPC, Actor, or being',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 30,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'TravelTo',
                family: 'movement',
                capability: 'action.travel_to',
                promptName: 'Travel_To',
                description: 'Travel long distance to a building, city, door or other location. Also known as lead the way.',
                returnMessage: '#SYNTH_NAME# begins travelling to #TARGET#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'location' => [
                            'type' => 'string',
                            'description' => 'Building, city, door, or other location to travel to.',
                        ],
                    ],
                    'required' => ['location'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'ComeCloser',
                family: 'movement',
                capability: 'action.come_closer',
                promptName: 'Come_Closer',
                description: '#SYNTH_NAME# approaches #PLAYER_NAME#.',
                returnMessage: '#SYNTH_NAME# approaches #PLAYER_NAME#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'required' => [],
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep blank.',
                        ],
                    ],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 30,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'IncreaseWalkSpeed',
                family: 'movement',
                capability: 'action.increase_walk_speed',
                promptName: 'Increase_Walk_Speed',
                description: 'Increase #SYNTH_NAME#\'s speed when moving or travelling.',
                returnMessage: 'Increases #SYNTH_NAME#\'s speed or pace when moving or travelling.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'speed' => [
                            'type' => 'string',
                            'description' => 'Speed',
                            'enum' => ['run', 'jog'],
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'DecreaseWalkSpeed',
                family: 'movement',
                capability: 'action.decrease_walk_speed',
                promptName: 'Decrease_Walk_Speed',
                description: 'Decrease #SYNTH_NAME#\'s speed when moving or travelling.',
                returnMessage: 'Decreases #SYNTH_NAME#\'s speed or pace when moving or travelling.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'speed' => [
                            'type' => 'string',
                            'description' => 'Speed',
                            'enum' => ['jog', 'walk'],
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'StopWalk',
                family: 'movement',
                capability: 'action.stop_walk',
                promptName: 'Stop_Walk',
                description: 'Stop all of #SYNTH_NAME#\'s actions immediately.',
                returnMessage: 'Stop all of #SYNTH_NAME#\'s actions immediately.',
                scopes: [],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'action',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
        ];
    }

    /**
     * Companion orders: Joining, leaving, waiting, sitting, relaxing, sleeping and going home.
     *
     * @return list<ActionDeclaration>
     */
    private static function orders(): array
    {
        return [
            new ActionDeclaration(
                code: 'FollowPlayer',
                family: 'orders',
                capability: 'action.follow_player',
                promptName: 'Follow_#PLAYER_NAME#',
                description: '#SYNTH_NAME# follows #PLAYER_NAME#.',
                returnMessage: '#SYNTH_NAME# follows #PLAYER_NAME#.',
                scopes: ['npc'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => '',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 30,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'StopFollowing',
                family: 'orders',
                capability: 'action.stop_following',
                promptName: 'Stop_Following_#PLAYER_NAME#',
                description: '#SYNTH_NAME# stops following #PLAYER_NAME# and leaves the current follower role.',
                returnMessage: '#SYNTH_NAME# stops following #PLAYER_NAME#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 30,
                dispatch: 'plugin_command',
                followup: [
                    'enabled' => false,
                ],
            ),
            new ActionDeclaration(
                code: 'MakeFollower',
                family: 'orders',
                capability: 'action.make_follower',
                promptName: 'Join_#PLAYER_NAME#_Party',
                description: '#SYNTH_NAME# joins #PLAYER_NAME#, forming a squad or adventuring party.',
                returnMessage: '#SYNTH_NAME# is now part of the adventuring party.',
                scopes: ['npc'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'WaitHere',
                family: 'orders',
                capability: 'action.wait_here',
                promptName: 'Wait_Here',
                description: '#SYNTH_NAME# waits and loiters at the current location.',
                returnMessage: '#SYNTH_NAME# waits and stands at the place.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => '',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 30,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'ReleaseWait',
                family: 'orders',
                capability: 'action.release_wait',
                promptName: 'ReleaseWait',
                description: 'Release #SYNTH_NAME# from SYNTH waiting at this location. This does not recruit a follower.',
                returnMessage: '#SYNTH_NAME# is released from SYNTH waiting.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'TakeASeat',
                family: 'orders',
                capability: 'action.take_a_seat',
                promptName: 'Take_A_Seat',
                description: '#SYNTH_NAME# takes a seat at a nearby seating location.',
                returnMessage: '#SYNTH_NAME# sits in a nearby chair or piece of furniture.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'SetPace',
                family: 'orders',
                capability: 'action.set_pace',
                promptName: 'Set_Pace',
                description: '#SYNTH_NAME# walks, jogs or runs while following #PLAYER_NAME# on an order.',
                returnMessage: '#SYNTH_NAME# changes pace.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'One pace: walk, jog, run or default.',
                            'enum' => ['walk', 'jog', 'run', 'default'],
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'EnterPowerArmor',
                family: 'orders',
                capability: 'action.enter_power_armor',
                promptName: 'Enter_Power_Armor',
                description: '#SYNTH_NAME# gets into a free power armor frame nearby.',
                returnMessage: '#SYNTH_NAME# gets into power armor.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'ExitPowerArmor',
                family: 'orders',
                capability: 'action.exit_power_armor',
                promptName: 'Exit_Power_Armor',
                description: '#SYNTH_NAME# gets out of power armor and leaves the frame standing.',
                returnMessage: '#SYNTH_NAME# gets out of power armor.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'Relax',
                family: 'orders',
                capability: 'action.relax',
                promptName: 'Relax',
                description: '#SYNTH_NAME# relaxes at the current location without being dismissed.',
                returnMessage: '#SYNTH_NAME# relaxes at the current location.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [],
                    'required' => [],
                    'additionalProperties' => false,
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'ReturnHome',
                family: 'orders',
                capability: 'action.return_home',
                promptName: 'Return_Home',
                description: 'Return to your home or usual place. Use only when your business here is finished and you mean to leave for home now.',
                returnMessage: '#SYNTH_NAME# sets off for home.',
                scopes: ['npc'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 60,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'Sleep',
                family: 'orders',
                capability: 'action.sleep',
                promptName: 'Go_To_Sleep',
                description: '#SYNTH_NAME# lies down in a free bed nearby and goes to sleep. Use only when #SYNTH_NAME# means to sleep now.',
                returnMessage: '#SYNTH_NAME# goes to sleep.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 60,
                dispatch: 'plugin_command',
            ),
        ];
    }

    /**
     * Observation: Reading the scene, an actor, the NPC's own pack or the quest log. Nothing in the game changes.
     *
     * @return list<ActionDeclaration>
     */
    private static function observation(): array
    {
        return [
            new ActionDeclaration(
                code: 'Inspect',
                family: 'observation',
                capability: 'action.inspect_actor',
                promptName: 'Inspect',
                description: 'Inspect a nearby actor or being for identity, condition and state. Use current_observed_equipment for captured visible gear; this action does not refresh an actor\'s equipment.',
                returnMessage: '#SYNTH_NAME# inspects #TARGET# and see this: #RESULT#',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Nearby NPC, actor, or being to inspect more closely',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
                followup: [
                    'enabled' => true,
                    'arg_name' => 'target',
                    'prompt' => 'Reply with one short in-character observation using the inspect result below. Do not ask follow-up questions.',
                ],
            ),
            new ActionDeclaration(
                code: 'InspectSurroundings',
                family: 'observation',
                capability: 'action.inspect_surroundings',
                promptName: 'Inspect_Surroundings',
                description: 'Look around and assess who or what is nearby, including people, creatures, and possible threats.',
                returnMessage: '#SYNTH_NAME# takes a look around and see this: #RESULT#',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
                followup: [
                    'enabled' => true,
                    'arg_name' => 'target',
                    'prompt' => 'Reply with one short in-character observation about the surroundings using the tool result below. Do not ask follow-up questions.',
                ],
            ),
            // Offered only while ACTION_USE_PIPVISION is on and a vision connector is set (UsePipVision). The game takes
            // one PipVision picture and the NPC answers about it in a bound reaction, so there is no follow-up here.
            new ActionDeclaration(
                code: 'UsePipVision',
                family: 'observation',
                capability: 'action.use_pipvision',
                promptName: 'Use_PipVision',
                description: 'Look at what #PLAYER_NAME# is looking at right now, when #PLAYER_NAME# asks what you see or think of it.',
                returnMessage: '#SYNTH_NAME# takes a look.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'required' => [],
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep blank.',
                        ],
                    ],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 300,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'CheckInventory',
                family: 'observation',
                capability: 'action.check_inventory',
                promptName: 'Check_Inventory',
                description: 'Search #SYNTH_NAME#\'s own captured inventory for items or counts, including items omitted from the short prompt preview. This does not inspect the player\'s inventory. Answer questions about the player\'s visible gear from current_observed_equipment with Talk when captured. A partial observation cannot prove absence.',
                returnMessage: '#SYNTH_NAME#\'s INVENTORY:#RESULT#',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Literal item name or FormID text to match, not an actor or category. Leave empty to return all captured inventory stacks.',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
                followup: [
                    'enabled' => true,
                    'arg_name' => 'target',
                    'prompt' => 'Reply with one short in-character line about the inventory result below. Do not ask follow-up questions.',
                ],
            ),
            new ActionDeclaration(
                code: 'ReadQuests',
                family: 'observation',
                capability: 'action.read_quests',
                promptName: 'Read_Quests',
                description: 'Only use if #PLAYER_NAME# explicitly asks about a quest. Read the quest log and get information about current quests.',
                returnMessage: '',
                scopes: ['npc', 'follower', 'narrator'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'id_quest' => [
                            'type' => 'string',
                            'description' => 'Specific quest to read. Leave blank to read current quests.',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
                followup: [
                    'enabled' => true,
                    'arg_name' => 'id_quest',
                    'prompt' => 'Reply with one short in-character line about the quest result below. Do not ask follow-up questions.',
                ],
            ),
        ];
    }

    /**
     * Gear: The NPC's own equipment and consumables.
     *
     * @return list<ActionDeclaration>
     */
    private static function gear(): array
    {
        return [
            new ActionDeclaration(
                code: 'EquipItem',
                family: 'gear',
                capability: 'action.equip_item',
                promptName: 'Equip_Item',
                description: '#SYNTH_NAME# equips a weapon or wearable item already present in their inventory. Use the exact item name from <inventory>.',
                returnMessage: '#SYNTH_NAME# equips #ITEM#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'item' => [
                            'type' => 'string',
                            'description' => 'Exact weapon or wearable item name from <inventory> to equip.',
                        ],
                    ],
                    'required' => ['item'],
                ],
                receipt: 'inventory_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'UnequipItem',
                family: 'gear',
                capability: 'action.unequip_item',
                promptName: 'Unequip_Item',
                description: '#SYNTH_NAME# removes a currently equipped weapon or wearable item. Use the exact equipped item name from <inventory>.',
                returnMessage: '#SYNTH_NAME# removes #ITEM#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'item' => [
                            'type' => 'string',
                            'description' => 'Exact currently equipped weapon or wearable item name from <inventory> to remove.',
                        ],
                    ],
                    'required' => ['item'],
                ],
                receipt: 'inventory_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'Consume',
                family: 'gear',
                capability: 'action.consume',
                promptName: 'Consume',
                description: '#SYNTH_NAME# consumes food, drink, chems, or another aid item from inventory. Use the exact inventory item name in the target field.',
                returnMessage: '#SYNTH_NAME# consumes an item from inventory.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'REQUIRED: Exact name of the food, drink, chem, or aid item from <inventory> to consume.',
                        ],
                        'item' => [
                            'type' => 'string',
                            'description' => 'Optional fallback copy of the same inventory item name if target is empty.',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'inventory_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'PickupItem',
                family: 'gear',
                capability: 'action.pickup_item',
                promptName: 'Pickup_Item',
                description: '#SYNTH_NAME# picks up a specific item from the ground. Use the exact RefID:ItemName format from nearby_items or from the representative RefID shown in ITEM DESCRIPTIONS when the nearby item list is grouped (e.g. 0x12345:9mm Pistol).',
                returnMessage: '#SYNTH_NAME# picks up #ITEM#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Target actor (leave empty for PickupItem)',
                        ],
                        'item' => [
                            'type' => 'string',
                            'description' => 'REQUIRED: Exact RefID:ItemName from <nearby_items> or from the representative RefID shown in ITEM DESCRIPTIONS when nearby items are grouped (e.g., 0x12345:9mm Pistol). Must match format exactly.',
                        ],
                        'amount' => [
                            'type' => 'integer',
                            'description' => 'Optional quantity to pick up when multiple matching items are stacked or grouped.',
                        ],
                    ],
                    'required' => ['item'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            // Off by default (it moves a world item into the NPC's inventory). Offered only on a direct flat player line while
            // the player holds exactly one item with the grab key (TakeHeldItem); the game captured that item, so there is
            // no argument and the server never moves an item.
            new ActionDeclaration(
                code: 'TakeHeldItem',
                family: 'gear',
                capability: 'action.take_held_item',
                promptName: 'Take_Held_Item',
                description: 'Take the item #PLAYER_NAME# is holding in their hands right now. Use it when #PLAYER_NAME# offers or hands it to you, or asks you to take it, and you accept. You walk to #PLAYER_NAME# if needed and take it. It takes no target, item or amount.',
                returnMessage: '#SYNTH_NAME# takes the item #PLAYER_NAME# is holding.',
                scopes: ['npc', 'follower'],
                activated: false,
                parameters: [
                    'type' => 'object',
                    'required' => [],
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep blank.',
                        ],
                    ],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            // Off by default. Offered only when the player describes an action on the wheel (InteractRecipe). The model names a
            // recipe; the server supplies its effects and the flat game applies them to the answering NPC.
            new ActionDeclaration(
                code: 'InteractRecipe',
                family: 'gear',
                capability: 'action.interact_recipe',
                promptName: 'Interact_Recipe',
                description: 'Let what #PLAYER_NAME# just did treat your injuries. Use it only when #PLAYER_NAME# physically tends to you (bandages you, sets a limb, gives you medicine) and you accept. It affects only you. Put the exact name of the one treatment that matches in target.',
                returnMessage: '#SYNTH_NAME# lets #PLAYER_NAME# treat their injuries.',
                scopes: ['npc', 'follower'],
                activated: false,
                parameters: [
                    'type' => 'object',
                    'required' => ['target'],
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'The exact name of one listed treatment.',
                        ],
                    ],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'SheatheWeapon',
                family: 'gear',
                capability: 'action.sheathe_weapon',
                promptName: 'Sheathe_Weapon',
                description: 'Sheathes/put away current weapon',
                returnMessage: 'Sheathes/put away current weapon',
                scopes: ['follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
        ];
    }

    /**
     * Transfers and trade: Items and caps moving between the NPC and someone else.
     *
     * @return list<ActionDeclaration>
     */
    private static function transfers(): array
    {
        return [
            new ActionDeclaration(
                code: 'GiveItemTo',
                family: 'transfers',
                capability: 'action.give_item_to',
                promptName: 'Give_Item_To',
                description: '#SYNTH_NAME# gives a specific item from inventory to another actor or #PLAYER_NAME#. REQUIRED: Must include \'item\' field with exact item name from <inventory> tag, and \'target\' field with recipient name.',
                returnMessage: '#SYNTH_NAME# gives #ITEM# to #TARGET#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Target NPC, Actor, or being to receive the item',
                        ],
                        'item' => [
                            'type' => 'string',
                            'description' => 'REQUIRED: Exact name of item from <inventory> tag. Must match item name exactly.',
                        ],
                        'amount' => [
                            'type' => 'integer',
                            'description' => 'Number of items to give (default: 1). Cannot exceed quantity in <inventory>.',
                        ],
                    ],
                    'required' => ['target', 'item'],
                ],
                receipt: 'transfer_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'GiveCapsTo',
                family: 'transfers',
                capability: 'action.give_caps_to',
                promptName: 'Give_Caps_To',
                description: '#SYNTH_NAME# gives caps to another actor or #PLAYER_NAME#. REQUIRED: include the recipient in \'target\' and the caps amount in \'amount\' or \'item\'.',
                returnMessage: '#SYNTH_NAME# gives #AMOUNT# caps to #TARGET#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Target NPC, Actor, or #PLAYER_NAME# who receives the caps.',
                        ],
                        'item' => [
                            'type' => 'string',
                            'description' => 'Optional caps amount as a number string if amount is not used.',
                        ],
                        'amount' => [
                            'type' => 'integer',
                            'description' => 'Caps amount to give.',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'transfer_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'TakeCapsFromPlayer',
                family: 'transfers',
                capability: 'action.take_caps_from_player',
                promptName: 'Take_Caps_From_#PLAYER_NAME#',
                description: '#SYNTH_NAME# takes the specified amount of caps from #PLAYER_NAME# once #PLAYER_NAME# agrees. Infer the amount from context.',
                returnMessage: '#PLAYER_NAME# gave #TARGET# caps to #SYNTH_NAME#. If this is a transaction, maybe GiveItemTo is needed.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'amount' => [
                            'type' => 'string',
                            'description' => 'Caps amount to take from #PLAYER_NAME#.',
                        ],
                    ],
                    'required' => ['amount'],
                ],
                receipt: 'transfer_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'TakeItemFromPlayer',
                family: 'transfers',
                capability: 'action.take_item_from_player',
                promptName: 'TakeItemFromPlayer',
                description: 'Accept an item the player explicitly offers from their pack as a gift into your own inventory. Use the exact observed player item, target Player, and optional integer amount. Decide whether to accept and how valuable it is from your own biography, personality, needs and goals. Never claim receipt before the result.',
                returnMessage: 'React to the verified gift transfer result as yourself; a failed transfer is not a received gift.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Player who explicitly offered the gift; always use Player',
                        ],
                        'item' => [
                            'type' => 'string',
                            'description' => 'REQUIRED: Exact name of item from the captured player inventory. Must match item name exactly.',
                        ],
                        'amount' => [
                            'type' => 'integer',
                            'description' => 'Number of items to accept (default: 1). Cannot exceed quantity in <inventory>.',
                        ],
                    ],
                    'required' => ['target', 'item'],
                ],
                receipt: 'transfer_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'Barter',
                family: 'transfers',
                capability: 'action.barter',
                promptName: 'Barter',
                description: '#SYNTH_NAME# offers to sell #PLAYER_NAME# one unit of one item from #SYNTH_NAME#\'s own inventory for caps. The player then confirms or cancels in a box; nothing moves without a Yes. Never claim the sale happened before the result.',
                returnMessage: '#SYNTH_NAME# offered #ITEM# to #TARGET# for caps; the player\'s answer follows.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'The player being sold to.',
                        ],
                        'item' => [
                            'type' => 'string',
                            'description' => 'Exact name of an item in your own <inventory>. One unit is offered.',
                        ],
                        'amount' => [
                            'type' => 'integer',
                            'description' => 'Price in caps, a whole number from 1 to 100000 that fits the item\'s value.',
                        ],
                    ],
                    'required' => ['target', 'item', 'amount'],
                ],
                receipt: 'transfer_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
                suppressPlaceholderInfoAction: true,
            ),
            new ActionDeclaration(
                code: 'OpenInventory',
                family: 'transfers',
                capability: 'action.open_inventory',
                promptName: 'Open_Inventory',
                description: 'Open #SYNTH_NAME#\'s inventory for free item exchange with #PLAYER_NAME#.',
                returnMessage: 'Opens #SYNTH_NAME#\'s inventory for item exchange with #PLAYER_NAME#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'transfer_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
                suppressPlaceholderInfoAction: true,
            ),
        ];
    }

    /**
     * Combat: Starting a fight or giving one up.
     *
     * @return list<ActionDeclaration>
     */
    private static function combat(): array
    {
        return [
            new ActionDeclaration(
                code: 'Attack',
                family: 'combat',
                capability: 'action.attack',
                promptName: 'Attack',
                description: 'Attack with intention to kill a target actor or entity.',
                returnMessage: '#SYNTH_NAME# attacks #TARGET#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Target NPC, Actor, or being',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'Surrender',
                family: 'combat',
                capability: 'action.surrender',
                promptName: 'Surrender',
                description: 'Yield to #PLAYER_NAME# and stop fighting: lower your weapon and stop attacking. Only while you are fighting #PLAYER_NAME#.',
                returnMessage: '#SYNTH_NAME# surrenders to #PLAYER_NAME#.',
                scopes: ['npc'],
                activated: false,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
        ];
    }

    /**
     * Conversation: Ending the conversation or reading a text aloud.
     *
     * @return list<ActionDeclaration>
     */
    private static function conversation(): array
    {
        return [
            new ActionDeclaration(
                code: 'EndConversation',
                family: 'conversation',
                capability: 'action.end_conversation',
                promptName: 'End_Conversation',
                description: '#SYNTH_NAME# ends the conversation and becomes unavailable to talk for a short time.',
                returnMessage: '#SYNTH_NAME# ends the conversation.',
                scopes: ['npc'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Keep it blank',
                        ],
                    ],
                    'required' => [],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'ReadBook',
                family: 'conversation',
                capability: 'action.read_book',
                promptName: 'Read_Aloud',
                description: 'Read a terminal entry, note or book aloud to #PLAYER_NAME#. Only when #PLAYER_NAME# asks you to read it, and only a text you saw #PLAYER_NAME# read. Do not quote the text yourself.',
                returnMessage: '#SYNTH_NAME# reads #TARGET# aloud.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'The exact title of the terminal entry, note or book to read.',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'server_action',
            ),
            new ActionDeclaration(
                code: 'PerformSong',
                family: 'conversation',
                capability: 'action.perform_song',
                promptName: 'PerformSong',
                description: 'Perform a sung song now when asked for a song. Introduce its subject in one short spoken sentence using relevant public details you know. Do not write the lyrics, just indicate your intention to sing. Never select this for talk about music or a future performance.',
                returnMessage: '#SYNTH_NAME# performs a song.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'required' => [],
                    'properties' => [],
                    'additionalProperties' => false,
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'server_action',
            ),
        ];
    }

    /**
     * Tasks and routine: Taking on and closing tasks, remembering places, going back to one and keeping a daily routine.
     *
     * Everything but Go_To_Place is the server's own (managers/NpcTaskManager): nothing reaches the game.
     *
     * @return list<ActionDeclaration>
     */
    private static function tasks(): array
    {
        return [
            new ActionDeclaration(
                code: 'CreateTask',
                family: 'tasks',
                capability: 'action.create_task',
                promptName: 'Create_Task',
                description: 'Take on one task you just agreed to do later, such as meeting #PLAYER_NAME# somewhere, fetching or delivering something, or waiting until a time. Write the task itself as one short sentence. Only for a real promise, never for something you do right now.',
                returnMessage: '#SYNTH_NAME# takes on a task.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'The task in one short sentence (3 to 200 characters), such as "Meet the player at the Dugout Inn tonight".',
                        ],
                        'kind' => [
                            'type' => 'string',
                            'enum' => ['go', 'meet', 'fetch', 'deliver', 'wait', 'other'],
                            'description' => 'What kind of task it is.',
                        ],
                        'hours' => [
                            'type' => 'integer',
                            'description' => 'Game hours until it is due, 1 to 168. Leave out for no deadline.',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'server_action',
            ),
            new ActionDeclaration(
                code: 'ResolveTask',
                family: 'tasks',
                capability: 'action.resolve_task',
                promptName: 'Resolve_Task',
                description: 'Close one of your own open tasks listed in <npc_tasks>: done when it has really been carried out, failed when it can no longer be, dropped when you give it up.',
                returnMessage: '#SYNTH_NAME# closes a task.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'The task\'s number in <npc_tasks>.',
                        ],
                        'outcome' => [
                            'type' => 'string',
                            'enum' => ['done', 'failed', 'dropped'],
                            'description' => 'How the task ended.',
                        ],
                    ],
                    'required' => ['target', 'outcome'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'server_action',
            ),
            new ActionDeclaration(
                code: 'RememberPlace',
                family: 'tasks',
                capability: 'action.remember_place',
                promptName: 'Remember_Place',
                description: 'Remember the place you are in now under a short name of your own, so you can go back to it or keep a routine there. Only when #PLAYER_NAME# asks you to remember it or it matters to you.',
                returnMessage: '#SYNTH_NAME# remembers this place as #TARGET#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Your name for this place, 1 to 60 characters, such as "home" or "the bar".',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'server_action',
            ),
            new ActionDeclaration(
                code: 'GoToPlace',
                family: 'tasks',
                capability: 'action.go_to_place',
                promptName: 'Go_To_Place',
                description: 'Walk to one of the places you remember (listed in <npc_tasks>). Use only when you mean to leave for it now.',
                returnMessage: '#SYNTH_NAME# sets off for #TARGET#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'The exact name of a place you remember.',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 60,
                dispatch: 'plugin_command',
            ),
            // The vanilla workshop Move to one of the player's settlements (WorldManager\SettlementContext).
            new ActionDeclaration(
                code: 'SendToSettlement',
                family: 'tasks',
                capability: 'action.send_to_settlement',
                promptName: 'Send_To_Settlement',
                description: 'Go and live at one of the settlements #PLAYER_NAME# owns, when #PLAYER_NAME# asks you to move there and you agree.',
                returnMessage: '#SYNTH_NAME# moves to #TARGET#.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'The exact name of one of the settlements the player owns.',
                        ],
                    ],
                    'required' => ['target'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 60,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'SetSchedule',
                family: 'tasks',
                capability: 'action.set_schedule',
                promptName: 'Set_Schedule',
                description: 'Set your daily routine when #PLAYER_NAME# asks you to keep one: sleep or work every day between two game hours, at a place you remember (sleep may leave it out to use the nearest bed). Clear removes your whole routine.',
                returnMessage: '#SYNTH_NAME# changes the daily routine.',
                scopes: ['npc', 'follower'],
                activated: true,
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'activity' => [
                            'type' => 'string',
                            'enum' => ['sleep', 'work', 'meet', 'clear'],
                            'description' => 'What the routine entry is for. Meet is one meeting with the player at a place you remember, today or tomorrow, only when you both agreed on it.',
                        ],
                        'target' => [
                            'type' => 'string',
                            'description' => 'The exact name of a place you remember. Needed for work and meet.',
                        ],
                        'day' => [
                            'type' => 'string',
                            'enum' => ['today', 'tomorrow'],
                            'description' => 'Meet only: the game day of the meeting.',
                        ],
                        'from_hour' => [
                            'type' => 'integer',
                            'description' => 'Game hour it starts, 0 to 23.',
                        ],
                        'to_hour' => [
                            'type' => 'integer',
                            'description' => 'Game hour it ends, 0 to 23.',
                        ],
                    ],
                    'required' => ['activity'],
                ],
                receipt: 'action_result',
                confirmation: ActionDeclaration::CONFIRM_NONE,
                cooldownSeconds: 0,
                dispatch: 'server_action',
            ),
        ];
    }

    /**
     * Narrator and Cheat Mode: Narrator-only actions that create things or change the world. The player confirms each one first.
     *
     * @return list<ActionDeclaration>
     */
    private static function cheats(): array
    {
        return [
            new ActionDeclaration(
                code: 'DirectorCommand',
                family: 'cheats',
                capability: 'action.director_command',
                promptName: 'Director_Command',
                description: 'Send a short freeform instruction to the game director so it can stage a scene or event.',
                returnMessage: 'The director is preparing a scene instruction.',
                scopes: ['narrator'],
                activated: false,
                parameters: [
                    'type' => 'object',
                    'required' => ['instruction'],
                    'properties' => [
                        'instruction' => [
                            'type' => 'string',
                            'description' => 'Short freeform director brief describing the scene instruction or event to stage.',
                        ],
                    ],
                ],
                receipt: 'confirm_result',
                confirmation: ActionDeclaration::CONFIRM_PLAYER,
                cooldownSeconds: 0,
                dispatch: 'server_action',
            ),
            new ActionDeclaration(
                code: 'SpawnCaps',
                family: 'cheats',
                capability: 'action.spawn_caps',
                promptName: 'Spawn_Caps',
                description: 'Create caps and give them to #PLAYER_NAME# or another nearby actor.',
                returnMessage: '#TARGET# receives #AMOUNT# caps.',
                scopes: ['narrator'],
                activated: false,
                parameters: [
                    'type' => 'object',
                    'required' => ['amount'],
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Recipient actor. Leave blank to give the caps to #PLAYER_NAME#.',
                        ],
                        'amount' => [
                            'type' => 'integer',
                            'description' => 'Positive caps amount, maximum 1000000.',
                        ],
                    ],
                ],
                receipt: 'confirm_result',
                confirmation: ActionDeclaration::CONFIRM_PLAYER,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'SpawnItem',
                family: 'cheats',
                capability: 'action.spawn_item',
                promptName: 'Spawn_Item',
                description: 'Create a named item from the descriptions database and give it to #PLAYER_NAME# or another nearby actor.',
                returnMessage: '#TARGET# receives #ITEM#.',
                scopes: ['narrator'],
                activated: false,
                parameters: [
                    'type' => 'object',
                    'required' => ['item'],
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Recipient actor. Leave blank to give the item to #PLAYER_NAME#.',
                        ],
                        'item' => [
                            'type' => 'string',
                            'description' => 'Item name from the descriptions database.',
                        ],
                        'amount' => [
                            'type' => 'integer',
                            'description' => 'Quantity to create, default 1 and maximum 100.',
                        ],
                    ],
                ],
                receipt: 'confirm_result',
                confirmation: ActionDeclaration::CONFIRM_PLAYER,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'TeleportActor',
                family: 'cheats',
                capability: 'action.teleport_actor',
                promptName: 'Teleport_Actor',
                description: 'Teleport #PLAYER_NAME# or another nearby actor to a named synchronized location.',
                returnMessage: '#TARGET# teleports to #LOCATION#.',
                scopes: ['narrator'],
                activated: false,
                parameters: [
                    'type' => 'object',
                    'required' => ['location'],
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Actor to teleport. Leave blank to teleport #PLAYER_NAME#.',
                        ],
                        'location' => [
                            'type' => 'string',
                            'description' => 'Destination from the synchronized Fallout location database.',
                        ],
                    ],
                ],
                receipt: 'confirm_result',
                confirmation: ActionDeclaration::CONFIRM_PLAYER,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            new ActionDeclaration(
                code: 'KillTarget',
                family: 'cheats',
                capability: 'action.kill_target',
                promptName: 'Kill_Target',
                description: 'Kill a chosen nearby actor immediately.',
                returnMessage: '#TARGET# is killed.',
                scopes: ['narrator'],
                activated: false,
                parameters: [
                    'type' => 'object',
                    'required' => ['target'],
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Nearby actor to kill, including #PLAYER_NAME# when explicitly requested.',
                        ],
                    ],
                ],
                receipt: 'confirm_result',
                confirmation: ActionDeclaration::CONFIRM_PLAYER,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
            // A87-3 (CHIM 4 narrator_teleport_npc): the private narrator brings one registered NPC the player named to the
            // player, through the NPC editor's flat Bring here move (PrivateNarratorActions). Flat only, off by default.
            new ActionDeclaration(
                code: 'BringNpc',
                family: 'cheats',
                capability: 'action.bring_npc',
                promptName: 'Bring_NPC',
                description: 'Bring a registered NPC that #PLAYER_NAME# named to #PLAYER_NAME#\'s side.',
                returnMessage: '#TARGET# is brought to you.',
                scopes: ['narrator'],
                activated: false,
                parameters: [
                    'type' => 'object',
                    'required' => ['target'],
                    'properties' => [
                        'target' => [
                            'type' => 'string',
                            'description' => 'Name of the registered NPC to bring, as #PLAYER_NAME# said it.',
                        ],
                    ],
                ],
                receipt: 'confirm_result',
                confirmation: ActionDeclaration::CONFIRM_PLAYER,
                cooldownSeconds: 0,
                dispatch: 'plugin_command',
            ),
        ];
    }

}
