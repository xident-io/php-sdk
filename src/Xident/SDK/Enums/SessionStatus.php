<?php

declare(strict_types=1);

namespace Xident\SDK\Enums;

/**
 * Verification session states.
 *
 * The result endpoint and the webhooks use these words. The `?status=` of the
 * browser callback has only three of them: `success`, `failed` and `canceled`.
 * It can say `canceled` while the result says `pending_tenant_review`: the
 * visitor left while a person still checks the document.
 */
enum SessionStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';

    /**
     * The PASS verdict: the user met the age threshold and every required
     * check passed.
     *
     * This is a verdict, not a lifecycle marker. A session that ran to the
     * end of the flow but did not meet the threshold is `Failed`, not this.
     */
    case Success = 'success';

    case Failed = 'failed';
    case Canceled = 'canceled';

    /**
     * The API never sends this word: it reports such a session as `success`.
     * It stays here so that older code still works.
     */
    case Claimed = 'claimed';

    /**
     * The time ran out: the visitor did not finish, or nobody decided the
     * review. Terminal.
     */
    case Expired = 'expired';

    /**
     * A document waits for a person's review. Not terminal. Show the visitor
     * "under review", and do not start a new verification: the decision comes
     * as the webhook `review.approved` or `review.rejected`.
     */
    case PendingTenantReview = 'pending_tenant_review';

    /**
     * The reviewer asked for new photos. Not terminal, and not a refusal.
     * Xident starts nothing by itself: a person who still has the page open
     * can take the photos there. If the person has left the page, start a new
     * verification.
     */
    case AwaitingRetake = 'awaiting_retake';

    /**
     * The person tried again on the page, and a new session replaced this
     * one. Terminal, and not a refusal. The new token comes with the next
     * callback or webhook: match it by the external user id.
     */
    case Retaken = 'retaken';

    /**
     * @deprecated The API renamed this verdict from `completed` to `success`
     * in July 2026, because "completed" described a lifecycle and was read by
     * at least one integrator as "the flow finished" regardless of the age
     * result. Use {@see SessionStatus::Success}.
     *
     * This is a CONSTANT, not a case: a backed enum cannot have two cases
     * with the same value, and the alias has to resolve to the new value
     * rather than the old one. Enum cases are singletons, so an existing
     * `$status === SessionStatus::Completed` comparison still works and still
     * returns true for a verified user. Had this stayed a case backed by
     * `'completed'` it would keep working syntactically and quietly report
     * every verified user as unverified.
     */
    public const Completed = self::Success;

    /**
     * The value the pass verdict carried before July 2026.
     *
     * Kept only so an SDK pointed at a deployment older than that rename
     * still behaves — an SDK outlives a rollout window, and gets aimed at
     * self-hosted and lagging installs long after our own migration finished.
     */
    private const LEGACY_SUCCESS = 'completed';

    /**
     * Map a raw wire status onto the current vocabulary.
     *
     * Returns null for anything unrecognised, so the caller decides what to
     * do with it rather than this method inventing a verdict.
     */
    public static function normalize(string $raw): ?self
    {
        return self::tryFrom($raw === self::LEGACY_SUCCESS ? self::Success->value : $raw);
    }

    /**
     * Whether the session has ended. A `Failed` one can still change, for
     * example to `Retaken` when the person tries again on the page.
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Success, self::Failed, self::Canceled, self::Claimed,
            self::Expired, self::Retaken => true,
            default => false,
        };
    }
}
