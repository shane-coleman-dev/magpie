<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            // Browser tier retry bookkeeping: how many times the listing
            // has been sent to the browser, and when last. Capped by
            // magpie.browser.max_attempts so a page that stays walled
            // isn't re-fetched every run forever.
            $table->unsignedTinyInteger('browser_attempts')->default(0);
            $table->timestamp('browser_attempted_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn(['browser_attempts', 'browser_attempted_at']);
        });
    }
};
