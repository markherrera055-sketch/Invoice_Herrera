@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@use('App\Http\Controllers\Ops\OpsController')
@section('title', 'Payment Monitoring')

@section('content')
@php
    $canPay = in_array('payments.record', $opsAbilities);
    $canRemind = in_array('reminders.send', $opsAbilities);
@endphp
<div class="page-head">
    <div><h1>Payment monitoring</h1><p>Real-time invoice payment status. Invoice generated → customer notified → payment received → status updated → official receipt issued.</p></div>
</div>

<div class="grid g-4 mb">
    @foreach (['unpaid' => 'Unpaid (open)', 'partial' => 'Partially paid', 'overdue' => 'Overdue', 'paid' => 'Paid this month'] as $k => $label)
        <a class="card stat" href="{{ route('ops.billing.index', ['bucket' => $k]) }}" style="{{ $bucket === $k ? 'border-color:var(--brand)' : '' }}">
            <div class="label">{{ $label }}</div>
            <div class="value">{{ OpsUi::money($summary[$k]->s) }}</div>
            <div class="sub">{{ $summary[$k]->c }} invoice{{ $summary[$k]->c == 1 ? '' : 's' }}</div>
        </a>
    @endforeach
</div>

<div class="card mb">
    <div class="card-head"><h2>Receivables aging</h2><small>Open balances by days past due</small></div>
    <div class="card-body">
        <div class="grid g-4" style="grid-template-columns:repeat(5,minmax(0,1fr))">
            @foreach ($aging as $key => $b)
                <div><div class="muted">{{ $b['label'] }}</div><strong style="font-size:17px">{{ OpsUi::money($b['amount']) }}</strong><br><small>{{ $b['count'] }} invoice{{ $b['count'] == 1 ? '' : 's' }}</small></div>
            @endforeach
        </div>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2>Invoices</h2>
        <form method="GET" class="filters"><input type="hidden" name="bucket" value="{{ $bucket }}"><div class="field"><input type="search" name="q" value="{{ request('q') }}" placeholder="Invoice no., job ref or customer" aria-label="Search"></div><button class="btn">Search</button></form>
    </div>
    <div class="table-wrap"><table class="t">
        <thead><tr><th>Invoice</th><th>Customer</th><th>Billing job</th><th>Due</th><th class="num">Amount</th><th class="num">Balance</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        @forelse ($invoices as $inv)
            @php $job = $jobsByInvoice[$inv->id] ?? null; $open = in_array((int) $inv->status_id, [2, 3], true); @endphp
            <tr>
                <td><a class="row-link" href="{{ OpsController::adminUrl('invoices/' . $inv->hashed_id . '/edit') }}" target="_blank" rel="noopener">{{ $inv->number }}</a>@if ($inv->po_number)<br><small class="mono">{{ $inv->po_number }}</small>@endif</td>
                <td><a href="{{ route('ops.customers.show', $inv->client->hashed_id) }}">{{ $inv->client?->present()->name() }}</a></td>
                <td>@if ($job)<a href="{{ route('ops.jobs.show', $job->hashed_id) }}">{{ $job->job_number }}</a>@else — @endif</td>
                <td>{{ $inv->due_date ? \Illuminate\Support\Carbon::parse($inv->due_date)->format('M j, Y') : '—' }}</td>
                <td class="num">{{ OpsUi::money($inv->amount) }}</td>
                <td class="num">{{ OpsUi::money($inv->balance) }}</td>
                <td>{!! OpsUi::invoiceStatus($inv) !!}</td>
                <td style="min-width:220px">
                    @if ($open && $canPay)
                    <details>
                        <summary class="btn btn-sm">Record payment</summary>
                        <form method="POST" action="{{ route('ops.billing.payment', $inv->hashed_id) }}" style="margin-top:8px">
                            @csrf
                            <div class="field"><label>Amount</label><input type="number" name="amount" step="0.01" min="0.01" max="{{ $inv->balance }}" value="{{ $inv->balance }}" required></div>
                            <div class="field"><label>Method</label><select name="method">@foreach ($methods as $k => $m)<option value="{{ $k }}">{{ $m['label'] }}</option>@endforeach</select></div>
                            <div class="field"><label>Reference no. <small class="muted">(required except cash)</small></label><input name="transaction_reference" maxlength="100"></div>
                            <div class="field"><label>Date</label><input type="date" name="date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}"></div>
                            <input type="hidden" name="email_receipt" value="0">
                            <label class="check"><input type="checkbox" name="email_receipt" value="1" checked> Email official receipt</label>
                            <button class="btn btn-primary btn-sm">Save payment</button>
                        </form>
                    </details>
                    @endif
                    @if ($open && $canRemind)
                    <details style="margin-top:4px">
                        <summary class="btn btn-sm">Send reminder</summary>
                        <form method="POST" action="{{ route('ops.billing.remind', $inv->hashed_id) }}" style="margin-top:8px">
                            @csrf
                            <label class="check"><input type="checkbox" name="channels[]" value="email" checked> Email</label>
                            <label class="check"><input type="checkbox" name="channels[]" value="sms" @checked($automation['sms']) @disabled(! $automation['sms'])> SMS{{ $automation['sms'] ? '' : ' (not configured)' }}</label>
                            <label class="check"><input type="checkbox" name="channels[]" value="messenger" @checked($automation['messenger']) @disabled(! $automation['messenger'])> Messenger{{ $automation['messenger'] ? '' : ' (not configured)' }}</label>
                            <button class="btn btn-sm">Send now</button>
                        </form>
                    </details>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="empty">No invoices in this view.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $invoices->links('ops::partials.pagination') }}
</div>

<div class="card mt">
    <div class="card-head"><h2>Automation status</h2><small>Invoice Ninja settings + .env</small></div>
    <div class="card-body">
        <div class="grid g-3">
            <div>{!! $automation['email_reminders'] ? '<span class="badge b-good">On</span>' : '<span class="badge b-warn">Off</span>' !!} Scheduled email reminders <small class="muted">(Settings → Reminders)</small></div>
            <div>{!! $automation['sms'] ? '<span class="badge b-good">On</span>' : '<span class="badge">Not configured</span>' !!} SMS reminders <small class="muted">(daily, due soon + overdue)</small></div>
            <div>{!! $automation['messenger'] ? '<span class="badge b-good">On</span>' : '<span class="badge">Not configured</span>' !!} Messenger reminders</div>
            <div>{!! $automation['online_receipts'] ? '<span class="badge b-good">On</span>' : '<span class="badge">Off</span>' !!} Native receipts for online payments</div>
            <div>{!! $automation['manual_receipts'] ? '<span class="badge b-good">On</span>' : '<span class="badge">Off</span>' !!} Native receipts for manual payments</div>
            <div>{!! $automation['receipt_auto_email'] ? '<span class="badge b-good">On</span>' : '<span class="badge b-warn">Off</span>' !!} Official receipt emailed when the native receipt is off</div>
        </div>
    </div>
</div>
@endsection
