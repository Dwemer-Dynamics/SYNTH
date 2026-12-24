<?php

declare(strict_types=1);

namespace Synth\Tests\PromptManager;

use DatabaseTestCase;
use sql;

use Synth\Core\DbManager\Database;
use Synth\Managers\CharacterManager\DrunkState;
use Synth\Managers\PromptManager\PromptDefaults;
use Synth\Managers\PromptManager\PromptTexts;

require_once dirname(__DIR__) . '/Fixtures/DatabaseTestCase.php';

final class DrunkPromptTest extends DatabaseTestCase
{
    private ?sql $db = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = new sql();
        \Synth\Bootstrap::set('db', $this->db);
        Database::reset();
        Database::boot($this->db);
    }

    public function tearDown(): void
    {
        Database::reset();
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        parent::tearDown();
    }

    public function testDrunkPromptIsEditableWithFormerTextAsDefaultAndHonorsOverride(): void
    {
        self::assertStringStartsWith('You have had too much to drink and you are drunk.', DrunkState::DEFAULT_DESCRIPTION);
        self::assertSame(DrunkState::DEFAULT_DESCRIPTION, PromptDefaults::builtIn('npc_drunk'));
        self::assertSame(DrunkState::DEFAULT_DESCRIPTION, DrunkState::describe());

        $list = (new PromptTexts())->list();
        $found = array_values(array_filter($list, static fn (array $row): bool => ($row['prompt_key'] ?? '') === 'npc_drunk'));
        self::assertCount(1, $found, 'npc_drunk must appear in Prompts Manager');
        self::assertSame(DrunkState::DEFAULT_DESCRIPTION, $found[0]['default_prompt']);

        // Saving a custom prompt overrides DrunkState::describe().
        $texts = new PromptTexts();
        $texts->setCustom('npc_drunk', 'You had too many Gwinnett Stouts and slur your words.');
        self::assertSame('You had too many Gwinnett Stouts and slur your words.', DrunkState::describe());

        // Clearing custom prompt restores the built-in default.
        $texts->setCustom('npc_drunk', '');
        self::assertSame(DrunkState::DEFAULT_DESCRIPTION, DrunkState::describe());
    }
}
