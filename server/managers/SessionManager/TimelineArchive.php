<?php

// Manage detached transcript reads and single-use archive confirmations.

declare(strict_types=1);

namespace Synth\Managers\SessionManager;

use Synth\Core\Entities\System\PlaythroughProfile;

final class TimelineArchive {
    // Consume the previous review under the browser session lock, even on a refused confirmation.
    public static function consumeReview(array &$session, string $action, mixed $confirm): ?array {
        $review = $session['timeline_review'] ?? null;
        if ($action === 'review' || $action === 'commit') {
            unset($session['timeline_review']);
        }
        if ($action !== 'commit' || !$review || time() >= $review['expires'] || $confirm !== 'SAVE ' . $review['id']) {
            return null;
        }
        return $review;
    }

    // Only a review can create a destination. A commit uses the stored source and digest.
    public static function process(array $body, ?array $review, array &$session): ?array {
        if ($body['action'] === 'list') {
            $rows = PlaythroughProfile::timelines($body['after']);
            return ['rows' => array_slice($rows, 0, 50), 'more' => count($rows) > 50];
        }
        if ($body['action'] === 'read') {
            return ['entries' => PlaythroughProfile::timelineEntries($body['archive'], $body['offset'])];
        }
        if ($body['action'] === 'commit' && $review !== null) {
            return PlaythroughProfile::timelineCapture($review['source'], $review['snapshot'], $review['label'], $review);
        }
        if ($body['action'] !== 'review') {
            return null;
        }
        $result = PlaythroughProfile::timelineCapture($body['source'], $body['snapshot'], $body['label'], null);
        if ($result !== null) {
            $session['timeline_review'] = $result + [
                'source' => $body['source'], 'snapshot' => $body['snapshot'],
                'label' => $body['label'], 'expires' => time() + 300,
            ];
            unset($result['digest']);
        }
        return $result;
    }
}
