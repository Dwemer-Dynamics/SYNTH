<?php

declare(strict_types=1);

namespace Synth\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

// Diaries and dynamic profile fields now fall back from a profile to the global settings on the Context & Memory tab. A
// profile that only repeats the old defaults drops the key, so it follows the global setting; one that differs from the new
// fallback stores its choice, so nothing changes for it. A saved Common list also gains the Chat Mode card, which used to
// be fixed there. Data only.
final class Version20270125120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let profiles follow the global diary and dynamic profile settings, and star Chat Mode in saved Common lists';
    }

    public function isTransactional(): bool
    {
        return true;
    }

    public function up(Schema $schema): void
    {
        // Waiting is on unless turned off, but a profile without the key had it off.
        $this->addSql("UPDATE public.core_profiles SET metadata = metadata || '{\"AUTO_DIARY_WAIT_ENABLED\": false}'::jsonb
            WHERE jsonb_typeof(metadata) = 'object' AND NOT jsonb_exists(metadata, 'AUTO_DIARY_WAIT_ENABLED')");
        foreach (['AUTO_DIARY_ENABLED' => 'false', 'AUTO_DIARY_WAIT_ENABLED' => 'true', 'DIARY_COOLDOWN' => '120',
            'CONTEXT_HISTORY_DIARY' => '100', 'DYNAMIC_PROFILE_FIELDS' => '["personality", "speechstyle", "goals"]'] as $key => $default) {
            $this->addSql("UPDATE public.core_profiles SET metadata = metadata - '$key'
                WHERE jsonb_typeof(metadata) = 'object' AND metadata->'$key' = '$default'::jsonb");
        }
        $this->addSql("UPDATE public.core_config_setting SET config_value = concat_ws(',', 'CHAT_MODE', NULLIF(config_value, ''))
            WHERE scope = 'meta' AND config_key = 'ui.favorite_settings' AND length(config_value) < 3800
              AND cardinality(string_to_array(config_value, ',')) < 60 AND 'CHAT_MODE' <> ALL (string_to_array(config_value, ','))");
    }

    // The dropped keys equal the old defaults and the kept choices read the same in the old code.
    public function down(Schema $schema): void
    {
    }
}
