<?php

/**
 * Reports why an edit request cannot be carried out, with the HTTP status and the stable code that fit it.
 *
 * Every message is written for the client: it names the rule that failed, never stored data, SQL or an exception text.
 */
declare(strict_types=1);

namespace Synth\Core\DbManager\Editor;

use RuntimeException;

final class EditError extends RuntimeException
{
    /**
     * Keeps the message for the caller, the status the API answers with and a stable code.
     */
    private function __construct(string $message, private readonly int $status, private readonly string $errorCode)
    {
        parent::__construct($message);
    }

    /**
     * The request is malformed or a value does not fit its field.
     */
    public static function invalid(string $message, string $code = 'invalid'): self
    {
        return new self($message, 400, $code);
    }

    /**
     * The entity or the record does not exist.
     */
    public static function notFound(string $message, string $code = 'not_found'): self
    {
        return new self($message, 404, $code);
    }

    /**
     * The entity exists but does not allow this operation, such as editing a log.
     */
    public static function notAllowed(string $message, string $code = 'read_only'): self
    {
        return new self($message, 405, $code);
    }

    /**
     * The change clashes with stored data, such as a duplicate key or a missing referenced record.
     */
    public static function conflict(string $message, string $code = 'conflict'): self
    {
        return new self($message, 409, $code);
    }

    /**
     * A service the change depends on, such as the global key store, cannot be used now; nothing was written.
     */
    public static function unavailable(string $message, string $code = 'unavailable'): self
    {
        return new self($message, 503, $code);
    }

    /**
     * Returns the HTTP status the API should answer with.
     */
    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * Returns the stable machine-readable code of the refusal, such as "unknown_entity".
     */
    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
