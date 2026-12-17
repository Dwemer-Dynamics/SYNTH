<?php

declare(strict_types=1);

namespace Synth\Managers\AssistantManager;

use InvalidArgumentException;
use Synth\Core\DbManager\Editor\AssistantCatalogue;

final class AssistantEditor
{
    public function __construct(
        private readonly AssistantSettings $settings,
        private readonly AssistantCatalogue $catalogue
    ) {
    }

    /** A null result means another editor changed settings or connectors since the page loaded. */
    public function open(?array $patch = null): ?array
    {
        if ($patch !== null && (array_diff(array_keys($patch), ['revision', 'changes']) !== []
            || !is_string($patch['revision'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $patch['revision'])
            || !is_array($patch['changes'] ?? null) || array_is_list($patch['changes']))) {
            throw new InvalidArgumentException('Expected a revision and assistant changes.');
        }

        $result = $this->catalogue->snapshot($patch !== null, function (array $choices, array $versions) use ($patch): array {
            $settings = $this->settings->read();
            $revision = $this->catalogue->revision($settings, $versions);
            if ($patch !== null) {
                if (!hash_equals($revision, $patch['revision'])) {
                    return [];
                }
                $this->settings->save($patch['changes'], static function (string $kind, int $id) use ($choices): bool {
                    foreach ($choices[$kind] as $choice) {
                        if ($choice['id'] === $id) {
                            return !$choice['disabled'];
                        }
                    }
                    return false;
                });
                $settings = $this->settings->read();
                $revision = $this->catalogue->revision($settings, $versions);
            }
            return compact('settings', 'revision', 'choices');
        });
        return $result ?: null;
    }
}
