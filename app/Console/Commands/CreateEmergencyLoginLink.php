<?php

namespace App\Console\Commands;

use App\Http\Controllers\Admin\EmergencyLoginController;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

#[Signature('admin:emergency-login {email : The super admin\'s email address}')]
#[Description('Create a single-use link that signs a super admin in without WorkOS')]
class CreateEmergencyLoginLink extends Command
{
    /**
     * For when WorkOS is down and nobody can reach the admin area. Only super
     * admins can get a link.
     */
    public function handle(): int
    {
        $user = User::where('email', Str::lower($this->argument('email')))
            ->where('is_super_admin', true)
            ->first();

        if (! $user) {
            $this->components->error('No super admin has that email address.');

            return self::FAILURE;
        }

        Log::warning('Emergency admin sign-in link created.', ['user_id' => $user->id, 'email' => $user->email]);

        $this->components->info('Single-use link, valid for '.EmergencyLoginController::LINK_LIFETIME_MINUTES.' minutes:');
        $this->line(EmergencyLoginController::linkFor($user));

        return self::SUCCESS;
    }
}
