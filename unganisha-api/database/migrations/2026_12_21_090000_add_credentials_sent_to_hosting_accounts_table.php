<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tracks whether the "your hosting is ready" welcome email/SMS/WhatsApp
     * (with login + password) actually reached the client, so staff can see
     * this on the invoice instead of just hoping ProvisionHostingAccount's
     * notify() call went through.
     */
    public function up(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $t) {
            $t->timestamp('credentials_sent_at')->nullable()->after('status');
            $t->text('credentials_send_error')->nullable()->after('credentials_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('hosting_accounts', function (Blueprint $t) {
            $t->dropColumn(['credentials_sent_at', 'credentials_send_error']);
        });
    }
};
