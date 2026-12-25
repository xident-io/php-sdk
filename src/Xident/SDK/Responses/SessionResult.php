<?php

declare(strict_types=1);

namespace Xident\SDK\Responses;

use Xident\SDK\Enums\SessionStatus;

/**
 * Verification session result.
 *
 * Mirrors the v1 tenant result contract — the `data` of
 * `GET /verify/v1/result/{token}` — which is FROZEN as of 2026-08-03
 * (additive-only from here on; see `checks` for the per-step detail).
 * Use the helper methods to check the verification outcome.
 */
final readonly class SessionResult
{
    /**
     * Fields mirror the `GET /verify/v1/result/{token}` response DTO. The
     * `$token` here is the RESULT token (`xtk_` prefixed) — the same one the
     * widget appends to your callback URL, NOT the short-lived `xit_` init token.
     */
    public function __construct(
        public string $token,
        public SessionStatus $status,
        /** The pass verdict. Redundant with `$status === SessionStatus::Success` — use {@see self::isVerified()}. */
        public bool $verified,
        /**
         * Why a non-success terminal status came out that way. Empty when
         * $status is Success.
         *
         * Known values: age_below_threshold, dob_unreadable, face_mismatch,
         * face_not_detected, docverify_reject, blacklist_match. Treat the set
         * as open — new reasons may be added, so always handle a default.
         */
        public string $reason,
        /**
         * Which PATH produced the verdict: "full" (document + face match),
         * "age_check" (browser-only), "xident_id" (Xident-ID reuse) or
         * "eu_wallet". Treat the set as open. Null until known.
         */
        public ?string $verificationType,
        /**
         * The ISO 3166-1 alpha-2 country the end user connected from,
         * IP-derived. Null on sessions created before 2026-08-04, or where
         * IP geolocation failed. Distinct from `$checks->document->country`,
         * which is the document's issuing country — the two can
         * legitimately differ.
         */
        public ?string $ipCountry,
        /** Your own user ID, echoed back if supplied at init. Null if you did not supply one. */
        public ?string $externalUserId,
        /** Per-step detail: liveness, age, document, face_match. */
        public ResultChecks $checks,
        /**
         * The session's risk assessment, or null when the session produced no
         * risk signals. Sent by the API since 2026-08-06 and discarded by this
         * SDK until 3.1.0 — see ResultChecks.
         */
        public ?Risk $risk,
        public string $createdAt,
        /** RFC 3339 timestamp the session reached a terminal state. Null while still in progress. */
        public ?string $completedAt,
        public ?string $expiresAt,
        /**
         * True when the verdict came from a test-mode session (a test key):
         * it settled at once, with no real liveness, age or document check,
         * and proves nothing about a person. The API sends `test: true` only
         * then and omits it on live sessions. {@see self::provesAge()}
         * refuses such a result unless you opt in.
         */
        public bool $test = false,
        /**
         * The public key of the website (project) that started the session:
         * `pk_live_...` or `pk_test_...`, or the `akp_...` key of the grant
         * for a session started with an agent OAuth token. When it is not
         * null, check that it equals your own public key.
         *
         * Null when the API did not send it: on a webhook delivery first
         * queued before the API added the field, and on that delivery's
         * retries and resends. Null never means another website: then rely
         * on the key or webhook secret you used.
         */
        public ?string $websitePublicKey = null,
    ) {}

    /**
     * The user PASSED verification. This is the check to gate on.
     *
     * False for a session that ran all the way through the flow but did not
     * meet the age threshold — that session is Failed with $reason
     * `age_below_threshold`.
     */
    public function isVerified(): bool
    {
        return $this->status === SessionStatus::Success;
    }

    /**
     * @deprecated Alias of {@see self::isVerified()}. Its docblock used to
     * claim "any outcome", which the code never did — it has always returned
     * the pass verdict only. For "reached any terminal state" use
     * {@see self::isTerminal()}.
     */
    public function isCompleted(): bool
    {
        return $this->isVerified();
    }

    /** Session failed verification. */
    public function isFailed(): bool
    {
        return $this->status === SessionStatus::Failed;
    }

    /**
     * There is no outcome yet: the visitor is not done (`pending`,
     * `in_progress`), a person reviews the document (`pending_tenant_review`),
     * or the visitor was asked to try again (`awaiting_retake`).
     */
    public function isPending(): bool
    {
        return $this->status === SessionStatus::Pending
            || $this->status === SessionStatus::InProgress
            || $this->status === SessionStatus::PendingTenantReview
            || $this->status === SessionStatus::AwaitingRetake;
    }

    /**
     * The session has ended. A `failed` one can still change, for example to
     * `retaken` when the person tries again on the page.
     */
    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    /**
     * The minimum age this result proves: `checks.age.gate` of a passed
     * session, or null when no age was proven, and null when the session had
     * no age threshold. It is the session's `min_age` as stored, for example
     * 19, so it is not always one of 12, 15, 18, 21 or 25. The name is
     * historical.
     *
     * The gate when the age check passed, or when the session passed with a
     * gate: a returning user who reused their Xident ID (`verification_type`
     * `xident_id`) proves the gate without a new age check in this session,
     * so `checks.age.passed` is false there. Null for a test-key result
     * (`$test`), which proves nothing.
     *
     * An `id_verification` session has no age threshold: its result carries
     * no `checks.age.gate`, which parses as `gate` 0. Its age check can still
     * pass (the document proved a date of birth), so `passed` alone would
     * make this return 0 as if 0 were an age. No minimum age is below 12.
     */
    public function ageBracket(): ?int
    {
        $age = $this->checks->age;
        if ($age->gate <= 0 || $this->test) {
            return null;
        }

        return $age->passed || $this->provesAge($age->gate) ? $age->gate : null;
    }

    /**
     * Whether this result proves the person is at least $minAge: the
     * session passed (`status` success and `verified` true), it has an age
     * gate (`checks.age.gate`), and that gate is $minAge or higher.
     *
     * `checks.age.gate` is the session's `min_age` as stored (12 to 25),
     * whatever completed the session. A session started at 19 reports 19,
     * also when the camera checked it with the 21 model, so a backend that
     * requires 21 refuses it. In Auto Mode the gate differs per country (the
     * highest of the local rule for the visitor's country, the content
     * category's default where there is none, the website's saved minimum
     * age and the init `min_age`). A session started with your own
     * `min_age` passes `provesAge($minAge)` because the gate is the
     * `min_age` you sent.
     *
     * It does not read `checks->age->passed`: a returning user who reused
     * their Xident ID (`verification_type` `xident_id`) passes with the gate
     * but with `checks.age` performed and passed false, because that session
     * captured no new evidence. The age was proven when the account was
     * verified.
     *
     * Pass the age YOUR server requires, never an age from the browser or
     * the callback URL. A result whose gate is lower (an 18+ result shown to
     * a 21+ page) is refused. An `id_verification` result has no gate, so it
     * never proves an age, even when the document showed a date of birth.
     *
     * In Auto Mode, pass the lowest age your backend itself accepts, or
     * compare `checks.age.gate` with your own rule for the visitor's
     * country. A higher value only refuses visitors the session passed; it
     * never lets one through. Never pass 0.
     *
     * False for a test-key result (`$test`): it settled without any real
     * check. Pass `$allowTest: true` only in code that runs with a test key
     * during development, never in production code.
     *
     * This does not check who the result belongs to. Compare
     * `$externalUserId` with the user id your server started the
     * verification for as well.
     */
    public function provesAge(int $minAge, bool $allowTest = false): bool
    {
        $age = $this->checks->age;

        return $this->isVerified()
            && $this->verified
            && (!$this->test || $allowTest)
            && $age->gate > 0
            && $age->gate >= $minAge;
    }

    /**
     * Which PATH produced the verdict: "full" (document + face match),
     * "age_check" (browser-only), "xident_id" (Xident-ID reuse) or
     * "eu_wallet". Treat the set as open. Alias of `$verificationType`.
     */
    public function method(): ?string
    {
        return $this->verificationType;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            token: (string)($data['token'] ?? ''),
            // normalize() maps a legacy `completed` from a pre-July-2026
            // deployment onto Success. An unrecognised value falls back to
            // Pending, which is neither terminal nor verified — so a caller
            // polling for an outcome keeps polling rather than treating
            // something it does not understand as a finished verification.
            status: SessionStatus::normalize((string)($data['status'] ?? 'pending')) ?? SessionStatus::Pending,
            verified: (bool)($data['verified'] ?? false),
            reason: (string)($data['reason'] ?? ''),
            verificationType: isset($data['verification_type']) ? (string)$data['verification_type'] : null,
            ipCountry: isset($data['ip_country']) ? (string)$data['ip_country'] : null,
            externalUserId: isset($data['external_user_id']) ? (string)$data['external_user_id'] : null,
            // A pre-v1 payload (or anything malformed) has no usable `checks`
            // object at all — ResultChecks::fromArray([]) degrades every
            // sub-check to performed:false rather than throwing, which is
            // what keeps an old deployment's response constructible.
            checks: ResultChecks::fromArray(is_array($data['checks'] ?? null) ? $data['checks'] : []),
            risk: Risk::fromMixed($data['risk'] ?? null),
            createdAt: (string)($data['created_at'] ?? ''),
            completedAt: isset($data['completed_at']) ? (string)$data['completed_at'] : null,
            expiresAt: isset($data['expires_at']) ? (string)$data['expires_at'] : null,
            test: ($data['test'] ?? false) === true,
            websitePublicKey: isset($data['website_public_key']) ? (string)$data['website_public_key'] : null,
        );
    }
}
