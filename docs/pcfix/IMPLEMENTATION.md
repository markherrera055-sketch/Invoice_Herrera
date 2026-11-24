# PCFix Hub — Billing System (TO-BE billing processes on Invoice Ninja v5)

In the PCFix Hub architecture, **Invoice Ninja is the billing system**. It handles billing the customer,
quotations and their approval, invoices, payments, official receipts, payment reminders and receivables.
Everything else belongs to the other PCFix systems, which work with billing through a REST API and
receive billing events as signed webhooks.

| System | Responsibility |
|---|---|
| **Invoice Ninja (this repository)** | Customer billing records, quotations + digital approval, invoices, payments, official receipts, reminders, receivables monitoring |
| Service / repair management system | Service requests, technician scheduling and assignment, device records, repair progress, warranty |
| Akaunting (accounting) | General ledger, expenses, financial statements |
| Sales system | Sales reporting and revenue analysis |
| Ordering system | Spare-parts purchasing, suppliers, inventory |
| HR system | Employees, payroll |

---

## 1. GAP analysis → where each TO-BE item is implemented

| Process area | TO-BE state | Owner | Implementation in billing |
|---|---|---|---|
| **1. Service request** | Standardized online request form | Service system | — (billing receives the job through `POST /jobs`) |
| **1. Customer information** | Automatic validation and duplicate checking | **Billing** | `CustomerMatcher::resolve` — validated input; matches on email, phone (last 10 digits), ≥85% name similarity, name + address. One strong match → existing customer, ambiguous → review, none → created. Console *Register Customer* and `POST /customers/resolve` |
| **1. Quotation preparation** | Standardized quotation templates in Invoice Ninja | **Billing** | *Quotation Templates* (`ops_quote_templates`): line items, notes, terms, validity. Quotes are created by Invoice Ninja's `QuoteRepository` (calc, taxes, numbering, PDF) |
| **1. Quotation approval** | Digital approval before repair begins | **Billing** | Customer approves/rejects in the Invoice Ninja client portal. `ops_job_quotes` keeps the approval record (decision, time, channel, contact/user, IP, notes). `quote.approved` webhook tells the service system that work may begin; `repair_may_begin` in the API |
| **1. Job assignment** | Automatic assignment by availability | Service system | — |
| **2. Repair assignment / device recording / repair progress** | Scheduling, required fields, real-time status | Service system | — |
| **2. Additional repairs** | Digital approval linked to the Invoice Ninja quotation | **Billing** | Quotation `kind=additional` requires an approved quotation and a reason, is linked to it (`parent_quote_id`) and approved digitally. Completion is blocked while a quotation is pending |
| **2. Service completion** | Automatic notification upon completion | Service → **Billing** | Service system calls `POST /jobs/{id}/complete`; billing staff are notified in-app |
| **3. Invoice creation** | Automatic invoice generation after service completion | **Billing** | `InvoiceGenerator` builds one invoice from every approved quotation via `InvoiceRepository`, marks it sent, emails it, links it to the job (PO number = service reference). Idempotent |
| **3. Payment recording** | Automatic payment synchronization | **Billing** | Online gateway payments are native. Counter / GCash / Maya / bank payments: console or `POST /payments` through `PaymentRepository` (balances, status, ledger update natively). Idempotent on the transaction reference, amount ≤ balance |
| **3. Payment reminder** | Multi-channel reminders (SMS, Email, Messenger) | **Billing** | Email: Invoice Ninja reminder engine (scheduled) + manual "send reminder". SMS (Twilio) and Facebook Messenger: daily for due-soon and overdue invoices, once per interval per channel; manual from console/API |
| **3. Official receipt** | Automatic receipt issuance | **Billing** | `ReceiptService`: one official receipt per payment from any source, sequential `OR-YYYY-00001`, emailed when Invoice Ninja's own receipt setting is off; printable in the console and the client portal |
| **3. Payment monitoring** | Dashboard with real-time payment status | **Billing** | *Payment Monitoring* (unpaid / partial / overdue / paid buckets, aging, actions) and *Billing Dashboard* |
| **4. Warranty and after-sales** | Warranty display, history, approval, tracking, notification | Service system | — (repair/warranty history stays with the service system; billing history per customer is in *Customer Accounts*) |
| **5. Expense and inventory monitoring** | Purchases, expenses, inventory, suppliers, cost dashboard | Ordering + Akaunting | — (they receive `invoice.*` / `payment.*` events) |
| **6. Sales reporting / revenue analysis** | Real-time financial dashboards, analytics | Sales + Akaunting | Billing publishes every invoice and payment; billing dashboard covers invoiced vs collected only |
| **6. Customer account monitoring** | Automatic monitoring of receivables | **Billing** | Receivables aging (current, 1–30, 31–60, 61–90, 90+), top balances, overdue list; `GET /receivables`, `GET /customers/{id}/account` |
| **6. Customer records** | Duplicate detection during registration | **Billing** | Same `CustomerMatcher` at registration + *Find duplicate profiles* for existing data (merge with Invoice Ninja's Merge Client) |

---

## 2. Architecture

- Built **on** Invoice Ninja 5.13.49 (Laravel 12, PHP 8.3, MySQL/MariaDB); nothing native was replaced.
- Staff use the **Billing Console** at `/ops` (Invoice Ninja credentials, 2FA, sessions, CSRF). Invoices, quotes and
  payments remain editable in the normal Invoice Ninja admin app; the console links into it.
- Customers use the existing **client portal** (quote approval, invoices, online payment) plus a new
  *Official Receipts* page.
- Other systems use the **Billing API** (`/api/v1/pcfix`, Invoice Ninja `X-API-TOKEN`) and receive **webhooks**
  from a transactional outbox (`ops_integration_events`) with HMAC-SHA256 signatures and retry with back-off.

### Modified Invoice Ninja files (minimal, additive)

| File | Change |
|---|---|
| `config/app.php` | Registers `App\Providers\PCFixServiceProvider` |
| `app/Http/Kernel.php` | `ops_auth` middleware alias |
| `app/Http/ViewComposers/PortalComposer.php` | "Official Receipts" in the client portal sidebar |
| `app/Services/Quote/QuoteService.php` | `approve()` does not auto-convert quotes that belong to a billing job (they are invoiced together on completion) |
| `docker/entrypoint.sh` | Runs the Laravel scheduler in the container (native reminders, recurring invoices, PCFix automation) |
| `.env.example` | Documents the optional `PCFIX_*` variables |

New code: `app/**/Ops`, `app/Console/Commands/PCFix*`, `resources/views/ops`, `routes/ops*.php`, `config/pcfix.php`,
migration `2026_11_22_000001_create_pcfix_billing_tables.php`.

### Database (additive)

| Table | Purpose |
|---|---|
| `company_user.ops_role` (column) | Billing role per user and company |
| `ops_sequences` | Row-locked numbering (BJ job numbers, OR receipt numbers, MAN references) |
| `ops_quote_templates` | Standardized quotation templates |
| `ops_billing_jobs` | Billing side of a service job: client, external system + reference (unique), status, invoice |
| `ops_job_quotes` | Quote ↔ job, kind (initial/additional), parent quote, template, **approval record** |
| `ops_receipts` | Official receipts (unique per payment, sequential per company) |
| `ops_integration_events` | Outbox of webhooks: event, target, payload, status, attempts, next attempt |
| `ops_notifications` | In-app inbox + email/SMS/Messenger delivery log with unique dedupe key |
| `ops_audit_logs` | Append-only audit trail |

### Billing job status (derived, never set by hand)

`open` → `awaiting_approval` (a quotation is pending) → `approved` (repair may begin) → `invoiced` → `paid`;
or `declined` (customer rejected, nothing approved) / `cancelled`.

---

## 3. Billing API (`/api/v1/pcfix`)

| Method / path | Purpose | Ability |
|---|---|---|
| `POST /customers/resolve` | Validated find-or-create (200 matched, 201 created, 409 review + candidates; `force_create`) | customers.manage |
| `GET /customers/{id}/account` | Balance, aging, open invoices, recent payments | customers.view |
| `GET /quote-templates` | Active templates | quotes.manage |
| `POST /jobs` | Open billing job (idempotent on external_system + external_reference) | quotes.manage |
| `GET /jobs`, `GET /jobs/{id}` | Look up jobs, quotations, approval records, invoice | billing.view |
| `POST /jobs/{id}/quotes` | Quotation from `template_id` and/or `line_items`; `kind=additional` + `reason` | quotes.manage |
| `POST /jobs/{id}/complete` | Service completed → invoice generated (idempotent) | invoices.generate |
| `POST /jobs/{id}/cancel` | Cancel a job that is not invoiced | quotes.manage |
| `GET /invoices/{id}` | Invoice and payment status | billing.view |
| `POST /invoices/{id}/remind` | Reminder now (email / sms / messenger) | reminders.send |
| `POST /payments` | Record payment (idempotent on `transaction_reference`) → receipt | payments.record |
| `GET /receipts` | Official receipts by client / payment | billing.view |
| `GET /receivables` | KPIs, aging, top balances | billing.view |

### Webhook events

`customer.created`, `quote.sent`, `quote.approved`, `quote.rejected`, `quote.withdrawn`, `invoice.created`,
`payment.received`, `invoice.paid`, `receipt.issued`, `job.cancelled`.
Envelope: `{id, event, occurred_at, source, company_key, data}`; headers `X-PCFix-Event`, `X-PCFix-Delivery`,
`X-PCFix-Signature: sha256=<HMAC(body, PCFIX_WEBHOOK_SECRET)>`. Routing (`config/pcfix.php`):
service system ← `quote.* invoice.* payment.* job.*`; Akaunting ← `customer.* invoice.* payment.* receipt.*`;
sales ← `customer.* invoice.* payment.*`.

Akaunting is additionally integrated through its REST API (outbox target `akaunting`): customers, issued
invoices and payments are written to Akaunting, read back and reconciled. See
[AKAUNTING_INTEGRATION.md](AKAUNTING_INTEGRATION.md).

---

## 4. Roles (server-side Gates `ops.*`)

| Role | Can |
|---|---|
| Billing Administrator | Everything |
| Billing Staff | Customers, jobs, quotations, templates, invoicing, payments, reminders, integration retry |
| Cashier | View billing, record payments / receipts, send reminders |
| Service Desk | Register customers, open jobs, prepare quotations, view billing |
| Management | Read-only dashboards, receivables, integration log, audit log |

Invoice Ninja owners/admins hold every ability. API tokens carry the role of the token's user, so each external
system gets a token for a user with just the abilities it needs.

---

## 5. Automation

| Trigger | Action |
|---|---|
| Quote approved / rejected (portal or admin app) | Approval record, job status, staff notified, `quote.approved/rejected` webhook |
| `POST /jobs/{id}/complete` | Invoice generated from approved quotations, emailed, `invoice.created` |
| Any payment (gateway, admin app, console, API) | Official receipt, job status, `payment.received`, `receipt.issued`, `invoice.paid` |
| Daily 08:00 `pcfix:daily` | SMS / Messenger reminders: due soon (3 days) and overdue (every 7 days) |
| Every 5 min `pcfix:integrations` | Deliver / retry webhooks (1, 5, 15, 60, 240, 720 min back-off) |
| Hourly (native) | Invoice Ninja email reminders, recurring invoices, overdue notifications |

---

## 6. Setup

```bash
php artisan migrate                       # additive
# .env (optional): PCFIX_SMS_FROM + TWILIO_*, PCFIX_MESSENGER_PAGE_TOKEN,
#                  PCFIX_WEBHOOK_SECRET, PCFIX_SERVICE_WEBHOOK_URL, PCFIX_ACCOUNTING_WEBHOOK_URL, PCFIX_SALES_WEBHOOK_URL
php artisan schedule:work                 # or cron; the Docker image runs the scheduler itself
```

1. Sign in at `http://<APP_URL>/ops` with an Invoice Ninja owner/admin account.
2. *Users & Roles*: assign billing roles. Create one API token per external system (Invoice Ninja → Settings →
   Account Management → API Tokens) for a user with the right role.
3. *Quotation Templates*: create the standard services.
4. Invoice Ninja → Settings → Reminders: enable email reminders.

Tests (separate database):

```bash
DB_CONNECTION=mysql DB_DATABASE=ninja_test php artisan migrate --force
DB_CONNECTION=mysql DB_DATABASE=ninja_test php vendor/bin/phpunit tests/Feature/PCFix
```

## 7. Limitations

- SMS needs Twilio credentials; Messenger needs a Facebook Page token and the customer's PSID in the contact
  custom field (`PCFIX_MESSENGER_PSID_FIELD`, default `custom_value4`). Without them those channels are reported as
  unavailable and email still works.
- Webhook URLs for the other systems are configuration; until they are set, events are logged as "no subscriber".
- Deleting an invoiced job's invoice in the admin app is not blocked; cancel or credit invoices instead.
