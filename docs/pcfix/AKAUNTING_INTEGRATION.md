# Invoice Ninja → Akaunting integration (one-way)

Billing (Invoice Ninja, `13.210.120.80`) is the source of truth for customers,
sales invoices and customer payments. It copies them to Akaunting 3.2.4
(`52.63.128.244`, managed by the accounting team) through Akaunting's REST API.
Nothing is read back from Akaunting except to verify what was written.

Status: implemented and tested against a mocked Akaunting API. **Disabled in
production until Akaunting is served over HTTPS.**

## 1. What is synced

| Billing record | Akaunting record | Stable identifier | When |
|---|---|---|---|
| Customer | Contact, `type=customer` | `reference = IN-CLIENT-<client id>` | created / edited |
| Issued invoice (sent, partial, paid) | Document, `type=invoice` | `order_number = IN-INVOICE-<invoice id>` | issued / edited |
| Completed payment (one per invoice it pays) | Income transaction on the invoice | `number = IN-PAY-<payment id>-<invoice id>`, `reference = IN-PAYMENT-<payment id>` | recorded |

`<… id>` is the Invoice Ninja hashed id; it never changes, unlike invoice or
payment numbers. Drafts, failed, pending and voided payments are never sent.

**Never done automatically:** deleting or cancelling anything in Akaunting.
These go to the review queue instead (status `needs_review`): invoices that are
deleted, cancelled or reversed, payments that are deleted, voided, refunded or
unapplied, credit notes, overpayments, and duplicate numbers that belong to
someone else. Deleting or cancelling an Akaunting document would also delete
its payments.

## 2. How it works

```
billing change ──► Invoice Ninja event ──► ops_integration_events (outbox, target "akaunting")
                                                │ delivered after the web response / by the scheduler
                                                ▼
                                AkauntingSync (current state of the record)
                    lookup by identifier ─► POST/PUT ─► read back ─► reconcile
                                                │
                                ops_akaunting_links (remote id, fingerprint, status, details)
```

- **Outbox:** the existing PCFix outbox, with a new `akaunting` target. Network
  errors, timeouts, 429 and 5xx are retried with back-off (1, 5, 15, 60, 240
  min, up to `AKAUNTING_RETRY_ATTEMPTS`) by `pcfix:integrations`, which runs
  every 5 minutes. Configuration, 401/403 and 422 errors fail at once.
- **Idempotency:** before creating, the record is looked up by its identifier
  (`contacts?search=type:customer reference:"…"`,
  `documents?search=type:invoice order_number:"…"`, or the transaction number
  on the invoice). A create that succeeded but timed out is adopted, not
  repeated. An unchanged record (same payload fingerprint) makes no call.
- **Verification:** after each write the record is read back. It becomes
  `synced` only when the values match. Otherwise it becomes `mismatch`, and the
  differences are stored and shown on the monitoring page.
  - Invoices: number, order_number, customer, currency, line count, tax total,
    total before tax, grand total. Subtotal and discounts are recorded
    alongside.
  - Payments: amount, number, account, currency, and the total paid on the
    invoice. When every billing payment of the invoice is in Akaunting, the
    invoice balance must match too.
- **Overpayment:** before posting a payment, the invoice's remaining balance in
  Akaunting is checked. A payment larger than that balance is held for review
  and not posted.
- **Ordering:** payments are synced one at a time per company (a cache lock).
- **Holds:** records in `mismatch` or `needs_review` are not synced
  automatically again. An administrator either retries them after fixing the
  cause, or marks them reviewed.
- **Every request** carries Basic auth, `X-Company`, `Accept: application/json`
  and the permission scope (`search=type:customer` / `search=type:invoice`).
  Redirects are not followed, TLS certificates are verified, and credentials
  never appear in logs or error messages.

## 3. Configuration (billing `.env`)

Every id comes from the Akaunting administrator; none is guessed. A missing
mapping stops that record with a configuration error.

| Variable | Example | Notes |
|---|---|---|
| `AKAUNTING_ENABLED` | `false` | keep `false` until HTTPS works and `check` passes |
| `AKAUNTING_BASE_URL` | `https://accounting.example.com` | `/api` suffix optional; `http://` only for localhost |
| `AKAUNTING_USERNAME` / `AKAUNTING_PASSWORD` | dedicated API user | needs API access (`read-api`) and create/update on customers, invoices, transactions |
| `AKAUNTING_COMPANY_ID` | `1` | sent as `X-Company` |
| `AKAUNTING_TIMEOUT` / `AKAUNTING_RETRY_ATTEMPTS` | `30` / `5` | |
| `AKAUNTING_INCOME_CATEGORY_ID` | `3` | income category for invoices and payments |
| `AKAUNTING_ITEM_MAP` | `LABOR=21,SSD-512=22` | billing product key → Akaunting item id |
| `AKAUNTING_DEFAULT_ITEM_ID` | `20` | item for unmapped or blank product keys (optional) |
| `AKAUNTING_TAX_MAP` | `VAT@12=7` | billing tax `name@rate` → Akaunting tax id |
| `AKAUNTING_INCLUSIVE_TAX_MAP` | `VAT@12=8` | the same, for tax-inclusive invoices |
| `AKAUNTING_ACCOUNT_<M>_ID` / `AKAUNTING_METHOD_<M>` | `3` / `offline-payments.gcash.3` | M = CASH, BANK, GCASH, MAYA, CHECK, CARD |

GCash and Maya share one Invoice Ninja payment type. The billing console's
method choice is kept on the official receipt (`ops_receipts.method`). A mobile
payment whose wallet is unknown (for example, one entered in the Invoice Ninja
admin app) stops with an error rather than being guessed.

## 4. Requirements from the Akaunting administrator

1. **HTTPS** (see section 6).
2. A dedicated API user. Send its email and password through a private
   channel, never in chat or git.
3. The company id; PHP enabled as a currency.
4. Ids for: the income category; an account for each payment method; the
   offline payment method codes; the taxes billing uses (with their rates);
   catalogue items for the product keys, or one default item.
5. A separate **test company** (its own `X-Company` id) for the first run.

## 5. AWS networking

Verified read-only on 2026-11-24 from both servers:

- Billing EC2 → Akaunting port 80: reachable (HTTP 401 without credentials),
  from the host and from the app container.
- Akaunting port 443: **closed** (no HTTPS). Akaunting port 3306: not public.
- Billing database container: not published; only 22 and 8000 listen publicly.

Required once HTTPS exists (changes made by each server's owner, with approval):

| Where | Rule |
|---|---|
| Akaunting security group, inbound | TCP 443 from `13.210.120.80/32` (billing), plus whatever the accounting users need; TCP 80 only for the certificate challenge and the redirect to HTTPS |
| Billing security group, outbound | TCP 443 to `52.63.128.244/32` (the default allow-all outbound already covers this) |
| Both | no database port open to the internet |

Use an Elastic IP for Akaunting so the DNS record stays valid.

## 6. HTTPS plan (Akaunting side)

An IP address alone does not give HTTPS: the certificate must match a name the
client connects to.

1. Get a hostname, for example `accounting.<your-domain>`, or a free dynamic-DNS
   name. Point its DNS A record at Akaunting's Elastic IP.
2. Open inbound 80 and 443 on Akaunting's security group.
3. Get a Let's Encrypt certificate. Akaunting runs on Apache:
   `sudo certbot --apache -d accounting.<your-domain>`. If Akaunting runs in
   Docker, put a TLS reverse proxy in front instead (Caddy or Nginx with
   certbot). Enable automatic renewal.
4. Redirect HTTP to HTTPS, and set `APP_URL=https://accounting.<your-domain>`
   in Akaunting.
5. From the billing server, check:
   `curl -sI https://accounting.<your-domain>/api/ping` should answer 401 with a
   valid certificate, without `-k`.
6. Set `AKAUNTING_BASE_URL=https://accounting.<your-domain>` on billing.

Certificate verification is never disabled. Let's Encrypt certificates issued
for a bare IP address exist, but they are short-lived and need an ACME client
that supports them; a hostname is the simpler, standard route.

## 7. Deployment (billing EC2, after approval)

```bash
ssh ec2-13-210-120-80.ap-southeast-2.compute.amazonaws.com
cd ~/Invoice_Herrera

# 1. Deploy the branch (DB dump + rollback image tag + thin image + restart; composer/Dockerfile unchanged)
~/backups/deploy-billing.sh feature/akaunting-integration     # or main after the PR is merged

# 2. Migration: runs in the entrypoint; it is additive (new ops_akaunting_links, new ops_receipts.method)
docker exec -u www-data invoice_herrera-app-1 php artisan migrate:status | grep akaunting

# 3. Add the AKAUNTING_* variables to ~/Invoice_Herrera/.env (bind-mounted), AKAUNTING_ENABLED=false
nano .env
docker compose up -d app        # re-reads .env
docker exec -u www-data invoice_herrera-app-1 php artisan config:clear

# 4. Verify connection and every mapped id (works while the sync is disabled; writes nothing)
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:akaunting check

# 5. Preview, then backfill existing records (safe to repeat)
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:akaunting backfill --dry-run
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:akaunting backfill --since=2026-11-01 --limit=20
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:akaunting backfill

# 6. Enable real-time sync
sed -i 's/^AKAUNTING_ENABLED=.*/AKAUNTING_ENABLED=true/' .env
docker compose up -d app && docker exec -u www-data invoice_herrera-app-1 php artisan config:clear
```

Always run artisan as `-u www-data`. Run as root, it creates root-owned cache
files and the admin app starts returning 500s.

Monitoring: billing console → Integration → **Akaunting Sync**
(`/ops/integrations/akaunting`). It shows connection, last successful sync,
counts per type, failures, the review queue with differences, **Retry** and
**Mark reviewed**. Visible to roles with `integrations.view`; actions need
`integrations.manage`. Failed outbox rows can also be retried in bulk with
`php artisan pcfix:akaunting retry`.

## 8. Rollback

- **Stop syncing now:** set `AKAUNTING_ENABLED=false`, then
  `docker compose up -d app` and `config:clear`. Billing is unaffected.
  Pending outbox rows simply stay pending.
- **Code:** `docker tag invoiceninja-local:rollback-<TS> invoiceninja-local:latest && docker compose up -d app`
  (the tag is printed by `deploy-billing.sh`). The migration is additive, so
  the previous code runs with the new tables in place.
- **Schema (only when abandoning the integration):**
  `php artisan migrate:rollback --path=database/migrations/2026_11_24_000001_create_akaunting_sync_tables.php`.
  This drops the mapping table and the receipts' method column.
- **Akaunting data:** the integration never deletes. Records it created can be
  found by `IN-CLIENT-` (contact reference), `IN-INVOICE-` (order number) and
  `IN-PAY-` (transaction number). Clean-up is done by the Akaunting
  administrator.

## 9. Integration testing procedure

1. **Automated (no network):**
   `DB_DATABASE=ninja_test php vendor/bin/phpunit tests/Feature/PCFix` runs 34
   tests: 20 Akaunting tests covering the required cases, plus the 14 existing
   billing tests. They run
   against `FakeAkaunting`, which also refuses deletes and requests that lack
   the permission scope.
2. **Against the Akaunting test company** (after HTTPS), with
   `AKAUNTING_COMPANY_ID` set to the test company:
   1. Run `pcfix:akaunting check`; every line should be ✓.
   2. Register a customer. One contact appears with reference `IN-CLIENT-…`.
      Edit the customer: the same contact is updated.
   3. Issue an invoice with a mapped product, a 12% VAT line and a line
      discount. The Akaunting invoice has `order_number IN-INVOICE-…`, and its
      total and tax equal billing. Status: Synced.
   4. Record a partial GCash payment, then a Maya payment for the rest. Two
      transactions are posted to the GCash and Maya accounts, and the
      Akaunting invoice shows Paid.
   5. Click Retry, or run the backfill again: no duplicates appear.
   6. Refund or void a payment, or delete the invoice: the record appears under
      Needs review, and Akaunting is unchanged.
   7. Map a tax to a different rate in Akaunting: the invoice shows Mismatch
      with the differences, and stays held until it is retried or marked
      reviewed.
3. Then switch `AKAUNTING_COMPANY_ID` to the production company and follow
   section 7.

## 10. Known limitations

- Refunds, credit notes, cancellations and deletions are not synced; they are
  handled manually from the review queue.
- Payments recorded outside the billing console as "mobile payment" cannot be
  told apart (GCash or Maya) and stop with an error.
- Akaunting recalculates totals. Rounding or tax-rate differences are reported
  as `mismatch` and never adjusted automatically.
- Invoice surcharges are sent as extra totals and are not taxed in Akaunting.
  A taxed surcharge therefore shows up as a mismatch.
- Only one Akaunting company per billing installation.
- Invoice Ninja's own `PaymentVoidedActivity` listener reads a property the
  void event does not have (upstream issue, outside this integration).
- `PaymentTest::testNegativePaymentPaidToDate` fails on `main` too, so it
  predates this work.
