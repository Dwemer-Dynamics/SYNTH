<?php

/**
 * The Songs page's read-only route (CHIM's /music/songs); included by routes.php. GET or HEAD only; it writes nothing.
 *
 * - GET roleplay/songs?offset=&q=&performer=&playthrough_id=   50 saved songs, newest first: {items: [{id, playthrough_id,
 *                                performer, title, lyrics, provider, duration_ms, recorded}], total, performers,
 *                                playthroughs: [{playthrough_id, character_name}]}. Audio never travels in a list.
 * - GET roleplay/songs?audio=ID  one song as audio/wav, checked by SongLibrary::read like a game request.
 *
 * Songs are the operator-owned repertoire under /var/lib/synth/songs/<playthrough>/<profile>/<identity>/
 * (managers/DialogueManager/SongLibrary): curated <name>.wav, then approved generated/<name>.wav. Drafts and links are
 * never listed. Lyrics come from a generated song's private notes when the server may read them and their digest
 * matches the recording. Gates: the dashboard's management guard, as the other Roleplay reads.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/lib/autoload.php';
require_once dirname(__DIR__, 3) . '/lib/management_request_guard.php';
require_once dirname(__DIR__, 3) . '/lib/runtime_bootstrap.php';
require_once dirname(__DIR__, 3) . '/managers/ListenerManager/Native/synth_ingress.php';
require_once dirname(__DIR__, 3) . '/core/contracts/dialogue.php';

use Synth\Core\DbManager\Dao\ActorIdentityDao;
use Synth\Core\TurnRejected;
use Synth\Managers\DialogueManager\SongLibrary;

if (!isset($route, $method)) {
    http_response_code(404);
    return;
}

(static function (): void {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (PHP_SAPI !== 'cli' && synthManagementRequestRefusal($_SERVER, 'browser') !== null) {
        synthApiRefuse(403, 'Request not allowed', 'forbidden');
        return;
    }
    foreach ($_GET as $name => $value) {
        if (!in_array($name, ['offset', 'q', 'performer', 'playthrough_id', 'audio'], true) || !is_string($value)
            || mb_strlen($value) > 300) {
            synthApiRefuse(400, 'Unknown or repeated query option: ' . (is_string($name) ? $name : '?'), 'unknown_parameter');
            return;
        }
    }
    $root = '/var/lib/synth/songs';
    $number = '/^[1-9][0-9]{0,18}$/D';
    $named = '/^([a-z0-9][a-z0-9_-]{0,47})\.wav$/D';
    // Only real directories under the root, as SongAuthoring::folder demands.
    $folders = static function (string $dir, callable $valid): array {
        $names = is_dir($dir) && realpath($dir) === $dir ? (@scandir($dir) ?: []) : [];
        return array_values(array_filter($names, static fn(string $name): bool => $valid($name)
            && realpath("$dir/$name") === "$dir/$name" && is_dir("$dir/$name")));
    };

    if (isset($_GET['audio'])) {
        $part = explode('/', $_GET['audio']);
        if (count($part) !== 4 || !synth_protocol_valid_id($part[0]) || !preg_match($number, $part[1])
            || !preg_match($number, $part[2]) || !preg_match($named, $part[3] . '.wav')) {
            synthApiRefuse(400, 'Choose a saved song.', 'invalid');
            return;
        }
        // A curated entry always wins, as in SongLibrary::recording.
        $path = "$root/$part[0]/$part[1]/$part[2]/$part[3].wav";
        if (!file_exists($path) && !is_link($path)) {
            $path = "$root/$part[0]/$part[1]/$part[2]/generated/$part[3].wav";
        }
        try {
            $wav = SongLibrary::read($path);
        } catch (TurnRejected) {
            synthApiRefuse(404, 'Recording unavailable.', 'not_found');
            return;
        }
        header('Content-Type: audio/wav');
        header('Content-Length: ' . strlen($wav));
        echo $wav;
        return;
    }

    $songs = [];
    foreach ($folders($root, 'synth_protocol_valid_id') as $save) {
        foreach ($folders("$root/$save", static fn($n) => preg_match($number, $n) === 1) as $profile) {
            foreach ($folders("$root/$save/$profile", static fn($n) => preg_match($number, $n) === 1) as $actor) {
                $folder = "$root/$save/$profile/$actor";
                foreach (['' => 'Operator recording', '/generated' => 'Generated'] as $dir => $provider) {
                    foreach (is_dir($folder . $dir) && realpath($folder . $dir) === $folder . $dir ? (@scandir($folder . $dir) ?: []) : [] as $file) {
                        $path = "$folder$dir/$file";
                        // A curated entry hides its generated namesake even when it is broken (SongLibrary::recording).
                        if (!preg_match($named, $file, $m) || is_link($path) || !is_file($path)
                            || ($dir !== '' && (file_exists("$folder/$m[1].wav") || is_link("$folder/$m[1].wav")))) {
                            continue;
                        }
                        $songs["$save/$profile/$actor/$m[1]"] = ['id' => "$save/$profile/$actor/$m[1]", 'playthrough_id' => $save,
                            'actor' => (int) $actor, 'title' => $m[1], 'lyrics' => $dir === '' ? '' : $path, 'provider' => $provider,
                            'duration_ms' => (int) round(max(0, (int) filesize($path) - 44) / 48), 'time' => (int) filemtime($path)];
                    }
                }
            }
        }
    }

    try {
        synthRuntimeBootstrapIfNeeded(dirname(__DIR__, 3), ['run_db_updates' => false]);
        \Synth\Core\DbManager\Database::boot(\Synth\Bootstrap::db());
        $identities = ActorIdentityDao::shared();
        $names = [];
        $name = static function (?int $id) use ($identities, &$names): ?string {
            if ($id === null) {
                return null;
            }
            return $names[$id] ??= ($identities->find($id)?->toArray()['display_name'] ?? null) ?: null;
        };
        $playthroughs = [];
        foreach ($songs as &$song) {
            $song['performer'] = $name($song['actor']) ?? 'Unknown performer';
            $save = $song['playthrough_id'];
            $playthroughs[$save] ??= ['playthrough_id' => $save,
                'character_name' => $name($identities->idByIdentity('0x00000014', 'Fallout4.esm', $save))];
        }
        unset($song);
    } catch (\Throwable $error) {
        \Synth\Lib\Logger::log(\Synth\Lib\Logger::ERROR, 'roleplay', 'roleplay/songs read failed: ' . get_class($error));
        synthApiRefuse(503, 'The song library could not be read right now.', 'unavailable');
        return;
    }

    // Lyrics only from notes that belong to this exact generated recording (SongAuthoring's notes rule).
    $lyrics = static function (string $path): string {
        $notes = dirname($path) . '/.synth-song-' . basename($path, '.wav') . '.json';
        $data = realpath($notes) === $notes && is_file($notes) && is_readable($notes)
            ? json_decode((string) @file_get_contents($notes, false, null, 0, 65536), true, 8) : null;
        if (!is_string($data['request']['lyrics'] ?? null)) {
            return '';
        }
        try {
            return hash_equals((string) ($data['sha256'] ?? ''), hash('sha256', SongLibrary::read($path))) ? $data['request']['lyrics'] : '';
        } catch (TurnRejected) {
            return '';
        }
    };
    $q = trim($_GET['q'] ?? '');
    $performer = $_GET['performer'] ?? '';
    $scope = $_GET['playthrough_id'] ?? '';
    $performers = array_values(array_unique(array_column($songs, 'performer')));
    sort($performers, SORT_NATURAL | SORT_FLAG_CASE);
    $matches = [];
    foreach ($songs as $song) {
        if (($performer !== '' && $song['performer'] !== $performer) || ($scope !== '' && $song['playthrough_id'] !== $scope)) {
            continue;
        }
        $song['lyrics'] = $song['lyrics'] === '' ? '' : $lyrics($song['lyrics']);
        if ($q !== '' && mb_stripos(implode("\n", [$song['title'], $song['performer'], $song['lyrics']]), $q) === false) {
            continue;
        }
        $matches[] = $song;
    }
    usort($matches, static fn(array $a, array $b): int => [$b['time'], $a['id']] <=> [$a['time'], $b['id']]);
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    $items = array_map(static function (array $song): array {
        $song['recorded'] = gmdate('j M Y', $song['time']);
        unset($song['actor'], $song['time']);
        return $song;
    }, array_slice($matches, $offset, 50));
    synthApiSend(200, ['ok' => true, 'items' => $items, 'total' => count($matches), 'performers' => $performers,
        'playthroughs' => array_values($playthroughs)]);
})();
