<?php

/**
 * One built-in SYNTH action, declared once in ActionDefinitions.
 *
 * The declaration owns everything the server needs to offer, resolve and check the action: the prompt row the model
 * sees (name, description, parameters), the follow-up text, who may be offered it (scopes), the game side of it
 * (wire name and capability), the receipt the game sends back, whether the player confirms it first, and its default
 * cooldown in game seconds.
 *
 * The Action Editor (core_action_custom) may override only the prompt text and activation; see ActionRegistry::merge().
 * Wire name, capability, scopes, receipt shape, confirmation and cooldown come from here and nowhere else.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

final class ActionDeclaration
{
    /** No confirmation: the game carries the action out when it accepts the line. */
    public const CONFIRM_NONE = 'none';

    /** The game asks the player first (action.player_confirm) and runs the action only after Yes. */
    public const CONFIRM_PLAYER = 'player_confirm';

    public const CONFIRMATIONS = [self::CONFIRM_NONE, self::CONFIRM_PLAYER];

    /** Where an action may be offered: an NPC turn, a follower turn, a narrator turn. */
    public const SCOPES = ['npc', 'follower', 'narrator'];

    /**
     * The receipt the game sends for the action (protocol/v2):
     * - action_result: synth.action.result.v1, status and detail only;
     * - inventory_result: synth.action.result.v2, with the acting NPC's inventory after the action;
     * - transfer_result: synth.action.transfer-result.v2, both inventories after a transfer;
     * - confirm_result: synth.action.confirm-result.v2, with the player's answer as receipt {outcome, reason}.
     */
    public const RECEIPTS = ['action_result', 'inventory_result', 'transfer_result', 'confirm_result'];

    /** plugin_command: the game carries it out. server_action: the server carries it out (Director). */
    public const DISPATCHES = ['plugin_command', 'server_action'];

    /** The longest cooldown a declaration may set, in game seconds (one game day). */
    public const MAX_COOLDOWN_SECONDS = 86400;

    /**
     * @param list<string> $scopes A subset of SCOPES.
     * @param array<string, mixed> $parameters The JSON schema of the model's arguments.
     * @param array<string, mixed>|null $followup The default follow-up settings shown in the Action Editor.
     */
    public function __construct(
        public readonly string $code,
        public readonly string $family,
        public readonly string $capability,
        public readonly string $promptName,
        public readonly string $description,
        public readonly string $returnMessage,
        public readonly array $scopes,
        public readonly bool $activated,
        public readonly array $parameters,
        public readonly string $receipt,
        public readonly string $confirmation,
        public readonly int $cooldownSeconds,
        public readonly string $dispatch,
        public readonly ?array $followup = null,
        public readonly bool $suppressPlaceholderInfoAction = false,
    ) {
    }

    /** The action's name on the wire: its capability without the "action." prefix (Inspect is inspect_actor). */
    public function wireName(): string
    {
        return substr($this->capability, strlen('action.'));
    }

    public function needsPlayerConfirm(): bool
    {
        return $this->confirmation === self::CONFIRM_PLAYER;
    }

    public function offeredIn(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /**
     * Tells whether a string argument is empty. Some models write "none", "null" or "n/a" in a
     * field the action does not use, often copying the "none" action name, so those count as empty.
     */
    public static function isBlankArgument(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['', 'none', 'null', 'n/a'], true);
    }

    /**
     * Replaces blank placeholder strings ("none", "null", "n/a") in string arguments with "".
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function normalizeBlankArguments(array $arguments): array
    {
        foreach ($arguments as $key => $value) {
            if (is_string($value) && self::isBlankArgument($value)) {
                $arguments[$key] = '';
            }
        }

        return $arguments;
    }

    /**
     * True when this action takes no model-supplied arguments (all properties absent or blank-only).
     */
    public function forbidsModelArguments(): bool
    {
        if (($this->parameters['required'] ?? []) !== []) {
            return false;
        }
        $properties = $this->parameters['properties'] ?? [];
        if (!is_array($properties) || $properties === []) {
            return true;
        }
        foreach ($properties as $property) {
            $desc = is_array($property) ? strtolower(trim((string) ($property['description'] ?? ''))) : '';
            if ($desc !== '' && !str_contains($desc, 'keep blank') && !str_contains($desc, 'keep it blank')
                && !str_contains($desc, 'leave empty')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The catalog metadata of the built-in row, exactly as the shipped seed stored it.
     *
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        $metadata = ['source' => 'functions.php', 'status' => 'active', 'builtin' => true, 'dispatch' => $this->dispatch];
        if ($this->cooldownSeconds > 0) {
            $metadata['cooldown_seconds'] = $this->cooldownSeconds;
        }
        if ($this->followup !== null) {
            $metadata['followup'] = $this->followup;
        }
        if ($this->suppressPlaceholderInfoAction) {
            $metadata['suppress_placeholder_infoaction'] = true;
        }

        return $metadata;
    }

    /**
     * The built-in catalog row, in the shape synthGetActionCatalogRowsByCode() returns.
     *
     * @return array<string, mixed>
     */
    public function row(): array
    {
        $metadata = $this->metadata();

        return [
            'code_name' => $this->code,
            'action_name' => $this->promptName,
            'description' => $this->description,
            'return_message' => $this->returnMessage,
            'available_to_npc' => $this->offeredIn('npc'),
            'available_to_followers' => $this->offeredIn('follower'),
            'available_to_narrator' => $this->offeredIn('narrator'),
            'is_activated' => $this->activated,
            'parameters_json' => $this->parameters,
            'metadata' => $metadata,
            'game_function' => ($metadata['dispatch'] ?? '') !== 'server_action',
            'import_version' => 0,
            'script_proxy_program' => [],
        ];
    }
}
