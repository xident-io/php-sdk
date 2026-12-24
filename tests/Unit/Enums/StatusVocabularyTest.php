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
     * Every word that this package knows, and what the two helpers say to it.
     * The API sends all of them but `claimed`, which it reports as `success`.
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
     * The result says that a review is open, or that the reviewer wants new
     * photos, not the address: anyone can edit an address. So the examples ask
     * the result, and each word gets its own answer: a review is no pass, and
     * new photos are no refusal. isPending() is true for both words, so it
     * must come after them. Each file imports the enum: PHP looks for a class
     * only when the line runs, so a missing import would show up with the
     * first review, not before.
     */
    #[DataProvider('callbackExamples')]
    public function testACallbackExampleAnswersAReviewAndNewPhotos(string $file, string $review, string $again): void
    {
        $code = (string)file_get_contents(__DIR__ . '/../../../' . $file);
        // The comments go, so that an answer stands right behind its question.
        $code = (string)preg_replace('~^\s*//.*\n~m', '', $code);
        $read = strpos($code, '->getResult(');
        $this->assertNotFalse($read, 'the result is read');

        foreach (['PendingTenantReview' => $review, 'AwaitingRetake' => $again] as $case => $answer) {
            $asked = '~\$result->status === (\\\\Xident\\\\SDK\\\\Enums\\\\)?SessionStatus::' . $case . '\) \{\s*' . preg_quote($answer, '~') . '~';
            $this->assertSame(1, preg_match($asked, $code, $found, PREG_OFFSET_CAPTURE), "$case is answered with $answer");
            $this->assertGreaterThan($read, $found[0][1]);
            $waiting = strpos($code, '$result->isPending()', $read);
            $this->assertTrue($waiting === false || $found[0][1] < $waiting, "$case is asked before isPending()");
            $this->assertTrue(isset($found[1]) || str_contains($code, 'use Xident\\SDK\\Enums\\SessionStatus;'), 'the enum is known');
        }
    }

    /** @return array<string, array{string, string, string}> file, answer to a review, answer to new photos */
    public static function callbackExamples(): array
    {
        return [
            'laravel' => [
                'examples/laravel.php',
                "return redirect()->route('verification.under-review');",
                "return redirect()->route('verification.again');",
            ],
            'symfony' => [
                'examples/symfony.php',
                "return \$this->redirectToRoute('verify_under_review');",
                "return \$this->redirectToRoute('verify_again');",
            ],
            'basic' => [
                'examples/basic.php',
                "echo \"<h2 style='color:orange'>A person still checks your document</h2>\";",
                "echo \"<h2 style='color:orange'>New photos are needed, please start again</h2>\";",
            ],
            'wordpress' => [
                'examples/wordpress.php',
                "wp_redirect(home_url('/verification-under-review/'));",
                "wp_redirect(home_url('/verification-again/'));",
            ],
            'the Laravel class of the README' => [
                'README.md',
                "return redirect()->route('verify.under-review');",
                "return redirect()->route('verify.again');",
            ],
        ];
    }

    /**
     * A reviewer's decision sends review.approved or review.rejected, and never
     * also session.success. A site that knows only session.success never lets
     * the person in whom a reviewer passed.
     */
    #[DataProvider('webhookExamples')]
    public function testAWebhookExampleKnowsADecision(string $file): void
    {
        $code = (string)file_get_contents(__DIR__ . '/../../../' . $file);

        $same = "~case 'session\.success':\s+(//.*\s+)*(case 'session\.completed':\s+)?(//.*\s+)*case 'review\.approved':([\s\S]*?)break;~";
        $this->assertSame(1, preg_match($same, $code, $pass), 'both events share one branch');
        // The whole condition and the only one: with "||" a pass that proves no
        // age would open the door.
        $website = $file === 'README.md' ? ' && $forThisWebsite' : '';
        preg_match_all('~\bif \(.*~', $pass[4], $conditions);
        $this->assertSame(
            ['if ($result->externalUserId !== null && $result->provesAge(REQUIRED_MIN_AGE)' . $website . ') {'],
            $conditions[0],
        );
        if ($website !== '') {
            $this->assertMatchesRegularExpression(
                '~\$forThisWebsite = \$result->websitePublicKey === null\s+\|\| \$result->websitePublicKey === OUR_PUBLIC_KEY;~',
                $pass[4],
            );
        }

        // The event comes for a refusal and for new photos. Only the status tells.
        $this->assertSame(1, preg_match("~case 'review\.rejected':([\s\S]*?)break;~", $code, $no));
        $this->assertMatchesRegularExpression(
            "~=== 'awaiting_retake'\) \{\n(\s*//.*\n)?.*New photos needed[\s\S]*\} else \{\n.*(Refused by|refused user)~",
            $no[1],
        );
    }

    /**
     * The token in the address can belong to somebody else, and a pass can be one
     * at a lower age. ExamplesTest runs the examples; these few lines cannot run.
     */
    public function testTheQuickStartAsksForThePersonAndTheAge(): void
    {
        $code = (string)file_get_contents(__DIR__ . '/../../../README.md');

        $this->assertSame(1, substr_count($code, 'if ($result->externalUserId === $currentUserId && $result->provesAge(REQUIRED_MIN_AGE) && $forThisWebsite) {'));
    }

    /** The old session of a person who starts again still sends session.expired. */
    public function testTheReadmeSaysWhichSessionCounts(): void
    {
        $skill = (string)preg_replace('~\s+~', ' ', (string)file_get_contents(__DIR__ . '/../../../.claude/skills/xident-php-sdk.md'));
        $this->assertStringContainsString('A yes for any of them counts, also for an older one. An expired or canceled session never takes access away, and a fail does so only when it is about the newest session and came after the yes.', $skill);
        $text = (string)preg_replace('~\s+~', ' ', (string)file_get_contents(__DIR__ . '/../../../README.md'));

        $this->assertStringContainsString('- `session.expired` comes when nobody decides in time, and also when the new photos never came.', $text);
        $this->assertStringContainsString('A yes for any of them counts, also for an older one. An expired or canceled session never takes access away, and a fail does so only when it is about the newest session and came after the yes.', $text);
    }

    /** @return array<string, array{string}> */
    public static function webhookExamples(): array
    {
        return ['webhook' => ['examples/webhook.php'], 'README' => ['README.md']];
    }

    /** The coding agents of other people read this file and copy its sample. */
    public function testTheAgentFileKnowsAReviewersPass(): void
    {
        $code = (string)file_get_contents(__DIR__ . '/../../../.claude/skills/xident-php-sdk.md');

        $this->assertSame(1, preg_match('~match \(\$event\[.type.\]\) \{([^}]*)\}~', $code, $match));
        $this->assertStringContainsString("'review.approved' => handleVerified(\$event['data']),", $match[1]);
        // Without this branch a site never hears of a refusal or of new photos.
        $this->assertStringContainsString(
            "'review.rejected' => \$event['data']['status'] === 'awaiting_retake'"
            . " ? askToVerifyAgain(\$event['data']) : handleFailed(\$event['data']),",
            (string)preg_replace('~\s+~', ' ', $match[1]),
        );
    }

    /** An open review and new photos are no refusal, so they must not reach "Deny access". */
    public function testTheAgentFileDeniesNobodyWhoIsStillChecked(): void
    {
        $code = (string)file_get_contents(__DIR__ . '/../../../.claude/skills/xident-php-sdk.md');
        $code = substr($code, (int)strpos($code, '### Step 3'), (int)strpos($code, '## Webhook Handling') - (int)strpos($code, '### Step 3'));

        $this->assertStringContainsString("\nuse Xident\\SDK\\Enums\\SessionStatus;\n", $code);
        preg_match_all('~^(?:if|\} elseif|\} else).*~m', $code, $branches);
        $this->assertSame([
            'if ($token === \'\') {',
            'if ($result->externalUserId !== $userId) {',
            '} elseif ($result->provesAge(18) && $forThisWebsite) {',
            '} elseif ($result->status === SessionStatus::PendingTenantReview) {',
            '} elseif ($result->status === SessionStatus::AwaitingRetake) {',
            '} elseif ($result->isPending()) {',
            '} else {',
        ], $branches[0]);
        $this->assertSame(1, substr_count($code, '// Deny access'));
        $this->assertStringContainsString("} else {\n    // Deny access\n}", $code);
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
