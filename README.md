# Xident PHP SDK

Server-side PHP SDK for [Xident](https://xident.io) age and identity verification. Zero external dependencies. Works with Laravel, Symfony, WordPress, and any PHP 8.2+ application.

> **v2.0.0 is a breaking release.** `SessionResult` was rewritten around the
> frozen v1 result contract (`GET /verify/v1/result/{token}`). Removed:
> `$ageResult`, `$livenessResult`, `$ocrResult`, `$faceMatchResult`,
> `$ocrTaskId`, `$countryCode`, `$regime`, `$requiredMethods`,
> `$remainingAttempts` — none of these were ever part of the actual `/result`
> response. Added: `$verified`, `$reason`, `$verificationType` (called
> `$verificationMode` before 3.0.0), `$externalUserId`, and `$checks` (per-step
> `liveness`/`age`/`document`/`face_match` detail — see below). `ageBracket()`
> and `method()` keep their signatures but now read from `$checks` and
> `$verificationType` respectively. See `CHANGELOG.md` for the full list.

## Requirements

- PHP 8.2+ (the response objects are `readonly` classes, which are 8.2 syntax)
- cURL extension (bundled with PHP)
- JSON extension (bundled with PHP)

## Installation

```bash
composer require xident-io/php-sdk
```

Without Composer: `require_once '/path/to/xident-php/autoload.php';`

This README needs version 3.5.0 or later of this package: the cases
`PendingTenantReview`, `AwaitingRetake`, `Expired` and `Retaken` are new there.

## Quick Start

```php
use Xident\SDK\Client;

$xident = new Client(apiKey: $_ENV['XIDENT_SECRET_KEY']);

// 1. Create init token (your backend, with your secret key)
const REQUIRED_MIN_AGE = 18; // your site's rule, decided on the server (12 to 25)
const OUR_PUBLIC_KEY = 'pk_live_xxx'; // your website's public key (pk_live_ / pk_test_)

$session = $xident->verification()->init([
    'callback_url' => 'https://yoursite.com/verify-callback',
    'user_id'      => $currentUserId,    // required: your own id for this person
    'min_age'      => REQUIRED_MIN_AGE,  // 12 to 25, checked exactly on a document (19 stays 19)
]);
// Redirect user to $session->verifyUrl

// 2. After user returns, verify server-side (NEVER trust URL params)
$result = $xident->verification()->getResult($token);

// Grant only when the result belongs to this user AND proves your age AND,
// when it names a website, names yours (null is an old webhook delivery,
// never another website).
$forThisWebsite = $result->websitePublicKey === null
    || $result->websitePublicKey === OUR_PUBLIC_KEY;
if ($result->externalUserId === $currentUserId && $result->provesAge(REQUIRED_MIN_AGE) && $forThisWebsite) {
    echo $result->ageBracket(); // 18
}
```

Checks on top of "verified", all on your server:

- **Whose result is it?** Compare `$result->externalUserId` with the user id
  your server sent to `init`, never with the `user_id` in the callback URL. A
  result token copied from someone else's callback is a real success, for
  somebody else.
- **Which website is it for?** When `$result->websitePublicKey` is not null,
  it must equal your own public key (`pk_live_...` or `pk_test_...`). It is
  null on a webhook delivery first queued before the API added the field,
  and on that delivery's retries and resends. Null never means another
  website: then rely on the key or webhook secret you used.
  For a session started with an agent OAuth access token (`xat_...`), the
  value is the `akp_...` public key of the key that the token's grant
  created. It never equals a website's `pk_` key, nor the key of another
  grant (a new consent creates a new grant with a new `akp_` key). A result
  read with an `xat_` token finds only sessions of the token's own grant
  (any other session answers 404), so such a result always carries that
  grant's key. To compare it, the agent can read the same key in the
  `api_key` field of `GET /verify/v1/init/{token}` for the init token it
  received, until that token expires 10 minutes after the init.
- **Which age does it prove?** `provesAge($minAge)` is true only when the
  session passed and its age gate (`checks.age.gate`) is `$minAge` or higher.
  It does not need `checks.age.passed`: a returning user who reused their
  Xident ID passes with the gate but without a new age check in that session. An 18+ result does
  not open a 21+ page, and an `id_verification` result (no gate) proves no age.
  Pass the age your server requires, never one from the request.

`checks.age.gate` is the session's `min_age` as stored, whatever completed the
session. A session started at 19 reports 19, also when the camera checked it
with the 21 model, so a backend that requires 21 refuses it. In Auto Mode the
gate differs per country (the highest of the local rule for the visitor's
country, the content category's default where there is none, the website's
saved minimum age and the init `min_age`). There, pass the lowest age your
backend itself accepts to `provesAge`, or compare `checks.age.gate` with your
own rule for the visitor's country. A higher value only refuses visitors the
session passed; it never lets one through. Never pass 0.

## How It Works

1. Your backend calls `POST /verify/v1/init` with your secret key
2. SDK returns an init token (`xit_`) + verify URL. You redirect the user there.
3. User completes verification on `verify.xident.io` (liveness + age check)
4. Widget redirects the browser back to your `callback_url` with query params:
   `status` (`success`, `failed`, or `canceled`), `token`
   (the **result** token, `xtk_` prefixed — a different token from the `xit_`
   init token), and `user_id` (if you supplied one). When the visitor left
   while a person still checks the document, `status` is `canceled` and there is
   also `xident_review=pending`. Ignore a parameter that you do not know: a
   later release can add one.
5. Your backend calls `GET /verify/v1/result/{token}` with the `xtk_` result
   token to get the result
6. You make the authorization decision based on the verified result

## API Reference

### Client

```php
$xident = new \Xident\SDK\Client(
    apiKey:     'sk_live_xxx',            // Required: sk_live_, sk_test_, ak_live_ or ak_test_
    baseUrl:    'https://api.xident.io',  // Optional (default)
    timeout:    30,                        // Optional seconds
    maxRetries: 3,                         // Optional (retries on 5xx)
);
```

### verification()->init(params): InitResult

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `callback_url` | string | Yes | HTTPS URL for callback (localhost OK for dev) |
| `user_id` | string | Yes | Your own identifier for the person being verified. It comes back on the callback and in the result. |
| `min_age` | int | Yes, unless Auto Mode | For `age_verification`: a whole number from 12 to 25, unless the website uses Auto Mode (a content category). Xident stores it exactly: an ID document is checked at that age, and the camera check starts from the next of 12, 15, 18, 21 or 25 at or above it; the strictness setting and country rules can make it use an older model age. So 19 is checked at 19 on a document and from 21 on the camera. In Auto Mode you may leave it out: the session then uses the highest of three ages: the local rule for the visitor's country (the content category's default where there is none), the website's own saved minimum age, and a `min_age` you send, so a `min_age` you send can only raise it. Without Auto Mode the API refuses a missing `min_age` with `INVALID_MIN_AGE`. An `id_verification` takes no `min_age` (leave it out, or send 0). Xident recommends Auto Mode without `min_age`. |
| `theme` | string | No | `light`, `dark`, or `system`. Unknown values coerce to `system`. |
| `locale` | string | No | `en`, `es`, `fr`, `de`, `pt`, `ar`, `zh`, `ja`, `hi`, `nl`. Unknown → `en`. |
| `purpose` | string | No | `age_verification` (default) or `id_verification`. An ID verification requires liveness, a document and a face match. |
| `verification_mode` | string | No | `auto` (default), `document` (a document and a face match are always required) or `facial` (on-device age estimation only). `facial` cannot be combined with purpose `id_verification`, which always needs a document. |
| `liveness_difficulty` | string | No | `easy` (default), `medium` or `hard`. |
| `expected` | array | No | Identity data you already hold about the user, checked against the document (data match). Any subset of `first_name`, `last_name`, `date_of_birth` (YYYY-MM-DD), `document_number`, `nationality` (ISO alpha-2). Needs a document: pair with `purpose: id_verification` or `verification_mode: document`. The values never reach the browser. |
| `mismatch_policy` | string | No | `report` (default): mismatches are reported, the outcome is unchanged. `review`: any mismatch sends the session to your review queue with reason `data_mismatch`. Only with `expected`. |

Returns: `$result->token` (init token, `xit_` prefixed), `$result->verifyUrl`

`init` needs a server key (`sk_live_`, `sk_test_`, `ak_live_` or `ak_test_`). A
public key (`pk_`) gets 403 `SECRET_KEY_REQUIRED`; the client refuses one when
it is built. Never put a server key in a browser or a mobile app.

Before it sends anything, the SDK checks `callback_url`, `user_id`, `purpose`,
`min_age` and the `id_verification` rules, in the API's order, and throws a
`ValidationException` with the same code the API would answer with. A local
refusal has HTTP status 400, the status the API answers the same request with,
and no request ID, because no request was sent. The SDK sends `min_age` as given, and the API
stores it exactly. A whole-number float such as `18.0` is sent as the integer `18`; `18.5` is refused.
An age verification with no `min_age` (absent, `null` or 0) is sent: only the API knows whether the
website uses Auto Mode, and it refuses the request with `INVALID_MIN_AGE` when it does not.

| Code | When |
|------|------|
| `INVALID_REQUEST` (400) | `callback_url`, `user_id` or `purpose` is not a string (the API's JSON decoder refuses the body). |
| `MISSING_CALLBACK_URL` (400) | `callback_url` is missing or empty. |
| `MISSING_USER_ID` (400) | `user_id` is missing or blank. |
| `INVALID_USER_ID` (400, API only) | `user_id` starts like a Xident key or token. |
| `INVALID_PURPOSE` (400) | `purpose` is not `age_verification` or `id_verification`. Checked before `min_age`. |
| `INVALID_MIN_AGE` (400) | `min_age` is not a whole number from 12 to 25 for `age_verification`, or is set (not 0) for `id_verification`. A missing `min_age` on a website that does not use Auto Mode is refused by the API only. |
| `INVALID_VERIFICATION_MODE` (400) | `verification_mode` is `facial` with purpose `id_verification`. The API also refuses a mode other than `auto`, `document` or `facial`. |
| `INVALID_LIVENESS_DIFFICULTY` (400, API only) | `liveness_difficulty` is not `easy`, `medium` or `hard`. |
| `SECRET_KEY_REQUIRED` (403, API only) | The client was built with a public key. |
| `IDEMPOTENCY_KEY_MISMATCH` (422, API only) | An `Idempotency-Key` was reused with a different body. |

To get a failed session in test mode, use a test key and a `user_id` that ends
in `+fail`. A test key settles every session at once, with no real check, and
the result says `test: true` (`$result->test`). `provesAge()` refuses it unless
you pass `allowTest: true`, which only code that runs with a test key during
development may do; production code never does.

### verification()->getResult(token): SessionResult

Pass the **result** token (`xtk_`) from the callback — not the `xit_` init token.

Properties: `$result->token` (the `xtk_` result token), `$result->status`, `$result->verified`, `$result->reason`, `$result->verificationType`, `$result->externalUserId`, `$result->websitePublicKey` (the public key of the website that started the session, or null when absent), `$result->checks`, `$result->createdAt`, `$result->completedAt`, `$result->expiresAt`.

`$result->verificationType` says how a **verified** result came about: `full` (a document was checked), `age_check` (only checks in the browser), `xident_id` (the person reused a Xident ID) or `eu_wallet`. Read it only when `$result->verified` is true: a session that ended before its first check says `xident_id` too.

`$result->status` is a `SessionStatus` with one of these values:

| Case | Value | `isPending()` | `isTerminal()` |
|------|-------|---------------|----------------|
| `Pending`, `InProgress` | `pending`, `in_progress` | true | false |
| `PendingTenantReview` | `pending_tenant_review`: a person checks the document | true | false |
| `AwaitingRetake` | `awaiting_retake`: the reviewer asked for new photos. Not a refusal: if the person has left the page, start a new verification | true | false |
| `Success`, `Failed`, `Canceled` | `success`, `failed`, `canceled` | false | true |
| `Claimed` | `claimed`: the API never sends it, it reports `success` | false | true |
| `Expired` | `expired`: the time ran out | false | true |
| `Retaken` | `retaken`: the person tried again, and a new session replaced this one. Not a refusal: the new token comes with the next callback or webhook, matched by `external_user_id` | false | true |

From 3.5.0 there is a case for each of `pending_tenant_review`,
`awaiting_retake`, `expired` and `retaken`. Up to 3.4.0 this SDK turned each of
these four words into `Pending`.

`isTerminal()` says that this session has ended. A `failed` one can still
change, for example to `retaken` when the person tries again on the page.

A value that this SDK does not know reads as `Pending`. So give a `match` on
`SessionStatus` a `default`: a later release can add a case. (The Go package
differs: it passes such a word on, and there both helpers are false.)

Give a review, and a reviewer's wish for new photos, a page of its own in your
callback. The [Laravel example](#laravel-example) shows both.

`$result->checks` is a `ResultChecks` object with one entry per verification
step — always present, `performed: false` when a step didn't run for this
session:

| Check | Type | Fields |
|-------|------|--------|
| `checks->liveness` | `CheckResult` | `performed`, `passed` |
| `checks->age` | `AgeGateCheck` | `performed`, `passed`, `gate` (the session's `min_age` as stored, whatever completed the session: a session started at 19 reports 19, also when the camera checked it with the 21 model; in Auto Mode it differs per country; 0 for an `id_verification`, which has none) |
| `checks->document` | `DocumentCheck` | `performed`, `passed`, `documentType`, `country` |
| `checks->faceMatch` | `CheckResult` | `performed`, `passed` |
| `checks->dataMatch` | `?DataMatchCheck` | `performed`, `passed`, `fields` — `null` unless you sent `expected` and a document was read. Each of `fields->firstName`, `lastName`, `dateOfBirth`, `documentNumber`, `nationality` is `match`, `mismatch`, `not_on_document` or `null`. Gate on `$checks->dataMatch?->passed === true`. |

Helpers: `isVerified()`, `isFailed()`, `isPending()`, `isTerminal()`, `provesAge(int $minAge)` (⇒ the session passed and `checks->age->gate` is `$minAge` or higher; false for an `id_verification` result, which has no gate), `ageBracket()` (⇒ `checks->age->gate` when that age was proven, by a passed age check or by a passed session with a gate, else `null`), `method()` (⇒ `$result->verificationType`)

### webhooks()->constructEvent(payload, signature, secret): array

Verify HMAC-SHA256 webhook signature and parse event.

```php
$event = $xident->webhooks()->constructEvent(
    payload:   file_get_contents('php://input'),
    signature: $_SERVER['HTTP_X_XIDENT_SIGNATURE'],
    secret:    $_ENV['XIDENT_WEBHOOK_SECRET'],
);
// $event['type'], $event['data']

switch ($event['type']) {
    case 'session.success':
    case 'review.approved': // a reviewer's pass: no session.success follows
        // The data is the same result getResult() returns: do the same checks.
        $result = \Xident\SDK\Responses\SessionResult::fromArray($event['data']);
        $forThisWebsite = $result->websitePublicKey === null
            || $result->websitePublicKey === OUR_PUBLIC_KEY;
        if ($result->externalUserId !== null && $result->provesAge(REQUIRED_MIN_AGE) && $forThisWebsite) {
            // mark the user $result->externalUserId as age-verified
        }
        break;
    case 'review.rejected':
        if ($event['data']['status'] === 'awaiting_retake') {
            // New photos needed, not a refusal: let the person verify again
        } else {
            // Refused by the reviewer: handle it like session.failed
        }
        break;
}
```

**A reviewer's decision sends `review.approved` or `review.rejected`, and never
also `session.success` or `session.failed`.** Subscribe to both, or a person
whom a reviewer passed never gets in.

- `review.approved`: the data is the same result as for `session.success`. Do
  the same checks on it.
- `review.rejected` comes for a refusal and for new photos. Read
  `$event['data']['status']`: `failed` is a refusal, `awaiting_retake` is not. If
  the person has left the page, start a new verification.
- Find the person with `external_user_id`, or the session with `token`.
- `session.expired` comes when nobody decides in time, and also when the new
  photos never came.
- A person can have more than one session. A yes for any of them counts, also for
  an older one. An expired or canceled session never takes access away, and a
  fail does so only when it is about the newest session and came after the yes.

## Error Handling

```php
use Xident\SDK\Exceptions\XidentException;
use Xident\SDK\Exceptions\AuthenticationException;
use Xident\SDK\Exceptions\NotFoundException;

try {
    $result = $xident->verification()->getResult($token);
} catch (AuthenticationException $e) {
    // 401 - Invalid API key
} catch (NotFoundException $e) {
    // 404 - Session not found
} catch (XidentException $e) {
    echo $e->getErrorCode();   // API error code
    echo $e->getRequestId();   // For support tickets
    echo $e->getHttpStatus();  // HTTP status
}
```

Exception hierarchy: `AuthenticationException` (401), `ValidationException` (400), `NotFoundException` (404), `RateLimitException` (429), `ServerException` (5xx), `NetworkException` (cURL errors).

## Retry Behavior

Automatic retry with exponential backoff (1s, 2s, 4s) on 5xx and network errors only. Never retries 4xx.

## Laravel Example

```php
// Both routes sit behind the `auth` middleware, so there is always a user.
class VerificationController extends Controller
{
    private const REQUIRED_MIN_AGE = 18; // decided on the server, never from the request
    private const OUR_PUBLIC_KEY = 'pk_live_xxx'; // your website's public key

    public function start(Request $request)
    {
        $xident = new \Xident\SDK\Client(apiKey: config('services.xident.secret_key'));
        $session = $xident->verification()->init([
            'callback_url' => route('verify.callback'),
            'min_age' => self::REQUIRED_MIN_AGE,
            'user_id' => (string) $request->user()->id,
        ]);
        return redirect($session->verifyUrl);
    }

    public function callback(Request $request)
    {
        $token = (string) $request->input('token');
        if ($token === '') { // the person left before the check started
            return redirect()->route('verify.failed');
        }

        $xident = new \Xident\SDK\Client(apiKey: config('services.xident.secret_key'));
        try {
            $result = $xident->verification()->getResult($token);
        } catch (\Xident\SDK\Exceptions\XidentException $e) {
            // Nobody knows yet how it ended, so say neither "failed" nor "under review".
            report($e);
            // Not abort(503, '...'): the 503 page of Laravel does not show the sentence.
            abort(response('We cannot read your result right now. Please open this page again in a few minutes.', 503));
        }
        // Ask whose result it is before anything else. A review is not for a stranger either.
        abort_if($result->externalUserId !== (string) $request->user()->id, 403, 'This result belongs to somebody else.');

        $forThisWebsite = $result->websitePublicKey === null
            || $result->websitePublicKey === self::OUR_PUBLIC_KEY;
        if ($result->provesAge(self::REQUIRED_MIN_AGE) && $forThisWebsite) {
            $request->user()->update(['age_verified' => true]);
            return redirect()->route('dashboard');
        }
        // A person still checks the document. Do not start a new verification:
        // the decision comes as the webhook review.approved or review.rejected.
        if ($result->status === \Xident\SDK\Enums\SessionStatus::PendingTenantReview) {
            return redirect()->route('verify.under-review');
        }
        // The reviewer asked for new photos. That is not a refusal: let the
        // person start a new verification.
        if ($result->status === \Xident\SDK\Enums\SessionStatus::AwaitingRetake) {
            return redirect()->route('verify.again');
        }
        return redirect()->route('verify.failed');
    }
}
```

See `examples/` for Symfony, WordPress, and webhook examples.

## Security

- **Server keys**: Never expose `sk_*` or `ak_*` in frontend code
- **TLS 1.2+**: Enforced on all API calls
- **Webhooks**: Always verify signatures (`hash_equals` for timing-attack resistance)
- **Verification tokens**: Always re-verify server-side. Never trust URL params alone.
- **SSRF**: HTTP client does not follow redirects

## Testing

```bash
composer test              # 366 tests, 1928 assertions
composer test:coverage     # With HTML coverage report
```

Mock the client in your tests:

```php
$transport = new \Xident\SDK\Tests\Helpers\MockTransport();
$transport->queueSuccess(['token' => 'xit_test', 'verify_url' => 'https://verify.xident.io?t=xit_test']);
$client = new \Xident\SDK\Client('sk_test_xxx', transport: $transport);
```

## Links

- [Try it live](https://demo.xident.io)
- [Documentation](https://docs.xident.io/sdks/php)
- [API Reference](https://docs.xident.io/api-reference)
- [JavaScript SDK](https://docs.xident.io/sdks/javascript) (client-side counterpart)
- [Dashboard](https://dashboard.xident.io) (get your API key)

## License

MIT
