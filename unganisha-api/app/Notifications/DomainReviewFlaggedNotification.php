<?php

namespace App\Notifications;

use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A staff member flagged a domain during a manual content review — another staff member (not the reviewer) needs to decide what to do. */
class DomainReviewFlaggedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $domain, public Ticket $ticket) {}

    public function via($notifiable): array
    {
        return ['database', 'mail', \App\Channels\FcmChannel::class];
    }

    public function toFcm($notifiable): ?array
    {
        return [
            'title' => 'Domain flagged for review',
            'body'  => "{$this->domain} was flagged during a content review.",
            'data'  => ['type' => 'domain_review', 'ticket_id' => $this->ticket->id],
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Domain flagged: {$this->domain}")
            ->line("{$this->domain} was flagged during a manual content review as a possible violation (illegal/prohibited content).")
            ->action('Open ticket', url('/tickets'))
            ->line('Please review and decide on next steps.');
    }

    public function toArray($notifiable): array
    {
        return [
            'type'    => 'domain_review',
            'title'   => 'Domain flagged for review',
            'message' => "{$this->domain} was flagged — ticket {$this->ticket->ticket_number} opened.",
            'ticket_id' => $this->ticket->id,
            'url'     => '/tickets',
        ];
    }
}
