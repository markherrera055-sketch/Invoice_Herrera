@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@use('App\Http\Controllers\Ops\OpsController')
@section('title', $job->job_number)

@section('content')
@php
    $can = fn ($a) => in_array($a, $opsAbilities, true);
    $steps = ['open' => 'Opened', 'awaiting_approval' => 'Quotation sent', 'approved' => 'Approved', 'invoiced' => 'Invoiced', 'paid' => 'Paid'];
    $order = array_keys($steps);
    $reached = array_search($job->status, $order, true);
@endphp
<div class="page-head">
    <div>
        <h1>{{ $job->job_number }} {!! OpsUi::badge($job->status, $job->statusLabel()) !!}</h1>
        <p>{{ $job->title }} · <a href="{{ route('ops.customers.show', $job->client->hashed_id) }}">{{ $job->client?->present()->name() }}</a> · {{ ucfirst($job->external_system) }} ref <span class="mono">{{ $job->external_reference }}</span></p>
    </div>
</div>

@if ($job->status !== 'cancelled' && $job->status !== 'declined')
<ol class="steps mb">
    @foreach ($steps as $k => $label)
        <li class="{{ $reached !== false && array_search($k, $order, true) <= $reached ? 'done' : '' }}">{{ $label }}</li>
    @endforeach
</ol>
@endif

@if ($job->status === 'approved')
    <div class="alert alert-success">Customer approval recorded — the service team may proceed. When the service system reports completion, the invoice is generated automatically.</div>
@elseif ($job->status === 'awaiting_approval')
    <div class="alert alert-warn">Waiting for the customer to approve the quotation in the client portal. Work must not start (or continue) until it is approved.</div>
@elseif ($job->status === 'declined')
    <div class="alert alert-error">The customer declined the quotation. Issue a revised quotation or cancel the job.</div>
@endif

<div class="grid g-main">
    <div class="stack">
        <div class="card">
            <div class="card-head"><h2>Quotations &amp; approval record</h2></div>
            <div class="table-wrap"><table class="t">
                <thead><tr><th>Quotation</th><th>Type</th><th class="num">Amount</th><th>Status</th><th>Approval record</th><th></th></tr></thead>
                <tbody>
                @forelse ($links as $l)
                    <tr>
                        <td>@if ($l->quote)<a href="{{ OpsController::adminUrl('quotes/' . $l->quote->hashed_id . '/edit') }}" target="_blank" rel="noopener">{{ $l->quote->number }}</a>@endif<br><small>{{ $l->quote?->date }}{{ $l->template ? ' · template: ' . $l->template->name : '' }}</small></td>
                        <td>{{ $l->kind === 'additional' ? 'Additional repairs' : 'Initial' }}@if ($l->parentQuote)<br><small>supplements {{ $l->parentQuote->number }}</small>@endif @if ($l->reason)<br><small>{{ $l->reason }}</small>@endif</td>
                        <td class="num">{{ OpsUi::money($l->quote?->amount) }}</td>
                        <td>{!! OpsUi::quoteStatus($l->quote) !!}</td>
                        <td>
                            @if ($l->decision)
                                {!! OpsUi::badge($l->decision, ucfirst($l->decision)) !!}<br>
                                <small>{{ $l->decided_at?->format('M j, Y g:i A') }} · {{ $l->decision_channel === 'portal' ? 'client portal' : $l->decision_channel }} · {{ $l->decidedByLabel() }}{{ $l->decision_ip ? ' · IP ' . $l->decision_ip : '' }}</small>
                                @if ($l->decision_notes)<br><small>“{{ $l->decision_notes }}”</small>@endif
                            @else
                                <small class="muted">Awaiting customer decision</small>
                            @endif
                        </td>
                        <td>
                            @if (! $l->decision && $l->quote && in_array((int) $l->quote->status_id, [1, 2], true) && $can('quotes.manage'))
                                <form method="POST" action="{{ route('ops.jobs.withdraw', [$job->hashed_id, $l->hashed_id]) }}" data-confirm="Withdraw quotation {{ $l->quote->number }}? The customer will no longer be able to approve it.">@csrf<button class="btn btn-sm">Withdraw</button></form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">No quotation yet.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>

        @if (! $job->isClosed() && ! $hasPending && $can('quotes.manage'))
        @php $kind = $hasApproved ? 'additional' : 'initial'; @endphp
        <div class="card">
            <div class="card-head"><h2>{{ $kind === 'additional' ? 'Quotation for additional repairs' : 'Prepare quotation' }}</h2><small>{{ $kind === 'additional' ? 'Linked to the approved quotation; the customer approves it digitally before the extra work.' : 'Emailed to the customer for digital approval in the client portal.' }}</small></div>
            <div class="card-body">
                @if ($templates->count())
                <form method="POST" action="{{ route('ops.jobs.quote', $job->hashed_id) }}" class="mb">
                    @csrf
                    <input type="hidden" name="mode" value="template"><input type="hidden" name="kind" value="{{ $kind }}">
                    <div class="form-row">
                        <div class="field"><label for="template">Standard template</label>
                            <select id="template" name="template" required>
                                @foreach ($templates->groupBy(fn ($t) => $t->category ?: 'General') as $cat => $group)
                                    <optgroup label="{{ $cat }}">@foreach ($group as $t)<option value="{{ $t->hashed_id }}">{{ $t->name }} — {{ OpsUi::money($t->total()) }}</option>@endforeach</optgroup>
                                @endforeach
                            </select>
                        </div>
                        @if ($kind === 'additional')<div class="field"><label for="reason_t">Additional repairs found (shown to the customer)</label><input id="reason_t" name="reason" required maxlength="1000"></div>@endif
                    </div>
                    <input type="hidden" name="send" value="0">
                    <label class="check"><input type="checkbox" name="send" value="1" checked> Email the quotation to the customer</label>
                    <button class="btn btn-primary">Issue from template</button>
                </form>
                <h3 style="margin:8px 0">Or custom lines</h3>
                @endif
                <form method="POST" action="{{ route('ops.jobs.quote', $job->hashed_id) }}">
                    @csrf
                    <input type="hidden" name="mode" value="custom"><input type="hidden" name="kind" value="{{ $kind }}">
                    @if ($kind === 'additional')<div class="field"><label for="reason_c">Additional repairs found (shown to the customer)</label><input id="reason_c" name="reason" required maxlength="1000"></div>@endif
                    @include('ops::partials.line_editor', ['products' => $products, 'prefill' => $kind === 'initial'])
                    <input type="hidden" name="send" value="0">
                    <label class="check"><input type="checkbox" name="send" value="1" checked> Email the quotation to the customer</label>
                    <button class="btn btn-primary">Issue quotation</button>
                </form>
            </div>
        </div>
        @endif

        @if ($job->invoice)
        <div class="card">
            <div class="card-head"><h2>Invoice {{ $job->invoice->number }} {!! OpsUi::invoiceStatus($job->invoice) !!}</h2><a href="{{ OpsController::adminUrl('invoices/' . $job->invoice->hashed_id . '/edit') }}" target="_blank" rel="noopener">Open in Invoice Ninja ↗</a></div>
            <div class="card-body">
                <dl class="kv">
                    <dt>Amount</dt><dd>{{ OpsUi::money($job->invoice->amount) }}</dd>
                    <dt>Balance</dt><dd>{{ OpsUi::money($job->invoice->balance) }}</dd>
                    <dt>Due</dt><dd>{{ $job->invoice->due_date ?: '—' }}</dd>
                    <dt>Generated</dt><dd>{{ $job->invoiced_at?->format('M j, Y g:i A') }}</dd>
                </dl>
            </div>
            <div class="table-wrap"><table class="t">
                <thead><tr><th>Payment</th><th>Date</th><th>Reference</th><th class="num">Amount</th><th>Official receipt</th></tr></thead>
                <tbody>
                @forelse ($payments as $p)
                    @php $r = $receipts[$p->id] ?? null; @endphp
                    <tr><td>{{ $p->number }}</td><td>{{ $p->date }}</td><td class="mono">{{ $p->transaction_reference ?: '—' }}</td><td class="num">{{ OpsUi::money($p->amount) }}</td><td>@if ($r)<a href="{{ route('ops.receipts.show', $r->hashed_id) }}">{{ $r->receipt_number }}</a>@else — @endif</td></tr>
                @empty
                    <tr><td colspan="5" class="empty">No payments yet. Record one under <a href="{{ route('ops.billing.index', ['q' => $job->invoice->number]) }}">Payment Monitoring</a>.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>
        @endif
    </div>

    <div class="stack">
        <div class="card"><div class="card-head"><h2>Job</h2></div><div class="card-body">
            <dl class="kv">
                <dt>Customer</dt><dd>{{ $job->client?->present()->name() }}</dd>
                <dt>Source</dt><dd>{{ ucfirst($job->external_system) }} system</dd>
                <dt>Reference</dt><dd class="mono">{{ $job->external_reference }}</dd>
                <dt>Opened</dt><dd>{{ $job->created_at?->format('M j, Y g:i A') }}{{ $job->user ? ' by ' . $job->user->present()->name() : '' }}</dd>
                @if ($job->completed_at)<dt>Completed</dt><dd>{{ $job->completed_at->format('M j, Y g:i A') }}</dd>@endif
                @if ($job->completion_summary)<dt>Summary</dt><dd>{{ $job->completion_summary }}</dd>@endif
            </dl>
            @if ($job->description)<p class="muted">{{ $job->description }}</p>@endif
        </div></div>

        @if ($job->status === 'approved' && $can('invoices.generate'))
        <div class="card"><div class="card-head"><h2>Service completed</h2></div>
            <form method="POST" action="{{ route('ops.jobs.complete', $job->hashed_id) }}" class="card-body" data-confirm="Mark the service as completed and generate the invoice from the approved quotations?">
                @csrf
                <p class="muted">Use this when the service system cannot report completion. The invoice is built from every approved quotation.</p>
                <div class="field"><label for="summary">Completion summary</label><textarea id="summary" name="summary" maxlength="2000"></textarea></div>
                <input type="hidden" name="send" value="0">
                <label class="check"><input type="checkbox" name="send" value="1" checked> Email the invoice to the customer</label>
                <button class="btn btn-primary">Complete &amp; generate invoice</button>
            </form>
        </div>
        @endif

        @if (! $job->invoice_id && $job->status !== 'cancelled' && $can('quotes.manage'))
        <div class="card"><div class="card-head"><h2>Cancel job</h2></div>
            <form method="POST" action="{{ route('ops.jobs.cancel', $job->hashed_id) }}" class="card-body" data-confirm="Cancel this billing job? Pending quotations are withdrawn.">
                @csrf
                <div class="field"><label for="reason">Reason</label><input id="reason" name="reason" required maxlength="500"></div>
                <button class="btn btn-danger btn-sm">Cancel billing job</button>
            </form>
        </div>
        @endif
    </div>
</div>
@endsection
