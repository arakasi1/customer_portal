<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\SonarApi;

require_once __DIR__.'/Helpers.php';

/*
 * A logged in session keeps checking with Sonar that its contact still
 * exists on its account, at most once per interval (5 minutes unless
 * configured). When Sonar says the contact is gone, the session ends. When
 * Sonar cannot answer, the session is kept and the portal waits a full
 * interval before asking again.
 *
 * The tests use /portal/billing/subdivisions/{country}, a portal page that
 * does not call Sonar itself, so every request to the contact comes from the
 * recheck.
 */

const AUTH_RECHECK_PAGE = '/portal/billing/subdivisions/US';

beforeEach(function () {
    authPortalSettings();
});

function authLogIn($test): void
{
    $test->post('/', ['username' => SonarApi::USERNAME, 'password' => SonarApi::PASSWORD])
        ->assertRedirect(authBillingUrl());
}

function authContactLookups(): int
{
    return count(sonar()->requestsTo('GET', authContactPath()));
}

function authAssertLoggedOut($response): void
{
    $response->assertRedirect('/')
        ->assertSessionMissing('authenticated')
        ->assertSessionMissing('user');
}

describe('rechecking the contact with Sonar', function () {
    it('does not ask Sonar about the contact before the interval has passed', function () {
        authLogIn($this);

        $this->travel(4)->minutes();
        $this->get(AUTH_RECHECK_PAGE)->assertOk();

        expect(authContactLookups())->toBe(0);
    });

    it('logs out a contact that Sonar no longer has once the interval has passed', function () {
        authLogIn($this);
        sonar()->failWith('GET', authContactPath(), 404, 'Contact not found.');

        $this->travel(6)->minutes();

        authAssertLoggedOut($this->get(AUTH_RECHECK_PAGE));
        expect(authContactLookups())->toBe(1);
    });

    it('shows the logged out contact the login page with a message', function () {
        authLogIn($this);
        sonar()->failWith('GET', authContactPath(), 404, 'Contact not found.');

        $this->travel(6)->minutes();

        $this->followingRedirects()->get(AUTH_RECHECK_PAGE)
            ->assertOk()
            ->assertSee(trans('errors.notAuthenticated'));
    });

    it('logs out a session whose contact is not on its account', function () {
        $otherAccount = SonarApi::ACCOUNT_ID + 1;
        sonar()->failWith('GET', "/accounts/{$otherAccount}/contacts/".SonarApi::CONTACT_ID, 404, 'Contact not found.');
        $this->withSession(customerSession(['account_id' => $otherAccount]))->get(AUTH_RECHECK_PAGE)->assertOk();

        $this->travel(6)->minutes();

        authAssertLoggedOut($this->get(AUTH_RECHECK_PAGE));
    });

    it('keeps a contact that Sonar still has logged in and waits another interval', function () {
        authLogIn($this);

        $this->travel(6)->minutes();
        $this->get(AUTH_RECHECK_PAGE)->assertOk();
        expect(authContactLookups())->toBe(1);

        $this->travel(4)->minutes();
        $this->get(AUTH_RECHECK_PAGE)->assertOk();
        expect(authContactLookups())->toBe(1);

        $this->travel(2)->minutes();
        $this->get(AUTH_RECHECK_PAGE)->assertOk();
        expect(authContactLookups())->toBe(2);
    });

    it('uses the configured interval', function () {
        config(['customer_portal.contact_recheck_minutes' => 15]);
        authLogIn($this);
        sonar()->failWith('GET', authContactPath(), 404, 'Contact not found.');

        $this->travel(10)->minutes();
        $this->get(AUTH_RECHECK_PAGE)->assertOk();
        expect(authContactLookups())->toBe(0);

        $this->travel(6)->minutes();
        authAssertLoggedOut($this->get(AUTH_RECHECK_PAGE));
    });

    it('starts the interval on the first request of a session that logged in before rechecks existed', function () {
        sonar()->failWith('GET', authContactPath(), 404, 'Contact not found.');
        $this->withSession(customerSession())->get(AUTH_RECHECK_PAGE)->assertOk();
        expect(authContactLookups())->toBe(0);

        $this->travel(6)->minutes();

        authAssertLoggedOut($this->get(AUTH_RECHECK_PAGE));
    });
});

describe('rechecking the contact while Sonar cannot answer', function () {
    it('keeps the session, logs a warning and waits a full interval when Sonar answers with an error', function (int $status) {
        Log::spy();
        authLogIn($this);
        sonar()->failWith('GET', authContactPath(), $status, 'Error forced by a test.');

        $this->travel(6)->minutes();
        $this->get(AUTH_RECHECK_PAGE)->assertOk()->assertSessionHas('authenticated', true);

        $this->travel(4)->minutes();
        $this->get(AUTH_RECHECK_PAGE)->assertOk();

        expect(authContactLookups())->toBe(1);
        Log::shouldHaveReceived('warning')->once();
    })->with([
        'server error' => [500],
        'unavailable' => [503],
        'API user refused' => [401],
        'API user not allowed' => [403],
    ]);

    it('keeps the session and logs a warning when Sonar cannot be reached', function () {
        Log::spy();
        authLogIn($this);
        $sonarUrl = getenv('SONAR_URL');
        // Port 1 on the loopback address refuses connections at once.
        putenv('SONAR_URL=http://127.0.0.1:1');

        try {
            $this->travel(6)->minutes();
            $this->get(AUTH_RECHECK_PAGE)->assertOk()->assertSessionHas('authenticated', true);
        } finally {
            putenv("SONAR_URL={$sonarUrl}");
        }

        Log::shouldHaveReceived('warning')->once();
    });

    it('keeps the session when a 404 comes without Sonar\'s error answer', function () {
        Log::spy();
        authLogIn($this);
        // A proxy or maintenance page in front of Sonar, rather than Sonar itself. The login above went to the
        // fake Sonar API; only Laravel's HTTP client sees this answer.
        Http::fake(['*' => Http::response('<html><body>Not Found</body></html>', 404)]);

        $this->travel(6)->minutes();

        $this->get(AUTH_RECHECK_PAGE)->assertOk()->assertSessionHas('authenticated', true);
        Log::shouldHaveReceived('warning')->once();
    });

    it('keeps the session when Sonar answers with a different contact', function () {
        Log::spy();
        authLogIn($this);
        sonar()->respondWith('GET', authContactPath(), ['id' => SonarApi::CONTACT_ID + 1, 'name' => 'Someone Else']);

        $this->travel(6)->minutes();

        $this->get(AUTH_RECHECK_PAGE)->assertOk()->assertSessionHas('authenticated', true);
        Log::shouldHaveReceived('warning')->once();
    });
});
