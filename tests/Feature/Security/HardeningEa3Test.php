<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Features;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\TestCase;

/** EA audit EA-3: trusted hosts, step-up for operator actions, reset-link enumeration, login limits, sessions, security.txt. */
class HardeningEa3Test extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_app_url_host_and_configured_aliases_are_trusted(): void
    {
        // The config file derives the list from APP_URL plus TRUSTED_HOSTS.
        $originalUrl = $_ENV['APP_URL'] ?? null;
        $_ENV['APP_URL'] = $_SERVER['APP_URL'] = 'https://tutor.infodot.co.za';
        $_ENV['TRUSTED_HOSTS'] = $_SERVER['TRUSTED_HOSTS'] = 'alias.example.test';
        $this->assertSame(['tutor.infodot.co.za', 'alias.example.test'], (require config_path('security.php'))['trusted_hosts']);
        unset($_ENV['TRUSTED_HOSTS'], $_SERVER['TRUSTED_HOSTS']);
        $_ENV['APP_URL'] = $_SERVER['APP_URL'] = $originalUrl;

        config(['security.trusted_hosts' => ['tutor.infodot.co.za']]);
        $patterns = app(TrustHosts::class)->hosts();
        $this->assertContains('^tutor\.infodot\.co\.za$', $patterns);

        SymfonyRequest::setTrustedHosts($patterns);
        $this->assertSame('tutor.infodot.co.za', SymfonyRequest::create('https://tutor.infodot.co.za/')->getHost());

        $this->expectException(SuspiciousOperationException::class);
        SymfonyRequest::create('https://evil.example/')->getHost();
    }

    public function test_operator_money_and_role_actions_need_a_recent_sign_in(): void
    {
        $operator = User::factory()->create(['is_platform_operator' => true]);

        $this->actingAs($operator)->withSession(['tutor.signed_in_at' => time() - 31 * 60])
            ->postJson('/api/tutor/money/ops/payout-batches')
            ->assertStatus(423)->assertJsonPath('error', 'reauthentication_required');

        $this->actingAs($operator)->withSession(['tutor.signed_in_at' => time() - 31 * 60])
            ->post('/ops/users/team', ['email' => 'x@example.test', 'roles' => ['support']])
            ->assertRedirect()->assertSessionHas('error');

        foreach (['ops.users.team.store', 'ops.users.team.update', 'ops.users.team.remove', 'ops.users.restrict', 'ops.users.age',
            'ops.users.guardian-links.revoke', 'money.api.ops.refunds.store', 'money.api.ops.credits.grant', 'money.api.ops.credits.revoke',
            'money.api.ops.payouts.paid', 'money.api.ops.payouts.transfer', 'money.api.ops.batches.store', 'money.api.ops.entitlements.gift',
            'ops.payments.refund', 'ops.payments.release', 'ops.payments.disputes.outcome', 'ops.payouts.draft', 'ops.payouts.paid', 'ops.payouts.failed',
            // EA-9 N-2: the actions that grant trust (approving a qualification, a tutor's level or standing, a screening
            // that clears someone to teach minors). Revoking and safeguarding responses stay fast on purpose.
            'ops.verification.decide', 'ops.verification.level', 'ops.verification.standing', 'ops.safeguarding.screening.store', 'ops.safeguarding.screening.review'] as $name) {
            $this->assertContains('tutor.recent-auth:operator', app('router')->getRoutes()->getByName($name)?->gatherMiddleware() ?? [], $name);
        }
    }

    public function test_forgot_password_answers_the_same_for_unknown_and_known_addresses(): void
    {
        if (! Features::enabled(Features::resetPasswords())) {
            $this->markTestSkipped('Password resets are not enabled.');
        }
        User::factory()->create(['email' => 'known@example.test']);

        $unknown = $this->post('/forgot-password', ['email' => 'nobody@example.test']);
        $known = $this->post('/forgot-password', ['email' => 'known@example.test']);

        $unknown->assertSessionHasNoErrors()->assertSessionHas('status', trans('passwords.sent'));
        $known->assertSessionHasNoErrors()->assertSessionHas('status', trans('passwords.sent'));

        for ($i = 0; $i < 4; $i++) {
            $this->post('/forgot-password', ['email' => "n{$i}@example.test"]);
        }
        $this->post('/forgot-password', ['email' => 'last@example.test'])->assertStatus(429);
    }

    public function test_login_is_also_capped_per_address(): void
    {
        $limits = RateLimiter::limiter('login')(request()->duplicate(['email' => 'a@example.test']));

        $this->assertCount(2, $limits);
        $this->assertSame(20, $limits[1]->maxAttempts);
        $this->assertStringStartsWith('login-ip|', $limits[1]->key);
    }

    public function test_sessions_are_encrypted_and_security_txt_is_published(): void
    {
        $this->assertTrue((bool) config('session.encrypt'));

        $txt = (string) file_get_contents(public_path('.well-known/security.txt'));
        $this->assertStringContainsString('Contact: mailto:', $txt);
        $this->assertMatchesRegularExpression('/^Expires: 20\d\d-/m', $txt);
        $this->assertStringContainsString('Canonical: https://tutor.infodot.co.za/.well-known/security.txt', $txt);
    }
}
