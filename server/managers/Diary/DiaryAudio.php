<?php

/**
 * On-demand bounded diary audio playback for NPC and private narrator diary entries (#712).
 *
 * Reads published diary text from the database only (no client text or voice overrides), chunks it on word
 * boundaries to at most VoicePreviewManager::MAX_TEXT_CHARACTERS (300) characters per section (parts 0..31),
 * synthesizes one WAV via VoicePreviewManager with privateText: true, and re-verifies that the active game
 * load and entry text did not change while the speech provider ran.
 */
declare(strict_types=1);

namespace Synth\Managers\Diary;

use DomainException;
use InvalidArgumentException;
use Synth\Core\DbManager\Dao\DiaryResultDao;
use Synth\Core\DbManager\Dao\NarratorDiaryDao;
use Synth\Core\DbManager\Dao\ProfileDao;
use Synth\Core\Entities\System\Profile;
use Synth\Managers\Narrator\PrivateNarratorProtocol;
use Synth\Managers\TtsStudio\VoicePreviewException;
use Synth\Managers\TtsStudio\VoicePreviewManager;

final class DiaryAudio
{
    public const MAX_PARTS = 32;
    private const ID_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/';

    /**
     * Synthesizes one WAV section of a published NPC or narrator diary entry.
     *
     * @param array<string, mixed> $input
     * @param (callable(array<string, mixed>, string): string)|null $synthesize Optional test seam returning WAV bytes
     * @return array{0: string, 1: bool} [wavBytes, hasMore]
     */
    public static function read(array $input, ?callable $synthesize = null, ?object $db = null): array
    {
        $authorKind = $input['author_kind'] ?? null;
        if (!in_array($authorKind, ['npc', 'narrator'], true)) {
            throw new InvalidArgumentException();
        }

        $playthroughId = $input['playthrough_id'] ?? null;
        $sessionId = $input['session_id'] ?? null;
        $entryRaw = $input['entry_id'] ?? null;
        $part = $input['part'] ?? null;

        if (!is_string($playthroughId) || preg_match(self::ID_PATTERN, $playthroughId) !== 1
            || !is_string($sessionId) || preg_match(self::ID_PATTERN, $sessionId) !== 1
            || !is_string($entryRaw) || preg_match('/\A[1-9][0-9]{0,17}\z/', $entryRaw) !== 1
            || !is_int($part) || $part < 0 || $part >= self::MAX_PARTS) {
            throw new InvalidArgumentException();
        }
        $entryId = (int) $entryRaw;

        if ($authorKind === 'narrator') {
            $allowed = ['playthrough_id', 'session_id', 'author_kind', 'definition_id', 'entry_id', 'part'];
            if (array_diff(array_keys($input), $allowed) !== [] || !PrivateNarratorProtocol::validDefinitionId($input['definition_id'] ?? null)) {
                throw new InvalidArgumentException();
            }
            $definitionId = (string) $input['definition_id'];
            $target = self::resolveNarratorEntry($playthroughId, $sessionId, $definitionId, $entryId, $db);
        } else {
            $allowed = ['playthrough_id', 'session_id', 'author_kind', 'character_id', 'npc_name', 'entry_id', 'part'];
            if (array_diff(array_keys($input), $allowed) !== []) {
                throw new InvalidArgumentException();
            }
            $characterId = $input['character_id'] ?? null;
            $npcName = $input['npc_name'] ?? null;
            if ($characterId !== null && (!is_int($characterId) || $characterId < 1 || $characterId > 2147483647)) {
                throw new InvalidArgumentException();
            }
            if ($npcName !== null && (!is_string($npcName) || trim($npcName) === '' || mb_strlen(trim($npcName), 'UTF-8') > 128
                || str_contains($npcName, "\0") || preg_match('//u', $npcName) !== 1)) {
                throw new InvalidArgumentException();
            }
            if ($characterId === null && $npcName === null) {
                throw new InvalidArgumentException();
            }
            $target = self::resolveNpcEntry($playthroughId, $sessionId, $characterId, $npcName !== null ? trim($npcName) : null, $entryId, $db);
        }

        [$section, $more] = self::section($target['text'], $part);

        if ($synthesize !== null) {
            $wav = (string) $synthesize($target, $section);
        } else {
            $wav = self::synthesizeSection($target, $section, $db);
        }

        // Re-verify the active loaded game and published entry text after synthesis completes.
        $after = $authorKind === 'narrator'
            ? self::resolveNarratorEntry($playthroughId, $sessionId, (string) $input['definition_id'], $entryId, $db)
            : self::resolveNpcEntry(
                $playthroughId,
                $sessionId,
                $input['character_id'] ?? null,
                isset($input['npc_name']) ? trim((string) $input['npc_name']) : null,
                $entryId,
                $db
            );

        if ($after['text'] !== $target['text']) {
            throw new DomainException('entry_unavailable');
        }

        return [$wav, $more];
    }

    /**
     * Splits text on word boundaries into sections of at most VoicePreviewManager::MAX_TEXT_CHARACTERS (300) chars.
     * Breaks long words only when no word boundary exists in the second half of the window.
     *
     * @return array{0: string, 1: bool} [sectionText, hasMore]
     */
    public static function section(string $text, int $part): array
    {
        if ($part < 0 || $part >= self::MAX_PARTS) {
            throw new InvalidArgumentException();
        }
        $remaining = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($remaining === '') {
            throw new DomainException('entry_unavailable');
        }
        $limit = VoicePreviewManager::MAX_TEXT_CHARACTERS;
        for ($index = 0; $remaining !== ''; ++$index) {
            $length = $limit;
            if (mb_strlen($remaining, 'UTF-8') > $length) {
                $space = mb_strrpos(mb_substr($remaining, 0, $length + 1, 'UTF-8'), ' ', 0, 'UTF-8');
                if ($space !== false && $space >= (int) ($length / 2)) {
                    $length = $space;
                }
            }
            $section = mb_substr($remaining, 0, $length, 'UTF-8');
            $remaining = ltrim(mb_substr($remaining, $length, null, 'UTF-8'));
            if ($index === $part) {
                return [$section, $remaining !== ''];
            }
        }

        throw new DomainException('entry_unavailable');
    }

    /**
     * @return array{kind: 'npc', text: string, npc_id: int, author_name: string}
     */
    private static function resolveNpcEntry(
        string $playthroughId,
        string $sessionId,
        ?int $characterId,
        ?string $npcName,
        int $entryId,
        ?object $db
    ): array {
        if (!NarratorDiaryDao::current($db)->sessionActive($playthroughId, $sessionId)) {
            throw new DomainException('no_loaded_game');
        }
        $dao = DiaryResultDao::current($db);
        $entry = null;
        if ($characterId !== null) {
            $entry = $dao->audioText($playthroughId, $characterId, $entryId);
        }
        if ($entry === null && $npcName !== null) {
            $entry = $dao->memoryAudioText($npcName, $entryId, $characterId);
        }
        if ($entry === null) {
            throw new DomainException('entry_unavailable');
        }

        return [
            'kind' => 'npc',
            'text' => $entry['text'],
            'npc_id' => $entry['npc_id'],
            'author_name' => $entry['author_name'],
        ];
    }

    /**
     * @return array{kind: 'narrator', text: string, author_name: string, voice: string, profile_id: ?int}
     */
    private static function resolveNarratorEntry(
        string $playthroughId,
        string $sessionId,
        string $definitionId,
        int $entryId,
        ?object $db
    ): array {
        $dao = NarratorDiaryDao::current($db);
        if (!$dao->sessionActive($playthroughId, $sessionId)) {
            throw new DomainException('no_loaded_game');
        }
        $entry = $dao->audioEntry($playthroughId, $definitionId, $entryId);
        if ($entry === null) {
            throw new DomainException('entry_unavailable');
        }

        return [
            'kind' => 'narrator',
            'text' => $entry['body'],
            'author_name' => $entry['author_name'],
            'voice' => $entry['voice'],
            'profile_id' => $entry['profile_id'],
        ];
    }

    /**
     * @param array<string, mixed> $target
     */
    private static function synthesizeSection(array $target, string $section, ?object $db): string
    {
        $enginePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        $preview = new VoicePreviewManager($enginePath);
        try {
            if ($target['kind'] === 'npc') {
                $npcId = (int) ($target['npc_id'] ?? 0);
                if ($npcId < 1) {
                    throw new DomainException('unknown_npc');
                }
                return $preview->preview($npcId, $section, privateText: true)['audio'];
            }

            $voice = trim((string) ($target['voice'] ?? ''));
            if ($voice === '') {
                throw new DomainException('voice_not_spoken');
            }
            $connectorId = self::resolveNarratorTtsConnectorId($target['profile_id'] ?? null, $db);
            return $preview->previewForVoice((string) $target['author_name'], $connectorId, $voice, $section, privateText: true)['audio'];
        } catch (VoicePreviewException $error) {
            throw new DomainException($error->reason, 0, $error);
        }
    }

    private static function resolveNarratorTtsConnectorId(?int $profileId, ?object $db): int
    {
        $profiles = ProfileDao::current($db);
        if ($profileId !== null && $profileId > 0) {
            $entity = $profiles->find($profileId);
            if ($entity !== null) {
                $row = Profile::fromMapped($entity)->toArray();
                $id = (int) ($row['tts_connector_id'] ?? 0);
                if ($id > 0) {
                    return $id;
                }
            }
        }
        foreach ($profiles->findAll(200) as $entity) {
            $row = Profile::fromMapped($entity)->toArray();
            if (in_array($row['default_narrator'] ?? null, ['1', 1, true, 't'], true)) {
                $id = (int) ($row['tts_connector_id'] ?? 0);
                if ($id > 0) {
                    return $id;
                }
            }
        }

        return 0;
    }
}
