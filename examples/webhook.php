<?php
/**
 * Xident PHP SDK — Webhook Handler Example
 *
 * Receives and verifies webhook events from Xident.
 * Configure your webhook URL in the Xident dashboard.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Xident\SDK\Client;
use Xident\SDK\Exceptions\ValidationException;
use Xident\SDK\Responses\SessionResult;

// The minimum age this site requires (12 to 25). Decided on the server.
const REQUIRED_MIN_AGE = 18;

$xident = new Client(
    apiKey: getenv('XIDENT_SECRET_KEY') ?: 'sk_test_xxx',
);

// Read raw request body and signature header
$payload   = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_XIDENT_SIGNATURE'] ?? '';

try {
    // Verify signature and parse event in one call
    $event = $xident->webhooks()->constructEvent(
        payload:   $payload,
        signature: $signature,
        secret:    getenv('XIDENT_WEBHOOK_SECRET') ?: '', // required: without it every webhook gets a 400
        tolerance: 300, // Reject events older than 5 minutes
    );

    // Handle the event
    switch ($event['type']) {
        // 'session.completed' is the pre-July-2026 name; an endpoint
        // registered before then still receives it.
        case 'session.success':
        case 'session.completed':
        // A reviewer's decision sends only review.approved or review.rejected,
        // never also session.success or session.failed.
        case 'review.approved':
            // `data` is the same result GET /verify/v1/result/{token} returns.
            $result = SessionResult::fromArray($event['data'] ?? []);
            // externalUserId is the user_id your server sent to init: look the
            // user up by it. Grant the age only when the result proves the age
            // this site requires; an ID-only result proves no age.
            if ($result->externalUserId !== null && $result->provesAge(REQUIRED_MIN_AGE)) {
                error_log("User {$result->externalUserId} proved " . REQUIRED_MIN_AGE . '+');
            }
            break;

        case 'session.failed':
            $token = $event['data']['token'] ?? '';
            error_log("Verification {$token} failed");
            break;

        case 'review.rejected':
            $user = $event['data']['external_user_id'] ?? '';
            if (($event['data']['status'] ?? '') === 'awaiting_retake') {
                // Not a refusal: let the person start a new verification.
                error_log("New photos needed from user {$user}");
            } else {
                error_log("A reviewer refused user {$user}");
            }
            break;

        case 'session.expired':
            // Nobody decided a review in time, or the new photos did not come
            break;

        default:
            error_log("Unhandled webhook event type: " . $event['type']);
    }

    // Always return 200 to acknowledge receipt
    http_response_code(200);
    echo json_encode(['received' => true]);

} catch (ValidationException $e) {
    // Signature verification failed — reject the request
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
}
