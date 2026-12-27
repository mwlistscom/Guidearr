<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run once more when the current run finishes.
     *
     * A guide built from other providers' data (Combined, Schedules Direct) is asked to rebuild when
     * one of those finishes refreshing. If that happens mid-build, the request used to be dropped
     * (a run in flight is never reset), so the guide missed the new data until the next night.
     */
    public function up(): void
    {
        Schema::table('feed_queue', function (Blueprint $table) {
            $table->boolean('rerun')->default(false)->after('state');
        });
    }

    public function down(): void
    {
        Schema::table('feed_queue', function (Blueprint $table) {
            $table->dropColumn('rerun');
        });
    }
};
