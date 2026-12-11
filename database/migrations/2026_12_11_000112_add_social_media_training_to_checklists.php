<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Unified schema v1.12 (11 December 2026), hand-written for databases built before it: the social media training of the
 * Checklist, shaped as the management training. A database created from the v1.12 migrations already has the columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('checklists', 'has_social_media_training')) {
            return;
        }
        Schema::table('checklists', function (Blueprint $table) {
            $table->boolean('has_social_media_training')->nullable()->after('management_training_result');
            $table->string('social_media_trainer', 255)->nullable()->after('has_social_media_training');
            $table->string('social_media_training_place', 255)->nullable()->after('social_media_trainer');
            $table->date('social_media_training_date')->nullable()->after('social_media_training_place');
            $table->text('social_media_training_result')->nullable()->after('social_media_training_date');
        });
    }

    public function down(): void
    {
        Schema::table('checklists', fn (Blueprint $table) => $table->dropColumn(['has_social_media_training', 'social_media_trainer', 'social_media_training_place', 'social_media_training_date', 'social_media_training_result']));
    }
};
