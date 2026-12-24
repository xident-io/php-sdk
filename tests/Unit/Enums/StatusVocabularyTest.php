<?php

declare(strict_types=1);

namespace Xident\SDK\Tests\Unit\Enums;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xident\SDK\Enums\SessionStatus;
use Xident\SDK\Responses\SessionResult;

/**
 * The API renamed the pass verdict from `completed` to `success` and dropped
 * the British `cancelled` from the browser callback. This SDK kept the old
 * vocabulary and so reported every verified user as unverified.
 *
 * The api repo has a guard for this, but it walks only the api module and is
 * structurally incapable of seeing a sibling repo — which is exactly how all
 * seven SDKs missed the rename. There is no CI spanning the eight repos, so
 * each one needs its own copy.
 */
final class StatusVocabularyTest extends TestCase
{
    /** The value the pass verdict carried before July 2026. */
    private const LEGACY_SUCCESS = 'completed';

    public function testWireValues(): void
    {
        // These strings are the API contract. Changing one here without
        // changing the API is how an SDK stops recognising a real verdict.
        $this->assertSame('pending', SessionStatus::Pending->value);
        $this->assertSame('in_progress', SessionStatus::InProgress->value);
        $this->assertSame('success', SessionStatus::Success->value);
        $this->assertSame('failed', SessionStatus::Failed->value);
        $this->assertSame('canceled', SessionStatus::Canceled->value);
        $this->assertSame('claimed', SessionStatus::Claimed->value);

        $values = array_map(static fn (SessionStatus $c): string => $c->value, SessionStatus::cases());
        $this->assertNotContains(self::LEGACY_SUCCESS, $values, 'the retired literal must not be a case');
    }

    /**
     * The deprecated alias must resolve to the CURRENT case. Existing consumer
     * code comparing against it has to keep being correct, not merely keep
     * parsing.
     */
    public function testDeprecatedCompletedAliasResolvesToSuccess(): void
    {
        $this->assertSame(SessionStatus::Success, SessionStatus::Completed);

        $result = SessionResult::fromArray(['token' => 'a', 'status' => 'success', 'created_at' => '']);
        $this->assertSame(
            SessionStatus::Completed,
            $result->status,
            'pre-rename consumer code comparing against SessionStatus::Completed no longer matches a verified session',
        );
    }

    public function testNormalizeMapsLegacyValueForward(): void
    {
        $this->assertSame(SessionStatus::Success, SessionStatus::normalize(self::LEGACY_SUCCESS));
        $this->assertSame(SessionStatus::Success, SessionStatus::normalize('success'));
        $this->assertSame(SessionStatus::Canceled, SessionStatus::normalize('canceled'));
        $this->assertNull(SessionStatus::normalize('nonsense'));
    }

    /**
     * A deployment older than the July 2026 rename still sends `completed`.
     * An SDK outlives a rollout window, so it must keep understanding it.
     */
    public function testLegacyStatusNormalisesThroughSessionResult(): void
    {
        $result = SessionResult::fromArray([
            'token' => 'xtk_a',
            'status' => self::LEGACY_SUCCESS,
            'created_at' => '',
        ]);

        $this->assertSame(SessionStatus::Success, $result->status);
        $this->assertTrue($result->isVerified());
        $this->assertTrue($result->isTerminal());
        $this->assertFalse($result->isPending());
    }

    public function testUnknownStatusIsNeitherVerifiedNorTerminal(): void
    {
        $result = SessionResult::fromArray([
            'token' => 'xtk_a',
            'status' => 'quarantined',
            'created_at' => '',
        ]);

        $this->assertFalse($result->isVerified());
        $this->assertFalse($result->isTerminal());
    }

    /**
     * Every word that the API can send, and what the two helpers say to it.
     * The four words of the review came later: until then they all read as
     * `pending`, so a site could not tell "a person is checking the document"
     * from "the visitor is not done yet", and waited for ever on a session
     * that was over.
     *
     * @return array<string, array{string, SessionStatus, bool}> word, case, is it over
     */
    public static function words(): array
    {
        return [
            'pending' => ['pending', SessionStatus::Pending, false],
            'in_progress' => ['in_progress', SessionStatus::InProgress, false],
            'pending_tenant_review' => ['pending_tenant_review', SessionStatus::PendingTenantReview, false],
            'awaiting_retake' => ['awaiting_retake', SessionStatus::AwaitingRetake, false],
            'success' => ['success', SessionStatus::Success, true],
            'failed' => ['failed', SessionStatus::Failed, true],
            'canceled' => ['canceled', SessionStatus::Canceled, true],
            'claimed' => ['claimed', SessionStatus::Claimed, true],
            'expired' => ['expired', SessionStatus::Expired, true],
            'retaken' => ['retaken', SessionStatus::Retaken, true],
        ];
    }

    #[DataProvider('words')]
    public function testAResultKeepsTheWordOfTheApi(string $word, SessionStatus $case, bool $over): void
    {
        $result = SessionResult::fromArray(['token' => 'xtk_a', 'status' => $word, 'created_at' => '']);

        $this->assertSame($case, $result->status);
        $this->assertSame($word, $result->status->value);
        $this->assertSame(!$over, $result->isPending());
        $this->assertSame($over, $result->isTerminal());
        // None of the new words is a pass or a refusal.
        $this->assertSame($word === 'success', $result->isVerified());
        $this->assertSame($word === 'failed', $result->isFailed());
    }

    public function testTheTableAboveNamesEveryCase(): void
    {
        $this->assertEqualsCanonicalizing(
            array_keys(self::words()),
            array_map(static fn (SessionStatus $c): string => $c->value, SessionStatus::cases()),
        );
    }

    /**
     * The result says that a review is open, not the address: anyone can edit
     * an address. So the examples ask the result. Each imports the enum: PHP
     * looks for a class only when the line runs, so a missing import would
     * show up with the first review, not before.
     */
    #[DataProvider('callbackExamples')]
    public function testACallbackExampleShowsAReview(string $file): void
    {
        $code = (string)file_get_contents(__DIR__ . '/../../../' . $file);

        $read = strpos($code, '->getResult(');
        $review = strpos($code, '$result->status === SessionStatus::PendingTenantReview');
        $this->assertNotFalse($read, 'the result is read');
        $this->assertNotFalse($review, 'the result is asked for a review');
        $this->assertGreaterThan($read, $review);
        $this->assertStringContainsString('use Xident\\SDK\\Enums\\SessionStatus;', $code);
    }

    /** @return array<string, array{string}> */
    public static function callbackExamples(): array
    {
        return [
            'laravel' => ['examples/laravel.php'],
            'symfony' => ['examples/symfony.php'],
            'basic' => ['examples/basic.php'],
            'wordpress' => ['examples/wordpress.php'],
        ];
    }

    public function testReasonIsCarriedForNonSuccessTerminalStatus(): void
    {
        $result = SessionResult::fromArray([
            'token' => 'xtk_a',
            'status' => 'failed',
            'reason' => 'age_below_threshold',
            'created_at' => '',
        ]);

        $this->assertFalse($result->isVerified());
        $this->assertSame('age_below_threshold', $result->reason);
    }

    /**
     * examples/ is shipped documentation — an integrator copies it verbatim,
     * so a stale comparison there is as harmful as one in the library.
     */
    public function testNoStaleVocabularyInSourceOrExamples(): void
    {
        $scanned = 0;
        foreach ([__DIR__ . '/../../../src', __DIR__ . '/../../../examples'] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $scanned++;
                $raw = (string)file_get_contents($file->getPathname());
                $name = $file->getPathname();

                // The British spelling is gone from every surface including
                // the callback, so it is stale in prose as well as in code.
                $this->assertStringNotContainsString(
                    'cancelled',
                    $raw,
                    "$name uses the British \"cancelled\"; the API uses \"canceled\" everywhere",
                );

                // "completed" is different: a docblock may legitimately
                // explain the rename, so strip comments before checking for a
                // hardcoded literal.
                $code = (string)preg_replace(['~/\*[\s\S]*?\*/~', '~//.*$~m'], '', $raw);
                $code = (string)preg_replace("~private const LEGACY_SUCCESS = '[^']*';~", '', $code);
                $this->assertDoesNotMatchRegularExpression(
                    "~['\"]completed['\"]~",
                    $code,
                    "$name hardcodes the retired \"completed\" literal; the pass verdict is \"success\"",
                );
            }
        }

        $this->assertGreaterThan(0, $scanned, 'scanned no files — the guard would pass vacuously');
    }
}
