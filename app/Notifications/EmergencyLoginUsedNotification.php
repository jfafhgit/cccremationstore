<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to every super admin whenever an emergency sign-in link is used, so
 * an unexpected use is noticed straight away.
 */
class EmergencyLoginUsedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly User $signedInUser, private readonly string $ipAddress) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Emergency admin sign-in used — Planning by Treasured Memories')
            ->greeting('An emergency sign-in link was just used.')
            ->line("Account: {$this->signedInUser->name} ({$this->signedInUser->email})")
            ->line("IP address: {$this->ipAddress}")
            ->line('These links bypass WorkOS and can only be created on the server. If nobody on your team expected this, treat it as a security incident.');
    }
}
