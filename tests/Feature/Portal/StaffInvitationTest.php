<?php

use App\Enums\StoreStatus;
use App\Models\Store;
use App\Models\StoreUser;
use App\Models\User;
use App\Notifications\StoreStaffInvitationNotification;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['name' => 'Jamie Admin']);
});

describe('sending invitations', function () {
    beforeEach(function () {
        Notification::fake();
        $this->actingAs($this->admin);
    });

    test('adding a staff login to a live store emails them a link to sign in there through WorkOS', function () {
        $store = Store::factory()->create(['name' => 'Riverside Cremation', 'slug' => 'riverside']);

        Livewire::test('pages::admin.stores.show', ['store' => $store])
            ->set('staffName', 'Jordan Lee')
            ->set('staffEmail', 'jordan@example.com')
            ->call('createStaffUser')
            ->assertHasNoErrors();

        $storeUser = $store->staff()->where('email', 'jordan@example.com')->sole();
        expect($storeUser->hasAcceptedInvitation())->toBeFalse()
            ->and($storeUser->invited_at)->not->toBeNull();

        $mail = null;
        Notification::assertSentTo($storeUser, StoreStaffInvitationNotification::class, function ($notification) use ($storeUser, &$mail) {
            $mail = $notification->toMail($storeUser);

            return true;
        });

        expect($mail->subject)->toBe("You're invited to the Riverside Cremation staff portal")
            ->and($mail->actionUrl)->toBe(route('staff-sso.redirect', ['store' => 'riverside']))
            ->and(implode(' ', $mail->introLines))->toContain('Jamie Admin')
            ->and(implode(' ', $mail->outroLines))->toContain('jordan@example.com');
    });

    test('a draft store holds invitations back until it goes live', function () {
        $store = Store::factory()->draft()->create();

        $component = Livewire::test('pages::admin.stores.show', ['store' => $store])
            ->set('staffName', 'Jordan Lee')
            ->set('staffEmail', 'jordan@example.com')
            ->call('createStaffUser');

        $storeUser = $store->staff()->sole();
        Notification::assertNothingSent();

        $component->set('status', StoreStatus::Active->value)->call('save')->assertHasNoErrors();

        Notification::assertSentTo($storeUser, StoreStaffInvitationNotification::class);
    });

    test('resending an invitation emails it again and updates the invited date', function () {
        $store = Store::factory()->create();
        $storeUser = StoreUser::factory()->forStore($store)->invited()->create();
        $this->travel(3)->days();

        Livewire::test('pages::admin.stores.show', ['store' => $store])
            ->call('sendStaffInvitation', $storeUser->id);

        Notification::assertSentTo($storeUser, StoreStaffInvitationNotification::class);
        expect($storeUser->fresh()->invited_at->isToday())->toBeTrue();
    });

    test('staff who have already signed in cannot be sent another invitation', function () {
        $store = Store::factory()->create();
        $storeUser = StoreUser::factory()->forStore($store)->create();

        Livewire::test('pages::admin.stores.show', ['store' => $store])
            ->call('sendStaffInvitation', $storeUser->id)
            ->assertNotFound();

        Notification::assertNothingSent();
    });

    test('the invitation email escapes the names it shows', function () {
        $store = Store::factory()->create(['name' => '<script>alert(1)</script> Home']);
        $storeUser = StoreUser::factory()->forStore($store)->invited()->create(['name' => '<b>Jordan</b>']);

        $html = (string) (new StoreStaffInvitationNotification($storeUser, $store, $this->admin))->toMail($storeUser)->render();

        expect($html)->not->toContain('<script>alert(1)</script>')
            ->not->toContain('<b>Jordan</b>')
            ->toContain('&lt;b&gt;Jordan&lt;/b&gt;');
    });
});
