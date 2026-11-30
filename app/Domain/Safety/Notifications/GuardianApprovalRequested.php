<?php

namespace App\Domain\Safety\Notifications;

use App\Domain\Comms\Mail\MarkdownText;
use App\Domain\Safety\Models\GuardianApproval;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GuardianApprovalRequested extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly GuardianApproval $approval, public readonly string $learnerName)
    {
        // Queued after the surrounding transaction commits (EA audit E-03/E-04): a mail-server failure can no longer
        // roll back the change that triggered it, and a rolled-back change never sends mail.
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->learnerName.' is waiting for your approval')
            ->line(MarkdownText::escape($this->learnerName.' asked for approval: '.($this->approval->summary ?? str_replace('_', ' ', $this->approval->kind)).'.'))
            ->action('Approve or decline', route('safety.guardian.dashboard'))
            ->line('The request lapses on its own if nobody decides in time.');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'approval_id' => $this->approval->id,
            'kind' => $this->approval->kind,
            'message' => $this->learnerName.' is waiting for your approval ('.str_replace('_', ' ', $this->approval->kind).').',
            'url' => route('safety.guardian.dashboard'),
        ];
    }
}
