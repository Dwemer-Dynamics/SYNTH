<?php

// Project enrolled actors and a bounded history window for the flat menu.
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglHistory;
use Synth\Core\Entities\System\BglLife;

final class BglPage
{
    // A page is relative to the exact roster selection and history revision. Names never select actors.
    public static function read(array $input): array
    {
        $keys = array_keys($input);
        sort($keys);
        if ($keys !== ['actor', 'context_request_id', 'context_sequence', 'generation', 'opening', 'page',
            'playthrough_id', 'request_id', 'revision', 'session_id', 'type'] || $input['type'] !== 'bgl.page.v1'
            || !is_int($input['page']) || $input['page'] < 0 || $input['page'] > 9
            || ($input['actor'] === '' && $input['page'] !== 0)
            || ($input['page'] > 0 && $input['revision'] === '') || ($input['actor'] === '' && $input['revision'] !== '')) {
            throw new \InvalidArgumentException();
        }
        foreach (['actor', 'revision'] as $key) {
            if ($input[$key] !== '' && (!is_string($input[$key]) || !preg_match('/^[a-f0-9]{64}$/D', $input[$key]))) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id'] as $key) {
            if (!is_string($input[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence', 'request_id', 'opening'] as $key) {
            if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > 9007199254740991) {
                throw new \InvalidArgumentException();
            }
        }

        return BglHistory::nativePage($input, static function () use ($input): array {
            $pt = $input['playthrough_id'];
            $roster = BglEnrollment::roster(null, $pt, false, BglRoster::MAX_LISTED + 1);
            $actors = [];
            $names = [];
            $selected = null;
            foreach ($roster as $row) {
                $form = $row['npc_form_id'];
                $name = trim($row['npc_name']);
                if (count($roster) > BglRoster::MAX_LISTED || isset($names[$form]) || $name === ''
                    || !preg_match('/^0x(?!00000000)[0-9A-F]{8}$/D', $form) || $row['npc_plugin'] === '') {
                    throw new \DomainException();
                }
                $names[$form] = $name;
                $actor = hash('sha256', json_encode([$pt, $input['session_id'], $input['generation'],
                    $input['context_request_id'], $input['opening'], $form, $row['npc_plugin'], $name], JSON_THROW_ON_ERROR));
                $actors[] = ['actor' => $actor, 'form' => $form, 'name' => mb_strcut($name, 0, 192, 'UTF-8')];
                if ($input['actor'] === $actor) {
                    $selected = $form;
                }
            }
            $reply = ['ok' => true, 'type' => 'bgl.page.v1.result', 'request' => $input];
            if ($input['actor'] === '') {
                return $reply + ['rows' => $actors, 'revision' => '', 'more' => false];
            }
            $load = BglLife::load(null, $input['session_id'], $pt);
            if ($selected === null || !$load || $load['generation'] !== $input['generation']
                || $load['sequence'] !== $input['context_sequence']) {
                throw new \DomainException();
            }
            $rows = BglHistory::newest($pt, $load, [$selected]);
            $revision = hash('sha256', json_encode([$selected, $rows], JSON_THROW_ON_ERROR));
            $offset = $input['page'] * 10;
            if (($offset && $offset >= count($rows)) || ($input['revision'] !== '' && $revision !== $input['revision'])) {
                throw new \DomainException();
            }
            $entries = [];
            foreach (BglJournal::entries($pt, $load, $names, array_slice($rows, $offset, 10)) as $entry) {
                $text = $entry['text'] !== '' ? $entry['text'] : implode("\n", array_map(static fn (array $line): string =>
                    $line['speaker'] . ': ' . $line['text'], $entry['lines'] ?? []));
                $entries[] = ['kind' => mb_strcut($entry['kind'], 0, 64, 'UTF-8'), 'date' => $entry['date'] ?? '',
                    'title' => mb_strcut($entry['title'] ?? '', 0, 512, 'UTF-8'),
                    'text' => mb_substr($text, 0, BglRoster::LIFE_TEXT, 'UTF-8')];
            }

            return $reply + ['rows' => $entries, 'revision' => $revision, 'more' => count($rows) > $offset + 10];
        });
    }
}
