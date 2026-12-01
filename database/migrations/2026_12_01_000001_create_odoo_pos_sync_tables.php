<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ops_odoo_checkpoints')) {
            Schema::create('ops_odoo_checkpoints', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('company_id');
                $table->string('odoo_database', 63);
                $table->unsignedInteger('odoo_company_id');
                $table->string('cursor_write_date', 19)->nullable();
                $table->unsignedBigInteger('cursor_order_id')->default(0);
                $table->dateTime('activated_at');
                $table->dateTime('last_sync_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();
                $table->unique(['company_id', 'odoo_database', 'odoo_company_id'], 'ops_odoo_checkpoint_source');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('ops_odoo_orders')) {
            Schema::create('ops_odoo_orders', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('company_id');
                $table->string('odoo_database', 63);
                $table->unsignedInteger('odoo_company_id');
                $table->unsignedBigInteger('odoo_order_id');
                $table->string('source_reference', 191)->nullable();
                $table->unsignedInteger('invoice_id')->nullable();
                $table->unsignedInteger('client_id')->nullable();
                $table->decimal('total', 20, 6)->nullable();
                $table->char('payload_hash', 64)->nullable();
                $table->string('status', 24)->default('pending');
                $table->text('last_error')->nullable();
                $table->dateTime('processed_at')->nullable();
                $table->timestamps();
                $table->unique(['odoo_database', 'odoo_company_id', 'odoo_order_id'], 'ops_odoo_order_source');
                $table->index(['company_id', 'status'], 'ops_odoo_order_status');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('ops_odoo_payments')) {
            Schema::create('ops_odoo_payments', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('company_id');
                $table->string('odoo_database', 63);
                $table->unsignedInteger('odoo_company_id');
                $table->unsignedBigInteger('odoo_payment_id');
                $table->unsignedBigInteger('odoo_order_id');
                $table->unsignedInteger('invoice_id')->nullable();
                $table->unsignedInteger('payment_id')->nullable();
                $table->string('payment_method', 30)->nullable();
                $table->decimal('amount', 20, 6)->default(0);
                $table->string('status', 24)->default('pending');
                $table->timestamps();
                $table->unique(['odoo_database', 'odoo_company_id', 'odoo_payment_id'], 'ops_odoo_payment_source');
                $table->index(['company_id', 'odoo_order_id'], 'ops_odoo_payment_order');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('ops_odoo_customers')) {
            Schema::create('ops_odoo_customers', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('company_id');
                $table->string('odoo_database', 63);
                $table->unsignedInteger('odoo_company_id');
                $table->unsignedBigInteger('odoo_partner_id')->default(0);
                $table->unsignedInteger('client_id');
                $table->timestamps();
                $table->unique(['company_id', 'odoo_database', 'odoo_company_id', 'odoo_partner_id'], 'ops_odoo_customer_source');
                $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_odoo_customers');
        Schema::dropIfExists('ops_odoo_payments');
        Schema::dropIfExists('ops_odoo_orders');
        Schema::dropIfExists('ops_odoo_checkpoints');
    }
};
