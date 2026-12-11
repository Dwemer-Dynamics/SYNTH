<?php

declare(strict_types=1);

use Synth\Api\V1\GameEndpoints\VisualCapture;
use Synth\Api\V1\LegacyEntry;

// POST /api/v1/vision/describe: a visual context capture, handled by GameEndpoints\VisualCapture (the itt.php
// endpoint), which validates and caps the body.
VisualCapture::serve(LegacyEntry::root());
