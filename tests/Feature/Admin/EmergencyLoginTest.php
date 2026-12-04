<?php

use App\Models\User;
use App\Notifications\EmergencyLoginUsedNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;

/**
 * Runs the command the way a super admin would on the server and returns the
 * link it prints.
 */
function createEmergencyLoginLink(string $email): string
{
    Artisan::call('admin:emergency-login', ['email' => $email]);

    preg_match('#https?://\S+/emergency-login/\S+#', Artisan::output(), $matches);

    return $matches[0];
}

test('a super admin can sign in with an emergency link and every super admin is told', function () {
    Notification::fake();
    $superAdmin = User::factory()->superAdmin()->create(['email' => 'owner@example.com']);
    $otherSuperAdmin = User::factory()->superAdmin()->create();
    $admin = User::factory()->create();

    $this->get(createEmergencyLoginLink('Owner@Example.com'))
        ->assertRedirect(route('admin.stores.index'))
        ->assertSessionHas('emergency_login', true);

    $this->assertAuthenticatedAs($superAdmin);
    Notification::assertSentTo([$superAdmin, $otherSuperAdmin], EmergencyLoginUsedNotification::class);
    Notification::assertNotSentTo($admin, EmergencyLoginUsedNotification::class);
});

test('the command will not create a link for anyone but a super admin', function () {
    $admin = User::factory()->create();

    $this->artisan('admin:emergency-login', ['email' => $admin->email])
        ->expectsOutputToContain('No super admin has that email address.')
        ->doesntExpectOutputToContain('emergency-login/')
        ->assertFailed();
});

test('an emergency link works only once', function () {
    Notification::fake();
    $link = createEmergencyLoginLink(User::factory()->superAdmin()->create()->email);

    $this->get($link)->assertRedirect(route('admin.stores.index'));
    auth()->logout();

    $this->get($link)->assertForbidden();
    $this->assertGuest();
});

test('an emergency link expires after fifteen minutes', function () {
    $link = createEmergencyLoginLink(User::factory()->superAdmin()->create()->email);

    $this->travel(16)->minutes();

    $this->get($link)->assertForbidden();
    $this->assertGuest();
});

test('an emergency link stops working if its owner is no longer a super admin', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $link = createEmergencyLoginLink($superAdmin->email);

    $superAdmin->forceFill(['is_super_admin' => false])->save();

    $this->get($link)->assertForbidden();
    $this->assertGuest();
});

test('a made-up emergency link is refused', function () {
    $this->get(route('emergency-login', ['token' => str_repeat('a', 64)]))->assertForbidden();
    $this->assertGuest();
});

test('the emergency sign-in email escapes the account name', function () {
    $user = User::factory()->superAdmin()->make(['name' => "O'Reilly <script>alert('xss')</script>"]);

    $content = (string) (new EmergencyLoginUsedNotification($user, '203.0.113.5'))->toMail($user)->render();

    expect($content)
        ->toContain('&lt;script&gt;')
        ->not->toContain("<script>alert('xss')</script>");
});
