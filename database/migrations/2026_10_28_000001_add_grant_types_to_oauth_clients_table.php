<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Passport 13 derives the grant types of clients without a `grant_types` value from the old
     * flag columns, and counts every confidential client without an owner as a client_credentials
     * client. Its token guard then rejects tokens whose user id equals such a client's id, which
     * would lock out e.g. user 3 holding a token of personal access client 3. Store the grant
     * types each client was actually created for.
     */
    public function up(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->text('grant_types')->nullable()->after('provider');
        });

        DB::table('oauth_clients')->where('personal_access_client', true)
            ->update(['grant_types' => json_encode(['personal_access'])]);
        DB::table('oauth_clients')->where('password_client', true)
            ->update(['grant_types' => json_encode(['password', 'refresh_token'])]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->dropColumn('grant_types');
        });
    }
};
