<?php

namespace App\Notifications;

use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Fired to staff with site_health.manage the moment a hosting/email account
 * crosses into the "investigate" bucket (see SiteHealthCheckService) —
 * everything on our side looks fine (DNS is ours, the cPanel account is
 * active) but the site still isn't answering, so it's most likely a server-
 * side problem nobody has noticed yet.
 */
class SiteHealthAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $domain, public ?string $fault, public Ticket $ticket) {}

    public function via($notifiable): array
    {
        return ['database', 'mail', \App\Channels\FcmChannel::class];
    }

    public function toFcm($notifiable): ?array
    {
        return [
            'title' => 'Possible outage',
            'body'  => "{$this->domain} isn't responding — please check.",
            'data'  => ['type' => 'site_health', 'ticket_id' => $this->ticket->id],
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Possible outage: {$this->domain}")
            ->line("{$this->domain} has not been reachable for the last few checks, and nothing points to a client-side cause (DNS is ours, the account is active).")
            ->line("Reason flagged: " . ($this->fault ?? 'unreachable'))
            ->action('Open ticket', url("/tickets"))
            ->line('Please check the server/vhost for this domain.');
    }

    public function toArray($notifiable): array
    {
        return [
            'type'    => 'site_health',
            'title'   => 'Possible outage',
            'message' => "{$this->domain} isn't responding — ticket {$this->ticket->ticket_number} opened.",
            'ticket_id' => $this->ticket->id,
            'url'     => '/tickets',
        ];
    }
}
