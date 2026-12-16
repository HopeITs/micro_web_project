<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Unified schema v1.14 (14 December 2026), hand-written for databases built before it: the volunteer responsible for a
 * project (X13). A database created from the v1.14 migrations already has the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('projects', 'responsible_account_id')) {
            return;
        }
        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedBigInteger('responsible_account_id')->nullable()->after('edited_by_account_id');
            $table->index('responsible_account_id', 'projects_responsible_account_id_ix');
            $table->foreign('responsible_account_id', 'projects_responsible_account_id_fk')->references('id')->on('web_accounts')->restrictOnDelete()->restrictOnUpdate();
        });
    }

    /**
     * Nothing to undo here: the column, its index and its key belong to the v1.14 base migrations, which drop them on their
     * way down (000099 the key, 000004 the table). Dropping them here as well made 000099's rollback fail on MySQL
     * ("Can't DROP 'projects_responsible_account_id_fk'"), on a fresh database and on one built before v1.14 alike.
     */
    public function down(): void {}
};
