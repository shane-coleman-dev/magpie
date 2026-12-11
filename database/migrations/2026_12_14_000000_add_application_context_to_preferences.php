<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's "context" (2026-12-11): experience, notes and lessons that
 * aren't on the resume, drawn on alongside it when drafting application
 * answers. Empty = drafts use the resume alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('preferences', function (Blueprint $table) {
            $table->text('application_context')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('preferences', function (Blueprint $table) {
            $table->dropColumn('application_context');
        });
    }
};
