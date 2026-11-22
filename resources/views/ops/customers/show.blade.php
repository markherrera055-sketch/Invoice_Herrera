@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@use('App\Http\Controllers\Ops\OpsController')
@section('title', $client->present()->name())

@section('content')
@php $pc = $client->contacts->first(); @endphp
<div class="page-head">
    <div><h1>{{ $client->present()->name() }}</h1><p>#{{ $client->number }} · {{ $pc?->email }} · {{ $client->phone ?: $pc?->phone }}</p></div>
    <div class="actions">
        @if (in_array('quotes.manage', $opsAbilities))<a class="btn btn-primary" href="{{ route('ops.jobs.create', ['client' => $client->hashed_id]) }}">Open billing job</a>@endif
        <a class="btn" href="{{ OpsController::adminUrl('clients/' . $client->hashed_id) }}" target="_blank" rel="noopener">Open in Invoice Ninja ↗</a>
    </div>
</div>

@if ($canBilling)
<div class="grid g-4 mb">
    <div class="card stat"><div class="label">Outstanding balance</div><div class="value">{{ OpsUi::money($client->balance) }}</div></div>
    <div class="card stat"><div class="label">Paid to date</div><div class="value">{{ OpsUi::money($client->paid_to_date) }}</div></div>
    <div class="card stat"><div class="label">Overdue</div><div class="value">{{ OpsUi::money(collect($aging)->except('current')->sum('amount')) }}</div><div class="sub">{{ collect($aging)->except('current')->sum('count') }} invoices</div></div>
    <div class="card stat"><div class="label">Credit balance</div><div class="value">{{ OpsUi::money($client->credit_balance) }}</div></div>
</div>
@endif

<div class="grid g-main">
    <div class="stack">
        @if ($canBilling)
        <div class="card">
            <div class="card-head"><h2>Invoices</h2></div>
            <div class="table-wrap"><table class="t">
                <thead><tr><th>Invoice</th><th>Date</th><th>Due</th><th class="num">Amount</th><th class="num">Balance</th><th>Status</th></tr></thead>
                <tbody>
                @forelse ($invoices as $inv)
                    <tr><td><a href="{{ OpsController::adminUrl('invoices/' . $inv->hashed_id . '/edit') }}" target="_blank" rel="noopener">{{ $inv->number }}</a></td>
                        <td>{{ \Illuminate\Support\Carbon::parse($inv->date)->format('M j, Y') }}</td>
                        <td>{{ $inv->due_date ? \Illuminate\Support\Carbon::parse($inv->due_date)->format('M j, Y') : '—' }}</td>
                        <td class="num">{{ OpsUi::money($inv->amount) }}</td><td class="num">{{ OpsUi::money($inv->balance) }}</td><td>{!! OpsUi::invoiceStatus($inv) !!}</td></tr>
                @empty
                    <tr><td colspan="6" class="empty">No invoices.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>
        <div class="card">
            <div class="card-head"><h2>Payments &amp; official receipts</h2></div>
            <div class="table-wrap"><table class="t">
                <thead><tr><th>Payment</th><th>Date</th><th>Reference</th><th class="num">Amount</th><th>Receipt</th></tr></thead>
                <tbody>
                @forelse ($payments as $p)
                    @php $r = $receipts[$p->id] ?? null; @endphp
                    <tr><td>{{ $p->number }}</td><td>{{ \Illuminate\Support\Carbon::parse($p->date)->format('M j, Y') }}</td><td class="mono">{{ $p->transaction_reference ?: '—' }}</td>
                        <td class="num">{{ OpsUi::money($p->amount) }}</td>
                        <td>@if ($r)<a href="{{ route('ops.receipts.show', $r->hashed_id) }}">{{ $r->receipt_number }}</a>@else — @endif</td></tr>
                @empty
                    <tr><td colspan="5" class="empty">No payments.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>
        @endif
    </div>
    <div class="stack">
        <div class="card"><div class="card-head"><h2>Billing jobs</h2></div><div class="card-body">
            @forelse ($jobs as $j)
                <div style="padding:4px 0"><a href="{{ route('ops.jobs.show', $j->hashed_id) }}">{{ $j->job_number }}</a> {!! OpsUi::badge($j->status, $j->statusLabel()) !!}<br><small>{{ $j->title }} · ref <span class="mono">{{ $j->external_reference }}</span></small></div>
            @empty <span class="muted">No billing jobs.</span> @endforelse
        </div></div>
        <div class="card"><div class="card-head"><h2>Quotations</h2></div><div class="card-body">
            @forelse ($quotes as $q)
                <div style="padding:4px 0">{{ $q->number ?: 'Draft' }} {!! OpsUi::quoteStatus($q) !!}<br><small>{{ OpsUi::money($q->amount) }} · {{ $q->date ? \Illuminate\Support\Carbon::parse($q->date)->format('M j, Y') : '' }}</small></div>
            @empty <span class="muted">No quotations.</span> @endforelse
        </div></div>
        @if ($canBilling)
        <div class="card"><div class="card-head"><h2>Receivables aging</h2></div><div class="card-body">
            <dl class="kv">@foreach ($aging as $b)<dt>{{ $b['label'] }}</dt><dd>{{ OpsUi::money($b['amount']) }} <small>({{ $b['count'] }})</small></dd>@endforeach</dl>
        </div></div>
        @endif
    </div>
</div>
@endsection
