@extends('portal.ninja2020.layout.app')
@use('App\Services\Ops\OpsUi')
@section('meta_title', 'Official Receipts')
@push('head')<link rel="stylesheet" href="{{ asset('css/pcfix-portal.css') }}?v=2">@endpush

@section('body')
<div class="pcx">
    <div class="head">
        <div><h1>Official receipts</h1><p>An official receipt is issued automatically for every payment you make.</p></div>
    </div>
    <div class="card">
        <div class="wrap"><table>
            <thead><tr><th>Receipt</th><th>Date</th><th>Invoices</th><th style="text-align:right">Amount</th></tr></thead>
            <tbody>
            @forelse ($receipts as $r)
                <tr>
                    <td><a href="{{ route('client.ops.receipts.show', $r->hashed_id) }}">{{ $r->receipt_number }}</a></td>
                    <td>{{ $r->issued_at?->format('M j, Y') }}</td>
                    <td>{{ $r->payment?->invoices->pluck('number')->implode(', ') ?: '—' }}</td>
                    <td style="text-align:right">{{ OpsUi::money($r->amount, $r->currency_id) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted" style="text-align:center;padding:28px">No receipts yet.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
    {{ $receipts->links() }}
</div>
@endsection
