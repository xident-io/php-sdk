<?php
/**
 * Xident PHP SDK — WordPress Integration Example
 *
 * Add this to your theme's functions.php or a custom plugin.
 * This example needs version 3.5.0 or later of this package.
 */

// Load SDK (if not using Composer)
// require_once __DIR__ . '/xident-php/autoload.php';

use Xident\SDK\Client;
use Xident\SDK\Enums\SessionStatus;
use Xident\SDK\Exceptions\XidentException;

/**
 * The minimum age this site requires: the `xident_min_age` option, a whole
 * number from 12 to 25. A document is checked at that exact age (19 stays
 * 19); the camera check starts from the next of 12, 15, 18, 21 or 25 at or
 * above it. It is read on the server for both the
 * start and the callback; never take it from the request.
 */
function xident_required_min_age(): int
{
    return (int) get_option('xident_min_age', 18);
}

/**
 * Register shortcode: [xident_verify text="Verify Your Age"]
 */
add_shortcode('xident_verify', function (array $atts): string {
    $atts = shortcode_atts([
        'text' => 'Verify Your Age',
    ], $atts);

    $url = esc_url(add_query_arg('action', 'xident_start', admin_url('admin-ajax.php')));
    $text = esc_html($atts['text']);

    return "<a href=\"{$url}\" class=\"xident-verify-btn\">{$text}</a>";
});

/**
 * AJAX handler: start verification.
 * wp_ajax_ (without nopriv) runs for logged-in users only, so the user id is set.
 */
add_action('wp_ajax_xident_start', function (): void {
    $apiKey = get_option('xident_secret_key', '');
    if ($apiKey === '') {
        wp_die('Xident not configured');
    }

    $xident = new Client(apiKey: $apiKey);

    try {
        $session = $xident->verification()->init([
            'callback_url' => home_url('/xident-callback/'),
            'user_id'      => (string) get_current_user_id(),           // required
            'min_age'      => xident_required_min_age(),
        ]);

        // Redirect is to a known Xident domain — safe
        if (str_starts_with($session->verifyUrl, 'https://verify.xident.io')) {
            wp_redirect($session->verifyUrl);
            exit;
        }

        wp_die('Invalid verify URL');
    } catch (XidentException $e) {
        wp_die('Verification error: ' . esc_html($e->getMessage()));
    }
});

/**
 * Handle callback: verify the result and store it in user meta.
 */
add_action('template_redirect', function (): void {
    if (!is_page('xident-callback')) {
        return;
    }

    // The result must belong to the signed-in user. Without one, WordPress shows
    // the login and comes back here. The cookie that it checks by itself goes only
    // to /wp-admin; "logged_in" is the one for the pages of the site.
    add_filter('auth_redirect_scheme', fn (): string => 'logged_in');
    auth_redirect();
    $userId = get_current_user_id();
    $token = filter_input(INPUT_GET, 'token', FILTER_SANITIZE_SPECIAL_CHARS);
    if (!$token) {
        wp_redirect(home_url('/verification-failed/'));
        exit;
    }

    $apiKey = get_option('xident_secret_key', '');
    $xident = new Client(apiKey: $apiKey);

    try {
        $result = $xident->verification()->getResult($token);
    } catch (XidentException $e) {
        // Nobody knows yet how it ended, so say neither "failed" nor "under review".
        error_log('Xident result: ' . $e->getMessage());
        wp_die('We cannot read your result right now. Please open this page again in a few minutes.', '', ['response' => 503]);
    }

    // Whose result is it? Compare with the id this server sent as user_id, never
    // with the user_id in the callback URL: a result token copied from someone
    // else's callback is a real success, for somebody else.
    if ($result->externalUserId !== (string) $userId) {
        wp_die('This result belongs to somebody else.', '', ['response' => 403]);
    }

    // It must also prove the age this site requires. An 18+ result does not open
    // a 21+ page, and an ID-only result proves no age.
    if ($result->provesAge(xident_required_min_age())) {
        update_user_meta($userId, 'age_verified', true);
        update_user_meta($userId, 'age_bracket', $result->ageBracket());
        wp_redirect(home_url('/age-verified/'));
    } elseif ($result->status === SessionStatus::PendingTenantReview) {
        // A person still checks the document. Do not start a new verification:
        // the decision comes as the webhook review.approved or review.rejected.
        wp_redirect(home_url('/verification-under-review/'));
    } elseif ($result->status === SessionStatus::AwaitingRetake) {
        // The reviewer asked for new photos. That is not a refusal: let the
        // person start a new verification.
        wp_redirect(home_url('/verification-again/'));
    } else {
        wp_redirect(home_url('/verification-failed/'));
    }

    exit;
});
