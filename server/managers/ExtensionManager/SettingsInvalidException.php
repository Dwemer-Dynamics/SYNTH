<?php

/**
 * Thrown when changes to an extension's settings are refused; nothing was saved.
 *
 * It carries one message per refused setting, so the API answers them field by field.
 */
declare(strict_types=1);

namespace Synth\Managers\ExtensionManager;

use InvalidArgumentException;

final class SettingsInvalidException extends InvalidArgumentException
{
    /**
     * Builds the exception from the refused settings; the message names each one, for the command line.
     *
     * @param array<string, string> $fields Setting name => what is wrong with the value sent.
     */
    public function __construct(public readonly array $fields)
    {
        $details = [];
        foreach ($fields as $name => $message) {
            $details[] = "{$name}: {$message}";
        }
        parent::__construct('Nothing was saved. ' . implode(' ', $details));
    }
}
