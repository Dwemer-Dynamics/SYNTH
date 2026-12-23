<?php

/**
 * Who takes part in learning from play: the Gameplay World Knowledge settings together with the NPCs that set their own
 * learns/tracked switch (on the NPC or its profile, resolved NPC -> profile -> global). Read once per event by
 * GameplayLearning.
 */
declare(strict_types=1);

namespace Synth\Managers\WorldKnowledgeManager;

use Synth\Core\Entities\System\Npc;

final class GameplayLearners
{
    /** @param array<string, array{learns: ?string, tracked: ?string}> $switches By name tag, only NPCs with their own value. */
    private function __construct(public readonly WorldKnowledgeGameplaySettings $settings, private readonly array $switches)
    {
    }

    public static function load(?object $db, string $playthrough): self
    {
        $switches = [];
        foreach (Npc::learningSwitches($db, $playthrough, WorldKnowledgeGameplaySettings::KEY_NPC_LEARNS,
            WorldKnowledgeGameplaySettings::KEY_NPC_TRACKED) as $row) {
            $switches[GameplayKnowledge::tag($row['npc_name'])] = ['learns' => $row['learns'], 'tracked' => $row['tracked']];
        }

        return new self(WorldKnowledgeGameplaySettings::load(), $switches);
    }

    /** Whether the NPC with this tag learns from play. */
    public function learns(string $tag): bool
    {
        return WorldKnowledgeGameplaySettings::boolValue($this->switches[$tag]['learns'] ?? null, $this->settings->npcLearnsDefault);
    }

    /** Whether others may learn about the NPC with this tag. */
    public function tracked(string $tag): bool
    {
        return WorldKnowledgeGameplaySettings::boolValue($this->switches[$tag]['tracked'] ?? null, $this->settings->npcTrackedDefault);
    }

    /**
     * The tags that learn, in order.
     *
     * @param list<string> $tags
     * @return list<string>
     */
    public function readers(array $tags): array
    {
        return array_values(array_filter($tags, fn (string $tag): bool => $this->learns($tag)));
    }

    /**
     * A severity rating of a new fact. With Rumors off it keeps no spread steps, so the fact stays with its audience.
     *
     * @param list<string> $regions
     * @param list<string> $factions the subject's factions (RumorSubject)
     * @return array<string, mixed>
     */
    public function rate(int $score, int $gamets, string $place, array $regions, array $factions = []): array
    {
        $rating = RumorSeverity::rate($score, $gamets, $place, $regions, $this->settings->severity, factions: $factions);

        return $this->settings->rumors ? $rating : ['spread' => []] + $rating;
    }
}
