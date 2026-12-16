<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Unified schema v1.16 (16 December 2026), hand-written for databases built before it: the account that matches a
 * checklist visitor, and the Arabic display name of an account (X13.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('web_accounts', 'display_name_ar')) {
            Schema::table('web_accounts', fn (Blueprint $table) => $table->string('display_name_ar', 255)->nullable()->after('username'));
        }
        if (! Schema::hasColumn('checklist_members', 'account_id')) {
            Schema::table('checklist_members', function (Blueprint $table) {
                $table->unsignedBigInteger('account_id')->nullable()->after('checklist_position_id');
                $table->index('account_id', 'checklist_members_account_id_ix');
                $table->foreign('account_id', 'checklist_members_account_id_fk')->references('id')->on('web_accounts')->restrictOnDelete()->restrictOnUpdate();
            });
        }
    }

    public function down(): void
    {
        Schema::table('checklist_members', function (Blueprint $table) {
            $table->dropForeign('checklist_members_account_id_fk');
            $table->dropIndex('checklist_members_account_id_ix');
            $table->dropColumn('account_id');
        });
        Schema::table('web_accounts', fn (Blueprint $table) => $table->dropColumn('display_name_ar'));
    }
};
