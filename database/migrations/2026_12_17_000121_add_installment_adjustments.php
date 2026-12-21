<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Unified schema v1.18 (17 December 2026), hand-written for databases built before it: instalment adjustments (waived, canceled,
 * compensating, split, postponed) and the waivers table (X15). No mobile or national number is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('installment_waivers')) {
            Schema::create('installment_waivers', function (Blueprint $table) {
                $table->id('id');
                $table->unsignedBigInteger('city_id');
                $table->index('city_id', 'installment_waivers_city_id_ix');
                $table->integer('legacy_id')->nullable();
                $table->enum('scope', ['city', 'group', 'project']);
                $table->unsignedBigInteger('donor_group_id')->nullable();
                $table->unsignedBigInteger('project_id')->nullable();
                $table->date('period_from');
                $table->date('period_to');
                $table->string('reason', 255);
                $table->text('message_text')->nullable();
                $table->string('notify_email', 255)->nullable();
                $table->dateTime('notified_at')->nullable();
                $table->unsignedBigInteger('created_by_account_id')->nullable();
                $table->dateTime('applied_at')->nullable();
                $table->dateTime('reverted_at')->nullable();
                $table->unsignedBigInteger('reverted_by_account_id')->nullable();
                $table->dateTime('created_at')->nullable();
                $table->dateTime('updated_at')->nullable();
                $table->dateTime('deleted_at')->nullable();
                $table->unique(['city_id', 'legacy_id'], 'installment_waivers_city_id_legacy_id_uq');
                $table->index('donor_group_id', 'installment_waivers_donor_group_id_ix');
                $table->index('project_id', 'installment_waivers_project_id_ix');
                $table->foreign('city_id', 'installment_waivers_city_id_fk')->references('id')->on('cities')->restrictOnDelete()->restrictOnUpdate();
                $table->foreign('donor_group_id', 'installment_waivers_donor_group_id_fk')->references('id')->on('donor_groups')->restrictOnDelete()->restrictOnUpdate();
                $table->foreign('project_id', 'installment_waivers_project_id_fk')->references('id')->on('projects')->restrictOnDelete()->restrictOnUpdate();
                $table->foreign('created_by_account_id', 'installment_waivers_created_by_fk')->references('id')->on('web_accounts')->restrictOnDelete()->restrictOnUpdate();
                $table->foreign('reverted_by_account_id', 'installment_waivers_reverted_by_fk')->references('id')->on('web_accounts')->restrictOnDelete()->restrictOnUpdate();
            });
        }
        if (! Schema::hasColumn('loan_installments', 'adjustment')) {
            Schema::table('loan_installments', function (Blueprint $table) {
                $table->enum('adjustment', ['waived', 'canceled'])->nullable();
                $table->enum('kind', ['makeup', 'split'])->nullable();
                $table->unsignedBigInteger('origin_id')->nullable();
                $table->date('original_due_on')->nullable();
                $table->unsignedBigInteger('waiver_id')->nullable();
                $table->index('origin_id', 'loan_installments_origin_id_ix');
                $table->index('waiver_id', 'loan_installments_waiver_id_ix');
                $table->foreign('origin_id', 'loan_installments_origin_id_fk')->references('id')->on('loan_installments')->restrictOnDelete()->restrictOnUpdate();
                $table->foreign('waiver_id', 'loan_installments_waiver_id_fk')->references('id')->on('installment_waivers')->restrictOnDelete()->restrictOnUpdate();
            });
        }
    }

    public function down(): void
    {
        Schema::table('loan_installments', function (Blueprint $table) {
            $table->dropForeign('loan_installments_origin_id_fk');
            $table->dropForeign('loan_installments_waiver_id_fk');
            $table->dropIndex('loan_installments_origin_id_ix');
            $table->dropIndex('loan_installments_waiver_id_ix');
            $table->dropColumn(['adjustment', 'kind', 'origin_id', 'original_due_on', 'waiver_id']);
        });
        Schema::dropIfExists('installment_waivers');
    }
};
