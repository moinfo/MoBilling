<?php

namespace App\Notifications;

use App\Channels\SmsChannel;
use App\Channels\WhatsAppChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Staff-triggered (never automatic — see SiteHealthController) message to a
 * client whose site/mail isn't reachable for a reason that traces back to
 * their own domain/account state (DNS pointed elsewhere, or suspended for
 * non-payment/bandwidth), not a server problem on our side.
 */
class SiteIssueClientNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $domain, public string $message, public \App\Models\Tenant $tenant) {}

    public function via($notifiable): array
    {
        $channels = [];
        if ($this->tenant->email_enabled && $notifiable->email) {
            $channels[] = 'mail';
        }
        if ($this->tenant->sms_enabled && $notifiable->phone) {
            $channels[] = SmsChannel::class;
        }
        if ($this->tenant->whatsapp_enabled && $notifiable->phone) {
            $channels[] = WhatsAppChannel::class;
        }

        return $channels;
    }

    public function toSms($notifiable): ?string
    {
        return $this->message;
    }

    public function toWhatsApp($notifiable): ?string
    {
        return $this->message;
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("About {$this->domain}")
            ->line($this->message);
    }
}
