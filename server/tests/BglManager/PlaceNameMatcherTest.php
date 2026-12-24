<?php

declare(strict_types=1);

namespace Synth\Tests\BglManager;

use PHPUnit\Framework\TestCase;
use Synth\Managers\BglManager\PlaceNameMatcher;

final class PlaceNameMatcherTest extends TestCase
{
    public function testExactAndNormalizedMatchesScoreOne(): void
    {
        self::assertSame(1.0, PlaceNameMatcher::score('Diamond City', 'Diamond City'));
        self::assertSame(1.0, PlaceNameMatcher::score('  diamond   city! ', 'Diamond City'));
        self::assertSame(1.0, PlaceNameMatcher::score("Kellogg's House", 'Kelloggs House'));
        self::assertSame(1.0, PlaceNameMatcher::score('Third Rail', 'The Third Rail'));
        self::assertSame(0.0, PlaceNameMatcher::score('', 'Diamond City'));
    }

    public function testFuzzyMatchingHandlesFalloutLocationTyposAndRejectsShortNames(): void
    {
        $places = ['Diamond City', 'Goodneighbor', 'Sanctuary Hills', 'The Third Rail', 'The Slog'];

        $diamond = PlaceNameMatcher::best('Dimond City', $places);
        self::assertNotNull($diamond);
        self::assertSame('Diamond City', $places[$diamond['key']]);
        self::assertGreaterThanOrEqual(PlaceNameMatcher::MIN_SCORE, $diamond['score']);

        $goodneighbor = PlaceNameMatcher::best('Goodneigbor', $places);
        self::assertNotNull($goodneighbor);
        self::assertSame('Goodneighbor', $places[$goodneighbor['key']]);

        $sanctuary = PlaceNameMatcher::best('Sanctury Hills', $places);
        self::assertNotNull($sanctuary);
        self::assertSame('Sanctuary Hills', $places[$sanctuary['key']]);

        // Short name (< MIN_FUZZY letters) requires exact spelling: "The Plug" must not match "The Slog".
        self::assertNull(PlaceNameMatcher::best('The Plug', $places));
        self::assertNotNull(PlaceNameMatcher::best('The Slog', $places));

        // First-letter typo is rejected.
        self::assertNull(PlaceNameMatcher::best('Biamond City', $places));
    }

    public function testAmbiguousTieWithinMinLeadReturnsNull(): void
    {
        $places = ['Vault 111', 'Vault 114'];
        self::assertNull(PlaceNameMatcher::best('Vault 118', $places));
    }

    public function testMentionedFindsPlacesInLetterTextWithTypos(): void
    {
        $places = ['Diamond City', 'Goodneighbor', 'Bunker Hill', 'Sanctuary Hills', 'The Slog'];
        $letter = 'Meet me near Dimond City tomorrow, or if the caravan moved on try Goodneigbor and The Slog.';

        $found = PlaceNameMatcher::mentioned($letter, $places);

        self::assertArrayHasKey('Diamond City', $found);
        self::assertArrayHasKey('Goodneighbor', $found);
        self::assertArrayHasKey('The Slog', $found);
        self::assertArrayNotHasKey('Bunker Hill', $found);
        self::assertSame(1.0, $found['The Slog']);
    }
}
