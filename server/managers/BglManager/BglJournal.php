<?php

declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\Entities\System\BglEnrollment;
use Synth\Core\Entities\System\BglHistory;
use Synth\Core\Entities\System\BglLife;
use Synth\Managers\ContextManager\AdventureJournal;

/** Read-only roster history. Only Background Life records, with the same prose bounds as the roster. */
final class BglJournal
{
    public static function view(string $pt, ?string $npc): ?array
    {
        $names = array_column(BglEnrollment::roster(null, $pt, false, BglRoster::MAX_LISTED), 'npc_name', 'npc_form_id');
        if ($npc !== null && !isset($names[$npc])) {
            return null;
        }
        $roster = [];
        foreach ($names as $form => $name) {
            $roster[] = ['form_id' => $form, 'name' => $name];
        }
        $load = BglLife::load(null, null, $pt);
        if (!$names || !$load) {
            return ['roster' => $roster, 'entries' => []];
        }
        $rows = BglHistory::newest($pt, $load, $npc === null ? array_keys($names) : [$npc]);
        $entries = self::entries($pt, $load, $names, $rows);
        $inceptions = BglInception::historyEntries($pt, $names, $npc);
        if ($inceptions !== []) {
            $merged = array_merge($entries, $inceptions);
            usort($merged, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
            $entries = array_map(static function (array $entry): array {
                unset($entry['_gamets']);

                return $entry;
            }, array_slice($merged, 0, 100));
        }

        return ['roster' => $roster, 'entries' => $entries];
    }

    // Use the caller's exact load for delivery states on both the dashboard and native pages.
    public static function entries(string $pt, array $load, array $names, array $rows): array
    {
        $letters = array_filter($rows, static fn (array $row): bool => $row['kind'] === 'letter');
        $states = BglLife::deliveryStates(null, $pt, $load, array_map('intval', array_column($letters, 'id')));
        $journal = new AdventureJournal();
        $entries = [];
        foreach ($rows as $row) {
            $data = json_decode($row['detail'], true, 32, JSON_THROW_ON_ERROR);
            $form = $row['npc_form_id'];
            $entry = ['form_id' => $form, 'name' => $names[$form], 'kind' => $row['kind'],
                'date' => $journal->dateTimeOf((int) $row['gamets']),
                'created_at' => (new \DateTimeImmutable($row['created_at']))->format(DATE_ATOM)];
            if ($row['kind'] === 'activity') {
                $entry['kind'] = match ($data['action']) {
                    'buy', 'sell' => 'deal', 'travel', 'socialize' => 'move', default => $data['action'],
                };
                $entry['status'] = $data['status'];
                $entry['reason'] = $data['reason'];
                $entry['text'] = BglDrive::describe($data);
            } elseif ($row['kind'] === 'meeting') {
                $entry['kind'] = $data['summary'] || $data['lines'] ? 'conversation' : 'meeting';
                $entry['title'] = 'With ' . $data['partner'];
                $entry['text'] = $data['summary'] ?? '';
                $entry['place'] = $data['place'];
                $entry['lines'] = array_map(static fn (array $line): array => [
                    'speaker' => $line['speaker'], 'text' => $line['text'],
                ], $data['lines'] ?? []);
            } elseif ($row['kind'] === 'encounter') {
                $attacker = trim((string) ($data['initiator_name'] ?? '')) ?: ($names[$data['initiator_form_id'] ?? ''] ?? 'Unknown');
                $defender = trim((string) ($data['target_name'] ?? '')) ?: ($names[$data['target_form_id'] ?? ''] ?? 'Unknown');
                $attackOutcome = str_replace('_', ' ', (string) ($data['initiator_outcome'] ?? 'unconfirmed'));
                $defenseOutcome = str_replace('_', ' ', (string) ($data['target_outcome'] ?? 'unconfirmed'));
                $taken = (int) ($data['items_taken'] ?? 0);
                $summary = sprintf(
                    '%s attacked %s. %s (%s), %s (%s).',
                    $attacker,
                    $defender,
                    $attacker,
                    $attackOutcome,
                    $defender,
                    $defenseOutcome
                );
                if ($taken > 0) {
                    $summary .= ' Items taken: ' . $taken . '.';
                }
                $narrative = is_string($data['narrative'] ?? null) ? trim($data['narrative']) : '';
                if ($narrative !== '') {
                    $summary .= ' ' . $narrative;
                }
                $entry['kind'] = 'encounter';
                $entry['title'] = $attacker . ' vs ' . $defender;
                $entry['place'] = '';
                if (is_string($data['result'] ?? null) && $data['result'] !== '') {
                    $entry['status'] = (string) $data['result'];
                }
                $entry['text'] = mb_substr($summary, 0, BglRoster::LIFE_TEXT, 'UTF-8');
            } else {
                $entry['text'] = mb_substr($data['text'], 0, BglRoster::LIFE_TEXT, 'UTF-8');
                $entry['title'] = $data['title'] ?? '';
                $entry['place'] = $data['place'] ?? '';
                if ($row['kind'] === 'sent') {
                    $entry['kind'] = 'letter';
                    $entry['title'] = 'From you to ' . $names[$form];
                    $entry['status'] = BglLetters::sentStatus($data['postage'] ?? 'sent', $data['read'], $load['gamets'] >= $data['arrives']);
                } elseif ($row['kind'] === 'letter') {
                    $entry['status'] = self::letterStatus($states[$row['id']] ?? null);
                }
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    public static function letterStatus(?string $state): string
    {
        return match ($state) {
            'read' => 'To you · read',
            'delivered' => 'To you · delivered',
            default => 'To you · on its way',
        };
    }
}
