<?php

declare(strict_types=1);

namespace Xident\SDK\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * People copy the examples, so each one runs here, with the real package and
 * small stand-ins for the frameworks (tests/Fixtures/run-example.php). Every
 * address carries xident_review=pending: the result decides, never the address.
 */
final class ExamplesTest extends TestCase
{
    private const ME = '7';
    private const TRY_AGAIN = 'We cannot read your result right now. Please open this page again in a few minutes.';

    /** @var array<string, array{under: string, again: string, failed: string, granted: string}> */
    private const PAGES = [
        'laravel' => ['under' => 'verification.under-review', 'again' => 'verification.again', 'failed' => 'verification.failed', 'granted' => 'verification.success'],
        'README' => ['under' => 'verify.under-review', 'again' => 'verify.again', 'failed' => 'verify.failed', 'granted' => 'dashboard'],
        'symfony' => ['under' => 'verify_under_review', 'again' => 'verify_again', 'failed' => 'verify_failed', 'granted' => 'verify_success'],
        'wordpress' => ['under' => '/verification-under-review/', 'again' => '/verification-again/', 'failed' => '/verification-failed/', 'granted' => '/age-verified/'],
    ];

    /** @return iterable<string, array{string}> */
    public static function callbacks(): iterable
    {
        foreach ([...array_keys(self::PAGES), 'basic'] as $example) {
            yield $example => [$example];
        }
    }

    #[DataProvider('callbacks')]
    public function testEachResultOfTheSignedInPersonGetsItsOwnAnswer(string $example): void
    {
        $expected = [
            'granted' => self::answer('success', gate: 18),
            'failed' => self::answer('success', gate: 15),
            'under' => self::answer('pending_tenant_review'),
            'again' => self::answer('awaiting_retake'),
        ];
        $words = [
            'granted' => 'Verified!',
            'failed' => 'Verified, but not for the age this site requires',
            'under' => 'A person still checks your document',
            'again' => 'New photos are needed, please start again',
        ];
        foreach ($expected as $answer => $result) {
            $did = self::example($example, $result);
            if ($example === 'basic') {
                $this->assertStringContainsString('>' . $words[$answer] . '<', $did['page']);
            } else {
                $this->assertSame([self::PAGES[$example][$answer], $answer === 'granted'], [$did['answer'], $did['granted']]);
            }
        }
        $refused = self::example($example, self::answer('failed'));
        $this->assertFalse($refused['granted']);
        $this->assertStringContainsStringIgnoringCase('failed', $refused['answer'] . $refused['page']);
    }

    /**
     * A token in the address can be anybody's. Its owner is asked before anything
     * else: also "a person still checks the document" is not for a stranger.
     */
    #[DataProvider('callbacks')]
    public function testAResultOfSomebodyElseSaysNothingAboutIt(string $example): void
    {
        foreach (['8', null] as $owner) {
            foreach (['success', 'pending_tenant_review', 'awaiting_retake', 'failed'] as $status) {
                $did = self::example($example, self::answer($status, gate: 18, user: $owner));

                $this->assertSame([403, false], [$did['answer'], $did['granted']], "$status of " . var_export($owner, true));
                $this->assertStringContainsString('This result belongs to somebody else', $did['page']);
            }
        }
    }

    /**
     * Without a result nobody knows how it ended. "Failed" would be wrong for a
     * person who passed, and "under review" would be a guess from the address.
     */
    #[DataProvider('callbacks')]
    public function testAResultThatCannotBeReadIsNoVerdict(string $example): void
    {
        foreach ([401, 402, 404, 500] as $status) {
            $did = self::example($example, ['status' => $status, 'body' => ['success' => false, 'error' => ['code' => 'X', 'message' => 'internal words']]]);

            $this->assertSame([503, false], [$did['answer'], $did['granted']], "HTTP $status");
            $this->assertStringContainsString(self::TRY_AGAIN, $did['page']);
            $this->assertStringNotContainsString('internal words', $did['page']);
        }
        $this->assertStringContainsString("    http_response_code(503);\n    exit('" . self::TRY_AGAIN . "');\n", self::file('.claude/skills/xident-php-sdk.md'));
    }

    /** A person who left before the check started comes back without a token. */
    public function testWithoutATokenThePersonGetsAPage(): void
    {
        foreach (['README' => 'verify.failed', 'laravel' => 'verification.failed', 'symfony' => 'verify_failed', 'wordpress' => '/verification-failed/'] as $example => $page) {
            $did = self::example($example, self::answer('success', gate: 18), token: null);
            $this->assertSame([$page, false], [$did['answer'], $did['granted']], $example);
        }
        $this->assertStringContainsString("if (\$token === '') {\n    exit('No check was started. Please start again.');\n}\n\ntry {", self::file('.claude/skills/xident-php-sdk.md'));
    }

    /** A result names the website that started it. Only an old webhook names none. */
    public function testTheReadmeAsksForTheWebsite(): void
    {
        foreach (['pk_live_xxx' => 'dashboard', 'pk_live_other' => 'verify.failed'] as $website => $answer) {
            $result = self::answer('success', gate: 18);
            $result['body']['data']['website_public_key'] = $website;
            $this->assertSame($answer, self::example('README', $result)['answer']);
        }
    }

    /** Laravel asks for the login with a middleware on its routes; basic.php has no login. */
    public function testWithoutALoginTheResultIsNotRead(): void
    {
        foreach (['symfony', 'wordpress'] as $example) {
            $did = self::example($example, self::answer('success', gate: 18), user: null);
            $this->assertSame(['login', false], [$did['answer'], $did['granted']], $example);
        }
        $this->assertStringContainsString("Route::middleware('auth')->group(", self::file('examples/laravel.php'));
        $this->assertStringContainsString('// Both routes sit behind the `auth` middleware', self::file('README.md'));
    }

    public function testBasicSaysThatACheckIsOver(): void
    {
        foreach (['canceled', 'expired', 'retaken'] as $status) {
            $this->assertStringContainsString('This check is over, please start again', self::example('basic', self::answer($status))['page']);
        }
    }

    /** @return iterable<string, array{?string, string, int}> the secret of the site, the one that signed, the answer */
    public static function secrets(): iterable
    {
        yield 'the right secret' => ['whsec_right', 'whsec_right', 200];
        yield 'a wrong secret' => ['whsec_right', 'whsec_wrong', 400];
        yield 'no secret' => [null, '', 400];
        yield 'no secret, any signature' => [null, 'whsec_xxx', 400];
    }

    #[DataProvider('secrets')]
    public function testTheWebhookExampleNeedsItsSecret(?string $secret, string $signedWith, int $answer): void
    {
        $body = (string)json_encode(['type' => 'session.success', 'data' => self::answer('success', gate: 18)['body']['data']]);
        $at = time();
        $signature = "t=$at,v1=" . hash_hmac('sha256', "$at.$body", $signedWith);

        $did = self::example('webhook', self::answer('success'), webhook: ['body' => $body, 'signature' => $signature], secret: $secret);

        $this->assertSame($answer, $did['answer']);
        $this->assertSame($answer === 200, $did['page'] === '{"received":true}');
    }

    /** Without one the package refuses every webhook, so nothing may stand in for it. */
    public function testNothingStandsInForTheSecret(): void
    {
        $this->assertSame(1, substr_count(self::file('examples/webhook.php'), "secret:    getenv('XIDENT_WEBHOOK_SECRET') ?: '',"));
        foreach (['README.md', '.claude/skills/xident-php-sdk.md'] as $file) {
            preg_match_all('~secret:\s+(.*),~', self::file($file), $found);
            $this->assertSame(["\$_ENV['XIDENT_WEBHOOK_SECRET']"], $found[1], $file);
        }
    }

    /** The two cases of a review are new in 3.5.0: with 3.4.0 PHP stops with a fatal error. */
    public function testAFileThatNeedsANewVersionSaysSoAtItsTop(): void
    {
        $named = [];
        foreach ([...(array)glob(__DIR__ . '/../../examples/*.php'), __DIR__ . '/../../README.md', __DIR__ . '/../../.claude/skills/xident-php-sdk.md'] as $path) {
            $text = (string)file_get_contents((string)$path);
            if (preg_match('~SessionStatus::(PendingTenantReview|AwaitingRetake|Expired|Retaken)~', $text) !== 1) {
                continue;
            }
            $named[] = basename((string)$path);
            $needs = strpos((string)preg_replace('~\s+(\* )?~', ' ', $text), 'needs version 3.5.0 or later of this package');
            $this->assertNotFalse($needs, (string)$path);
            $this->assertLessThan(1600, $needs, (string)$path);
        }
        $this->assertSame(['basic.php', 'laravel.php', 'symfony.php', 'wordpress.php', 'README.md', 'xident-php-sdk.md'], $named);
    }

    public function testEveryInstallLineNamesThisPackage(): void
    {
        $name = json_decode(self::file('composer.json'), true)['name'];
        foreach (['README.md', '.claude/skills/xident-php-sdk.md'] as $file) {
            preg_match_all('~composer require (\S+)~', self::file($file), $found);
            $this->assertSame([$name], $found[1], $file);
        }
    }

    private static function file(string $path): string
    {
        return (string)file_get_contents(__DIR__ . '/../../' . $path);
    }

    /** @return array{status: int, body: array{success: true, data: array<string, mixed>}} */
    private static function answer(string $status, int $gate = 0, ?string $user = self::ME): array
    {
        return ['status' => 200, 'body' => ['success' => true, 'data' => [
            'token' => 'xtk_a',
            'status' => $status,
            'verified' => $status === 'success',
            'external_user_id' => $user,
            'checks' => ['age' => ['performed' => true, 'passed' => $status === 'success', 'gate' => $gate]],
            'created_at' => '',
        ]]];
    }

    /**
     * @param array{status: int, body: array<string, mixed>} $result
     * @param array{body: string, signature: string}|null    $webhook
     * @return array{answer: int|string, granted: bool, page: string}
     */
    private static function example(string $example, array $result, ?string $user = self::ME, ?array $webhook = null, ?string $secret = null, ?string $token = 'xtk_a'): array
    {
        $job = json_encode([...$result, 'example' => $example, 'user' => $user, 'token' => $token, 'webhook' => $webhook, 'secret' => $secret], JSON_THROW_ON_ERROR);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../Fixtures/run-example.php') . ' ' . escapeshellarg($job) . ' 2>&1', $lines);

        return json_decode(implode("\n", $lines), true) ?? throw new \RuntimeException(implode("\n", $lines));
    }
}
