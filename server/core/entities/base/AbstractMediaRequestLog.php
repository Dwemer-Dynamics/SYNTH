<?php

// The mapped row of public.core_media_request_log: one finished speech, transcription or vision request. Read-only
// mapping: rows are written by MediaRequestLogDao's parameterized statement and read through the edit API.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Synth\Core\DbManager\Types\PreciseDateTimeType;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_media_request_log', schema: 'public')]
class AbstractMediaRequestLog
{
    #[ORM\Id]
    #[ORM\Column(type: 'bigint')]
    protected int|string $id;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'duration_ms', type: 'integer')]
    protected int $durationMs;

    /** tts, stt or vision */
    #[ORM\Column(type: 'text')]
    protected string $kind;

    /** completed or failed */
    #[ORM\Column(type: 'text')]
    protected string $status;

    #[ORM\Column(name: 'correlation_id', type: 'text', nullable: true)]
    protected ?string $correlationId = null;

    /** The id in the connector table of the row's kind: core_tts_connector, core_stt_connector or core_itt_connector. */
    #[ORM\Column(name: 'connector_id', type: 'integer', nullable: true)]
    protected ?int $connectorId = null;

    #[ORM\Column(type: 'text')]
    protected string $driver;

    #[ORM\Column(type: 'text')]
    protected string $model = '';

    /** The spoken line or the vision instruction. */
    #[ORM\Column(name: 'input_text', type: 'text', nullable: true)]
    protected ?string $inputText = null;

    /** The transcript or the image description. */
    #[ORM\Column(name: 'output_text', type: 'text', nullable: true)]
    protected ?string $outputText = null;

    /** @var array<string, mixed> facts about the request: voice, language, sizes, HTTP status */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $details = [];

    #[ORM\Column(name: 'error_message', type: 'text', nullable: true)]
    protected ?string $errorMessage = null;
}
