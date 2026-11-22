@extends('ops::layouts.app')
@section('title', 'API Reference')

@section('content')
<div class="page-head">
    <div><h1>Billing API reference</h1><p>How the other PCFix systems (service/repair, ordering, accounting, sales) work with billing. Base URL <span class="mono">{{ $base }}</span></p></div>
    <a class="btn" href="{{ route('ops.integrations.index') }}">Integration events</a>
</div>

<div class="card mb"><div class="card-head"><h2>Authentication</h2></div><div class="card-body">
    <p>Each system uses its own Invoice Ninja API token (Settings → Account Management → API Tokens), created for a user whose billing role grants the abilities below. Send it as <span class="mono">X-API-TOKEN</span> with <span class="mono">Content-Type: application/json</span> and <span class="mono">X-Requested-With: XMLHttpRequest</span>. Ids are Invoice Ninja hashed ids.</p>
    <pre class="mono" style="white-space:pre-wrap;font-size:12px">curl -X POST {{ $base }}/jobs \
  -H "X-API-TOKEN: &lt;token&gt;" -H "Content-Type: application/json" -H "X-Requested-With: XMLHttpRequest" \
  -d '{"client_id":"VolejRejNm","external_system":"service","external_reference":"RJ-2026-00042","title":"ThinkPad E14 - no power"}'</pre>
</div></div>

<div class="card mb"><div class="card-head"><h2>Endpoints</h2></div>
<div class="table-wrap"><table class="t">
    <thead><tr><th>Method / path</th><th>Purpose (TO-BE process)</th><th>Ability</th></tr></thead>
    <tbody>
        <tr><td class="mono">POST /customers/resolve</td><td>Validated find-or-create customer with duplicate detection. <small>200 matched · 201 created · 409 review (candidates returned; resend with <span class="mono">force_create</span>)</small></td><td class="mono">customers.manage</td></tr>
        <tr><td class="mono">GET /customers/{id}/account</td><td>Balance, aging, open invoices, recent payments (account monitoring).</td><td class="mono">customers.view</td></tr>
        <tr><td class="mono">GET /quote-templates</td><td>Standardized quotation templates.</td><td class="mono">quotes.manage</td></tr>
        <tr><td class="mono">POST /jobs</td><td>Open the billing job for a service job (idempotent on <span class="mono">external_system + external_reference</span>).</td><td class="mono">quotes.manage</td></tr>
        <tr><td class="mono">GET /jobs?external_reference=</td><td>Look up jobs; <span class="mono">repair_may_begin</span> is true once a quotation is approved.</td><td class="mono">billing.view</td></tr>
        <tr><td class="mono">GET /jobs/{id}</td><td>Job with quotations, approval records and invoice status.</td><td class="mono">billing.view</td></tr>
        <tr><td class="mono">POST /jobs/{id}/quotes</td><td>Issue a quotation from <span class="mono">template_id</span> and/or <span class="mono">line_items</span>; <span class="mono">kind=additional</span> + <span class="mono">reason</span> for additional repairs. Emailed for digital approval.</td><td class="mono">quotes.manage</td></tr>
        <tr><td class="mono">POST /jobs/{id}/complete</td><td>Service completed → invoice generated automatically from approved quotations (idempotent).</td><td class="mono">invoices.generate</td></tr>
        <tr><td class="mono">POST /jobs/{id}/cancel</td><td>Cancel a job that is not invoiced (pending quotations withdrawn).</td><td class="mono">quotes.manage</td></tr>
        <tr><td class="mono">GET /invoices/{id}</td><td>Invoice with payment status (unpaid / partially_paid / paid / overdue).</td><td class="mono">billing.view</td></tr>
        <tr><td class="mono">POST /payments</td><td>Record a payment (cash, GCash, Maya, bank transfer, check, card). Idempotent on <span class="mono">transaction_reference</span>; official receipt issued automatically.</td><td class="mono">payments.record</td></tr>
        <tr><td class="mono">POST /invoices/{id}/remind</td><td>Send a payment reminder now (<span class="mono">channels</span>: email, sms, messenger).</td><td class="mono">reminders.send</td></tr>
        <tr><td class="mono">GET /receipts?client_id=&amp;payment_id=</td><td>Official receipts.</td><td class="mono">billing.view</td></tr>
        <tr><td class="mono">GET /receivables?from=&amp;to=</td><td>Collected, invoiced, outstanding, overdue, aging, top balances.</td><td class="mono">billing.view</td></tr>
    </tbody>
</table></div></div>

<div class="card mb"><div class="card-head"><h2>Outbound events (webhooks)</h2></div><div class="card-body">
    <p>Every event is a JSON POST <span class="mono">{"id","event","occurred_at","source","company_key","data"}</span> with headers <span class="mono">X-PCFix-Event</span>, <span class="mono">X-PCFix-Delivery</span> (use it to ignore duplicates) and <span class="mono">X-PCFix-Signature: sha256=HMAC_SHA256(body, PCFIX_WEBHOOK_SECRET)</span>. Respond with any 2xx to acknowledge.</p>
    <dl class="kv">
        <dt class="mono">customer.created</dt><dd>New billing customer.</dd>
        <dt class="mono">quote.sent</dt><dd>Quotation issued for a job.</dd>
        <dt class="mono">quote.approved</dt><dd>Customer approved digitally → the service system may start / continue the work.</dd>
        <dt class="mono">quote.rejected</dt><dd>Customer declined (with notes).</dd>
        <dt class="mono">quote.withdrawn</dt><dd>Quotation withdrawn by billing staff.</dd>
        <dt class="mono">invoice.created</dt><dd>Any invoice created (accounting / sales posting).</dd>
        <dt class="mono">payment.received</dt><dd>Payment recorded from any source (with receipt number).</dd>
        <dt class="mono">invoice.paid</dt><dd>Invoice fully paid.</dd>
        <dt class="mono">receipt.issued</dt><dd>Official receipt issued.</dd>
        <dt class="mono">job.cancelled</dt><dd>Billing job cancelled.</dd>
    </dl>
</div></div>

<div class="card"><div class="card-head"><h2>Typical service job flow</h2></div><div class="card-body">
    <ol style="margin:0;padding-left:20px;line-height:1.8">
        <li>Service system: <span class="mono">POST /customers/resolve</span> → <span class="mono">client_id</span></li>
        <li>Service system: <span class="mono">POST /jobs</span> with its job number as <span class="mono">external_reference</span></li>
        <li>Service system or billing staff: <span class="mono">POST /jobs/{id}/quotes</span> (template) → customer gets the quotation by email</li>
        <li>Customer approves in the client portal → <span class="mono">quote.approved</span> webhook → repair starts</li>
        <li>Extra work found: <span class="mono">POST /jobs/{id}/quotes</span> with <span class="mono">kind=additional</span> → approved digitally → <span class="mono">quote.approved</span></li>
        <li>Repair finished: <span class="mono">POST /jobs/{id}/complete</span> → invoice generated and emailed → <span class="mono">invoice.created</span></li>
        <li>Customer pays online, at the counter, or via GCash → <span class="mono">payment.received</span>, <span class="mono">receipt.issued</span>, <span class="mono">invoice.paid</span> → Akaunting posts the entries</li>
    </ol>
</div></div>
@endsection
