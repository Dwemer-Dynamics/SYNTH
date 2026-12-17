<?php

declare(strict_types=1);

namespace Synth\Managers\AssistantManager;

use InvalidArgumentException;
use RuntimeException;
use Synth\Managers\ConfigManager\ConfigManager;

final class AssistantSettings
{
    private const DEFAULTS = [
        'enabled' => true,
        'in_game' => true,
        'name' => 'Assistant',
        'connector_id' => null,
        'tts_connector_id' => null,
        'voice' => '',
        'brain' => 'distro',
    ];

    public function __construct(private readonly ConfigManager $config)
    {
    }

    /** Only global rows participate. Invalid storage must never select a different provider. */
    public function read(): array
    {
        $keys = [];
        foreach (self::DEFAULTS as $field => $default) {
            $keys[$field] = 'assistant.' . $field;
        }
        $stored = $this->config->getMany('general', array_values($keys));
        $settings = self::DEFAULTS;
        foreach ($keys as $field => $key) {
            if (!array_key_exists($key, $stored)) {
                continue;
            }
            $raw = $stored[$key];
            $value = match ($field) {
                'enabled', 'in_game' => match ($raw) {
                    'true', '1' => true,
                    'false', '0' => false,
                    default => throw new RuntimeException('Invalid assistant switch.'),
                },
                'connector_id', 'tts_connector_id' => $raw === '' ? null : filter_var($raw, FILTER_VALIDATE_INT),
                default => $raw,
            };
            $settings[$field] = self::validate($field, $value);
        }
        return $settings;
    }

    /** @param callable(string, int): bool $connectorExists Trusted server catalogue lookup by kind and ID. */
    public function save(array $changes, callable $connectorExists): void
    {
        if ($changes === [] || array_diff_key($changes, self::DEFAULTS) !== []) {
            throw new InvalidArgumentException('Expected assistant settings only.');
        }
        $rows = [];
        foreach ($changes as $field => $value) {
            $value = self::validate($field, $value);
            if (is_int($value) && $connectorExists($field === 'connector_id' ? 'llm' : 'tts', $value) !== true) {
                throw new InvalidArgumentException('Choose an existing connector.');
            }
            $rows['assistant.' . $field] = $value ?? '';
        }
        if (!$this->config->setMany('general', $rows)) {
            throw new RuntimeException('Could not save assistant settings.');
        }
    }

    private static function validate(string $field, mixed $value): mixed
    {
        if (is_string($value)) {
            if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[[:cntrl:]]/u', $value)) {
                throw new InvalidArgumentException('Expected printable assistant text.');
            }
            if ($field === 'name' || $field === 'voice') {
                $value = trim($value);
            }
        }
        $valid = match ($field) {
            'enabled', 'in_game' => is_bool($value),
            'connector_id', 'tts_connector_id' => $value === null
                || (is_int($value) && $value >= 1 && $value <= 2147483647),
            'name' => is_string($value) && $value !== '' && mb_strlen($value, 'UTF-8') <= 40,
            'voice' => is_string($value) && mb_strlen($value, 'UTF-8') <= 128,
            'brain' => in_array($value, ['local', 'distro'], true),
        };
        if (!$valid) {
            throw new InvalidArgumentException('Invalid assistant setting.');
        }
        return $value;
    }
}
