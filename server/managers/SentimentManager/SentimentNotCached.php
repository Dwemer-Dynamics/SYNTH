<?php

/**
 * Thrown by a cache-only SentimentEvaluator when an evaluation answer is not yet in the reply cache.
 */
declare(strict_types=1);

namespace Synth\Managers\SentimentManager;

use RuntimeException;

final class SentimentNotCached extends RuntimeException
{
}
