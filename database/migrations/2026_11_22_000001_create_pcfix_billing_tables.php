<?php

/**
 * PCFix Hub - Billing system (TO-BE billing processes on Invoice Ninja).
 *
 * Additive only: creates new tables and one nullable column on company_user.
 * No existing Invoice Ninja column is altered or dropped.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /* Billing role per user and company (RBAC for the billing console). */
        if (! Schema::hasColumn('company_user', 'ops_role')) {
            Schema::table('company_user', function (Blueprint $table) {
                $table->string('ops_role', 40)->nullable();
            });
        }

        /* Row-locked per-company numbering (billing jobs, official receipts). */
        Schema::create('ops_sequences', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->string('key', 40);
            $table->unsignedInteger('next_value')->default(1);
            $table->timestamps();
            $table->unique(['company_id', 'key']);
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
        });

        /* Standardized quotation templates (line-item bundles). */
        Schema::create('ops_quote_templates', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('name', 150);
            $table->string('category', 100)->nullable();
            $table->text('description')->nullable();
            $table->json('lines');
            $table->text('public_notes')->nullable();
            $table->text('terms')->nullable();
            $table->unsignedSmallInteger('valid_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['company_id', 'is_active']);
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
        });

        /*
         * Billing job: the billing account of one service job that lives in the
         * service/repair system (external_system + external_reference). It ties
         * that job to Invoice Ninja quotes, the invoice and the payments.
         */
        Schema::create('ops_billing_jobs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('client_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('job_number', 30);
            $table->string('external_system', 40)->default('service');
            $table->string('external_reference', 100);
            $table->string('title', 191);
            $table->text('description')->nullable();
            $table->string('status', 24)->default('open');
            $table->timestamp('completed_at')->nullable();
            $table->text('completion_summary')->nullable();
            $table->unsignedInteger('invoice_id')->nullable();
            $table->timestamp('invoiced_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'external_system', 'external_reference'], 'ops_billing_jobs_external');
            $table->unique(['company_id', 'job_number']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'client_id']);
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            $table->foreign('client_id')->references('id')->on('clients')->onDelete('cascade');
            $table->foreign('invoice_id')->references('id')->on('invoices')->nullOnDelete();
        });

        /* Quotes issued for a billing job, with the formal approval record. */
        Schema::create('ops_job_quotes', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('billing_job_id');
            $table->unsignedInteger('quote_id');
            $table->string('kind', 12)->default('initial'); // initial | additional
            $table->unsignedInteger('parent_quote_id')->nullable();
            $table->unsignedInteger('template_id')->nullable();
            $table->text('reason')->nullable();
            $table->string('decision', 12)->nullable(); // approved | rejected | withdrawn
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_channel', 12)->nullable(); // portal | staff | api
            $table->unsignedInteger('decided_by_contact_id')->nullable();
            $table->unsignedInteger('decided_by_user_id')->nullable();
            $table->string('decision_ip', 45)->nullable();
            $table->text('decision_notes')->nullable();
            $table->timestamps();
            $table->unique('quote_id');
            $table->index(['company_id', 'billing_job_id']);
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            $table->foreign('billing_job_id')->references('id')->on('ops_billing_jobs')->onDelete('cascade');
            $table->foreign('quote_id')->references('id')->on('quotes')->onDelete('cascade');
            $table->foreign('template_id')->references('id')->on('ops_quote_templates')->nullOnDelete();
        });

        /* Official receipts: one per payment, sequential per company. */
        Schema::create('ops_receipts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('payment_id');
            $table->unsignedInteger('client_id');
            $table->string('receipt_number', 30);
            $table->decimal('amount', 20, 6)->default(0);
            $table->unsignedInteger('currency_id')->nullable();
            $table->timestamp('issued_at');
            $table->timestamp('emailed_at')->nullable();
            $table->string('email_channel', 12)->nullable(); // native | pcfix | none
            $table->timestamps();
            $table->unique('payment_id');
            $table->unique(['company_id', 'receipt_number']);
            $table->index(['company_id', 'client_id']);
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
            $table->foreign('payment_id')->references('id')->on('payments')->onDelete('cascade');
            $table->foreign('client_id')->references('id')->on('clients')->onDelete('cascade');
        });

        /* Outbox of events delivered to the other systems (webhooks with retry). */
        Schema::create('ops_integration_events', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->uuid('uuid');
            $table->string('event', 60);
            $table->string('target', 40);
            $table->string('url', 500)->nullable();
            $table->json('payload');
            $table->string('status', 16)->default('pending'); // pending | delivered | failed | not_configured
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->string('subject_type', 40)->nullable();
            $table->unsignedInteger('subject_id')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
            $table->index(['company_id', 'created_at']);
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
        });

        /* In-app inbox + delivery log for email / SMS / Messenger (unique dedupe key). */
        Schema::create('ops_notifications', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->string('channel', 10); // database | mail | sms | messenger
            $table->string('recipient_type', 10); // user | contact
            $table->unsignedInteger('recipient_id');
            $table->string('type', 60);
            $table->string('title', 191);
            $table->text('body')->nullable();
            $table->string('url', 500)->nullable();
            $table->string('dedupe_key', 191);
            $table->string('delivery_status', 12)->nullable(); // sent | failed | skipped
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'channel', 'recipient_type', 'recipient_id', 'dedupe_key'], 'ops_notifications_dedupe');
            $table->index(['company_id', 'recipient_type', 'recipient_id', 'read_at'], 'ops_notifications_inbox');
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
        });

        /* Append-only audit trail. */
        Schema::create('ops_audit_logs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->unsignedInteger('client_contact_id')->nullable();
            $table->string('action', 60);
            $table->string('subject_type', 40);
            $table->unsignedInteger('subject_id')->nullable();
            $table->json('changes')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'created_at']);
            $table->index(['company_id', 'subject_type', 'subject_id']);
            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        foreach ([
            'ops_audit_logs', 'ops_notifications', 'ops_integration_events', 'ops_receipts',
            'ops_job_quotes', 'ops_billing_jobs', 'ops_quote_templates', 'ops_sequences',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        // company_user.ops_role is intentionally left in place (role assignments are user data).
    }
};
