<?php

declare(strict_types=1);

namespace Synth\Tests\ActionsManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\ActionsManager\ActionReceipt;
use Synth\Managers\ActionsManager\ConsumeAction;
use Synth\Managers\ContextManager\NpcActionOutcomes;

final class ConsumeActionTest extends TestCase
{
    public function testMissingItemAcceptsOnlyPlainNameNoOfferedFormResembles(): void
    {
        $forms = ConsumeAction::offeredForms([
            'inventory' => [
                ['form_id' => '0x00023736', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 48, 'display_name' => 'Stimpak', 'count' => 2],
                ['form_id' => '0x0004835D', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 48, 'display_name' => 'Ice Cold Nuka-Cola', 'count' => 1],
                ['form_id' => '0x00004822', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 41, 'display_name' => '10mm Pistol', 'count' => 1],
                ['form_id' => '0x00009999', 'origin_plugin' => 'Fallout4.esm', 'form_type' => 47, 'display_name' => 'Not An ALCH Form', 'count' => 1],
            ],
        ]);
        self::assertCount(2, $forms, 'only FO4 ALCH form_type 48 (0x30) consumables must appear in offered consumable forms');

        self::assertSame('Purified Water', ConsumeAction::missingItem(' Purified Water ', array_slice($forms, 0, 1)));
        self::assertNull(ConsumeAction::missingItem('Nuka-Cola', $forms), 'carried lookalike must not report missing');
        self::assertNull(ConsumeAction::missingItem('0x0004835D', []), 'base FormID must never be reported as item name');
        self::assertNull(ConsumeAction::missingItem('0004835D', []), 'bare hex FormID must never be reported');
        self::assertNull(ConsumeAction::missingItem('Whiskey <script>', []), 'unsafe punctuation must be rejected');
        self::assertNull(ConsumeAction::missingItem(str_repeat('a', ConsumeAction::MAX_MISSING_ITEM_BYTES + 1), []));
        self::assertSame('Gwinnett Stout', ConsumeAction::missingIntentItem(ConsumeAction::missingIntent('Gwinnett Stout')));
        self::assertNull(ConsumeAction::missingIntentItem('consume: drink beer'));
    }

    public function testActionReceiptAndNpcActionOutcomesFormatMissingConsumable(): void
    {
        $validated = ActionReceipt::validate(['outcome' => 'refused', 'reason' => ConsumeAction::RECEIPT_REASON_NOT_CARRIED]);
        self::assertSame(['outcome' => 'refused', 'reason' => 'item_missing'], $validated);

        $section = NpcActionOutcomes::prompt([
            ['action' => 'Consume', 'outcome' => 'refused', 'reason' => ConsumeAction::RECEIPT_REASON_NOT_CARRIED],
        ]);
        self::assertStringContainsString('<action_outcomes>', $section);
        self::assertStringContainsString('consume: did not happen (you carry none left)', $section);

        $unfulfilled = NpcActionOutcomes::unfulfilledOutcomeLine(ConsumeAction::missingIntent('Nuka-Cola Quantum'));
        self::assertSame(
            '  <outcome>You meant to consume Nuka-Cola Quantum, but you carry none: you have no Nuka-Cola Quantum left.</outcome>',
            $unfulfilled
        );
        self::assertSame(
            '  <outcome>You meant to act (sit down), but no game action was carried out.</outcome>',
            NpcActionOutcomes::unfulfilledOutcomeLine('sit down')
        );
    }
}
