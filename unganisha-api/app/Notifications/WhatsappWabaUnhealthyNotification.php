<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The +255 689 011 111 WhatsApp Business Account has a problem (quality rating dropped, the
 * lead_check_in template lost approval, or recent cadence/broadcast sends are failing) --
 * every automated follow-up and broadcast send through it is affected until this is fixed.
 */
class WhatsappWabaUnhealthyNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param string[] $issues */
    public function __construct(public array $issues) {}

    private function summary(): string
    {
        return implode('; ', $this->issues);
    }

    public function via($notifiable): array
    {
        return ['database', 'mail', \App\Channels\FcmChannel::class];
    }

    public function toFcm($notifiable): ?array
    {
        return [
            'title' => 'WhatsApp (+255 689 011 111) needs attention',
            'body'  => $this->summary(),
            'data'  => ['type' => 'whatsapp_waba_unhealthy'],
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('WhatsApp Business Account needs attention (+255 689 011 111)')
            ->greeting("Hi {$notifiable->name},")
            ->line('The WhatsApp number used for lead follow-up and broadcast has one or more problems:');
        foreach ($this->issues as $issue) {
            $mail->line('- ' . $issue);
        }

        return $mail->line('Automated follow-up messages and WhatsApp broadcasts may be failing silently until this is resolved.')
            ->action('Open WhatsApp Contacts', url('/whatsapp-contacts'));
    }

    public function toArray($notifiable): array
    {
        return [
            'type'    => 'whatsapp_waba_unhealthy',
            'title'   => 'WhatsApp (+255 689 011 111) needs attention',
            'message' => $this->summary(),
            'url'     => '/whatsapp-contacts',
        ];
    }
}
