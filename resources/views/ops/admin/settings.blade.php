@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@section('title', 'Settings')

@section('content')
<div class="page-head"><div><h1>Billing settings</h1><p>Values come from <span class="mono">config/pcfix.php</span> / <span class="mono">.env</span> and Invoice Ninja's company settings.</p></div></div>
<div class="grid g-2">
    <div class="card">
        <div class="card-head"><h2>Scope of this system</h2></div>
        <div class="card-body">
            <p>Invoice Ninja is the <strong>billing system</strong>: customer billing records, quotations and digital approval, invoices, payments, official receipts, reminders and receivables.</p>
            <p class="muted">Service intake, technician assignment, repair execution, warranty, inventory, purchasing, expenses, accounting, sales reporting and HR are handled by the other PCFix systems, which use the billing API and receive billing events.</p>
        </div>
    </div>
    <div class="card">
        <div class="card-head"><h2>Quotations &amp; invoices</h2></div>
        <div class="card-body">
            <dl class="kv">
                <dt>Service fee</dt><dd>{{ OpsUi::money(config('pcfix.defaults.service_fee')) }} <small class="mono">PCFIX_SERVICE_FEE</small></dd>
                <dt>Labor rate / hour</dt><dd>{{ OpsUi::money(config('pcfix.defaults.labor_rate')) }} <small class="mono">PCFIX_LABOR_RATE</small></dd>
                <dt>Auto-convert quotes</dt><dd>{{ ($settings->auto_convert_quote ?? false) ? 'On' : 'Off' }} — quotations linked to a billing job are never auto-converted; they are invoiced together when the service is completed.</dd>
                <dt>Invoice terms</dt><dd>Due date, numbering, taxes and PDF design follow Invoice Ninja settings.</dd>
            </dl>
        </div>
    </div>
    <div class="card">
        <div class="card-head"><h2>Receipts &amp; reminders</h2></div>
        <div class="card-body">
            <dl class="kv">
                <dt>Receipt numbering</dt><dd><span class="mono">{{ config('pcfix.receipts.prefix') }}-{{ now()->year }}-00001</span> <small class="mono">PCFIX_RECEIPT_PREFIX</small></dd>
                <dt>Receipt email</dt><dd>{{ config('pcfix.receipts.auto_email') ? 'Always (when the native receipt is off)' : 'Only Invoice Ninja native receipts' }} <small class="mono">PCFIX_RECEIPT_AUTO_EMAIL</small></dd>
                <dt>Email reminders</dt><dd>Invoice Ninja → Settings → Reminders (scheduled)</dd>
                <dt>SMS</dt><dd>{!! $smsConfigured ? '<span class="badge b-good">Configured</span>' : '<span class="badge">Not configured</span> set PCFIX_SMS_FROM, TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN' !!}</dd>
                <dt>Messenger</dt><dd>{!! $messengerConfigured ? '<span class="badge b-good">Configured</span>' : '<span class="badge">Not configured</span> set PCFIX_MESSENGER_PAGE_TOKEN' !!}<br><small>Customer PSID in contact field <span class="mono">{{ config('pcfix.messenger.psid_field') }}</span></small></dd>
                <dt>Reminder channels</dt><dd>{{ implode(', ', config('pcfix.reminders.channels')) ?: 'none' }} · every {{ config('pcfix.reminders.interval_days') }} days while overdue · {{ config('pcfix.reminders.due_soon_days') }} days before due</dd>
                <dt>Automation</dt><dd><span class="mono">pcfix:daily</span> 08:00 · <span class="mono">pcfix:integrations</span> every 5 min (Laravel scheduler)</dd>
            </dl>
        </div>
    </div>
    <div class="card">
        <div class="card-head"><h2>Integration</h2></div>
        <div class="card-body">
            <dl class="kv">
                @foreach (config('pcfix.integrations.targets') as $name => $t)
                    <dt>{{ $t['label'] }}</dt><dd>{!! $t['url'] ? '<span class="badge b-good">Connected</span>' : '<span class="badge">Not set</span>' !!} <small class="mono">PCFIX_{{ strtoupper($name) }}_WEBHOOK_URL</small></dd>
                @endforeach
                <dt>Signature</dt><dd>{!! config('pcfix.integrations.secret') ? '<span class="badge b-good">HMAC-SHA256</span>' : '<span class="badge b-warn">Unsigned</span> set PCFIX_WEBHOOK_SECRET' !!}</dd>
                <dt>API</dt><dd><a href="{{ route('ops.integrations.api') }}">API reference</a></dd>
            </dl>
        </div>
    </div>
</div>
@endsection
