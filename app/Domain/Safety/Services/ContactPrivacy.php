<?php

namespace App\Domain\Safety\Services;

use App\Domain\Safety\Contracts\SafeguardingGate;
use App\Models\User;

/**
 * For profile text (a tutor's bio, a learner's about-me) shown to someone else: when the gate's view_contact
 * check fails, contact details are hidden and the note says why. Marketplace and community views call this.
 */
class ContactPrivacy
{
    public function __construct(
        private readonly SafeguardingGate $gate,
        private readonly ContactRedactor $redactor,
    ) {}

    /**
     * The redactor runs first: text with no contact details reads the same to everyone, so the safeguarding gate (about
     * ten queries: profiles, ages, guardian links) is asked only when there is something to hide. Lists of tutors
     * used to ask it for every row (EA audit P-01); the outcome is identical.
     *
     * @return array{text: string, redacted: bool, note: ?string}
     */
    public function profileText(?User $viewer, User $owner, string $text): array
    {
        $result = $this->redactor->redact($text);

        if ($result['redactions'] === []) {
            return ['text' => $text, 'redacted' => false, 'note' => null];
        }

        if ($viewer !== null && $this->gate->allows($viewer, 'view_contact', $owner)->allowed) {
            return ['text' => $text, 'redacted' => false, 'note' => null];
        }

        return ['text' => $result['text'], 'redacted' => true, 'note' => ContactRedactor::NOTE];
    }
}
