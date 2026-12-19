<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks Sonar whether a logged in session's contact still exists on the session's account.
 * PortalAuth runs it at most once per customer_portal.contact_recheck_minutes.
 */
class SonarContactCheck
{
    /**
     * Where a session keeps the time (a Unix timestamp) it last asked Sonar about its contact.
     */
    public const SESSION_KEY = 'contact_checked_at';

    /**
     * Whether Sonar says the contact is no longer on the account.
     *
     * Only a definite answer counts: Sonar answering 404, with its error object, for the contact on that account.
     * If Sonar answers with any other error or something unexpected, or cannot be reached, this logs a warning and
     * returns false, so that a Sonar outage does not log every customer out.
     */
    public function contactIsGone(int $accountId, int $contactId): bool
    {
        /*
         * The same request as the framework's ContactController::getContact(), made here because the framework
         * reports a missing contact and a failing Sonar with the same exception, and sets no timeout. Not
         * ContactService either: it caches the contact for 10 minutes.
         */
        try {
            $response = Http::withBasicAuth((string) getenv('API_USERNAME'), (string) getenv('API_PASSWORD'))
                ->connectTimeout(5)
                ->timeout(10)
                ->get(rtrim((string) getenv('SONAR_URL'), '/')."/api/v1/accounts/{$accountId}/contacts/{$contactId}");
        } catch (Throwable $e) {
            $this->warnNoAnswer(['error' => get_class($e)]);

            return false;
        }

        // Sonar's own errors carry an "error" object. A bare 404 from a proxy or maintenance page in front of
        // Sonar is not an answer about the contact.
        if ($response->status() === 404 && is_array($response->json('error'))) {
            return true;
        }

        if ($response->successful() && (int) $response->json('data.id') === $contactId) {
            return false;
        }

        $this->warnNoAnswer(['status' => $response->status()]);

        return false;
    }

    private function warnNoAnswer(array $context): void
    {
        Log::warning('Sonar gave no clear answer when the portal rechecked a contact; the session stays logged in.', $context);
    }
}
