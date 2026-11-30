<?php

namespace App\Domain\Safety\Notifications;

use App\Domain\Comms\Mail\MarkdownText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/** Mail to an address that may not have an account yet (on-demand notifiable). */
class GuardianInvited extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $learnerName,
        public readonly string $relationship,
        public readonly string $url,
        public readonly Carbon $expiresAt,
    ) {
        // Queued after the surrounding transaction commits (EA audit E-03/E-04): a mail-server failure can no longer
        // roll back the change that triggered it, and a rolled-back change never sends mail.
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * The address is not verified yet (anyone a learner types in), so it gets the learner's first name only, never
     * their full name (EA audit E-09).
     */
    private function firstName(): string
    {
        return strtok(trim($this->learnerName), ' ') ?: 'A learner';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->firstName().' asked you to be their guardian on Dot.Tutor')
            ->line(MarkdownText::escape($this->firstName()).' uses Dot.Tutor for tutoring and learning and named you as their '.str_replace('_', ' ', $this->relationship).'.')
            ->line('Learners under 18 need a parent or guardian to link and give consent before they can book, pay or message tutors. You will be able to see their lessons, purchases and messages, and approve bookings.')
            ->action('Review and give consent', $this->url)
            ->line('You sign in with InfoDot. This link works until '.$this->expiresAt->timezone(config('tutor.timezone'))->format('j F Y, H:i').' and only for this email address.')
            ->line('If you do not know this learner, ignore this email.');
    }
}
