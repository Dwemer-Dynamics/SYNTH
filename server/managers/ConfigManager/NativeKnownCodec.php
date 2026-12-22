<?php

// Closed wire format for the paired placement reader. No bootstrap or data access.
declare(strict_types=1);

namespace Synth\Managers\ConfigManager;

final class NativeKnownCodec {
    private const PAGE = 'settings.known.page.v1';
    private const DETAIL = 'settings.known.detail.v1';
    private const PAGE_V2 = 'settings.known.page.v2';
    private const DETAIL_V2 = 'settings.known.detail.v2';
    private const PAGE_V3 = 'settings.known.page.v3';
    private const DETAIL_V3 = 'settings.known.detail.v3';
    private const MAX_SAFE = 9007199254740991;
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_LINE_TERMINATORS;

    /** A byte comparison also rejects duplicate keys, including escaped aliases, without counting commas. */
    public static function parse(string $body): array {
        if (strlen($body) > 1024) {
            throw new \InvalidArgumentException();
        }
        $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
        if (!is_array($input) || json_encode($input, self::FLAGS) !== $body) {
            throw new \InvalidArgumentException();
        }
        $keys = ['type', 'session_id', 'playthrough_id', 'generation', 'context_request_id',
            'context_sequence', 'opening', 'request_id', 'query', 'offset', 'page_request_id'];
        $type = $input['type'] ?? null;
        $detail = in_array($type, [self::DETAIL, self::DETAIL_V2, self::DETAIL_V3], true);
        if (in_array($type, [self::PAGE_V2, self::DETAIL_V2, self::PAGE_V3, self::DETAIL_V3], true)) {
            $keys[] = 'profile';
            if (isset($input['profile']) && !self::validProfile($input['profile'])) {
                throw new \InvalidArgumentException();
            }
        }
        if ($detail) {
            $keys[] = 'pick';
            self::checkPick($input['pick'] ?? null);
        }
        if (array_keys($input) !== $keys || (!$detail && !in_array($type, [self::PAGE, self::PAGE_V2, self::PAGE_V3], true))) {
            throw new \InvalidArgumentException();
        }
        foreach (['session_id', 'playthrough_id', 'context_request_id'] as $key) {
            if (!is_string($input[$key]) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $input[$key])) {
                throw new \InvalidArgumentException();
            }
        }
        foreach (['generation', 'context_sequence', 'opening', 'request_id', 'page_request_id'] as $key) {
            if (!is_int($input[$key]) || $input[$key] < 1 || $input[$key] > self::MAX_SAFE) {
                throw new \InvalidArgumentException();
            }
        }
        if (!is_string($input['query']) || strlen($input['query']) > 64 || preg_match('/\p{Cc}/u', $input['query']) !== 0
            || !is_int($input['offset']) || $input['offset'] < 0 || $input['offset'] > 100000
            || ($detail ? $input['page_request_id'] >= $input['request_id']
                        : $input['page_request_id'] !== $input['request_id'])) {
            throw new \InvalidArgumentException();
        }
        return $input;
    }

    /** Compare the coordinator result with the original parsed request before serializing any fields. */
    public static function encode(array $input, array $result): string {
        self::parse(json_encode($input, self::FLAGS));
        $pick = $input['pick'] ?? null;
        unset($input['pick']);
        $data = array_diff_key($result, $input);
        foreach ($input as $key => $value) {
            if (!array_key_exists($key, $result) || $result[$key] !== $value) {
                throw new \DomainException();
            }
        }
        if ($pick !== null) {
            if (array_keys($data) !== ['item'] || ($data['item']['pick'] ?? null) !== $pick) {
                throw new \DomainException();
            }
            $input['item'] = self::item($data['item']);
        } else {
            $total = $data['total'] ?? null;
            $items = $data['items'] ?? null;
            $cards = $input['type'] === self::PAGE_V3;
            $filtered = $cards || $input['type'] === self::PAGE_V2;
            if (count($data) !== ($filtered ? 4 : 2) || !is_int($total) || $total < 0 || $total > self::MAX_SAFE
                || !is_array($items) || !array_is_list($items)
                || count($items) !== min($cards ? 16 : 6, max(0, $total - $input['offset']))) {
                throw new \DomainException();
            }
            $input['total'] = $total;
            $input['items'] = array_map($cards ? self::card(...) : self::item(...), $items);
            if ($filtered) {
                $input['choices'] = self::choices($data['choices'] ?? null, $data['overflow'] ?? null, $input['profile']);
                $input['overflow'] = $data['overflow'];
            }
            if (count(array_unique(array_column($input['items'], 'pick'))) !== count($items)) {
                throw new \DomainException();
            }
        }
        $body = json_encode($input, self::FLAGS);
        if (strlen($body) > ($input['type'] === self::PAGE_V3 && $pick === null ? 655360 : 32768)) {
            throw new \DomainException();
        }
        return $body;
    }

    /** Accept only positive integer assignment IDs in the shared wire range. */
    private static function validProfile(mixed $id): bool {
        return is_int($id) && $id > 0 && $id <= 2147483647;
    }

    /** Overflow is decided before the coordinator binds the page. Never silently drop a selection. */
    private static function choices(mixed $rows, mixed $overflow, ?int $profile): array {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 64
            || !is_bool($overflow) || ($overflow && $rows !== [])) {
            throw new \DomainException();
        }
        $choices = [];
        $previous = 0;
        $available = $profile === null;
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 2 || !array_key_exists('label', $row)
                || !self::validProfile($row['id'] ?? null) || $row['id'] <= $previous) {
                throw new \DomainException();
            }
            $label = $row['label'];
            if ($label !== null && (!is_string($label) || strlen($label) > 512
                || preg_match('/\A.{0,128}\z/us', $label) !== 1)) {
                throw new \DomainException();
            }
            $previous = $row['id'];
            $available = $available || $profile === $previous;
            $choices[] = ['id' => $previous, 'label' => $label];
        }
        if (!$available || strlen(json_encode($choices, self::FLAGS)) > 16384) {
            throw new \DomainException();
        }
        return $choices;
    }

    /** Accept only the exact digest spelling emitted by the page reader. */
    private static function checkPick(mixed $pick): void {
        if (!is_string($pick) || !preg_match('/^[a-f0-9]{64}$/D', $pick)) {
            throw new \InvalidArgumentException();
        }
    }

    /** A v3 card: the base item, then the stored role, assignment, flags and an optional JPEG thumbnail. */
    private static function card(array $row): array {
        $role = $row['role'] ?? null;
        $profile = $row['profile'] ?? null;
        $portrait = $row['portrait'] ?? null;
        if (count($row) !== 9 || !is_string($role) || strlen($role) > 128 || trim($role, ' ') !== $role
            || preg_match('/\A\P{Cc}*\z/u', $role) !== 1
            || ($profile !== null && !self::validProfile($profile))
            || !is_bool($row['favourite'] ?? null) || !is_bool($row['locked'] ?? null)
            || ($portrait !== null && (!is_string($portrait) || strlen($portrait) < 4 || strlen($portrait) > 32768
                || !preg_match('~^(?:[A-Za-z0-9+/]{4})*(?:[A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$~D', $portrait)))) {
            throw new \DomainException();
        }
        $base = self::item(array_intersect_key($row, ['pick' => 0, 'name' => 0, 'plugin' => 0, 'local' => 0]));

        return $base + ['role' => $role, 'profile' => $profile, 'favourite' => $row['favourite'],
            'locked' => $row['locked'], 'portrait' => $portrait];
    }

    /** Keep the item order stable even when the coordinator constructs keys in another order. */
    private static function item(array $row): array {
        self::checkPick($row['pick'] ?? null);
        $name = $row['name'] ?? null;
        $plugin = $row['plugin'] ?? null;
        $local = $row['local'] ?? null;
        if (count($row) !== 4 || !is_string($name) || strlen($name) < 1 || strlen($name) > 128
            || !is_string($plugin) || strlen($plugin) < 5 || strlen($plugin) > 255
            || trim($name, ' ') !== $name || trim($plugin, ' ') !== $plugin
            || preg_match('/\p{Cc}/u', $name . $plugin) !== 0
            || !is_string($local) || !preg_match('/^[a-f0-9]{6}$/D', $local) || $local === '000000') {
            throw new \DomainException();
        }
        return ['pick' => $row['pick'], 'name' => $name, 'plugin' => $plugin, 'local' => $local];
    }
}
