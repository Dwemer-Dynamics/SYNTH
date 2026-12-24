<?php

/**
 * The caps economy of Background Life (CHIM 4 parity: chevo's BglEconomy, BglJobs and BglMerchants, for Fallout 4): a driven
 * roster NPC may work a shift at its job, sell goods it carries to the local market or to an enrolled merchant, or buy goods
 * from an enrolled merchant. It is simulated on the server only: each NPC has an off-screen purse of caps and a pack of goods,
 * the sum of its done core_bgl_activity rows as the loaded save sees them on top of a starting amount. Nothing ever moves in
 * the game, so the player's caps and inventory and the NPC's real inventory never change. The model names the goods and a
 * count; the server sets every price and checks every bound. Rules and caps: README.md.
 */
declare(strict_types=1);

namespace Synth\Managers\BglManager;

use Synth\Core\DbManager\Dao\BglLifeDao;
use Synth\Core\Entities\System\BglActivity;
use Synth\Core\Entities\System\BglEnrollment;
use Synth\Managers\NpcTaskManager\NpcTaskActions;

final class BglEconomy
{
    /** Goods kinds with the caps one unit is worth; buyPrice() and salePrice() turn it into what a deal moves. */
    public const GOODS = ['food' => 6, 'water' => 10, 'chems' => 30, 'ammo' => 2, 'scrap' => 3, 'weapons' => 60, 'armor' => 45,
        'clothing' => 15];
    public const GOODS_NAMES = ['food' => 'food', 'water' => 'purified water', 'chems' => 'chems and stimpaks',
        'ammo' => 'rounds of ammunition', 'scrap' => 'scrap and junk', 'weapons' => 'weapons', 'armor' => 'armor pieces',
        'clothing' => 'clothing'];
    /** What a shift of each job earns: caps drawn from a range, or goods it brings in. */
    public const JOBS = [
        'farmer' => ['goods' => 'food', 'min' => 2, 'max' => 5],
        'scavenger' => ['goods' => 'scrap', 'min' => 3, 'max' => 8],
        'laborer' => ['min' => 8, 'max' => 16],
        'guard' => ['min' => 12, 'max' => 22],
        'mechanic' => ['min' => 15, 'max' => 30],
        'doctor' => ['min' => 20, 'max' => 35],
        'bartender' => ['min' => 10, 'max' => 25],
        'caravan' => ['min' => 15, 'max' => 35],
    ];
    /** The goods each kind of merchant sells, and buys back. */
    public const MERCHANTS = [
        'general' => ['food', 'water', 'chems', 'ammo', 'scrap', 'clothing'],
        'weapons' => ['weapons', 'ammo'],
        'armor' => ['armor', 'clothing'],
        'chems' => ['chems', 'water'],
        'food' => ['food', 'water'],
        'clothing' => ['clothing'],
    ];
    // The caps an NPC starts with, and a merchant; goods a job starts with.
    public const START_CAPS = 60;
    public const MERCHANT_START_CAPS = 400;
    public const START_GOODS = ['farmer' => ['food' => 4], 'scavenger' => ['scrap' => 6]];
    // Most units of one goods kind in one deal, and in one NPC's pack.
    public const MAX_COUNT = 20;
    public const MAX_PACK = 100;
    // Most merchants a run is told about.
    public const MERCHANTS_LISTED = 8;

    /** Describe only settled lots, using their signed movements even if shop rates have since changed. */
    public static function recordedDeal(array $row): string
    {
        $direction = match ($row['action']) {
            'buy' => 1,
            'sell' => -1,
            default => 0,
        };
        if ($row['status'] !== 'done' || !$direction || !isset(self::GOODS_NAMES[$row['goods']])) {
            return '';
        }
        $quantity = $direction * $row['goods_count'];
        $total = -$direction * $row['caps'];
        if ($quantity <= 0 || $total <= 0) {
            return '';
        }

        $unit = $total % $quantity === 0 ? ' Recorded unit price: ' . intdiv($total, $quantity) . ' caps each.' : '';
        return 'Past deal (total for the lot, no current quote): ' . BglDrive::describe($row) . $unit;
    }

    /** Whether driven NPCs trade: BGL_ECONOMY (off by default) with drive mode on. */
    public static function enabled(): bool
    {
        return BglDrive::enabled() && BglRoster::setting('BGL_ECONOMY') === true;
    }

    /** The caps $count units of a goods kind bring in: BGL_SALE_PRICE (0 to 1, default half) of their worth, rounded down. */
    public static function salePrice(string $goods, int $count): int
    {
        $share = BglRoster::setting('BGL_SALE_PRICE');

        return (int) floor(self::GOODS[$goods] * $count * (is_numeric($share) ? max(0.0, min(1.0, (float) $share)) : 0.5));
    }

    /** The caps one unit costs at a merchant: BGL_PURCHASE_PRICE (1 to 5, default 1) times its worth, rounded up. */
    public static function buyPrice(string $goods): int
    {
        $times = BglRoster::setting('BGL_PURCHASE_PRICE');

        return (int) ceil(self::GOODS[$goods] * (is_numeric($times) ? max(1.0, min(5.0, (float) $times)) : 1.0));
    }

    /**
     * Lowest caps one unit of anything in $purseGoods pays when sold (optionally limited to $merchantGoods),
     * or null when the NPC carries nothing sellable to that merchant.
     *
     * @param array<string, int> $purseGoods
     * @param list<string> $merchantGoods
     */
    public static function cheapestSale(array $purseGoods, array $merchantGoods = []): ?int
    {
        $prices = [];
        foreach ($purseGoods as $kind => $count) {
            if (!is_string($kind) || !isset(self::GOODS[$kind]) || (int) $count < 1) {
                continue;
            }
            if ($merchantGoods !== [] && !in_array($kind, $merchantGoods, true)) {
                continue;
            }
            $price = self::salePrice($kind, 1);
            if ($price >= 1) {
                $prices[] = $price;
            }
        }

        return $prices === [] ? null : min($prices);
    }

    /**
     * Prompt suffix marking a merchant whose caps cannot buy even one unit of what the NPC carries,
     * plus an optional restock awareness note when the merchant's container was just refilled.
     *
     * @param array{caps: int, goods?: list<string>, restocked?: bool} $merchant
     * @param array<string, int> $purseGoods
     */
    public static function merchantPromptSuffix(string $npcName, array $merchant, array $purseGoods): string
    {
        $suffix = '';
        $cheapest = self::cheapestSale($purseGoods, $merchant['goods'] ?? []);
        if ($cheapest !== null && (int) ($merchant['caps'] ?? 0) < $cheapest) {
            $suffix .= " (too little to buy anything {$npcName} carries)";
        }
        if (($merchant['restocked'] ?? false) === true) {
            $suffix .= ' (freshly restocked)';
        }

        return $suffix;
    }

    /**
     * Records one settled Background Life merchant deal as a private `bgl.trade` context event visible only to the NPC
     * and the merchant. Market sales (no merchant), work shifts, and refused deals are skipped.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array<string, mixed> $activity
     */
    public static function recordTrade(string $playthroughId, array $load, string $npcName, array $activity,
        ?int $activityId = null, ?int $runId = null): bool
    {
        if (($activity['status'] ?? null) !== 'done'
            || !in_array($activity['action'] ?? null, ['buy', 'sell'], true)
            || empty($activity['other_form_id']) || empty($activity['other_name'])) {
            return false;
        }
        $merchantName = trim((string) $activity['other_name']);
        $npcName = trim($npcName);
        if ($merchantName === '' || $npcName === '') {
            return false;
        }
        $sentence = BglDrive::describe(['npc_name' => $npcName] + $activity);
        $metadata = [
            'action' => (string) $activity['action'],
            'goods' => $activity['goods'] ?? null,
            'goods_count' => (int) ($activity['goods_count'] ?? 0),
            'caps' => (int) ($activity['caps'] ?? 0),
            'other_form_id' => (string) $activity['other_form_id'],
            'other_name' => $merchantName,
        ];
        if ($activityId !== null) {
            $metadata['activity_id'] = $activityId;
        }
        if ($runId !== null) {
            $metadata['run_id'] = $runId;
        }
        $dedupe = $activityId !== null ? ['activity_id' => $activityId] : [];
        $altDedupe = $runId !== null ? ['run_id' => $runId, 'other_form_id' => (string) $activity['other_form_id']] : [];

        return BglLifeDao::current(null)->recordBglContextEvent(
            $playthroughId,
            $load,
            'bgl.trade',
            $sentence,
            [$npcName, $merchantName],
            (string) ($activity['place_name'] ?? ''),
            $metadata,
            $dedupe,
            $altDedupe
        );
    }

    /** Most caps one NPC's purse holds (BGL_CAPS_MAX, 100 to 20000). */
    public static function capsMax(): int
    {
        return BglRoster::bounded('BGL_CAPS_MAX', 2000, 100, 20000);
    }

    /** Most shifts and deals of one NPC per game day (BGL_TRADES_PER_DAY, 1 to 10). */
    public static function tradesPerDay(): int
    {
        return BglRoster::bounded('BGL_TRADES_PER_DAY', 3, 1, 10);
    }

    /** Most caps one deal or shift moves (BGL_TRADE_MAX_CAPS, 10 to 2000). */
    public static function tradeMaxCaps(): int
    {
        return BglRoster::bounded('BGL_TRADE_MAX_CAPS', 300, 10, 2000);
    }

    /**
     * Most caps of sales and purchases one purse takes part in over the last game day, rolling (BGL_TRADE_BUDGET_CAPS, 100 to
     * 20000). The default 900 is three of the largest deals; shifts do not count.
     */
    public static function tradeBudgetCaps(): int
    {
        return BglRoster::bounded('BGL_TRADE_BUDGET_CAPS', 900, 100, 20000);
    }

    /**
     * Most net caps one purse may gain or lose over the last game day, rolling, from shifts and deals (BGL_SUSPEND_NET_CAPS, 50
     * to 20000). A settlement that would pass it is refused and suspends that purse's trading for a game day.
     */
    public static function suspendNetCaps(): int
    {
        return BglRoster::bounded('BGL_SUSPEND_NET_CAPS', 600, 50, 20000);
    }

    /**
     * One NPC's purse as the load sees it: its caps, its goods, and its shifts and deals since the start of the game day.
     *
     * @param array{drive: string, job: string, merchant: string} $rule
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @return array{caps: int, goods: array<string, int>, busy: int}
     */
    public static function purse(string $playthroughId, string $npcFormId, array $rule, array $load): array
    {
        $dayStart = intdiv($load['gamets'], BglInnerLife::GAMETS_PER_DAY) * BglInnerLife::GAMETS_PER_DAY;
        $totals = BglActivity::totals(null, $playthroughId, $npcFormId, $load, $dayStart);
        $goods = [];
        foreach (array_keys(self::GOODS) as $kind) {
            $count = (self::START_GOODS[$rule['job']][$kind] ?? 0) + ($totals['goods'][$kind] ?? 0);
            if ($count > 0) {
                $goods[$kind] = $count;
            }
        }

        return ['caps' => max(0, min(self::capsMax(), ($rule['merchant'] !== 'none' ? self::MERCHANT_START_CAPS : self::START_CAPS))
            + $totals['caps']), 'goods' => $goods, 'busy' => $totals['busy']];
    }

    /**
     * The enrolled merchants of the playthrough other than $selfFormId, with their place, goods and purse, merchants at the
     * NPC's own place first.
     *
     * @param array<string, array{drive: string, job: string, merchant: string}> $rules
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @return list<array{form_id: string, origin_plugin: string, name: string, kind: string, goods: list<string>, place: string, here: bool, caps: int}>
     */
    public static function merchants(string $playthroughId, array $rules, array $load, string $selfFormId, string $here): array
    {
        $merchants = [];
        foreach (BglEnrollment::roster(null, $playthroughId, false, BglRoster::MAX_LISTED) as $row) {
            $formId = (string) $row['npc_form_id'];
            $rule = $rules[$formId] ?? null;
            if ($formId === $selfFormId || $rule === null || !isset(self::MERCHANTS[$rule['merchant']]) || self::flag($row['dead'])) {
                continue;
            }
            $place = trim((string) ($row['location_name'] ?? '')) ?: trim((string) ($row['cell_name'] ?? ''));
            $merchants[] = ['form_id' => $formId, 'origin_plugin' => (string) $row['npc_plugin'],
                'name' => (string) $row['npc_name'], 'kind' => $rule['merchant'],
                'goods' => self::MERCHANTS[$rule['merchant']], 'place' => $place,
                'here' => $here !== '' && strcasecmp($place, $here) === 0, 'caps' => 0];
        }
        usort($merchants, static fn (array $a, array $b): int => [$b['here'], $a['name']] <=> [$a['here'], $b['name']]);
        $merchants = array_slice($merchants, 0, self::MERCHANTS_LISTED);
        foreach ($merchants as &$merchant) {
            $merchant['caps'] = self::purse($playthroughId, $merchant['form_id'], $rules[$merchant['form_id']], $load)['caps'];
        }

        return $merchants;
    }

    /**
     * Checks one work, sell or buy action and returns the activity to store: `done` with the caps and goods it moves, or
     * `refused` with a fixed code and nothing moved. Call inside the run's transaction: it holds the playthrough's economy
     * lock, so purses and the rolling budget are read and written one settlement at a time.
     *
     * @param array{name: string, goods: ?string, count: ?int, with: ?string, reason: ?string} $action
     * @param array{drive: string, job: string, merchant: string} $rule
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array{name: string, text: string} $place
     * @param list<array<string, mixed>> $merchants as merchants() lists them
     * @return array<string, mixed>
     */
    public static function settle(string $playthroughId, string $npcFormId, string $npcPlugin, array $action, array $rule,
        array $load, array $place, array $merchants): array
    {
        if (!self::enabled()) {
            return BglDrive::activity($action, 'refused', 'economy_off', $place['name']);
        }
        BglActivity::lockEconomy(null, $playthroughId);
        $activity = self::check($playthroughId, $npcFormId, $npcPlugin, $action, $rule, $load, $place, $merchants);

        return $activity['status'] === 'done' ? self::budget($playthroughId, $npcFormId, $load, $place, $activity) : $activity;
    }

    /**
     * The rolling game-day bounds on a settlement that passed every other check (CHIM 4 parity: chevo's over_daily_cap,
     * anomaly and suspended, in caps). Each purse it moves, the NPC's and a merchant's, is checked on its own, in this order:
     * a refused trigger in the last game day (`trade_suspended`, `merchant_suspended`); the caps of its deals with this one
     * over BGL_TRADE_BUDGET_CAPS (`over_trade_budget`, `merchant_over_budget`; deals only); its net caps change with this one
     * over BGL_SUSPEND_NET_CAPS (`caps_anomaly`, `merchant_anomaly`). An anomaly refusal is the trigger that suspends that
     * purse for a game day from its own game time; a later suspended refusal is no trigger, so it never extends the window.
     *
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array{name: string, text: string} $place
     * @param array<string, mixed> $activity a done economy activity of check()
     * @return array<string, mixed>
     */
    private static function budget(string $playthroughId, string $npcFormId, array $load, array $place, array $activity): array
    {
        // Each purse with its caps change and its refusal codes: suspended, over the budget, the anomaly trigger.
        $sides = [[$npcFormId, (int) $activity['caps'], ['trade_suspended', 'over_trade_budget', 'caps_anomaly']]];
        if ($activity['other_form_id'] !== null) {
            $sides[] = [(string) $activity['other_form_id'], -(int) $activity['caps'],
                ['merchant_suspended', 'merchant_over_budget', 'merchant_anomaly']];
        }
        $window = BglActivity::tradeWindow(null, $playthroughId, array_column($sides, 0), $load,
            $load['gamets'] - BglInnerLife::GAMETS_PER_DAY);
        $traded = in_array($activity['action'], ['sell', 'buy'], true) ? abs((int) $activity['caps']) : 0;
        for ($check = 0; $check < 3; $check++) {
            foreach ($sides as $side => [$purse, $delta, $codes]) {
                $seen = $window[$purse] ?? ['traded' => 0, 'net' => 0, 'suspended' => false];
                $over = match ($check) {
                    0 => $seen['suspended'],
                    1 => $traded > 0 && $seen['traded'] + $traded > self::tradeBudgetCaps(),
                    default => abs($seen['net'] + $delta) > self::suspendNetCaps(),
                };
                if ($over) {
                    $refused = BglDrive::activity(['name' => $activity['action'], 'reason' => $activity['reason']], 'refused',
                        $codes[$check], $place['name']);

                    // A merchant's refusal names it, so its trigger suspends the merchant's purse.
                    return $side === 0 ? $refused
                        : ['other_form_id' => $activity['other_form_id'], 'other_name' => $activity['other_name']] + $refused;
                }
            }
        }

        return $activity;
    }

    /**
     * The fixed checks of one work, sell or buy action (settle() adds the rolling budget): the activity to store.
     *
     * @param array{name: string, goods: ?string, count: ?int, with: ?string, reason: ?string} $action
     * @param array{drive: string, job: string, merchant: string} $rule
     * @param array{session_id: string, generation: int, sequence: int, gamets: int} $load
     * @param array{name: string, text: string} $place
     * @param list<array<string, mixed>> $merchants as merchants() lists them
     * @return array<string, mixed>
     */
    private static function check(string $playthroughId, string $npcFormId, string $npcPlugin, array $action, array $rule,
        array $load, array $place, array $merchants): array
    {
        $refuse = static fn (string $code): array => BglDrive::activity($action, 'refused', $code, $place['name']);
        $purse = self::purse($playthroughId, $npcFormId, $rule, $load);
        if ($purse['busy'] >= self::tradesPerDay()) {
            return $refuse('daily_limit');
        }
        $max = self::capsMax();
        if ($action['name'] === 'work') {
            $job = self::JOBS[$rule['job']] ?? null;
            if ($job === null) {
                return $refuse('no_job');
            }
            $shift = self::workShift($playthroughId, $npcFormId, $npcPlugin, $load['gamets']);
            if ($shift === false) {
                return $refuse('off_shift');
            }
            $amount = random_int($job['min'], $job['max']);
            $where = $shift !== null && $shift !== '' ? $shift : $place['name'];
            if (isset($job['goods'])) {
                // BGL_NPC_JOB_ITEM: other goods of about the same worth, or the caps the job's own goods would sell for.
                $item = BglRoster::setting('BGL_NPC_JOB_ITEM');
                if ($item === 'caps') {
                    $amount = max(1, self::salePrice($job['goods'], $amount));
                } else {
                    $goods = isset(self::GOODS[$item]) ? $item : $job['goods'];
                    $amount = max(1, (int) round($amount * self::GOODS[$job['goods']] / self::GOODS[$goods]));

                    return ($purse['goods'][$goods] ?? 0) + $amount > self::MAX_PACK ? $refuse('pack_full')
                        : ['goods' => $goods, 'goods_count' => $amount] + BglDrive::activity($action, 'done', null, $where);
                }
            }

            return $purse['caps'] + $amount > $max ? $refuse('purse_full')
                : ['caps' => $amount] + BglDrive::activity($action, 'done', null, $where);
        }
        $goods = $action['goods'];
        $count = $action['count'];
        if ($goods === null || !isset(self::GOODS[$goods])) {
            return $refuse('unknown_goods');
        }
        if ($count === null || $count < 1 || $count > self::MAX_COUNT) {
            return $refuse('bad_count');
        }
        $merchant = null;
        if ($action['with'] !== null) {
            $merchant = self::pick($merchants, $action['with']);
            if ($merchant === null) {
                return $refuse('unknown_merchant');
            }
            if (!in_array($goods, $merchant['goods'], true)) {
                return $refuse($action['name'] === 'buy' ? 'merchant_no_goods' : 'merchant_not_buying');
            }
        } elseif ($action['name'] === 'buy') {
            return $refuse('unknown_merchant');
        }
        $where = $merchant === null || $merchant['place'] === '' ? $place['name'] : $merchant['place'];
        $other = $merchant === null ? [] : ['other_form_id' => $merchant['form_id'], 'other_name' => $merchant['name']];
        if ($action['name'] === 'sell') {
            $value = self::salePrice($goods, $count);

            return match (true) {
                ($purse['goods'][$goods] ?? 0) < $count => $refuse('not_carried'),
                $value < 1 => $refuse('worthless'),
                $value > self::tradeMaxCaps() => $refuse('over_trade_cap'),
                $merchant !== null && $merchant['caps'] < $value => $refuse('merchant_no_caps'),
                $purse['caps'] + $value > $max => $refuse('purse_full'),
                default => ['goods' => $goods, 'goods_count' => -$count, 'caps' => $value] + $other
                    + BglDrive::activity($action, 'done', null, $where),
            };
        }
        $cost = self::buyPrice($goods) * $count;

        return match (true) {
            $cost > self::tradeMaxCaps() => $refuse('over_trade_cap'),
            $purse['caps'] < $cost => $refuse('no_caps'),
            $merchant['caps'] + $cost > $max => $refuse('merchant_purse_full'),
            ($purse['goods'][$goods] ?? 0) + $count > self::MAX_PACK => $refuse('pack_full'),
            default => ['goods' => $goods, 'goods_count' => $count, 'caps' => -$cost] + $other
                + BglDrive::activity($action, 'done', null, $where),
        };
    }

    /**
     * Whether the NPC may work now by its P17 routine: the work entry's place name while its window runs, false outside it, and
     * null when it has no work routine (it works where it is, at any hour).
     */
    private static function workShift(string $playthroughId, string $npcFormId, string $npcPlugin, int $gamets): string|false|null
    {
        $minute = intdiv(($gamets % BglInnerLife::GAMETS_PER_DAY) * 1440, BglInnerLife::GAMETS_PER_DAY);
        foreach (\Synth\Core\Entities\System\NpcSchedule::forNpc(null, $playthroughId, $npcFormId, $npcPlugin) as $entry) {
            if ($entry['activity'] !== 'work') {
                continue;
            }
            $start = $entry['start_minute'];
            $end = $entry['end_minute'];
            $running = $start < $end ? $minute >= $start && $minute < $end : $minute >= $start || $minute < $end;

            return $running ? (string) ($entry['place']['name'] ?? '') : false;
        }

        return null;
    }

    /** The merchant the model named, by full name or first word, ignoring case; null for anyone else. */
    private static function pick(array $merchants, string $given): ?array
    {
        $given = mb_strtolower(trim($given), 'UTF-8');
        foreach ($merchants as $merchant) {
            $full = mb_strtolower($merchant['name'], 'UTF-8');
            if ($given === $full || $given === explode(' ', $full)[0]) {
                return $merchant;
            }
        }

        return null;
    }

    /** The game hours of a work routine window, for the prompt ("08:00 to 18:00 at the bar"); null without one. */
    public static function routineText(string $playthroughId, string $npcFormId, string $npcPlugin): ?string
    {
        $parts = [];
        foreach (\Synth\Core\Entities\System\NpcSchedule::forNpc(null, $playthroughId, $npcFormId, $npcPlugin) as $entry) {
            // A one-time meeting with the player is not part of the daily routine.
            if ($entry['activity'] === \Synth\Core\Entities\System\NpcSchedule::MEET) {
                continue;
            }
            $parts[] = ($entry['activity'] === 'sleep' ? 'sleeps' : 'works') . ' ' . sprintf('%02d:%02d', intdiv($entry['start_minute'], 60),
                $entry['start_minute'] % 60) . ' to ' . sprintf('%02d:%02d', intdiv($entry['end_minute'], 60), $entry['end_minute'] % 60)
                . ($entry['place'] === null ? '' : ' at ' . $entry['place']['name']);
        }

        return $parts === [] ? null : implode('; ', $parts);
    }

    /** The goods of a pack as words: "4 food, 6 scrap and junk"; "nothing to trade" when empty. */
    public static function packText(array $goods): string
    {
        $parts = [];
        foreach ($goods as $kind => $count) {
            $parts[] = $count . ' ' . self::GOODS_NAMES[$kind];
        }

        return $parts === [] ? 'nothing to trade' : implode(', ', $parts);
    }

    /** Game time of the start of the game day a game time is in. */
    public static function dayStart(int $gamets): int
    {
        return intdiv($gamets, BglInnerLife::GAMETS_PER_DAY) * BglInnerLife::GAMETS_PER_DAY;
    }

    /** Game time of $hours game hours. */
    public static function hours(int $hours): int
    {
        return (int) round($hours * NpcTaskActions::GAMETS_PER_HOUR);
    }

    /** A boolean column as either PostgreSQL driver returns it. */
    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1';
    }
}
