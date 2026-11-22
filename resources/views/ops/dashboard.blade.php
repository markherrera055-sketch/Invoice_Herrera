@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@section('title', 'Billing Dashboard')

@section('content')
@php $can = fn ($a) => in_array($a, $opsAbilities, true); @endphp
<div class="page-head">
    <div>
        <h1>Billing dashboard</h1>
        <p>{{ $metrics->from()->format('M j, Y') }} – {{ $metrics->to()->format('M j, Y') }} · live from Invoice Ninja invoices and payments</p>
    </div>
    <form method="GET" class="filters no-print">
        <div class="field"><label for="from">From</label><input id="from" type="date" name="from" value="{{ $metrics->from()->toDateString() }}"></div>
        <div class="field"><label for="to">To</label><input id="to" type="date" name="to" value="{{ $metrics->to()->toDateString() }}"></div>
        <button class="btn">Apply</button>
    </form>
</div>

<div class="grid g-4 mb">
    <a class="card stat" href="{{ $can('billing.view') ? route('ops.billing.index') : '#' }}"><div class="label">Outstanding receivables</div><div class="value">{{ OpsUi::money($kpis['outstanding']) }}</div><div class="sub">{{ $kpis['outstanding_count'] }} open invoice{{ $kpis['outstanding_count'] == 1 ? '' : 's' }}</div></a>
    <a class="card stat" href="{{ $can('billing.view') ? route('ops.billing.index', ['bucket' => 'overdue']) : '#' }}"><div class="label">Overdue</div><div class="value">{{ OpsUi::money($kpis['overdue']) }}</div><div class="sub">{{ $kpis['overdue_count'] }} invoice{{ $kpis['overdue_count'] == 1 ? '' : 's' }} past due</div></a>
    <div class="card stat"><div class="label">Collected in period</div><div class="value">{{ OpsUi::money($kpis['collected']) }}</div><div class="sub">{{ $kpis['collected_count'] }} payments · {{ $kpis['receipts_issued'] }} receipts issued</div></div>
    <div class="card stat"><div class="label">Invoiced in period</div><div class="value">{{ OpsUi::money($kpis['invoiced']) }}</div><div class="sub">{{ $kpis['invoiced_count'] }} invoices{{ $kpis['collection_rate'] !== null ? ' · ' . $kpis['collection_rate'] . '% collected' : '' }}</div></div>
</div>

<div class="grid g-4 mb">
    <a class="card stat" href="{{ route('ops.jobs.index', ['status' => 'awaiting_approval']) }}"><div class="label">Awaiting customer approval</div><div class="value">{{ $kpis['jobs_awaiting_approval'] }}</div><div class="sub">{{ $kpis['quotes_awaiting'] }} open quotations · {{ OpsUi::money($kpis['quotes_awaiting_amount']) }}</div></a>
    <a class="card stat" href="{{ route('ops.jobs.index', ['status' => 'approved']) }}"><div class="label">Approved, in service</div><div class="value">{{ $kpis['jobs_approved'] }}</div><div class="sub">Invoiced automatically on completion</div></a>
    @if (! is_null($failedEvents))
        <a class="card stat" href="{{ route('ops.integrations.index', ['status' => 'failed']) }}"><div class="label">Failed integration events</div><div class="value">{{ $failedEvents }}</div><div class="sub">Deliveries to other systems</div></a>
    @endif
</div>

@if ($aging)
<div class="grid g-main mb">
    <div class="card">
        <div class="card-head"><h2>Invoiced vs collected</h2></div>
        <div class="card-body">@include('ops::partials.trend_chart', ['trend' => $trend])</div>
    </div>
    <div class="card">
        <div class="card-head"><h2>Receivables aging</h2><a href="{{ route('ops.billing.index') }}">Monitor</a></div>
        <div class="card-body">
            @php $agingMax = max(1, collect($aging)->max('amount')); @endphp
            @foreach ($aging as $key => $b)
                <div class="hbar" data-tip="{{ $b['label'] }}: {{ OpsUi::money($b['amount']) }} ({{ $b['count'] }} invoices)">
                    <span>{{ $b['label'] }}</span>
                    <span class="track"><span class="fill" style="display:block;width:{{ round($b['amount'] / $agingMax * 100, 1) }}%"></span></span>
                    <span class="num">{{ OpsUi::money($b['amount']) }}</span>
                </div>
            @endforeach
        </div>
    </div>
</div>
@endif

<div class="grid g-2">
    @if ($overdueInvoices->count())
    <div class="card">
        <div class="card-head"><h2>Oldest overdue invoices</h2><a href="{{ route('ops.billing.index', ['bucket' => 'overdue']) }}">All overdue</a></div>
        <div class="table-wrap"><table class="t">
            <thead><tr><th>Invoice</th><th>Customer</th><th>Due</th><th class="num">Balance</th></tr></thead>
            <tbody>
            @foreach ($overdueInvoices as $inv)
                <tr><td>{{ $inv->number }}</td><td>{{ $inv->client?->present()->name() }}</td><td>{{ \Illuminate\Support\Carbon::parse($inv->due_date)->format('M j') }} <small>({{ \Illuminate\Support\Carbon::parse($inv->due_date)->diffForHumans() }})</small></td><td class="num">{{ OpsUi::money($inv->balance) }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </div>
    @endif

    @if ($topBalances)
    <div class="card">
        <div class="card-head"><h2>Largest customer balances</h2><a href="{{ route('ops.customers.index', ['view' => 'balance']) }}">All balances</a></div>
        <div class="table-wrap"><table class="t">
            <thead><tr><th>Customer</th><th class="num">Balance</th><th class="num">Paid to date</th></tr></thead>
            <tbody>
            @foreach ($topBalances as $c)
                <tr><td><a href="{{ route('ops.customers.show', \App\Services\Ops\BillingPayloads::id($c['id'])) }}">{{ $c['name'] }}</a></td><td class="num">{{ OpsUi::money($c['balance']) }}</td><td class="num">{{ OpsUi::money($c['paid_to_date']) }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </div>
    @endif

    @if ($approvedJobs->count())
    <div class="card">
        <div class="card-head"><h2>Active billing jobs</h2><a href="{{ route('ops.jobs.index') }}">All jobs</a></div>
        <div class="table-wrap"><table class="t">
            <thead><tr><th>Job</th><th>Customer</th><th>Service ref</th><th>Status</th></tr></thead>
            <tbody>
            @foreach ($approvedJobs as $job)
                <tr><td><a class="row-link" href="{{ route('ops.jobs.show', $job->hashed_id) }}">{{ $job->job_number }}</a></td><td>{{ $job->client?->present()->name() }}</td><td class="mono">{{ $job->external_reference }}</td><td>{!! OpsUi::badge($job->status, $job->statusLabel()) !!}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </div>
    @endif
</div>

<p class="muted mt">Sales analysis, expenses and accounting reports are produced by the sales and accounting systems, which receive every invoice and payment from this billing system as integration events.</p>
@endsection
