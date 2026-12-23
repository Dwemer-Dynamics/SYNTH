<?php declare(strict_types=1);

namespace Synth\Tests\ContextManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\ContextManager\EventCommentCatalog;
use Synth\Managers\ContextManager\EventCommentSpeaker;

// The event-comment catalog and the order of the admission checks; no database.
final class EventCommentSpeakerTest extends TestCase
{
    private const NOW = 1_000_000.0;

    private static function npc(string $key, float $distance = 300.0, bool $follower = false, bool $sees = true): array
    {
        return ['key' => $key, 'distance' => $distance, 'follower' => $follower, 'sees_player' => $sees];
    }

    private static function speaker(array $types = ['levelup', 'combat_end', 'sleep']): EventCommentSpeaker
    {
        return new EventCommentSpeaker(static fn (string $key): array => $types);
    }

    public function testCatalogFactsAliasesAndFallbacks(): void
    {
        $this->assertSame('level_up', EventCommentCatalog::canonical('levelup'));
        $this->assertSame('woke_up', EventCommentCatalog::canonical('sleep'));
        $this->assertFalse(EventCommentCatalog::has('unknown_event'));
        $this->assertSame('Nora reached level 12 (previous observed level 11).',
            EventCommentCatalog::fact('level_up', ['player' => " Nora\n", 'level' => 12, 'previous' => 11]));
        $this->assertSame('Combat ended near the Sole Survivor. The cause and outcome are unknown.', EventCommentCatalog::fact('combat_end'));
        $this->assertStringNotContainsString('{', EventCommentCatalog::fact('lockpick', ['target' => '{x}']));
        $this->assertSame(3600, EventCommentCatalog::longestCooldown());
    }

    public function testChecksRunInOrder(): void
    {
        $line = static fn (?string $event, ?string $speaker, float $ago): array => ['event' => $event, 'speaker' => $speaker, 'at' => self::NOW - $ago];
        $one = [self::npc('A')];
        $speaker = self::speaker();

        $this->assertSame('gap', $speaker->choose('level_up', $one, [$line(null, 'B', 10)], self::NOW)['reason']);
        $this->assertSame('budget', $speaker->choose('level_up', $one,
            [$line(null, 'B', 40), $line(null, 'B', 100), $line(null, 'B', 500)], self::NOW)['reason']);
        $this->assertSame('cooldown', $speaker->choose('level_up', $one, [$line('level_up', 'B', 200)], self::NOW)['reason']);
        $this->assertSame('chosen', $speaker->choose('combat_end', $one, [$line('level_up', 'B', 200)], self::NOW)['reason']);
        $this->assertSame('disabled', self::speaker([])->choose('level_up', $one, [], self::NOW)['reason']);
        // woke_up is a party event: a non-follower never says it.
        $this->assertSame('disabled', $speaker->choose('woke_up', $one, [], self::NOW)['reason']);
        $this->assertSame('chosen', $speaker->choose('woke_up', [self::npc('A', follower: true)], [], self::NOW)['reason']);
        $this->assertSame('npc_cooldown', $speaker->choose('combat_end', $one, [$line('level_up', 'A', 60)], self::NOW)['reason']);
        // A bored line is not an event comment, so it starts no NPC cooldown.
        $this->assertSame('chosen', $speaker->choose('combat_end', $one, [$line(null, 'A', 60)], self::NOW)['reason']);
    }

    public function testScoringPrefersFollowersThenNearerAndAvoidsTheLastSpeaker(): void
    {
        $speaker = self::speaker();
        $pick = static fn (array $candidates, array $history = []): string
            => $speaker->choose('combat_end', $candidates, $history, self::NOW)['candidate']['key'];

        $this->assertSame('F', $pick([self::npc('N', 100.0), self::npc('F', 1500.0, true)]));
        $this->assertSame('B', $pick([self::npc('C', 400.0), self::npc('B', 200.0)]));
        $this->assertSame('B', $pick([self::npc('B', 200.0), self::npc('A', 200.0, sees: false)]));
        $this->assertSame('N', $pick([self::npc('F', 100.0, true), self::npc('N', 100.0, true)],
            [['event' => null, 'speaker' => 'F', 'at' => self::NOW - 120]]));
    }

    public function testCandidatesComeFromCalmLivingActorsOfTheContext(): void
    {
        $actor = static fn (string $form): array => ['form_id' => $form, 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save-1'];
        $state = static fn (string $form, array $extra = []): array => $extra + ['actor' => $actor($form), 'alive' => true,
            'in_combat' => false, 'hostile_to_player' => false, 'teammate' => false, 'distance' => 250, 'line_of_sight' => 'visible'];
        $payload = ['player' => $actor('0x00000014'), 'actor_states' => [
            $state('0x00000014'),
            $state('0x0002F25E', ['teammate' => true]),
            $state('0x0001A4D7', ['in_combat' => true]),
            $state('0x0001A4D8', ['alive' => false]),
            $state('0x0001A4D9', ['hostile_to_player' => true]),
            $state('0x0001A4DA', ['line_of_sight' => 'blocked', 'distance' => -1]),
        ]];

        $candidates = EventCommentSpeaker::candidatesFromContext($payload);
        $this->assertSame(['0X0002F25E|fallout4.esm|save-1', '0X0001A4DA|fallout4.esm|save-1'], array_column($candidates, 'key'));
        $this->assertTrue($candidates[0]['follower']);
        $this->assertSame([false, 0.0], [$candidates[1]['sees_player'], $candidates[1]['distance']]);
        $this->assertSame([], EventCommentSpeaker::candidatesFromContext($payload, ['0X99999999|fallout4.esm|save-1']));
        $this->assertNull(EventCommentSpeaker::key(['form_id' => '0x1', 'origin_plugin' => '']));
    }
}
