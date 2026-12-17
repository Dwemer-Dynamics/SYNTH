<?php

declare(strict_types=1);

namespace Synth\Managers\SaveState;

use Synth\Core\Entities\System\ChatPanel;

require_once __DIR__.'/HistoryRead.php';

/** Two explicit actions. Neither accepts captions, event IDs nor a default count. */
final class RecentHistoryDelete
{
    public static function run(object $db, array $request): array
    {
        $confirm = ($request['type'] ?? null) === 'history.recent.confirm';
        $keys = ['type', 'playthrough_id', 'session_id', 'generation', 'count', 'request_id',
            'context_request_id', 'context_sequence', 'form_id', 'origin_plugin'];
        $echo = array_intersect_key($request, array_flip($keys));
        if ($confirm) array_push($keys, 'offer', 'offer_request_id', 'confirmed');
        if ((!$confirm && ($request['type'] ?? null) !== 'history.recent.offer')
            || count($request) !== count($keys) || array_diff($keys, array_keys($request))
            || !in_array($request['count'], [5, 10, 20, 50, 100], true)
            || !is_int($request['generation']) || $request['generation'] < 1 || $request['generation'] > 9007199254740991
            || !is_int($request['context_sequence']) || $request['context_sequence'] < 1 || $request['context_sequence'] > 9007199254740991
            || !is_string($request['form_id']) || !preg_match('/^0x(?!00000000|00000014|[Ff]{2})[A-Fa-f0-9]{8}$/D', $request['form_id'])
            || !is_string($request['origin_plugin']) || strlen($request['origin_plugin']) > 255
            || !preg_match('~^[^/\\\\\x00-\x1f]+\.es[mpl]$~iD', $request['origin_plugin'])
            || ($confirm && ($request['confirmed'] !== true || $request['offer_request_id'] === $request['request_id']
                || !is_string($request['offer']) || !preg_match('/\A[a-f0-9]{64}\z/', $request['offer'])))) {
            throw new \InvalidArgumentException('recent history request');
        }
        $ids = ['playthrough_id', 'session_id', 'context_request_id', 'request_id'];
        if ($confirm) $ids[] = 'offer_request_id';
        foreach ($ids as $key) {
            if (!is_string($request[$key]) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $request[$key])) {
                throw new \InvalidArgumentException('recent history owner');
            }
        }

        $save = $request['playthrough_id'];
        $session = $request['session_id'];
        $count = $request['count'];
        $read = static function () use ($db, $save, $session, $count): array {
            $view = HistoryRead::read($db, $save, $session, HistoryRead::MAX_LIMIT, $context);
            // Take the tail before checking eligibility. Never backfill a refused line.
            return [$view['generation'], $context, array_slice($view['messages'], -$count)];
        };

        return $echo + ChatPanel::recentDelete($db, $request, $read);
    }
}
