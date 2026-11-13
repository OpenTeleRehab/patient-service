<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * laravel-activitylog v5 stores tracked model changes in `attribute_changes`, and keeps
     * `properties` for custom data only. The existing rows only hold changes, so they move as-is.
     */
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->renameColumn('properties', 'attribute_changes');
        });

        Schema::table('activity_log', function (Blueprint $table) {
            $table->json('properties')->nullable()->after('attribute_changes');
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropColumn('properties');
        });

        Schema::table('activity_log', function (Blueprint $table) {
            $table->renameColumn('attribute_changes', 'properties');
        });
    }
};
