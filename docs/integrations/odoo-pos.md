# Odoo POS 18.0 integration

Invoice Ninja reads completed Odoo POS orders through Odoo's XML-RPC API. It
does not connect to, query, or modify Odoo's database. Odoo data is imported
read-only; an Invoice Ninja payment records money already received and never
charges a customer.

## Secure connection

The API key is sent to Odoo as the XML-RPC password. Do not send it to the
provided `http://13.54.198.229:8069` endpoint: credentials over that public
HTTP connection are not protected. The client refuses credentialed plain HTTP
unless `ODOO_SSH_TUNNEL=true` and `ODOO_URL` points to a local tunnel listener.
Normal HTTPS certificate verification remains enabled.

Before entering `ODOO_API_KEY`, arrange one of the following with the Odoo
administrator:

1. A verified HTTPS Odoo URL with a valid certificate; or
2. An authorized SSH account on the Odoo host and an SSH tunnel from the
   Invoice Ninja host to Odoo port 8069, restricted to the Docker bridge. Pin
   and verify the Odoo SSH host key. Do not expose the tunnel listener publicly.

For a tunnel, bind the listener only to the Invoice Ninja Docker bridge gateway
(currently `172.18.0.1` on the production host) and a private port, for example
`172.18.0.1:18069`. Set `ODOO_URL=http://172.18.0.1:18069` and
`ODOO_SSH_TUNNEL=true`. The bridge address must be checked against
`docker network inspect invoice_herrera_default`; never bind the tunnel to
`0.0.0.0` or expose its port in the AWS security group. The application allows
RFC1918 private IPv4 tunnel addresses only when the explicit tunnel setting is
enabled. It does not create or validate the SSH tunnel itself.
Never disable TLS verification or place the API key in a URL, source file, or
shell command.

## Configuration

Set these in the protected production `.env` file. Keep the API key empty until
the secure transport has been established and verified:

```dotenv
ODOO_URL=http://13.54.198.229:8069
ODOO_DB=freshbite_pos
ODOO_USERNAME=freshbite@pos.local
ODOO_API_KEY=
ODOO_ENABLED=false
ODOO_SYNC_INTERVAL=5
ODOO_SSH_TUNNEL=false
ODOO_COMPANY_ID=
ODOO_INVOICE_NINJA_COMPANY_ID=
ODOO_PAYMENT_METHOD_MAP=
ODOO_AKAUNTING_DUPLICATE_CHECKED=false
ODOO_TIMEOUT=20
ODOO_BATCH_SIZE=100
ODOO_WALK_IN_NAME=Odoo POS Walk-in Customer
```

`ODOO_COMPANY_ID` must identify exactly one Odoo company accessible to the API
user. If it is unset, the integration proceeds only when that user can access
exactly one company. `ODOO_INVOICE_NINJA_COMPANY_ID` is optional when Invoice
Ninja has exactly one company; otherwise set it or pass `--company=<id>`.
Payment methods are matched conservatively by name (Cash, GCash, Maya, Check,
Bank/Transfer, Card). Configure exact Odoo method IDs where names are
ambiguous, for example `ODOO_PAYMENT_METHOD_MAP=5:cash,8:card`. A method with
no configured or recognized Invoice Ninja payment type quarantines its order.

The Odoo key is read from the process environment/config cache and is never
written to the synchronization tables or logs. After changing `.env`, refresh
Laravel's config cache using the deployment procedure.

## API and field validation

The integration uses:

* `POST /xmlrpc/2/common` for `version` and `authenticate(database, username,
  api_key, {})`.
* `POST /xmlrpc/2/object` for `execute_kw`, including `fields_get`,
  `search_count`, `search_read`, and `read`.

Before synchronization, `pcfix:odoo check` authenticates, checks that the
server reports Odoo 18.0, inspects the actual fields exposed by the API user,
and verifies read access to `pos.order`, `pos.order.line`, `pos.payment`,
`pos.payment.method`, `res.partner`, `product.product`, `account.tax`,
`res.currency`, and `res.company`. It does not retrieve all customer or
transaction records during the access check.

Order data uses Odoo's order state, dates, source/company/currency IDs, line
and payment relations, totals, and `write_date`; line data uses product,
quantity, unit price, discount, subtotal, tax IDs, and tax-inclusive subtotal;
payment data uses amount, method, date, and the change flag. The runtime
field check fails closed if required fields or access are missing.

## Synchronization behavior

1. The first successful `check` creates a local checkpoint at the current
   time. Orders from before that checkpoint are not backfilled.
2. Incremental sync reads only paid/done/invoiced orders changed after the
   checkpoint, ordered by `write_date` and ID. Checkpoints advance with each
   handled order; failed API/import attempts are retried.
3. Odoo customer IDs map to Invoice Ninja clients. Existing clients are never
   overwritten. Strong unique matches are reused; ambiguous matches are
   quarantined. Orders without a customer use the dedicated walk-in client.
4. Invoices are created through Invoice Ninja's repository, use the POS
   transaction date/reference, product descriptions, quantities, prices,
   discounts, and representable taxes. Invoice totals and currency are
   checked before commit. No invoice email is sent automatically.
5. Existing POS payments are entered through Invoice Ninja's payment recorder.
   Split payments remain separate; Odoo cash-change rows reduce the associated
   cash payment. Partial payment remains an open/partial Invoice Ninja invoice.
6. Cancellation is not imported. Refund orders, negative adjustments,
   unsupported/group/fixed/compounding taxes, mixed inclusive/exclusive tax
   modes, ambiguous customer records, unsupported payment methods, and
   inconsistent totals are quarantined. No invoice or payment is created for
   a quarantined order.
7. Unique source keys use the Odoo database, Odoo company, and order/payment
   IDs. Invoice, customer/payment mappings, and checkpoint updates are stored
   transactionally. A synchronization lock prevents overlapping runs.
8. Invoice and payment events flow through the existing Invoice Ninja
   integration outbox. Akaunting forwarding occurs only when the existing
   Akaunting integration is enabled; this integration does not enable it.
   Before enabling Odoo in production, verify Akaunting is not independently
   importing the same Odoo POS transactions. If `AKAUNTING_ENABLED=true`, sync
   also requires `ODOO_AKAUNTING_DUPLICATE_CHECKED=true` as an explicit operator
   confirmation; otherwise even dry-run synchronization is blocked.

The scheduler runs `pcfix:odoo sync` at `ODOO_SYNC_INTERVAL` minutes only while
`ODOO_ENABLED=true`. The Docker entrypoint already invokes Laravel's scheduler
every minute.

## Commands

Run from the application container or the Laravel application directory:

```bash
php artisan pcfix:odoo check
php artisan pcfix:odoo sync --dry-run
php artisan pcfix:odoo sync
php artisan pcfix:odoo status
```

Use `--company=<Invoice Ninja company id>` when multiple Invoice Ninja
companies exist. The dry run makes no local writes. A successful `check`
creates the initial new-only baseline; review the dry run and enable the
integration immediately after readiness is confirmed.

Example Docker commands:

```bash
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:odoo check
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:odoo sync --dry-run
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:odoo status
docker exec -u www-data invoice_herrera-app-1 tail -f storage/logs/laravel.log
docker exec invoice_herrera-app-1 tail -f /var/www/html/storage/logs/scheduler.log
```

## Troubleshooting

* **Plain HTTP blocked:** provide a verified HTTPS URL or establish the
  authorized, host-key-verified SSH tunnel. Do not enter the key until then.
* **Authentication failed:** confirm the Odoo database, username, and API key
  with the Odoo administrator; never paste the key into chat or a command.
* **Missing model permission/field:** grant the integration user read access
  for the named model/fields, then rerun `check`.
* **Company selection error:** set `ODOO_COMPANY_ID` and/or
  `ODOO_INVOICE_NINJA_COMPANY_ID`.
* **Quarantined order:** inspect `pcfix:odoo status` and the Laravel log. Fix
  the source data or mappings, then coordinate a controlled retry; a
  quarantined record is not silently rewritten.
* **Akaunting duplication concern:** keep Odoo disabled until the Akaunting
  administrator confirms whether Akaunting already receives the same POS
  transactions directly. After confirming no independent importer exists, set
  `ODOO_AKAUNTING_DUPLICATE_CHECKED=true`. Existing Invoice Ninja-to-Akaunting
  forwarding is controlled by `AKAUNTING_ENABLED`.

Do not manually delete source-mapping or checkpoint rows to force a replay.
Review the linked Invoice Ninja invoice/payment and accounting records first.
