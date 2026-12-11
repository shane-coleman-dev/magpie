<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Listings first seen on a paid source (JobLeads, FlexJobs): where the
 * same job is posted for free, found after a Strong/Moderate score.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->string('original_url', 2048)->nullable();
            $table->string('original_status', 20)->nullable();
            $table->text('original_note')->nullable();
            $table->unsignedTinyInteger('original_attempts')->default(0);
            $table->timestamp('original_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn(['original_url', 'original_status', 'original_note', 'original_attempts', 'original_checked_at']);
        });
    }
};
