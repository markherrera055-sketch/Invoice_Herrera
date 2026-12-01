<?php

/**
 * PCFix Hub billing system configuration.
 *
 * Invoice Ninja is the BILLING system of PCFix Hub: customer billing records,
 * quotations and their digital approval, invoices, payments, official receipts,
 * payment reminders and receivables monitoring.
 *
 * Everything else (service intake, technician assignment, repair execution,
 * warranty, inventory, purchasing, expenses, accounting, sales reporting, HR)
 * belongs to the other PCFix systems. They talk to billing through the REST API
 * (/api/v1/pcfix, X-API-TOKEN) and receive billing events through the webhooks
 * configured under "integrations" below.
 */

return [

    'enabled' => env('PCFIX_ENABLED', true),

    /* Billing defaults */
    'defaults' => [
        'labor_product_key' => env('PCFIX_LABOR_PRODUCT_KEY', 'LABOR'),
        'labor_rate' => (float) env('PCFIX_LABOR_RATE', 500),
        'service_fee' => (float) env('PCFIX_SERVICE_FEE', 300),
    ],

    /* Payment methods offered when recording a payment => Invoice Ninja payment type id. */
    'payment_methods' => [
        'cash' => ['label' => 'Cash', 'type_id' => 2],
        'gcash' => ['label' => 'GCash', 'type_id' => 53],
        'maya' => ['label' => 'Maya', 'type_id' => 53],
        'bank_transfer' => ['label' => 'Bank transfer', 'type_id' => 1],
        'check' => ['label' => 'Check', 'type_id' => 15],
        'card' => ['label' => 'Credit / debit card', 'type_id' => 12],
    ],

    /* Official receipts */
    'receipts' => [
        'prefix' => env('PCFIX_RECEIPT_PREFIX', 'OR'),
        // Email the receipt for every payment, including manual payments for which
        // Invoice Ninja's own "payment receipt" setting is switched off.
        'auto_email' => (bool) env('PCFIX_RECEIPT_AUTO_EMAIL', true),
    ],

    /* Multi-channel payment reminders (email reminders are Invoice Ninja's native engine). */
    'reminders' => [
        'interval_days' => (int) env('PCFIX_REMINDER_INTERVAL_DAYS', 7),
        'due_soon_days' => (int) env('PCFIX_REMINDER_DUE_SOON_DAYS', 3),
        'channels' => array_values(array_filter(array_map('trim', explode(',', (string) env('PCFIX_REMINDER_CHANNELS', 'sms,messenger'))))),
    ],

    /* SMS through Twilio. When unset, SMS is skipped and logged. */
    'sms' => [
        'from' => env('PCFIX_SMS_FROM'),
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
    ],

    /*
     * Facebook Messenger through the Graph "Send API". The customer's Page-scoped
     * ID (PSID) is stored in a client contact custom field.
     */
    'messenger' => [
        'page_token' => env('PCFIX_MESSENGER_PAGE_TOKEN'),
        'graph_version' => env('PCFIX_MESSENGER_GRAPH_VERSION', 'v19.0'),
        'psid_field' => env('PCFIX_MESSENGER_PSID_FIELD', 'custom_value4'),
        'tag' => env('PCFIX_MESSENGER_TAG', 'POST_PURCHASE_UPDATE'),
    ],

    /*
     * Integration with the other PCFix systems.
     *
     * Each target receives the events it subscribes to as a signed JSON POST
     * (header X-PCFix-Signature: sha256=<HMAC of the body with the secret>).
     * Failed deliveries are retried with back-off by `php artisan pcfix:integrations`.
     */
    'integrations' => [
        'secret' => env('PCFIX_WEBHOOK_SECRET'),
        'deliver_immediately' => (bool) env('PCFIX_WEBHOOK_DELIVER_IMMEDIATELY', true),
        'timeout' => (int) env('PCFIX_WEBHOOK_TIMEOUT', 5),
        'max_attempts' => 6,
        'targets' => [
            'service' => [
                'label' => 'Service / repair management system',
                'url' => env('PCFIX_SERVICE_WEBHOOK_URL'),
                'events' => ['quote.*', 'invoice.*', 'payment.*', 'job.*'],
            ],
            'accounting' => [
                'label' => 'Accounting system (Akaunting)',
                'url' => env('PCFIX_ACCOUNTING_WEBHOOK_URL'),
                'events' => ['customer.*', 'invoice.*', 'payment.*', 'receipt.*'],
            ],
            'sales' => [
                'label' => 'Sales system',
                'url' => env('PCFIX_SALES_WEBHOOK_URL'),
                'events' => ['customer.*', 'invoice.*', 'payment.*'],
            ],
            // Not a webhook: delivered by App\Services\Ops\Akaunting\AkauntingSync
            // through Akaunting's REST API (see "akaunting" below).
            'akaunting' => [
                'label' => 'Akaunting (REST API)',
                'driver' => 'akaunting',
                'url' => null,
                'events' => ['customer.*', 'invoice.*', 'payment.*', 'receipt.issued', 'credit.*'],
            ],
        ],
    ],

    /*
     * One-way sync Invoice Ninja -> Akaunting 3.2.x (customers, issued sales
     * invoices, successful payments). Invoice Ninja is the source of truth;
     * nothing is read back except to verify what was written. Synced records are
     * never deleted or cancelled automatically: deletions, voids, refunds and
     * credit notes are flagged for manual review.
     *
     * Every Akaunting id below must come from the Akaunting administrator; none
     * is guessed. A missing mapping stops the sync with a configuration error.
     */
    'akaunting' => [
        'enabled' => (bool) env('AKAUNTING_ENABLED', false),
        // e.g. https://accounting.example.com (with or without /api). HTTPS is required;
        // plain http is only accepted for localhost test instances, or for the local
        // end of the SSH tunnel when AKAUNTING_SSH_TUNNEL=true.
        'base_url' => env('AKAUNTING_BASE_URL'),
        // true: Akaunting is reached through the SSH tunnel on the billing host
        // (AKAUNTING_BASE_URL=http://host.docker.internal:18080/api from the app container;
        // Akaunting's http://127.0.0.1:18080/api is the EC2 host's view of the same listener,
        // see docs/pcfix/AKAUNTING_INTEGRATION.md). Any other host is then refused.
        'ssh_tunnel' => (bool) env('AKAUNTING_SSH_TUNNEL', false),
        // Host header sent on every request (required with the tunnel): Akaunting only
        // trusts its own host name, not "host.docker.internal:18080". Agreed: 52.63.128.244
        'host_header' => env('AKAUNTING_HOST_HEADER'),
        // API Key / API Token of the dedicated Akaunting API user (read-api permission),
        // sent as HTTP Basic auth in the Authorization header, never in a URL.
        // AKAUNTING_USERNAME / AKAUNTING_PASSWORD are still read as older names.
        'username' => env('AKAUNTING_API_KEY') ?: env('AKAUNTING_USERNAME'),
        'password' => env('AKAUNTING_API_TOKEN') ?: env('AKAUNTING_PASSWORD'),
        'company_id' => env('AKAUNTING_COMPANY_ID'),  // sent as the X-Company header
        'timeout' => (int) env('AKAUNTING_TIMEOUT', 30),
        'retry_attempts' => (int) env('AKAUNTING_RETRY_ATTEMPTS', 5),
        // Sync right after the billing change (after the HTTP response is sent);
        // otherwise only the 5-minute pcfix:integrations run delivers.
        'deliver_immediately' => (bool) env('AKAUNTING_DELIVER_IMMEDIATELY', true),
        // Payments are synced one at a time per company; seconds to wait for the previous one.
        'lock_wait' => (int) env('AKAUNTING_LOCK_WAIT', 120),

        'income_category_id' => env('AKAUNTING_INCOME_CATEGORY_ID'),

        // Catalogue items: "PRODUCT_KEY=item_id,..." plus an optional item for
        // lines whose product key is not mapped (or empty).
        'item_map' => env('AKAUNTING_ITEM_MAP', ''),
        'default_item_id' => env('AKAUNTING_DEFAULT_ITEM_ID'),

        // Taxes: "NAME@RATE=tax_id,..." e.g. "VAT@12=3". Inclusive-tax invoices use the second map.
        'tax_map' => env('AKAUNTING_TAX_MAP', ''),
        'inclusive_tax_map' => env('AKAUNTING_INCLUSIVE_TAX_MAP', ''),

        // Billing payment method => Akaunting bank account id + offline payment method code
        // (Akaunting Settings > Offline Payments, e.g. "offline-payments.cash.1").
        'methods' => [
            'cash' => ['account_id' => env('AKAUNTING_ACCOUNT_CASH_ID'), 'payment_method' => env('AKAUNTING_METHOD_CASH')],
            'bank_transfer' => ['account_id' => env('AKAUNTING_ACCOUNT_BANK_ID'), 'payment_method' => env('AKAUNTING_METHOD_BANK')],
            'gcash' => ['account_id' => env('AKAUNTING_ACCOUNT_GCASH_ID'), 'payment_method' => env('AKAUNTING_METHOD_GCASH')],
            'maya' => ['account_id' => env('AKAUNTING_ACCOUNT_MAYA_ID'), 'payment_method' => env('AKAUNTING_METHOD_MAYA')],
            'check' => ['account_id' => env('AKAUNTING_ACCOUNT_CHECK_ID'), 'payment_method' => env('AKAUNTING_METHOD_CHECK')],
            'card' => ['account_id' => env('AKAUNTING_ACCOUNT_CARD_ID'), 'payment_method' => env('AKAUNTING_METHOD_CARD')],
        ],
    ],

    /* External systems that may own billing jobs (external_system values). */
    'external_systems' => ['service', 'ordering', 'sales', 'manual'],

    /*
     * Read-only Odoo POS import. Plain HTTP is accepted only when the URL is
     * the local endpoint of an explicitly configured SSH tunnel.
     */
    'odoo' => [
        'url' => env('ODOO_URL', ''),
        'database' => env('ODOO_DB', ''),
        'username' => env('ODOO_USERNAME', ''),
        'api_key' => env('ODOO_API_KEY', ''),
        'enabled' => (bool) env('ODOO_ENABLED', false),
        'sync_interval' => (int) env('ODOO_SYNC_INTERVAL', 5),
        'company_id' => env('ODOO_COMPANY_ID'),
        'invoice_ninja_company_id' => env('ODOO_INVOICE_NINJA_COMPANY_ID'),
        'ssh_tunnel' => (bool) env('ODOO_SSH_TUNNEL', false),
        'timeout' => (int) env('ODOO_TIMEOUT', 20),
        'batch_size' => (int) env('ODOO_BATCH_SIZE', 100),
        'walk_in_name' => env('ODOO_WALK_IN_NAME', 'Odoo POS Walk-in Customer'),
        // Optional explicit "odoo payment-method id:pcfix method" pairs.
        'payment_method_map' => env('ODOO_PAYMENT_METHOD_MAP', ''),
        'akaunting_duplicate_check_confirmed' => (bool) env('ODOO_AKAUNTING_DUPLICATE_CHECKED', false),
    ],

    /* ---------------- Role based access control ---------------- */

    'abilities' => [
        'dashboard.view' => 'View billing dashboard',
        'customers.view' => 'View customer billing accounts',
        'customers.manage' => 'Register customers (validated, duplicate-checked)',
        'quotes.manage' => 'Open billing jobs; prepare, send and revise quotations',
        'templates.manage' => 'Manage standardized quotation templates',
        'invoices.generate' => 'Generate invoices for completed services',
        'billing.view' => 'View invoices, payment monitoring and receivables',
        'payments.record' => 'Record payments and issue official receipts',
        'reminders.send' => 'Send payment reminders',
        'integrations.view' => 'View integration events and the API reference',
        'integrations.manage' => 'Retry integration deliveries',
        'admin.users' => 'Assign billing roles',
        'audit.view' => 'View audit log',
    ],

    'roles' => [
        'administrator' => [
            'label' => 'Billing Administrator',
            'abilities' => ['*'],
        ],
        'billing_staff' => [
            'label' => 'Billing Staff',
            'abilities' => [
                'dashboard.view', 'customers.view', 'customers.manage', 'quotes.manage', 'templates.manage',
                'invoices.generate', 'billing.view', 'payments.record', 'reminders.send', 'integrations.view',
                'integrations.manage',
            ],
        ],
        'cashier' => [
            'label' => 'Cashier',
            'abilities' => ['dashboard.view', 'customers.view', 'billing.view', 'payments.record', 'reminders.send'],
        ],
        'service_desk' => [
            'label' => 'Service Desk (quotations)',
            'abilities' => ['dashboard.view', 'customers.view', 'customers.manage', 'quotes.manage', 'billing.view'],
        ],
        'management' => [
            'label' => 'Management (read only)',
            'abilities' => ['dashboard.view', 'customers.view', 'billing.view', 'integrations.view', 'audit.view'],
        ],
    ],

    /*
     * Invoice Ninja native permissions merged (never removed) when a role is
     * assigned from the billing console, so the main admin app matches.
     */
    'native_permissions' => [
        'billing_staff' => ['view_client', 'create_client', 'edit_client', 'view_quote', 'create_quote', 'edit_quote', 'view_invoice', 'create_invoice', 'edit_invoice', 'view_payment', 'create_payment', 'edit_payment', 'view_product', 'view_reports'],
        'cashier' => ['view_client', 'view_invoice', 'view_payment', 'create_payment'],
        'service_desk' => ['view_client', 'create_client', 'edit_client', 'view_quote', 'create_quote', 'edit_quote', 'view_product'],
        'management' => ['view_client', 'view_invoice', 'view_quote', 'view_payment', 'view_reports', 'view_dashboard'],
    ],
];
