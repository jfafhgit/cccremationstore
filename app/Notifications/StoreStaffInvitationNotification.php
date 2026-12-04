<?php

namespace App\Notifications;

use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to a funeral home staff member when a platform admin gives their email
 * access to a store. The link starts a Treasured Memories (WorkOS) sign-in for
 * that store, where they sign in or create their login with this email.
 */
class StoreStaffInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly StoreUser $storeUser,
        private readonly Store $store,
        private readonly User $invitedBy,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $storeName = $this->store->name;

        return (new MailMessage)
            ->subject("You're invited to the {$storeName} staff portal")
            ->greeting("Hi {$this->storeUser->name},")
            ->line("{$this->invitedBy->name} from ".config('app.name')." has set up a staff login for you at {$storeName}.")
            ->line($this->storeUser->isOwnerOf($this->store)
                ? 'As the account owner, you can see your online orders, connect your Stripe account to receive payments, and manage billing.'
                : 'You can see and follow up on your online orders.')
            ->action('Sign in to the staff portal', route('staff-sso.redirect', ['store' => $this->store->slug]))
            ->line("Sign in with Treasured Memories using this email address ({$this->storeUser->email}). If you don't have a Treasured Memories login yet, you can create one on the sign-in screen.")
            ->line("If you weren't expecting this, you can ignore this email.");
    }
}
