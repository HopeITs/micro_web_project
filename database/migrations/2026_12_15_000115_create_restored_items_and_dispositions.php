<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * X14 — approved unified schema v1.15, 15 December 2026.
 * SHA-256: 79790e65956cafa4dca0a71303748f86eaf023f549df5b65be17e4f5e67d3cc4.
 * Existing deployed migrations stay unchanged. No historical business rows are imported here.
 */
return new class extends Migration
{
    // SQLite must be able to rebuild a table when adding/removing the circular foreign key.
    public $withinTransaction = false;

    public function up(): void
    {
        // A future full generator run may already include this approved column in the base schema.
        if (! Schema::hasColumn('purchases', 'is_historical')) {
            Schema::table('purchases', function (Blueprint $table) {
                $table->boolean('is_historical')->default(false);
            });
        }

        Schema::create('restored_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('city_id');
            $table->integer('legacy_id')->nullable();
            $table->unsignedBigInteger('purchase_id');
            $table->unsignedBigInteger('source_project_id');
            $table->unsignedBigInteger('source_disposition_id')->nullable();
            $table->unsignedInteger('quantity');
            $table->date('recovered_on')->nullable();
            $table->text('description')->nullable();
            $table->decimal('current_new_price', 15, 2)->nullable();
            $table->decimal('current_used_price', 15, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->date('priced_on')->nullable();
            $table->text('notes')->nullable();
            $table->char('operation_key', 64);
            $table->char('request_hash', 64);
            $table->char('import_key', 64)->nullable();
            $table->json('source_refs')->nullable();
            $table->unsignedInteger('lock_version');
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
            $table->unique('operation_key', 'restored_items_operation_key_uq');
            $table->unique('import_key', 'restored_items_import_key_uq');
            $table->unique(['city_id', 'legacy_id'], 'restored_items_city_id_legacy_id_uq');
            $table->index(['city_id', 'recovered_on'], 'restored_items_city_id_recovered_on_ix');
            $table->index(['purchase_id', 'source_disposition_id'], 'restored_items_purchase_id_source_disposition_id_ix');
            $table->index('source_project_id', 'restored_items_source_project_id_ix');
            $table->index('source_disposition_id', 'restored_items_source_disposition_id_ix');
            $table->foreign('city_id', 'restored_items_city_id_fk')->references('id')->on('cities')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('purchase_id', 'restored_items_purchase_id_fk')->references('id')->on('purchases')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('source_project_id', 'restored_items_source_project_id_fk')->references('id')->on('projects')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::create('restored_dispositions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('city_id');
            $table->integer('legacy_id')->nullable();
            $table->unsignedBigInteger('restored_item_id');
            $table->enum('kind', ['sale', 'free', 'destroy']);
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('target_project_id')->nullable();
            $table->string('recipient_name', 255)->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->date('occurred_on')->nullable();
            $table->text('notes')->nullable();
            $table->char('operation_key', 64);
            $table->char('request_hash', 64);
            $table->char('import_key', 64)->nullable();
            $table->json('source_refs')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
            $table->unique('operation_key', 'restored_dispositions_operation_key_uq');
            $table->unique('import_key', 'restored_dispositions_import_key_uq');
            $table->unique(['city_id', 'legacy_id'], 'restored_dispositions_city_id_legacy_id_uq');
            $table->index(['restored_item_id', 'kind'], 'restored_dispositions_restored_item_id_kind_ix');
            $table->index('target_project_id', 'restored_dispositions_target_project_id_ix');
            $table->index(['city_id', 'occurred_on'], 'restored_dispositions_city_id_occurred_on_ix');
            $table->foreign('city_id', 'restored_dispositions_city_id_fk')->references('id')->on('cities')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('restored_item_id', 'restored_dispositions_restored_item_id_fk')->references('id')->on('restored_items')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign('target_project_id', 'restored_dispositions_target_project_id_fk')->references('id')->on('projects')->restrictOnDelete()->restrictOnUpdate();
        });

        Schema::table('restored_items', function (Blueprint $table) {
            $table->foreign('source_disposition_id', 'restored_items_source_disposition_id_fk')->references('id')->on('restored_dispositions')->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        // Remove the back-reference before either end of the recovery/disposition chain is dropped.
        Schema::table('restored_items', function (Blueprint $table) {
            $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite'
                ? ['source_disposition_id']
                : 'restored_items_source_disposition_id_fk');
        });
        Schema::dropIfExists('restored_dispositions');
        Schema::dropIfExists('restored_items');
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn('is_historical');
        });
    }
};
