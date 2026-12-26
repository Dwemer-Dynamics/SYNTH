<?php

declare(strict_types=1);

namespace Synth\Tests\CharacterManager;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Synth\Core\AdmittedTurn;
use Synth\Core\CharacterKey;
use Synth\Core\PlacedCharacter;
use Synth\Core\TurnRequest;
use Synth\Managers\CharacterManager\FillerVoices;

require_once dirname(__DIR__, 2) . '/managers/ListenerManager/Native/synth_ingress.php';
require_once dirname(__DIR__, 2) . '/core/entities/dialogue.php';

/**
 * Verifies FillerVoices::snapshot() admits both text and voice player turns (input_text & input_audio)
 * matching client FillerTurn::prepare(), while refusing non-ordinary modes, non-normal audience,
 * selected_reply/player_action payloads, and player2 connectors.
 */
final class FillerVoicesTest extends TestCase
{
    /**
     * @param array<string, mixed> $eventOverrides
     * @param array<string, mixed> $connectorOverrides
     * @param array<string, mixed>|null $exactPayload
     */
    private static function makeTurn(
        array $eventOverrides = [],
        array $connectorOverrides = [],
        ?array $exactPayload = null
    ): array
    {
        $identity = [
            'form_id' => '0x00002F1F',
            'origin_plugin' => 'Fallout4.esm',
            'playthrough_id' => 'save-filler-1',
            'display_name' => 'Piper',
        ];
        $event = array_replace_recursive([
            'schema' => 'synth.event.v2',
            'protocol_version' => 2,
            'type' => 'input_text',
            'session_id' => 'sess-filler-1',
            'request_id' => 'req-filler-1',
            'turn_id' => 'turn-filler-1',
            'generation' => 1,
            'game' => 'fo4',
            'runtime_variant' => 'flat',
            'client_version' => '0.1.0',
            'runtime_version' => '1.10.163',
            'context_sequence' => 3,
            'capabilities' => [
                'dialogue.turn_ownership',
                'dialogue.native_turn',
                'dialogue.filler.v1',
            ],
            'payload' => [
                'intent' => 'conversation',
                'text' => 'Hey Piper, what do you think?',
                'control' => ['mode' => 'STANDARD'],
            ],
        ], $eventOverrides);
        if ($exactPayload !== null) {
            $event['payload'] = $exactPayload;
        }

        $context = [
            'player' => [
                'form_id' => '0x00000014',
                'origin_plugin' => 'Fallout4.esm',
                'playthrough_id' => 'save-filler-1',
                'display_name' => 'Sole Survivor',
            ],
            'target' => $identity,
            'payload' => [],
        ];

        $ref = new ReflectionClass(\SYNTHClaimedRequest::class);
        $claim = $ref->newInstanceWithoutConstructor();
        $prop = $ref->getProperty('event');
        $prop->setValue($claim, $event);

        $key = CharacterKey::of($identity);
        self::assertNotNull($key);
        $character = new PlacedCharacter(
            $key,
            $identity,
            42,
            ['id' => 7, 'npc_name' => 'Piper'],
            ['id' => 3],
            $connectorOverrides + ['driver' => 'openrouterjson']
        );
        $turn = new AdmittedTurn(
            new TurnRequest($event, $context),
            $character,
            ['TTSFUNCTION' => 'xtts-fastapi', 'TTS_NPC_RESOLVED_VOICE' => 'piper']
        );

        return [$claim, $turn];
    }

    public function testAcceptsBothInputTextAndInputAudioTurns(): void
    {
        [$textClaim, $textTurn] = self::makeTurn();
        $textSnapshot = FillerVoices::snapshot($textClaim, $textTurn);
        self::assertIsArray($textSnapshot);
        self::assertSame(7, $textSnapshot['npc']);
        self::assertSame('0x00002F1F', $textSnapshot['form']);

        // Voice turn (input_audio): carries synth.media.v1 media, no intent field, optional name_candidates and WHISPER mode.
        [$audioClaim, $audioTurn] = self::makeTurn(
            ['type' => 'input_audio'],
            [],
            [
                'media' => [
                    'schema' => 'synth.media.v1',
                    'media_id' => 'media-1',
                    'content_type' => 'audio/wav',
                    'sha256' => str_repeat('a', 64),
                    'size' => 128,
                ],
                'conversation_id' => 'conv-1',
                'control' => ['mode' => 'WHISPER', 'audience' => 'normal'],
                'name_candidates' => [
                    ['form_id' => '0x00002F1F', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save-filler-1', 'display_name' => 'Piper'],
                    ['form_id' => '0x00002F25', 'origin_plugin' => 'Fallout4.esm', 'playthrough_id' => 'save-filler-1', 'display_name' => 'Nick'],
                ],
            ]
        );

        $audioSnapshot = FillerVoices::snapshot($audioClaim, $audioTurn);
        self::assertIsArray($audioSnapshot);
        self::assertSame(7, $audioSnapshot['npc']);
        self::assertSame('Fallout4.esm', $audioSnapshot['plugin']);
    }

    public function testRejectsNonOrdinaryModesSpecialPayloadsAndPlayer2(): void
    {
        [$autoClaim, $autoTurn] = self::makeTurn(['payload' => ['control' => ['mode' => 'AUTOCHAT']]]);
        self::assertNull(FillerVoices::snapshot($autoClaim, $autoTurn));

        [$audClaim, $audTurn] = self::makeTurn(['payload' => ['control' => ['mode' => 'STANDARD', 'audience' => 'everyone']]]);
        self::assertNull(FillerVoices::snapshot($audClaim, $audTurn));

        [$sugClaim, $sugTurn] = self::makeTurn(['payload' => ['selected_reply' => true]]);
        self::assertNull(FillerVoices::snapshot($sugClaim, $sugTurn));

        [$actClaim, $actTurn] = self::makeTurn(['payload' => ['player_action' => ['item' => 'Stimpak', 'count' => 1]]]);
        self::assertNull(FillerVoices::snapshot($actClaim, $actTurn));

        [$p2Claim, $p2Turn] = self::makeTurn([], ['driver' => 'player2']);
        self::assertNull(FillerVoices::snapshot($p2Claim, $p2Turn));
    }

    public function testRejectsMalformedControlMediaCandidatesAndEmptyText(): void
    {
        // String control must return null (no TypeError).
        [$strCtrlClaim, $strCtrlTurn] = self::makeTurn([], [], ['text' => 'Hi', 'control' => 'AUTOCHAT']);
        self::assertNull(FillerVoices::snapshot($strCtrlClaim, $strCtrlTurn));

        // Empty control array or null mode must not fall back to STANDARD.
        [$emptyCtrlClaim, $emptyCtrlTurn] = self::makeTurn([], [], ['text' => 'Hi', 'control' => []]);
        self::assertNull(FillerVoices::snapshot($emptyCtrlClaim, $emptyCtrlTurn));

        // Empty or whitespace-only text must be rejected.
        [$emptyTextClaim, $emptyTextTurn] = self::makeTurn([], [], ['text' => '   ']);
        self::assertNull(FillerVoices::snapshot($emptyTextClaim, $emptyTextTurn));

        // input_audio without valid media or with disallowed intent must be rejected.
        [$noMediaClaim, $noMediaTurn] = self::makeTurn(['type' => 'input_audio'], [], []);
        self::assertNull(FillerVoices::snapshot($noMediaClaim, $noMediaTurn));

        [$badMediaClaim, $badMediaTurn] = self::makeTurn(['type' => 'input_audio'], [], ['media' => ['content_type' => 'image/jpeg', 'size' => 10]]);
        self::assertNull(FillerVoices::snapshot($badMediaClaim, $badMediaTurn));

        [$voiceIntentClaim, $voiceIntentTurn] = self::makeTurn(['type' => 'input_audio'], [], [
            'media' => ['content_type' => 'audio/wav', 'size' => 128],
            'intent' => 'conversation',
        ]);
        self::assertNull(FillerVoices::snapshot($voiceIntentClaim, $voiceIntentTurn));

        // Malformed name_candidates (non-list, too few, or non-array items) must be rejected.
        [$badCandClaim, $badCandTurn] = self::makeTurn(['type' => 'input_audio'], [], [
            'media' => ['content_type' => 'audio/wav', 'size' => 128],
            'name_candidates' => [null, null],
        ]);
        self::assertNull(FillerVoices::snapshot($badCandClaim, $badCandTurn));
    }
}
