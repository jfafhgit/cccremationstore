<?php

namespace App\Models;

use App\Enums\StoreUserRole;
use App\Notifications\StoreStaffInvitationNotification;
use Database\Factories\StoreUserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * A funeral home staff member. Staff sign in through WorkOS only; one login
 * can have access to several locations, with its own role at each.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $workos_id
 * @property Carbon|null $invited_at
 * @property Carbon|null $invitation_accepted_at
 */
class StoreUser extends Authenticatable
{
    /** @use HasFactory<StoreUserFactory> */
    use HasFactory, Notifiable;

    /**
     * Staff logins have no "remember me" token: sessions come from WorkOS.
     *
     * @var string
     */
    protected $rememberTokenName = '';

    protected $fillable = [
        'name',
        'email',
    ];

    protected $hidden = [
        'workos_id',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'invited_at' => 'datetime',
            'invitation_accepted_at' => 'datetime',
        ];
    }

    /**
     * The locations this login can sign in to.
     *
     * @return BelongsToMany<Store, $this, StoreMembership, 'membership'>
     */
    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'store_memberships')
            ->using(StoreMembership::class)
            ->as('membership')
            ->withPivot('id', 'role', 'receives_order_emails')
            ->withTimestamps();
    }

    /**
     * This login's role at the store, or null when it has no access there.
     */
    public function roleAt(Store $store): ?StoreUserRole
    {
        return StoreMembership::query()
            ->where('store_user_id', $this->id)
            ->where('store_id', $store->id)
            ->first()
            ?->role;
    }

    public function belongsToStore(Store $store): bool
    {
        return $this->roleAt($store) !== null;
    }

    public function isOwnerOf(Store $store): bool
    {
        return $this->roleAt($store) === StoreUserRole::Owner;
    }

    /**
     * Whether this staff member has signed in through WorkOS at least once.
     */
    public function hasAcceptedInvitation(): bool
    {
        return $this->invitation_accepted_at !== null;
    }

    /**
     * Email an invitation to sign in at the store. The link needs no token:
     * access comes from the admin adding this email to the store, and the
     * first WorkOS sign-in with that verified email claims the login.
     */
    public function sendInvitation(Store $store, User $invitedBy): void
    {
        $this->forceFill(['invited_at' => now()])->save();

        $this->notify(new StoreStaffInvitationNotification($this, $store, $invitedBy));
    }
}
