<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270123100000 extends AbstractMigration
{
    // The values every profile was seeded with. A profile that still holds one never chose it.
    private const SEEDED = [
        'RPG_COMMENTS' => ['["levelup","combat_end","lockpick","sleep","location_changed","quest_updated"]'],
        'RPG_COMMENTS_CHANCE' => ['20', '"20"'],
        'COMBAT_BARK_COOLDOWN' => ['30', '"30"'],
    ];

    public function getDescription(): string
    {
        return 'Let the global event comment and combat callout settings reach profiles that only hold the seeded values';
    }

    public function up(Schema $schema): void
    {
        foreach (self::SEEDED as $key => $values) {
            foreach ($values as $value) {
                $this->addSql("UPDATE public.core_profiles SET metadata = metadata - '{$key}'
                    WHERE jsonb_typeof(metadata) = 'object' AND metadata -> '{$key}' = '{$value}'::jsonb");
            }
        }
    }

    public function down(Schema $schema): void
    {
        // The removed values equal the global defaults, so there is nothing to put back.
    }
}
