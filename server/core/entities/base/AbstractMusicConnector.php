<?php

// The mapped row of public.core_music_connector: one saved music preset. Read-only mapping: reads go through
// MusicConnectorDao; the edit API owns writes, so Doctrine never flushes it.

declare(strict_types=1);

namespace Synth\Core\Entities\Base;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'core_music_connector', schema: 'public')]
class AbstractMusicConnector
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    protected int $id;

    #[ORM\Column(type: 'text')]
    protected string $label = '';

    #[ORM\Column(type: 'text')]
    protected string $driver = '';

    #[ORM\Column(type: 'text')]
    protected string $model = '';

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $url = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    protected ?int $duration = null;

    #[ORM\Column(type: 'text')]
    protected string $style = '';

    #[ORM\Column(type: 'text')]
    protected string $conversion = 'off';

    public function getId(): int
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function getDuration(): ?int
    {
        return $this->duration;
    }

    public function getStyle(): string
    {
        return $this->style;
    }

    public function getConversion(): string
    {
        return $this->conversion;
    }

    /** The row as an array keyed by column name, for pages and tests. @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'driver' => $this->driver,
            'model' => $this->model,
            'url' => $this->url,
            'duration' => $this->duration,
            'style' => $this->style,
            'conversion' => $this->conversion,
        ];
    }
}
