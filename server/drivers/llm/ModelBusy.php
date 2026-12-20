<?php

// Capacity is unavailable. Do not try a profile backup or record a bad model answer.
declare(strict_types=1);

namespace Synth\Drivers\Llm;

final class ModelBusy extends \RuntimeException {}
