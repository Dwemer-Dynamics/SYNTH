<?php

/**
 * Interact Recipe: the player describes doing something to an NPC on the wheel ("I bandage your arm"), and the NPC may
 * choose interact_recipe with the recipe that matches. The flat game then carries out the recipe's Fallout 4 effects
 * (InteractManager\InteractEffects) on the NPC and reports what each step did; the server turns that into the recipe's
 * narration.
 *
 * Off by default (activated=false). Offered only on a described wheel action (InteractManager\PlayerAction), to a game
 * that listed action.interact_recipe, while a recipe is switched on. The model names a recipe, never an effect or an
 * amount; the server reads those from InteractManager\InteractCompositions. The answering NPC is the only target, and no
 * extra model call is made. Adapted from CHIM 4 Interact compositions.
 */
declare(strict_types=1);

namespace Synth\Managers\ActionsManager;

use Synth\Managers\InteractManager\InteractCompositions;
use Synth\Managers\InteractManager\InteractEffects;
use Synth\Managers\InteractManager\PlayerAction;

final class InteractRecipe
{
    public const CODE = 'InteractRecipe';
    public const CAPABILITY = 'action.interact_recipe';

    /** One outcome per step, as the game reports them. */
    private const DETAIL_PATTERN = '/^recipe:((?:applied|failed|refused|skipped)(?:,(?:applied|failed|refused|skipped)){0,4})$/D';

    /** @param array<string, mixed> $event */
    public static function offered(?object $db, array $event): bool
    {
        return ($event['protocol_version'] ?? 1) === 2
            && ($event['runtime_variant'] ?? '') === 'flat'
            && PlayerAction::present($event)
            && in_array($event['payload']['control']['mode'] ?? 'STANDARD', ['STANDARD', 'WHISPER', 'CLOSE', 'SHOUT'], true)
            && in_array(self::CAPABILITY, $event['capabilities'] ?? [], true)
            && $db !== null && InteractCompositions::admitted($db) !== [];
    }

    /** The recipes this request may name and what each does, for the action's description. */
    public static function choices(?object $db): string
    {
        $choices = [];
        foreach (InteractCompositions::admitted($db) as $recipe) {
            $effects = array_map(static function (array $step): string {
                $definition = InteractEffects::definition($step['effect']);
                if ($definition === null) {
                    return (string) $step['effect'];
                }

                return sprintf($definition['about'], $step['value']);
            }, $recipe['steps']);
            $choices[] = self::label($recipe) . ' (' . implode(', ', $effects) . ')';
        }

        return implode('; ', $choices);
    }

    /**
     * The wire arguments of the switched-on recipe named $name (label or id), or null when that names none or several.
     *
     * @return array{recipe: string, revision: int, steps: list<array{effect: string, value: int|float, requires: list<int>, duration?: int, direction?: string, axis?: string}>}|null
     */
    public static function wireArguments(?object $db, string $name): ?array
    {
        $wanted = mb_strtolower(trim($name), 'UTF-8');
        $found = array_values(array_filter(InteractCompositions::admitted($db), static fn (array $recipe): bool =>
            $wanted === $recipe['id'] || $wanted === mb_strtolower(self::label($recipe), 'UTF-8')));
        if (count($found) !== 1) return null;

        return ['recipe' => $found[0]['id'], 'revision' => $found[0]['rev'], 'steps' => array_map(static function (array $step): array {
            $wire = ['effect' => $step['effect'], 'value' => $step['value'], 'requires' => $step['requires']];
            if (isset($step['duration']) && is_int($step['duration']) && $step['duration'] > 0) {
                $wire['duration'] = $step['duration'];
            }
            if (isset($step['direction']) && is_string($step['direction']) && $step['direction'] !== '') {
                $wire['direction'] = $step['direction'];
            }
            if (isset($step['axis']) && is_string($step['axis']) && $step['axis'] !== '') {
                $wire['axis'] = $step['axis'];
            }

            return $wire;
        }, $found[0]['steps'])];
    }

    /**
     * The result text the NPC and history see: the recipe's narration for what the game says each step did. A recipe
     * edited since gives a plain line instead, and so does a detail outside the grammar.
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $row The issued action.
     */
    public static function boundResultDetail(?object $db, array $event, array $row): string
    {
        $actor = trim(strval($row['actor_name'] ?? ''));
        if ($actor === '') $actor = 'the NPC';
        $detail = strval($event['payload']['result']['detail'] ?? '');
        if (preg_match(self::DETAIL_PATTERN, $detail, $match) !== 1) {
            return "The treatment had no confirmed effect on {$actor}. Do not assume it worked.";
        }
        $outcomes = explode(',', $match[1]);
        $arguments = $row['arguments'] ?? null;
        if (is_string($arguments)) $arguments = json_decode($arguments, true);
        $recipe = is_string($arguments['recipe'] ?? null) ? InteractCompositions::find($db, $arguments['recipe']) : null;
        if ($recipe === null || $recipe['rev'] !== ($arguments['revision'] ?? null) || count($recipe['steps']) !== count($outcomes)) {
            return match (true) {
                in_array('applied', $outcomes, true) => "The treatment helped {$actor}.",
                in_array('failed', $outcomes, true) => "The treatment did not work on {$actor}.",
                default => "There was nothing to treat on {$actor}.",
            };
        }

        return self::label($recipe) . " on {$actor}: " . self::narrate($recipe, $outcomes);
    }

    /**
     * CHIM's narration rule: when every step failed, the recipe's failure line; otherwise each applied step adds its
     * success line and each failed step its failure line. A refused step (nothing to treat) or a skipped one adds none.
     *
     * @param array<string, mixed> $recipe
     * @param list<string> $outcomes
     */
    private static function narrate(array $recipe, array $outcomes): string
    {
        if (array_unique($outcomes) === ['failed']) return $recipe['failure_narration'];
        $lines = [];
        foreach ($recipe['steps'] as $index => $step) {
            if ($outcomes[$index] === 'applied') $lines[] = $step['narration'];
            elseif ($outcomes[$index] === 'failed') $lines[] = $step['failure_narration'];
        }

        return $lines === [] ? 'There was nothing to treat.' : implode(' ', $lines);
    }

    /** A label on one line. */
    private static function label(array $recipe): string
    {
        return trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $recipe['label']));
    }
}
