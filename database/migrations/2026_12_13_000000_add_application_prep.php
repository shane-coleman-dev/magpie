<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Application prep (owner's request, 2026-12-11): for Strong/Moderate
 * listings, step through the application form to find its questions and
 * keep draft answers as a comment on the listing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->string('apply_prep_status', 24)->nullable();
            $table->string('apply_prep_url', 2048)->nullable();
            $table->unsignedTinyInteger('apply_prep_attempts')->default(0);
            $table->timestamp('apply_prep_at')->nullable();
        });

        Schema::table('preferences', function (Blueprint $table) {
            // Name, email, phone, LinkedIn, website, location: the only
            // fields the scout may type into an application form.
            $table->json('application_profile')->nullable();
        });

        Schema::create('listing_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('listing_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 40);
            $table->string('author', 40)->default('magpie');
            $table->text('body');
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->index(['listing_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_comments');

        Schema::table('preferences', function (Blueprint $table) {
            $table->dropColumn('application_profile');
        });

        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn(['apply_prep_status', 'apply_prep_url', 'apply_prep_attempts', 'apply_prep_at']);
        });
    }
};
