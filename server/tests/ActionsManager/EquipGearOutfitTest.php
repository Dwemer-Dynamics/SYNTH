<?php

declare(strict_types=1);

namespace Synth\Tests\ActionsManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\ActionsManager\ActionResolver;
use Synth\Managers\ActionsManager\EquipGearOutfit;

final class EquipGearOutfitTest extends TestCase
{
    public function testNamedFalloutOutfitCollapsesIntoOneOptionSoWeightIsNotSplit(): void
    {
        $row = static fn (string $name, string $rid, int $slots, bool $worn = false): array => [
            'name' => $name,
            'count' => 1,
            'equipped' => $worn,
            'base_rid' => $rid,
            'base_plugin' => 'Fallout4.esm',
            'wear_slots' => $slots,
        ];
        $inventory = [
            'items' => [
                $row('Vault 111 Jumpsuit', '0001EEED', 1 << 3),
                $row('Leather Left Arm', '0007B9C3', 1 << 11),
                $row('10mm Pistol', '00004822', 0, true),
                $row('Hooded Cleanroom Suit', '00115AEB', (1 << 3) | (1 << 0)),
            ],
        ];
        $equipForms = [
            ['base_rid' => '0001EEED', 'base_plugin' => 'Fallout4.esm', 'wear_slots' => 1 << 3],
            ['base_rid' => '0007B9C3', 'base_plugin' => 'Fallout4.esm', 'wear_slots' => 1 << 11],
            ['base_rid' => '00115AEB', 'base_plugin' => 'Fallout4.esm', 'wear_slots' => (1 << 3) | (1 << 0)],
        ];
        $itemNames = [
            '0001EEED' => 'Vault 111 Jumpsuit',
            '0007B9C3' => 'Leather Left Arm',
            '00115AEB' => 'Hooded Cleanroom Suit',
        ];
        $options = [
            ['id' => 'c1', 'description' => 'equip_gear: action_item Vault 111 Jumpsuit', 'answer' => ['action' => 'equip_gear', 'target' => '', 'item' => '0x0001EEED', 'amount' => 0]],
            ['id' => 'c2', 'description' => 'equip_gear: action_item Leather Left Arm', 'answer' => ['action' => 'equip_gear', 'target' => '', 'item' => '0x0007B9C3', 'amount' => 0]],
            ['id' => 'c3', 'description' => 'equip_gear: action_item Hooded Cleanroom Suit', 'answer' => ['action' => 'equip_gear', 'target' => '', 'item' => '0x00115AEB', 'amount' => 0]],
        ];

        $collapsed = ActionResolver::collapseNamedOutfitOptions(
            $options,
            ['message' => 'Let me gear up.', 'action_item' => 'Vault 111 Jumpsuit, Leather Left Arm, 10mm Pistol'],
            $equipForms,
            $inventory,
            $itemNames
        );

        self::assertCount(2, $collapsed);
        self::assertSame(['c1', 'c2'], array_column($collapsed, 'id'));
        self::assertSame('equip_gear: action_item Hooded Cleanroom Suit', $collapsed[0]['description']);
        self::assertSame('equip_gear: action_item Vault 111 Jumpsuit, Leather Left Arm', $collapsed[1]['description']);
        self::assertSame('0x0001EEED,0x0007B9C3', $collapsed[1]['answer']['item']);
    }

    public function testOneNamedPieceCommaNameAndSlotConflictOfferNoOutfit(): void
    {
        $equipForms = [
            ['base_rid' => '0001EEED', 'base_plugin' => 'Fallout4.esm', 'wear_slots' => 1 << 3],
            ['base_rid' => '00115AEB', 'base_plugin' => 'Fallout4.esm', 'wear_slots' => 1 << 3],
            ['base_rid' => '00099999', 'base_plugin' => 'Fallout4.esm', 'wear_slots' => 1 << 12],
        ];
        $inventory = [
            'items' => [
                ['name' => 'Vault 111 Jumpsuit', 'base_rid' => '0001EEED'],
                ['name' => 'Road Leathers', 'base_rid' => '00115AEB'],
                ['name' => 'Armor, Heavy Leather', 'base_rid' => '00099999'],
            ],
        ];

        // One named piece: no outfit.
        self::assertNull(EquipGearOutfit::namedOutfit(['action_item' => 'Vault 111 Jumpsuit'], $equipForms, $inventory));
        // Only one named piece matches an offered item alongside an uncarried name: no outfit.
        self::assertNull(EquipGearOutfit::namedOutfit(['action_item' => 'Vault 111 Jumpsuit, Combat Helmet'], $equipForms, $inventory));
        // Single carried item whose own name contains a comma is never split.
        self::assertNull(EquipGearOutfit::namedOutfit(['action_item' => 'Armor, Heavy Leather'], $equipForms, $inventory));
        // Two pieces sharing the exact same body biped slot cannot be worn together.
        self::assertNull(EquipGearOutfit::namedOutfit(['action_item' => 'Vault 111 Jumpsuit, Road Leathers'], $equipForms, $inventory));
    }
}
