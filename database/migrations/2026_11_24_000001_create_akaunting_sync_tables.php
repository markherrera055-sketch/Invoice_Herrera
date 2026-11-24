<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice Ninja -> Akaunting sync state (additive).
 *
 *  - ops_akaunting_links: one row per synchronized record: local key, Akaunting
 *    id, fingerprint of the last payload sent, sync status and last error.
 *  - ops_receipts.method: the billing payment method key (cash, gcash, maya,
 *    bank_transfer, check, card). Invoice Ninja stores GCash and Maya with the
 *    same payment type, so the key is kept next to the official receipt.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ops_akaunting_links')) {
            Schema::create('ops_akaunting_links', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('company_id');
                $table->string('entity', 20);          // contact | invoice | transaction | credit
                $table->string('local_key', 120);      // client id, invoice id, "p<payment>:i<invoice>", credit id
                $table->unsignedInteger('local_id')->nullable(); // client / invoice / payment id (for lookups)
                $table->unsignedBigInteger('remote_id')->nullable();
                $table->string('remote_number', 120)->nullable(); // document / transaction number in Akaunting
                $table->string('external_ref', 120)->nullable();  // contact reference / invoice order_number / payment reference
                $table->char('fingerprint', 64)->nullable();     // sha256 of the last payload Akaunting accepted
                // pending | synced | mismatch (accepted but values differ) | needs_review | failed | skipped
                $table->string('status', 16)->default('pending');
                $table->json('details')->nullable();            // reconciliation: billing vs Akaunting values
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->timestamp('last_attempt_at')->nullable();
                $table->timestamp('synced_at')->nullable();    // last successful (reconciled) sync
                $table->timestamps();
                $table->unique(['company_id', 'entity', 'local_key']);
                $table->index(['company_id', 'status']);
                $table->index(['entity', 'local_id']);
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (Schema::hasTable('ops_receipts') && ! Schema::hasColumn('ops_receipts', 'method')) {
            Schema::table('ops_receipts', function (Blueprint $table) {
                $table->string('method', 30)->nullable()->after('currency_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ops_receipts', 'method')) {
            Schema::table('ops_receipts', function (Blueprint $table) {
                $table->dropColumn('method');
            });
        }

        Schema::dropIfExists('ops_akaunting_links');
    }
};
