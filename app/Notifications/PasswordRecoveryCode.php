<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PasswordRecoveryCode extends Notification
{
    use Queueable;

    public function __construct(public string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Código de recuperación de contraseña')
            ->line('Tu código de recuperación es:')
            ->line($this->code)
            ->line('Este código vence en 10 minutos y solo se puede usar una vez.')
            ->line('Si no solicitaste este cambio, puedes ignorar este mensaje.');
    }
}
