<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's two-gate "worth my time" rule: a free word-match
 * percentage before scoring (listings.match_percent, gated by
 * preferences.min_match_percent) and Claude's own 0-100 fit after it
 * (listing_scores.fit_percent, gated by preferences.min_fit_percent).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->unsignedTinyInteger('match_percent')->nullable();
        });

        Schema::table('listing_scores', function (Blueprint $table) {
            $table->unsignedTinyInteger('fit_percent')->nullable();
        });

        Schema::table('preferences', function (Blueprint $table) {
            $table->unsignedTinyInteger('min_match_percent')->default(20);
            $table->unsignedTinyInteger('min_fit_percent')->default(20);
        });
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn('match_percent'));
        Schema::table('listing_scores', fn (Blueprint $table) => $table->dropColumn('fit_percent'));
        Schema::table('preferences', fn (Blueprint $table) => $table->dropColumn(['min_match_percent', 'min_fit_percent']));
    }
};
