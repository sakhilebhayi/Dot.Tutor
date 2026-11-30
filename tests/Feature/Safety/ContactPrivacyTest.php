<?php

namespace Tests\Feature\Safety;

use App\Domain\Safety\Contracts\SafeguardingGate;
use App\Domain\Safety\Services\ContactPrivacy;
use App\Domain\Safety\Support\Decision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** EA audit P-01: the safeguarding gate is asked only when profile text holds contact details; the outcome is unchanged. */
class ContactPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function privacy(bool $allow, int &$asked): ContactPrivacy
    {
        $this->app->instance(SafeguardingGate::class, new class($allow, $asked) implements SafeguardingGate
        {
            public function __construct(private bool $allow, private int &$asked) {}

            public function allows(?User $actor, string $ability, mixed $subject = null, array $context = []): Decision
            {
                $this->asked++;

                return $this->allow ? Decision::allow() : Decision::deny('test', 'denied');
            }
        });

        return $this->app->make(ContactPrivacy::class);
    }

    public function test_text_without_contact_details_never_asks_the_gate(): void
    {
        $asked = 0;
        [$viewer, $owner] = [User::factory()->create(), User::factory()->create()];

        $result = $this->privacy(false, $asked)->profileText($viewer, $owner, 'Grade 11 Maths and Physical Sciences, ten years of matric revision.');

        $this->assertSame(0, $asked);
        $this->assertSame(['text' => 'Grade 11 Maths and Physical Sciences, ten years of matric revision.', 'redacted' => false, 'note' => null], $result);
    }

    public function test_contact_details_are_shown_or_hidden_by_the_gate_as_before(): void
    {
        [$viewer, $owner] = [User::factory()->create(), User::factory()->create()];
        $text = 'WhatsApp me on 082 555 1234 or thandi@example.com';

        $asked = 0;
        $denied = $this->privacy(false, $asked)->profileText($viewer, $owner, $text);
        $this->assertSame(1, $asked);
        $this->assertTrue($denied['redacted']);
        $this->assertStringNotContainsString('082 555 1234', $denied['text']);
        $this->assertStringNotContainsString('thandi@example.com', $denied['text']);

        $asked = 0;
        $allowed = $this->privacy(true, $asked)->profileText($viewer, $owner, $text);
        $this->assertSame(1, $asked);
        $this->assertSame($text, $allowed['text']);

        $asked = 0;
        $guest = $this->privacy(true, $asked)->profileText(null, $owner, $text);
        $this->assertSame(0, $asked, 'A guest never sees contact details and needs no gate check.');
        $this->assertTrue($guest['redacted']);
    }
}
