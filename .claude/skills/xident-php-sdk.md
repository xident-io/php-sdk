---
name: xident-php-sdk
description: Integrate Xident age verification into a PHP application using the official PHP SDK. Use when user asks to add age verification, implement Xident, or integrate identity verification in PHP, Laravel, Symfony, or WordPress.
---

# Xident PHP SDK Integration

## Install

```bash
composer require xident-io/php-sdk
```

This file needs version 3.5.0 or later of this package: older ones do not know
`SessionStatus::PendingTenantReview` and `SessionStatus::AwaitingRetake`.

## Complete Integration (3 Steps)

### Step 1: Create init token (your backend)

```php
use Xident\SDK\Client;

$xident = new Client(apiKey: $_ENV['XIDENT_SECRET_KEY']);

$session = $xident->verification()->init([
    'callback_url' => 'https://yoursite.com/verify-callback',
    'user_id'      => $userId,   // required: your own id for this person
    'min_age'      => 18,        // for age_verification: 12 to 25, stored exactly (19 stays 19); may be left out only in Auto Mode
    'success_url'  => 'https://yoursite.com/welcome',
    'failed_url'   => 'https://yoursite.com/sorry',
]);
// id_verification takes no min_age and cannot use verification_mode 'facial'.
// A public key (pk_) gets 403 SECRET_KEY_REQUIRED: init needs a server key.

// Redirect user to $session->verifyUrl
header('Location: ' . $session->verifyUrl);
```

### Step 2: User completes verification on verify.xident.io

The user is redirected back to your `success_url` or `failed_url` with `?token=xxx`.

### Step 3: Verify result server-side (CRITICAL)

```php
use Xident\SDK\Enums\SessionStatus;
use Xident\SDK\Exceptions\XidentException;

// This page needs a signed-in user: without one, show the login first.
$token = $_GET['token'] ?? ''; // or $request->input('token', '') in Laravel
if ($token === '') {
    exit('No check was started. Please start again.');
}

try {
    $result = $xident->verification()->getResult($token);
} catch (XidentException $e) {
    // Nobody knows yet how it ended, so say neither "failed" nor "under review".
    http_response_code(503);
    exit('We cannot read your result right now. Please open this page again in a few minutes.');
}

// Ask first whose result it is: the user your server started it for (never the
// user_id in the URL). Then grant only when it proves the age your site requires
// (an 18+ result does not open a 21+ page; an ID-only result proves no age)
// AND, when it names a website, names yours. websitePublicKey is null only on
// an old webhook delivery; null never means another website.
$forThisWebsite = $result->websitePublicKey === null
    || $result->websitePublicKey === $ourPublicKey; // your pk_live_ / pk_test_ key
if ($result->externalUserId !== $userId) {
    // Somebody else's result: answer 403 and say nothing about it.
} elseif ($result->provesAge(18) && $forThisWebsite) {
    $ageBracket = $result->ageBracket(); // 18
    $method = $result->method();          // "full", "age_check", "xident_id" or "eu_wallet"
    // Grant access
} elseif ($result->status === SessionStatus::PendingTenantReview) {
    // A person still checks the document. Show "under review" and start no new
    // verification: the decision comes as the webhook review.approved or review.rejected.
} elseif ($result->status === SessionStatus::AwaitingRetake) {
    // The reviewer asked for new photos. That is not a refusal: let the person
    // start a new verification.
} elseif ($result->isPending()) {
    // Not finished yet: show "in progress" and read the result again later.
} else {
    // Deny access
}
```

## Webhook Handling

```php
$event = $xident->webhooks()->constructEvent(
    payload: file_get_contents('php://input'),
    signature: $_SERVER['HTTP_X_XIDENT_SIGNATURE'],
    secret: $_ENV['XIDENT_WEBHOOK_SECRET'],
);

// handleVerified() does the checks of step 3 on SessionResult::fromArray($event['data']).
match ($event['type']) {
    'session.success', 'session.completed' => handleVerified($event['data']),
    'review.approved' => handleVerified($event['data']), // a reviewer's pass: no session.success follows
    'session.failed' => handleFailed($event['data']),
    // A reviewer's no. 'awaiting_retake' asks for new photos and is not a refusal.
    'review.rejected' => $event['data']['status'] === 'awaiting_retake'
        ? askToVerifyAgain($event['data'])
        : handleFailed($event['data']),
    default => null,
};
```

`session.expired` comes when nobody decides in time, and also when the new
photos never came. A person can have more than one session. A yes for any of
them counts, also for an older one. An expired or canceled session never takes
access away, and a fail does so only when it is about the newest session and
came after the yes.

## Error Handling

```php
try {
    $result = $xident->verification()->getResult($token);
} catch (\Xident\SDK\Exceptions\AuthenticationException $e) {
    // Invalid API key (401)
} catch (\Xident\SDK\Exceptions\NotFoundException $e) {
    // Token not found (404)
} catch (\Xident\SDK\Exceptions\XidentException $e) {
    // Any other error — $e->getErrorCode(), $e->getRequestId()
}
```

## Key Rules

1. NEVER trust URL parameters — always call `getResult()` server-side
2. Use a server key (`sk_*` secret key or `ak_*` agent key) server-side only, never in frontend
3. Always verify webhook signatures before processing events
4. The SDK auto-retries on 5xx errors (3 times, exponential backoff)
