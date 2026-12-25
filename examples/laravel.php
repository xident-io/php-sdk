<?php
/**
 * Xident PHP SDK — Laravel Integration Example
 *
 * Add to your routes/web.php or a controller.
 * This example needs version 3.5.0 or later of this package.
 */

// ─── config/services.php ───
// 'xident' => [
//     'secret_key' => env('XIDENT_SECRET_KEY'),
//     'webhook_secret' => env('XIDENT_WEBHOOK_SECRET'),
// ],

// ─── app/Http/Controllers/VerificationController.php ───

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Xident\SDK\Client;
use Xident\SDK\Enums\SessionStatus;
use Xident\SDK\Exceptions\XidentException;

class VerificationController extends Controller
{
    /**
     * The minimum age this site requires. Decided here, on the server: never
     * take it from the request, or the browser could ask for a lower age.
     */
    private const REQUIRED_MIN_AGE = 18; // 12 to 25, checked exactly on a document (19 stays 19)

    private Client $xident;

    public function __construct()
    {
        $this->xident = new Client(
            apiKey: config('services.xident.secret_key'),
        );
    }

    /**
     * Start verification — redirect user to Xident widget.
     * The route sits behind the `auth` middleware, so there is always a user.
     */
    public function start(Request $request): RedirectResponse
    {
        $session = $this->xident->verification()->init([
            'callback_url' => route('verification.callback'),
            'user_id'      => (string) $request->user()->id, // required: your own id for this person
            'min_age'      => self::REQUIRED_MIN_AGE,
            'theme'        => 'system',
        ]);

        return redirect($session->verifyUrl);
    }

    /**
     * Handle callback: read the result server-side and decide.
     * Also behind the `auth` middleware: the result must belong to this user.
     */
    public function callback(Request $request): RedirectResponse
    {
        $token = (string) $request->input('token');
        if ($token === '') { // the person left before the check started
            return redirect()->route('verification.failed');
        }
        $user = $request->user();

        try {
            $result = $this->xident->verification()->getResult($token);
        } catch (XidentException $e) {
            // Nobody knows yet how it ended, so say neither "failed" nor "under review".
            report($e);
            // Not abort(503, '...'): the 503 page of Laravel does not show the sentence.
            abort(response('We cannot read your result right now. Please open this page again in a few minutes.', 503));
        }

        // Whose result is it? Compare with the id this server sent as user_id,
        // never with the user_id in the callback URL: a result token copied from
        // someone else's callback is a real success, for somebody else.
        abort_if($result->externalUserId !== (string) $user->id, 403, 'This result belongs to somebody else.');

        // It must also prove the age this site requires. An 18+ result does not
        // open a 21+ page, and an ID-only result proves no age.
        if ($result->provesAge(self::REQUIRED_MIN_AGE)) {
            $user->update([
                'age_verified'    => true,
                'age_bracket'     => $result->ageBracket(),
                'verified_method' => $result->method(),
                'verified_at'     => now(),
            ]);
            return redirect()->route('verification.success');
        }

        // A person still checks the document. Do not start a new verification:
        // the decision comes as the webhook review.approved or review.rejected.
        if ($result->status === SessionStatus::PendingTenantReview) {
            return redirect()->route('verification.under-review');
        }

        // The reviewer asked for new photos. That is not a refusal: let the
        // person start a new verification.
        if ($result->status === SessionStatus::AwaitingRetake) {
            return redirect()->route('verification.again');
        }

        return redirect()->route('verification.failed');
    }
}

// ─── routes/web.php ───
// Route::middleware('auth')->group(function () {
//     Route::get('/verify', [VerificationController::class, 'start'])->name('verification.start');
//     Route::get('/verify/callback', [VerificationController::class, 'callback'])->name('verification.callback');
//     Route::view('/verify/success', 'verification.success')->name('verification.success');
//     Route::view('/verify/under-review', 'verification.under-review')->name('verification.under-review');
//     Route::view('/verify/again', 'verification.again')->name('verification.again');
//     Route::view('/verify/failed', 'verification.failed')->name('verification.failed');
// });
