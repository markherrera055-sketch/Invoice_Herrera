@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@section('title', 'Official Receipts')

@section('content')
<div class="page-head">
    <div><h1>Official receipts</h1><p>Issued automatically for every payment (online gateway, admin app, console or another system's API call), numbered sequentially.</p></div>
</div>
<div class="card">
    <div class="card-head">
        <form method="GET" class="filters">
            <div class="field"><input type="search" name="q" value="{{ request('q') }}" placeholder="Receipt, payment, reference, customer" aria-label="Search"></div>
            <div class="field"><input type="date" name="from" value="{{ request('from') }}" aria-label="From"></div>
            <div class="field"><input type="date" name="to" value="{{ request('to') }}" aria-label="To"></div>
            <button class="btn">Filter</button>
        </form>
    </div>
    <div class="table-wrap"><table class="t">
        <thead><tr><th>Receipt</th><th>Issued</th><th>Customer</th><th>Payment</th><th class="num">Amount</th><th>Emailed</th></tr></thead>
        <tbody>
        @forelse ($receipts as $r)
            <tr>
                <td><a class="row-link mono" href="{{ route('ops.receipts.show', $r->hashed_id) }}">{{ $r->receipt_number }}</a></td>
                <td>{{ $r->issued_at?->format('M j, Y g:i A') }}</td>
                <td>{{ $r->client?->present()->name() }}</td>
                <td>{{ $r->payment?->number }}@if ($r->payment?->transaction_reference)<br><small class="mono">{{ $r->payment->transaction_reference }}</small>@endif</td>
                <td class="num">{{ OpsUi::money($r->amount, $r->currency_id) }}</td>
                <td>{!! $r->emailed_at ? '<span class="badge b-good">' . e($r->email_channel === 'native' ? 'Invoice Ninja' : 'Billing') . '</span>' : '<span class="badge">No</span>' !!}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">No receipts yet. They are created automatically when payments are recorded.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $receipts->links('ops::partials.pagination') }}
</div>
@endsection
