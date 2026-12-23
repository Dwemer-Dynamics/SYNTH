<?php

// A LLM connector (a model endpoint) as pages and managers see it, copied out of the mapped row so changing it never touches the database.

declare(strict_types=1);

namespace Synth\Core\Entities\System;

use Synth\Core\DbManager\Dao\LlmConnectorDao;
use Synth\Core\Doctrine\EntityManagerFactory;
use Synth\Core\Entities\Base\AbstractLlmConnector;


/** One row of core_llm_connector. */
final class LlmConnector extends AbstractLlmConnector
{
    use CopiesMappedEntity;

    /** Copies a loaded row into an untracked system object. */
    public static function fromMapped(AbstractLlmConnector $mapped): self
    {
        return self::copyOf($mapped);
    }

    /** The row id. */
    public function id(): int
    {
        return $this->id;
    }

    // Standard inherits the default NPC profile's primary until explicitly assigned.
    public static function standardDestination(): array {
        return LlmConnectorDao::current()->standardDestination();
    }

    // Keep lock ownership on the same database session throughout a call.
    public static function modelLock(string $key, int $priority, bool $acquire, ?object $db = null): bool {
        return LlmConnectorDao::current($db)->modelLock($key, $priority, $acquire);
    }

    // A lower number takes precedence.
    public static function modelWaiting(string $key, int $priority, ?object $db = null): bool {
        return LlmConnectorDao::current($db)->modelWaiting($key, $priority);
    }

    // Use current routing even in long-lived workers.
    public static function destination(int $id, ?object $db = null): ?array {
        return LlmConnectorDao::current($db)->destination($id);
    }

    /** Server-side routing data indexed by immutable key. Only display fields go to the game. */
    public static function chatModes(?object $db = null, array $overrides = []): array
    {
        // An explicit session must win even when current() has a process-wide DAO.
        $dao = $db === null
            ? LlmConnectorDao::current(\Synth\Bootstrap::db())
            : LlmConnectorDao::using(EntityManagerFactory::forSharedSession($db));
        return array_column($dao->chatModes($overrides), null, 'mode_key');
    }

    /** One connector's label, or null (Quickstart's list of the other connectors in use). */
    public static function labelById(int $id): ?string
    {
        return \Synth\Core\DbManager\Dao\LlmConnectorDao::current()->labelById($id);
    }
}
