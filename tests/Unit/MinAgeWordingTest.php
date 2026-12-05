<?php

declare(strict_types=1);

namespace Xident\SDK\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The API stores min_age exactly since 2026-11-16 (api 53764a0b: "19 stays
 * 19"). It does not round it to a band, and checks.age.gate reports the
 * stored age. A website in Auto Mode may leave min_age out. These checks keep
 * the old rounding text out of what developers read: the README, the
 * library source, the examples and the skill file. CHANGELOG.md is history
 * and is not read. A leading comment marker (" * ", "//", "#") is removed
 * from each line and whitespace is then collapsed, so a phrase wrapped over
 * two lines, comment lines included, is still found.
 * (projects plans/sdk-min-age-texts.md)
 */
final class MinAgeWordingTest extends TestCase
{
    /** Old phrasings, case ignored. */
    private const STALE = [
        '/enforced as/i',
        '/\bround(s|ed|ing)?\b(\s+\S+){0,2}\s+(up|to (the )?(next )?band|to 1[2-9]|to 2[0-5])\b/i',
        '/enforces that band/i',
        '/turns 19 into 21/i',
        '/enforce[sd]? (the )?band/i',
        '/\bband 21\b/i',
        '/checked as 21/i',
        '/age band/i',
        '/the band 12/i',
        "/session'?s band/i",
        '/\bthe band (it|the session|this session) (was|is)\b/i',
        '/\brounds? it\b/i',
    ];

    /** Known old phrasings; every STALE pattern must catch at least one. */
    private const KNOWN_STALE_PHRASES = [
        'Xident rounds it up to the next of 12, 15, 18, 21 or 25',
        'it is rounded up to the next of 12, 15, 18, 21 or 25',
        "and enforces that\n  band, so 19 is enforced as 21",
        '12 to 25, rounded up to 12, 15, 18, 21 or 25',
        'The SDK sends min_age as given; the API rounds it.',
        'one place that rounds it to the band',
        'gate (`checks.age.gate`, the band it was checked against)',
        '19, sent as 19 (the API rounds it to 21)',
        'the API enforces band 21',
        'the gate is the session\'s band',
        'The verified age band',
        // Wrapped across comment lines: the " * " or "//" must not split it.
        "so 19 is enforced\n     * as 21",
        "the API rounds\n    // it",
        'the API turns 19 into 21',
        '19 is checked as 21',
        'the age gate (the band 12, 15, 18, 21 or 25)',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function flat(string $text): string
    {
        $unmarked = (string) preg_replace('/^\s*(\*|#:?|\/\/)\s?/m', '', $text);

        return (string) preg_replace('/\s+/', ' ', $unmarked);
    }

    private static function matchesStale(string $text): bool
    {
        foreach (self::STALE as $pattern) {
            if (preg_match($pattern, self::flat($text)) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array{0: string}> */
    public static function fileProvider(): array
    {
        $root = self::root();
        $files = ['README.md', '.claude/skills/xident-php-sdk.md'];
        foreach (['src', 'examples'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir));
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($files);

        $cases = [];
        foreach ($files as $file) {
            $cases[$file] = [$file];
        }

        return $cases;
    }

    #[DataProvider('fileProvider')]
    public function testFileHasNoRoundingText(string $file): void
    {
        $text = self::flat((string) file_get_contents(self::root() . '/' . $file));
        foreach (self::STALE as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $text, "{$file}: {$pattern}");
        }
    }

    public function testThePatternsCatchTheOldPhrasings(): void
    {
        // Fails if a pattern is loosened so far that it misses a known stale phrase.
        foreach (self::KNOWN_STALE_PHRASES as $phrase) {
            $this->assertTrue(self::matchesStale($phrase), $phrase);
        }
    }

    public function testEveryPatternCatchesAKnownPhraseOfItsOwn(): void
    {
        // Fails if a pattern is removed or broken while another pattern still
        // catches the same phrases.
        foreach (self::STALE as $pattern) {
            $caught = false;
            foreach (self::KNOWN_STALE_PHRASES as $phrase) {
                if (preg_match($pattern, self::flat($phrase)) === 1) {
                    $caught = true;
                    break;
                }
            }
            $this->assertTrue($caught, $pattern);
        }
    }

    public function testThePatternsLeaveTheCorrectPhrasingsAlone(): void
    {
        foreach ([
            'the camera check starts from the next of 12, 15, 18, 21 or 25 at or above it',
            'liveness + age bracket recognition failing over to document upload',
            'So 19 is checked at 19 on a document and from 21 on the camera.',
            'and a whole-number float such as 18.0 is sent as the integer 18',
        ] as $phrase) {
            $this->assertFalse(self::matchesStale($phrase), $phrase);
        }
    }

    public function testTheReadmeMinAgeRowSaysTheExactAgeAndAutoMode(): void
    {
        $readme = (string) file_get_contents(self::root() . '/README.md');
        $this->assertSame(1, preg_match('/^\| `min_age` \|.*$/m', $readme, $row), 'README has no min_age row');
        $this->assertStringContainsString('unless the website uses Auto Mode (a content category)', $row[0]);
        $this->assertStringContainsString('19 is checked at 19 on a document and from 21 on the camera', $row[0]);
        $this->assertStringContainsString('the highest of three ages', $row[0]);
    }
}
