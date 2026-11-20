<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A patient can be signed in on several devices: each gets its own FCM (and iOS VoIP) token, as in the
     * therapist service.
     */
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('fcm_token')->index();
            $table->string('voip_token')->nullable()->index();
            $table->string('device_id')->nullable()->unique();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        $now = Carbon::now();

        DB::table('users')
            ->whereNotNull('firebase_token')
            ->where('firebase_token', '<>', '')
            ->select(['id', 'firebase_token', 'voip_token'])
            ->orderBy('id')
            ->chunk(500, function ($users) use ($now) {
                DB::table('devices')->insert($users->map(fn ($user) => [
                    'user_id' => $user->id,
                    'fcm_token' => $user->firebase_token,
                    'voip_token' => $user->voip_token,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['firebase_token', 'voip_token']);
        });
    }

    /**
     * Reverse the migrations: each user keeps the token of their most recently registered device.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('firebase_token')->nullable();
            $table->string('voip_token')->nullable()->after('firebase_token');
        });

        DB::table('devices')->orderBy('updated_at')->orderBy('id')->chunk(500, function ($devices) {
            foreach ($devices as $device) {
                DB::table('users')->where('id', $device->user_id)->update([
                    'firebase_token' => $device->fcm_token,
                    'voip_token' => $device->voip_token,
                ]);
            }
        });

        Schema::dropIfExists('devices');
    }
};
