<?php

/**
 * Tunable sentiment parameters for one NPC, resolved through NPC -> profile -> global -> safe default cascade.
 *
 * Changing a parameter never alters any decision model request body, so recalculations after parameter edits
 * are answered directly from the SHA-256 reply cache.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

use InvalidArgumentException;
use Synth\Managers\ConfigManager\ConfigManager;

final readonly class SentimentParameters
{
    public const KEY_REACTION_STRENGTH = 'SENTIMENTS_REACTION_STRENGTH';
    public const KEY_MIN_REACTION = 'SENTIMENTS_MIN_REACTION';
    public const KEY_FADE_DAYS = 'SENTIMENTS_FADE_DAYS';
    public const KEY_PROMPT_MIN_FEELING = 'SENTIMENTS_PROMPT_MIN_FEELING';
    public const KEY_PROMPT_FEELINGS = 'SENTIMENTS_PROMPT_FEELINGS';

    public function __construct(
        public float $reactionStrength = SentimentRules::INITIAL_MULTIPLIER,
        public float $minimumReaction = SentimentRules::MIN_MULTIPLIER,
        public int $fadeGamets = SentimentRules::SILENCE_DECAY_GAMETS,
        public float $combatStrength = SentimentRules::COMBAT_MULTIPLIER,
        public float $combatRecovery = SentimentRules::COMBAT_RECOVERY_RATE,
        public float $repeatedDiaryFactor = SentimentRules::REPEATED_DIARY_FACTOR,
        public int $hirerFadeGamets = SentimentClassifier::HIRER_DECAY_GAMETS,
        public int $promptMinFeeling = 15,
        public int $promptFeelings = 5,
    ) {
        if (!is_finite($reactionStrength) || $reactionStrength <= 0
            || !is_finite($minimumReaction) || $minimumReaction < 0
            || $fadeGamets < 0
            || !is_finite($combatStrength) || $combatStrength < 0
            || !is_finite($combatRecovery) || $combatRecovery < 0 || $combatRecovery > 1
            || !is_finite($repeatedDiaryFactor) || $repeatedDiaryFactor < 0
            || $hirerFadeGamets <= 0
            || $promptMinFeeling < 0 || $promptMinFeeling > 100
            || $promptFeelings < 0 || $promptFeelings > count(SentimentClassifier::DIMENSIONS)) {
            throw new InvalidArgumentException('A sentiment parameter is out of range.');
        }
    }

    /**
     * Resolves the effective parameters for one NPC: NPC overrides -> profile overrides -> Global -> defaults.
     */
    public static function forNpc(?ConfigManager $config, int $npcId, ?object $db = null): self
    {
        $defaults = new self();
        $reactionStrength = SentimentManager::readNpcFloat(
            $config,
            $npcId,
            self::KEY_REACTION_STRENGTH,
            ['sentiments_reaction_strength', 'relationships.sentiments.reaction_strength'],
            $defaults->reactionStrength,
            0.05,
            50.0,
            $db
        );
        $minReaction = SentimentManager::readNpcFloat(
            $config,
            $npcId,
            self::KEY_MIN_REACTION,
            ['sentiments_min_reaction', 'relationships.sentiments.min_reaction'],
            $defaults->minimumReaction,
            0.0,
            50.0,
            $db
        );
        $fadeDays = SentimentManager::readNpcFloat(
            $config,
            $npcId,
            self::KEY_FADE_DAYS,
            ['sentiments_fade_days', 'relationships.sentiments.fade_days'],
            $defaults->fadeDays(),
            0.0,
            36500.0,
            $db
        );
        $promptMinFeeling = SentimentManager::readNpcInt(
            $config,
            $npcId,
            self::KEY_PROMPT_MIN_FEELING,
            ['sentiments_prompt_min_feeling', 'relationships.sentiments.prompt_min_feeling'],
            $defaults->promptMinFeeling,
            0,
            100,
            $db
        );
        $promptFeelings = SentimentManager::readNpcInt(
            $config,
            $npcId,
            self::KEY_PROMPT_FEELINGS,
            ['sentiments_prompt_feelings', 'relationships.sentiments.prompt_feelings'],
            $defaults->promptFeelings,
            0,
            count(SentimentClassifier::DIMENSIONS),
            $db
        );

        return new self(
            reactionStrength: $reactionStrength,
            minimumReaction: $minReaction,
            fadeGamets: (int) round($fadeDays * SentimentRules::GAMETS_PER_DAY),
            promptMinFeeling: $promptMinFeeling,
            promptFeelings: $promptFeelings,
        );
    }

    /**
     * Returns the silence fade time in in-game days.
     */
    public function fadeDays(): float
    {
        return $this->fadeGamets / SentimentRules::GAMETS_PER_DAY;
    }

    /**
     * Builds a SentimentClassifier configured with these parameters (including custom Hirer fade duration).
     */
    public function classifier(): SentimentClassifier
    {
        if ($this->hirerFadeGamets === SentimentClassifier::HIRER_DECAY_GAMETS) {
            return new SentimentClassifier();
        }
        $hirer = SentimentClassifier::LABEL_METADATA['Hirer'];
        $hirer['decay']['duration'] = $this->hirerFadeGamets;

        return new SentimentClassifier([], ['Hirer' => $hirer]);
    }

    /**
     * Effective settings summary for the NPC editor and HTML report.
     *
     * @return array{reaction_strength: float, min_reaction: float, fade_days: float, prompt_min_feeling: int, prompt_feelings: int}
     */
    public function summary(): array
    {
        return [
            'reaction_strength' => $this->reactionStrength,
            'min_reaction' => $this->minimumReaction,
            'fade_days' => round($this->fadeDays(), 2),
            'prompt_min_feeling' => $this->promptMinFeeling,
            'prompt_feelings' => $this->promptFeelings,
        ];
    }
}
