<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class ResetPasswordMail extends Notification
{
    use Queueable, SerializesModels;

    public string $token;

    public string $resetUrl;

    public function __construct(string $token, string $resetUrl)
    {
        $this->token = $token;
        $this->resetUrl = $resetUrl;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $fullName = $notifiable->full_name ?? $notifiable->name ?? null;
        $siteTitle = config('app.name', 'Flazpedia');

        $message = (new MailMessage)
            ->subject('Lupa Password ' . $siteTitle)
            ->line($fullName ? 'Haii, **' . $fullName . '**' : 'Haii,')
            ->line('Klik tombol dibawah untuk reset password baru, jangan sampai melebihi 60 menit ya')
            ->action('Reset password', $this->resetUrl)
            ->line('Jika Anda tidak meminta reset password, abaikan email ini.')
            ->line('&mdash; ' . $siteTitle);

        return $message;
    }
}
