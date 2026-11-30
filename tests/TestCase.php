<?php

namespace Tests;

use App\Domain\Security\Http\Middleware\RequireRecentSignIn;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Symfony\Component\HttpFoundation\Request;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /**
     * The person acting in this test has just signed in: operator money and role actions and bank-detail changes need
     * a recent sign-in (`tutor.recent-auth`, EA audit S-03).
     */
    protected function signedInRecently(): static
    {
        return $this->withSession([RequireRecentSignIn::SIGNED_IN_AT => time()]);
    }

    protected function tearDown(): void
    {
        // TrustHosts (EA audit S-02) writes Symfony's process-wide trusted-host list when a test switches the app to
        // production; without this reset the next test's "localhost" request would be refused with 400.
        Request::setTrustedHosts([]);

        parent::tearDown();
    }
}
