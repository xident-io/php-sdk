<?php

declare(strict_types=1);

namespace Xident\SDK\Tests\Unit\Responses;

use PHPUnit\Framework\TestCase;
use Xident\SDK\Responses\SessionResult;

/**
 * website_public_key is OPTIONAL on the wire (added to the API in
 * xident-io/api#186). Two fixtures pin both states: the base golden has no key
 * and must parse to null; the website golden has it and must parse to its
 * value.
 */
final class WebsitePublicKeyTest extends TestCase
{
    private const BASE = __DIR__ . '/../../Fixtures/tenant_result_v1.golden.json';
    private const WITH_WEBSITE = __DIR__ . '/../../Fixtures/tenant_result_v1_website.golden.json';

    /** @return array<string, mixed> */
    private static function load(string $path): array
    {
        $raw = file_get_contents($path);
        self::assertNotFalse($raw);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return $decoded;
    }

    public function testAbsentOnTheBaseGolden(): void
    {
        $result = SessionResult::fromArray(self::load(self::BASE));
        self::assertNull($result->websitePublicKey);
    }

    public function testParsedFromItsGolden(): void
    {
        $result = SessionResult::fromArray(self::load(self::WITH_WEBSITE));
        self::assertSame('pk_live_golden0001', $result->websitePublicKey);
    }

    /**
     * An empty string the API sent stays an empty string: only an absent key
     * becomes null. empty() instead of isset() would turn "" into null and
     * make a present (if empty) value look absent.
     */
    public function testKeepsAnEmptyStringAsAnEmptyString(): void
    {
        $data = self::load(self::WITH_WEBSITE);
        $data['website_public_key'] = '';
        $result = SessionResult::fromArray($data);
        self::assertSame('', $result->websitePublicKey);
    }
}
