<?php

namespace App\Notifications;

use App\Channels\SmsChannel;
use App\Channels\WhatsAppChannel;
use App\Models\LinodeResource;
use App\Notifications\Concerns\HasTenantBranding;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent after staff reset a VPS's root password (support request, lost
 * password, etc.) — same shape as the original provisioning email.
 */
class LinodeVpsPasswordResetNotification extends Notification
{
    use Queueable, HasTenantBranding;

    public function __construct(
        public LinodeResource $resource,
        private string $rootPassword,
    ) {}

    public function via($notifiable): array
    {
        $tenant = $this->resource->tenant;

        $channels = [];
        if (($tenant?->email_enabled ?? true) && $notifiable->email) {
            $channels[] = 'mail';
        }
        if ($tenant?->sms_enabled && $notifiable->phone) {
            $channels[] = SmsChannel::class;
        }
        if ($tenant?->whatsapp_enabled && $notifiable->phone) {
            $channels[] = WhatsAppChannel::class;
        }
        $channels[] = \App\Channels\FcmChannel::class;

        return $channels;
    }

    private function ip(): ?string
    {
        return $this->resource->ipv4[0] ?? null;
    }

    public function toFcm($notifiable): ?array
    {
        return [
            'title' => "VPS ({$this->resource->label}) password reset",
            'body'  => 'A new root password was sent to your email.',
            'data'  => ['type' => 'linode_vps', 'linode_resource_id' => $this->resource->id],
        ];
    }

    public function toSms($notifiable): ?string
    {
        $tenant = $this->resource->tenant;

        return "Root password ya VPS yako ({$this->resource->label}) imebadilishwa kama ulivyoomba. Password mpya imetumwa kwenye email yako. — " . ($tenant?->name ?? 'MoBilling');
    }

    public function toWhatsApp($notifiable): ?string
    {
        $tenant = $this->resource->tenant;

        return "🔑 Root password ya VPS yako ({$this->resource->label}) imebadilishwa kama ulivyoomba. Password mpya imetumwa kwenye email yako. — " . ($tenant?->name ?? 'MoBilling');
    }

    public function toMail($notifiable): MailMessage
    {
        $tenant = $this->resource->tenant;

        $mail = (new MailMessage)
            ->subject("Your VPS ({$this->resource->label}) root password has been reset")
            ->greeting("Dear {$this->properCase($notifiable->name)},")
            ->line('As requested, the root password for your VPS has been reset. This is the only time the new password is sent — please save it now.')
            ->line('---')
            ->line('**Server Information**')
            ->line("Label: {$this->resource->label}")
            ->line('IP Address: ' . ($this->ip() ?: '—'))
            ->line('---')
            ->line('**Login Details**')
            ->line('Username: root')
            ->line("Password: {$this->rootPassword}")
            ->line('_Please change this password after your first login._')
            ->line("SSH: ssh root@{$this->ip()}")
            ->line('---')
            ->line('The server rebooted as part of this reset and is now back online.')
            ->line('Thank you for choosing us.');

        return $this->applyBranding($mail, $tenant);
    }
}
