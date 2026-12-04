<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store staff now sign in through WorkOS only, so their logins no longer
     * hold a password, a "remember me" token or a choose-your-password
     * invitation token, and there are no staff password resets.
     */
    public function up(): void
    {
        Schema::table('store_users', function (Blueprint $table): void {
            $table->dropColumn(['password', 'remember_token', 'invitation_token']);
        });

        Schema::dropIfExists('store_user_password_reset_tokens');
    }

    public function down(): void
    {
        Schema::table('store_users', function (Blueprint $table): void {
            $table->string('password')->nullable()->after('email');
            $table->rememberToken();
            $table->string('invitation_token', 64)->nullable();
        });

        Schema::create('store_user_password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }
};
