<?php

namespace App\Http\Middleware;

use App\ContactCredentialVersion;
use App\Services\SonarContactCheck;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PortalAuth
{
    public function __construct(private readonly SonarContactCheck $contactCheck)
    {
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->session()->get('authenticated') !== true) {
            return $this->sendToLogin($request);
        }

        if ($this->passwordChangedSinceLogin($request)) {
            return $this->endSession($request);
        }

        if ($this->contactGoneFromSonar($request)) {
            return $this->endSession($request);
        }

        return $next($request);
    }

    /**
     * Whether the contact's password was changed or reset after this session logged in.
     */
    private function passwordChangedSinceLogin(Request $request): bool
    {
        $contactId = (int) ($request->session()->get('user')->contact_id ?? 0);

        return (int) $request->session()->get(ContactCredentialVersion::SESSION_KEY, 0)
            !== ContactCredentialVersion::current($contactId);
    }

    /**
     * Whether Sonar says the session's contact is no longer on the session's account. Sonar is asked at most once
     * per customer_portal.contact_recheck_minutes. A session with no time of a last check, which logged in before
     * these checks existed, starts its interval now.
     */
    private function contactGoneFromSonar(Request $request): bool
    {
        $session = $request->session();
        $now = now()->getTimestamp();
        $checkedAt = $session->get(SonarContactCheck::SESSION_KEY);

        if ($checkedAt === null) {
            $session->put(SonarContactCheck::SESSION_KEY, $now);

            return false;
        }

        if ($now - (int) $checkedAt < max(0, (int) config('customer_portal.contact_recheck_minutes')) * 60) {
            return false;
        }

        // Stored whatever Sonar answers, so that while Sonar is failing each session waits a full interval
        // before asking again instead of asking on every request.
        $session->put(SonarContactCheck::SESSION_KEY, $now);
        $user = $session->get('user');

        return $this->contactCheck->contactIsGone((int) ($user->account_id ?? 0), (int) ($user->contact_id ?? 0));
    }

    /**
     * Log this session out and send it to the login page.
     */
    private function endSession(Request $request): Response
    {
        // Without this the guest middleware on the login page would still see a logged in session and send it back.
        $request->session()->invalidate();

        return $this->sendToLogin($request);
    }

    private function sendToLogin(Request $request): Response
    {
        return redirect('/')->withErrors(utrans('errors.notAuthenticated', [], $request));
    }
}
