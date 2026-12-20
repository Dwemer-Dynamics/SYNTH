<?php

// Manage detached transcript reads and single-use archive confirmations.

declare(strict_types=1);

namespace Synth\Managers\SessionManager;

use Synth\Core\Entities\System\PlaythroughProfile;

final class TimelineArchive {
    // Consume the previous review under the browser session lock, even on a refused confirmation.
    public static function consumeReview(array &$session, string $action, mixed $confirm): ?array {
        $review = $session['timeline_review'] ?? null;
        if (in_array($action, ['review', 'state', 'branch', 'history', 'commit'], true)) {
            unset($session['timeline_review']);
        }
        $prefix = ($review['state'] ?? false) && $review['snapshot'] !== null ? 'RESTORE ' : 'SAVE ';
        if ($action !== 'commit' || !$review || time() >= $review['expires'] || $confirm !== $prefix . $review['id']) {
            return null;
        }
        return $review;
    }

    // Only a review can create a destination. A commit uses the stored source and digest.
    public static function process(array $body, ?array $review, array &$session): ?array {
        if (in_array($body['action'], ['list', 'catalogue'], true)) {
            $rows = PlaythroughProfile::timelines($body['after'], $body['action'] === 'catalogue');
            return ['rows' => array_slice($rows, 0, 50), 'more' => count($rows) > 50];
        }
        if ($body['action'] === 'read') {
            return ['entries' => PlaythroughProfile::timelineEntries($body['archive'], $body['offset'])];
        }
        if ($body['action'] === 'commit' && $review !== null) {
            if ($review['history'] ?? false) {
                return PlaythroughProfile::timelineHistory($review['source'], $review['snapshot'], $review['label'], $review);
            }
            if ($review['state'] ?? false) {
                return PlaythroughProfile::timelineState($review['source'], $review['snapshot'], $review['label'], $review, $review['branch'] ?? false);
            }
            return PlaythroughProfile::timelineCapture($review['source'], $review['snapshot'], $review['label'], $review);
        }
        if (!in_array($body['action'], ['review', 'state', 'branch', 'history'], true)) {
            return null;
        }
        $branch = $body['action'] === 'branch';
        $history = $body['action'] === 'history';
        $state = $history || $branch || $body['action'] === 'state';
        $result = $history
            ? PlaythroughProfile::timelineHistory($body['source'], $body['snapshot'], $body['label'], null)
            : ($state
            ? PlaythroughProfile::timelineState($body['source'], $body['snapshot'], $body['label'], null, $branch)
            : PlaythroughProfile::timelineCapture($body['source'], $body['snapshot'], $body['label'], null));
        if ($result !== null) {
            $session['timeline_review'] = $result + [
                'source' => $body['source'], 'snapshot' => $body['snapshot'],
                'state' => $state, 'history' => $history, 'branch' => $branch, 'label' => $body['label'], 'expires' => time() + 300,
            ];
            unset($result['digest']);
        }
        return $result;
    }
}
