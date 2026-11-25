# Invoice Ninja → Akaunting integration (one-way)

Billing (Invoice Ninja, `13.210.120.80`) is the source of truth for customers,
sales invoices and customer payments. It copies them to Akaunting 3.2.4
(`52.63.128.244`, managed by the accounting team) through Akaunting's REST API.
Nothing is read back from Akaunting except to verify what was written.

Status: implemented and tested against a mocked Akaunting API. The connection
runs through an **SSH tunnel** from the billing EC2 to the Akaunting EC2 (no
domain, DNS, certificate or extra server). **Disabled in production
(`AKAUNTING_ENABLED=false`) until the tunnel is set up and
`pcfix:akaunting check` passes.**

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
- **Every request** carries Basic auth (API Key and API Token, in the
  `Authorization` header only), `X-Company`, `Accept: application/json` and
  the permission scope (`search=type:customer` / `search=type:invoice`).
  Redirects are not followed, TLS certificates are verified, and credentials
  never appear in URLs, logs or error messages.
- **Tunnel failures** are retried by the outbox like any network error. The
  error says which kind it is: *SSH tunnel unavailable* (nothing listens on the
  local end), *Akaunting API unavailable through the SSH tunnel* (the tunnel
  answered but Akaunting did not, or the tunnel dropped mid-request), *timed
  out*, or an authentication failure (401, not retried). Every request opens a
  new connection, so nothing needs resetting when the tunnel comes back. A
  write whose response was lost with the tunnel is found by its identifier on
  the retry and adopted, never repeated.

## 3. Configuration (billing `.env`)

Every id comes from the Akaunting administrator; none is guessed. A missing
mapping stops that record with a configuration error.

| Variable | Example | Notes |
|---|---|---|
| `AKAUNTING_ENABLED` | `false` | keep `false` until the tunnel works and `check` passes |
| `AKAUNTING_SSH_TUNNEL` | `true` | the base URL is the local end of the SSH tunnel; any other host is refused |
| `AKAUNTING_BASE_URL` | `http://host.docker.internal:18080/api` | the tunnel's local end as seen from the app container (`/api`, `/api/` or no suffix all give `…/api/<path>`). `127.0.0.1` is refused inside the container. `http://` is accepted only for the tunnel end or localhost, otherwise `https://` |
| `AKAUNTING_HOST_HEADER` | `52.63.128.244` | `Host` header on every request; **required** with the tunnel, because Akaunting only trusts its own host name and answers `host.docker.internal:18080` with HTTP 500 "Untrusted Host". Bare host or IP, optionally `:port` |
| `AKAUNTING_API_KEY` | `in-integration@…` | the integration user's **email** (HTTP Basic user-id; must not contain `:`) |
| `AKAUNTING_API_TOKEN` | `'…'` | that user's **generated password** (HTTP Basic password; may contain `:`). Wrap it in single quotes. Older names `AKAUNTING_USERNAME` / `AKAUNTING_PASSWORD` still work. The user needs `read-api` and create/update on customers, invoices, transactions |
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

1. **SSH tunnel access** for the billing server only (section 6.2).
2. The API Key (the dedicated integration user's email) and API Token (its
   generated password). Send them through a private channel, never in chat or
   git.
3. The company id; PHP enabled as a currency.
4. Ids for: the income category; an account for each payment method; the
   offline payment method codes; the taxes billing uses (with their rates);
   catalogue items for the product keys, or one default item.
5. A separate **test company** (its own `X-Company` id) for the first run.

## 5. Connection: SSH tunnel

Akaunting answers only plain HTTP, so the API calls travel inside an SSH
connection from the billing EC2 to the Akaunting EC2. No domain, DNS,
certificate or extra server is needed.

```
billing EC2 13.210.120.80                                     Akaunting EC2 52.63.128.244
┌──────────────────────────────────────────────┐              ┌──────────────────────────┐
│ app container                                │              │                          │
│  http://host.docker.internal:18080/api ┐     │              │                          │
│                                      ▼       │  SSH (22),   │  sshd: user ninja-tunnel,│
│ systemd "akaunting-tunnel" (ssh -N)          │  encrypted,  │  key-only, forwarding    │
│  listens 172.17.0.1:18080 (Docker bridge) ───┼─────────────►│  only to 127.0.0.1:80 ──►│ Akaunting
│  and 127.0.0.1:18080 (host checks)           │  key auth    │                          │ (Apache, port 80)
└──────────────────────────────────────────────┘              └──────────────────────────┘
```

- The app runs in Docker, so its own `127.0.0.1` is the container, not the
  host. The tunnel therefore also listens on the Docker bridge address
  (`172.17.0.1`), which only this host and its containers can reach, and the
  app calls it as `host.docker.internal` (`extra_hosts: host-gateway` in
  `docker-compose.yml`). Nothing is published on the public interface.
- Between the two servers, everything (including the `Authorization` header)
  is inside SSH. Plain HTTP only exists inside the billing host and on the
  Akaunting host's loopback.
- The SSH key belongs to a dedicated, no-login user on the billing host. On the
  Akaunting side it may only open forwards to `127.0.0.1:80`, only from
  `13.210.120.80`: no shell, no other ports, no agent or X11.
- systemd restarts the tunnel 10 s after it drops. `ServerAliveInterval`
  detects a dead connection within about 90 s. Pending syncs are retried by the
  outbox (1, 5, 15, 60, 240 min).
- The integration refuses `AKAUNTING_BASE_URL=http://52.63.128.244` (plain HTTP
  across the internet). With `AKAUNTING_SSH_TUNNEL=true` it accepts only the
  tunnel's local end.

### 5.1 Shared contract with Akaunting

The Akaunting repository documents the tunnel in
`docs/integrations/ssh-tunnel.md`. Both sides describe the **same listener**
from different places:

| Contract item | Akaunting document | Billing (Invoice Ninja in Docker) |
|---|---|---|
| Tunnel listener on the billing EC2 | `127.0.0.1:18080` | `127.0.0.1:18080` **and** `172.17.0.1:18080` (Docker bridge), both forwarded to Akaunting's `127.0.0.1:80` |
| API base URL | `http://127.0.0.1:18080/api` (EC2 host view) | `AKAUNTING_BASE_URL=http://host.docker.internal:18080/api` (container view; `host-gateway` = `172.17.0.1`) |
| Authentication | HTTP Basic | HTTP Basic, `Authorization` header only |
| API Key | integration user's email | `AKAUNTING_API_KEY` → Basic user-id |
| API Token | integration user's generated password | `AKAUNTING_API_TOKEN` → Basic password |
| Host header | `Host: 52.63.128.244` on every request | `AKAUNTING_HOST_HEADER=52.63.128.244`, sent on every request (required in tunnel mode) |
| Company | `X-Company: 1` | `AKAUNTING_COMPANY_ID=1` → `X-Company: 1` on every request, never `?company_id=` |
| SSH destination | `ninja-tunnel@52.63.128.244` (*user name and authorized key to be confirmed by the Akaunting administrator*) | systemd `akaunting-tunnel` → `ninja-tunnel@52.63.128.244` |
| Health check | `GET /api/ping`, then a read-only company-scoped endpoint | `pcfix:akaunting check` / console **Check**: `GET /api/ping` (tunnel + credentials), then `GET /api/contacts?search=type:customer&limit=1` (company access via `X-Company`; any returned `company_id` must equal `AKAUNTING_COMPANY_ID`) |
| Host key | *to confirm: the Akaunting administrator sends the ed25519 fingerprint* | pinned in `known_hosts`, `StrictHostKeyChecking=yes`, `HostKeyAlgorithms=ssh-ed25519`, `UpdateHostKeys=no` |

Do **not** copy `http://127.0.0.1:18080/api` into billing's `.env`. Inside the
app container, `127.0.0.1` is the container, not the EC2 host, so nothing would
answer. The integration refuses it with a message pointing to
`host.docker.internal`. On the EC2 host itself (shell, `curl`), use
`127.0.0.1:18080` as the Akaunting document says.

`GET /api/ping` proves the tunnel and the credentials. It does not prove that
the user may work in the company named in `X-Company`, so the health check also
makes one read-only, company-scoped request. A 403 there means the user lacks
`read-api` or customer permissions in that company. When that request returns
a contact, its `company_id` must equal `AKAUNTING_COMPANY_ID`; otherwise the
check fails. With no contacts yet, company access is confirmed but not
cross-checked against data.

Expected answers: valid credentials and company → 200. Wrong API Key/Token →
401 (not retried). No access to the company → 401 or 403, depending on
Akaunting (not retried). Wrong or missing Host header → 500 "Untrusted Host"
(not retried; the message names `AKAUNTING_HOST_HEADER`). Other 500s, 502, 503,
504, timeouts and tunnel failures are retried by the outbox.

### 5.2 Billing EC2 status (read-only inspection, 2026-11-25)

| Item | Found |
|---|---|
| OpenSSH client | installed (OpenSSH 10.2) |
| `akaunting-tunnel` user, tunnel key | **not created yet** |
| Pinned host key for 52.63.128.244 | **none yet** |
| `akaunting-tunnel.service` | **not installed**; nothing listens on 18080 |
| `docker0` | `172.17.0.1/16` (matches the `-L 172.17.0.1:18080` binding); compose network gateway `172.18.0.1` |
| Firewall | UFW inactive, iptables `INPUT ACCEPT`: nothing blocks container → `172.17.0.1:18080` |
| Container → `172.17.0.1:18080` | TCP *connection refused*: the route to the host works, there is just no listener yet |
| `host.docker.internal` in the container | **does not resolve**: the running container predates the `extra_hosts` change |
| Deployed code | `main` at `b9ee545`: the Akaunting integration is not deployed; no `AKAUNTING_*` in `.env` |

The Akaunting server was not contacted.

Verified read-only on 2026-11-24 from both servers: Akaunting port 80 was
reachable from billing (401 without credentials), 443 closed, 3306 not public.
The billing database container is not published.

Network rules (made by each server's owner; none by this integration):

| Where | Rule |
|---|---|
| Akaunting security group, inbound | **TCP 22 from `13.210.120.80/32`** (billing), plus the administrator's own IP. Never `0.0.0.0/0` |
| Billing security group, outbound | TCP 22 to `52.63.128.244/32` (the default allow-all outbound already covers this) |
| Both | no database port open; the tunnel port 18080 is never opened in a security group |

## 6. SSH tunnel setup

### 6.1 Billing EC2 (Invoice Ninja administrator)

```bash
ssh ec2-13-210-120-80.ap-southeast-2.compute.amazonaws.com

# 1. Dedicated no-login user that owns the tunnel key
sudo useradd --system --create-home --home-dir /var/lib/akaunting-tunnel --shell /usr/sbin/nologin akaunting-tunnel
sudo -u akaunting-tunnel mkdir -m 700 /var/lib/akaunting-tunnel/.ssh
sudo -u akaunting-tunnel ssh-keygen -t ed25519 -N '' -C 'billing-13.210.120.80 akaunting-tunnel' \
     -f /var/lib/akaunting-tunnel/.ssh/id_ed25519

# 2. Send ONLY the public key to the Akaunting administrator (the private key never leaves this host)
sudo cat /var/lib/akaunting-tunnel/.ssh/id_ed25519.pub

# 3. Docker bridge address the container reaches as host.docker.internal (normally 172.17.0.1)
ip -4 -br addr show docker0
```

Once the Akaunting administrator has done section 6.2, pin Akaunting's host
key and test the tunnel by hand (stop it with Ctrl-C):

```bash
# 4. Compare this fingerprint with the one the Akaunting administrator sent (6.2 step 5).
#    Install it only if they match.
ssh-keyscan -t ed25519 52.63.128.244 2>/dev/null > /tmp/akaunting_hostkey
ssh-keygen -lf /tmp/akaunting_hostkey
sudo install -o akaunting-tunnel -g akaunting-tunnel -m 644 /tmp/akaunting_hostkey /var/lib/akaunting-tunnel/.ssh/known_hosts
rm /tmp/akaunting_hostkey

# 5. Manual test
sudo -u akaunting-tunnel ssh -N -T -i /var/lib/akaunting-tunnel/.ssh/id_ed25519 \
     -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o HostKeyAlgorithms=ssh-ed25519 \
     -o ExitOnForwardFailure=yes -L 127.0.0.1:18080:127.0.0.1:80 ninja-tunnel@52.63.128.244
# in a second shell (host view, as in Akaunting's document): expect 401 (no credentials sent)
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: 52.63.128.244' http://127.0.0.1:18080/api/ping
```

Then install it as a service. Replace `172.17.0.1` if step 3 showed another
address.

```bash
sudo tee /etc/systemd/system/akaunting-tunnel.service >/dev/null <<'EOF'
[Unit]
Description=SSH tunnel to the Akaunting API (52.63.128.244)
After=network-online.target docker.service
Wants=network-online.target
StartLimitIntervalSec=0

[Service]
User=akaunting-tunnel
ExecStart=/usr/bin/ssh -N -T \
  -i /var/lib/akaunting-tunnel/.ssh/id_ed25519 \
  -o IdentitiesOnly=yes -o BatchMode=yes \
  -o StrictHostKeyChecking=yes -o HostKeyAlgorithms=ssh-ed25519 -o UpdateHostKeys=no \
  -o UserKnownHostsFile=/var/lib/akaunting-tunnel/.ssh/known_hosts \
  -o ExitOnForwardFailure=yes -o ServerAliveInterval=30 -o ServerAliveCountMax=3 -o ConnectTimeout=10 \
  -L 127.0.0.1:18080:127.0.0.1:80 \
  -L 172.17.0.1:18080:127.0.0.1:80 \
  ninja-tunnel@52.63.128.244
Restart=always
RestartSec=10
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=strict
ProtectHome=yes

[Install]
WantedBy=multi-user.target
EOF

sudo systemctl daemon-reload
sudo systemctl enable --now akaunting-tunnel
systemctl status akaunting-tunnel --no-pager
sudo ss -ltnp | grep 18080          # expect 127.0.0.1:18080 and 172.17.0.1:18080 only
```

If `sudo ufw status` reports `active`, the container cannot reach
`172.17.0.1:18080` until the firewall allows it. That change is the billing
administrator's to make; the integration does not change firewall rules.

Troubleshooting: `journalctl -u akaunting-tunnel -n 50`. *Permission denied
(publickey)* means the key is not installed on the Akaunting side. *Host key
verification failed* means the known_hosts entry is missing or Akaunting's host
key changed: confirm with the administrator before replacing it. *cannot listen
to port* means another process holds 18080, or `docker0` was not up yet (systemd
retries).

### 6.2 Akaunting EC2 (Akaunting administrator only)

The billing team never logs in to the Akaunting server. Its administrator
runs these steps there, with the public key from 6.1 step 2.

```bash
# 1. Forward-only user: no password, no shell
sudo useradd --create-home --shell /usr/sbin/nologin ninja-tunnel
sudo passwd -l ninja-tunnel
sudo install -d -m 700 -o ninja-tunnel -g ninja-tunnel /home/ninja-tunnel/.ssh

# 2. Authorize the billing key: only from 13.210.120.80, only to 127.0.0.1:80, nothing else
echo 'from="13.210.120.80",restrict,port-forwarding,permitopen="127.0.0.1:80",command="/usr/sbin/nologin" ssh-ed25519 AAAA...PASTE-PUBLIC-KEY... billing-13.210.120.80 akaunting-tunnel' \
  | sudo tee /home/ninja-tunnel/.ssh/authorized_keys >/dev/null
sudo chown ninja-tunnel:ninja-tunnel /home/ninja-tunnel/.ssh/authorized_keys
sudo chmod 600 /home/ninja-tunnel/.ssh/authorized_keys

# 3. Recommended: the same limits in sshd itself (also needed if AllowTcpForwarding is "no";
#    if sshd_config has AllowUsers, add ninja-tunnel there)
sudo tee /etc/ssh/sshd_config.d/60-ninja-tunnel.conf >/dev/null <<'EOF'
Match User ninja-tunnel
    AllowTcpForwarding local
    PermitOpen 127.0.0.1:80
    X11Forwarding no
    AllowAgentForwarding no
    PermitTTY no
    PasswordAuthentication no
EOF
sudo sshd -t && (sudo systemctl reload ssh || sudo systemctl reload sshd)

# 4. Akaunting must answer on the loopback (expect 401)
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: 52.63.128.244' http://127.0.0.1/api/ping

# 5. Send the host key fingerprint to the billing administrator (for 6.1 step 4)
ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub
```

6. Security group: allow inbound TCP 22 from `13.210.120.80/32`. If port 22 is
   open to `0.0.0.0/0`, narrow it to this address and the administrator's own.
7. Create the API Key / API Token for a dedicated API user (`read-api`, and
   create/update on customers, invoices and transactions). Send them privately.

If Akaunting listens on a port other than 80 on its host, use that port in
`permitopen`, `PermitOpen` and the `-L …:127.0.0.1:<port>` arguments. If
Akaunting's web server only answers a specific host name, `pcfix:akaunting
check` will report HTTP 404. The requests arrive with `Host:
host.docker.internal:18080`.

### 6.3 Removing access

- Billing side: `sudo systemctl disable --now akaunting-tunnel`.
- Akaunting side: delete the line from `/home/ninja-tunnel/.ssh/authorized_keys`,
  or `sudo usermod -L -s /usr/sbin/nologin ninja-tunnel`, and remove the security
  group rule.

## 7. Deployment (billing EC2, after approval)

```bash
ssh ec2-13-210-120-80.ap-southeast-2.compute.amazonaws.com
cd ~/Invoice_Herrera

# 1. Deploy the branch (DB dump + rollback image tag + thin image + restart; composer/Dockerfile unchanged)
~/backups/deploy-billing.sh feature/akaunting-integration     # or main after the PR is merged

# 2. Migration: runs in the entrypoint; it is additive (new ops_akaunting_links, new ops_receipts.method)
docker exec -u www-data invoice_herrera-app-1 php artisan migrate:status | grep akaunting

# 3. SSH tunnel running (section 6.1)
systemctl is-active akaunting-tunnel

# 4. Add the AKAUNTING_* variables to ~/Invoice_Herrera/.env (bind-mounted), with
#    AKAUNTING_ENABLED=false
#    AKAUNTING_SSH_TUNNEL=true
#    AKAUNTING_BASE_URL=http://host.docker.internal:18080/api   (not 127.0.0.1: inside the container that is the container)
#    AKAUNTING_HOST_HEADER=52.63.128.244
#    AKAUNTING_API_KEY=<integration user email>
#    AKAUNTING_API_TOKEN='<generated password>'   (single quotes; typed in, never pasted into chat or shell history)
#    AKAUNTING_COMPANY_ID=<company id, sent as X-Company>
chmod 600 .env
nano .env
docker compose up -d app        # re-reads .env; also applies extra_hosts host.docker.internal
docker exec invoice_herrera-app-1 getent hosts host.docker.internal   # expect 172.17.0.1
docker exec -u www-data invoice_herrera-app-1 php artisan config:clear

# 5. Verify tunnel, authentication and every mapped id (works while the sync is disabled; writes nothing)
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:akaunting check

# 6. Preview, then backfill existing records (safe to repeat)
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:akaunting backfill --dry-run
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:akaunting backfill --since=2026-11-01 --limit=20
docker exec -u www-data invoice_herrera-app-1 php artisan pcfix:akaunting backfill

# 7. Enable real-time sync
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

After a tunnel outage: once `systemctl is-active akaunting-tunnel` says
`active`, pending events go out on the next 5-minute run. Events that used up
their attempts (an outage longer than about 5 hours) are `failed`. Re-send them
with `pcfix:akaunting retry`; duplicates are prevented by the identifier
lookup.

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
   `DB_DATABASE=ninja_test php vendor/bin/phpunit tests/Feature/PCFix` runs 39
   tests: 25 Akaunting tests covering the required cases, plus the 14 existing
   billing tests. They run
   against `FakeAkaunting`, which also refuses deletes and requests that lack
   the permission scope. Five of them use the tunnel endpoint
   (`http://host.docker.internal:18080/api`) with the agreed contract values: an
   email as API Key, and a generated password containing `:` and `#` as API
   Token. They also cover the company-scoped health check, refusing
   `127.0.0.1` inside the container, and `/api` normalisation. They check that credentials appear
   only in the header (never in URLs, stored errors or logs), that the tunnel
   configuration rules hold, and that each failure type is classified. They
   also check recovery after the tunnel is down, drops mid-write, or Akaunting
   is down behind it, with no duplicates and every record read back.
2. **Against the Akaunting test company** (after the tunnel is up), with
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
- The tunnel is a single SSH connection. While it is down, syncs wait in the
  outbox; billing itself is unaffected. The tunnel protects only this
  integration: Akaunting's own web pages are still plain HTTP for its users.
- Invoice Ninja's own `PaymentVoidedActivity` listener reads a property the
  void event does not have (upstream issue, outside this integration).
- `PaymentTest::testNegativePaymentPaidToDate` fails on `main` too, so it
  predates this work.
