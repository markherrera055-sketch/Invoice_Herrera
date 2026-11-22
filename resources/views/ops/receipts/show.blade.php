@extends($layout === 'portal' ? 'portal.ninja2020.layout.app' : 'ops::layouts.app')
@section('title', $receipt->receipt_number)
@section('meta_title', 'Official Receipt ' . $receipt->receipt_number)

@push('head')<link rel="stylesheet" href="{{ asset('css/pcfix-portal.css') }}?v=2"><style>@media print { nav, aside, header, .no-print { display: none !important; } }</style>@endpush

{{-- Billing console --}}
@section('content')
<div class="page-head no-print">
    <div><h1>Official receipt {{ $receipt->receipt_number }}</h1><p>Emailed: {{ $receipt->emailed_at ? $receipt->emailed_at->format('M j, Y g:i A') . ' (' . $receipt->email_channel . ')' : 'not emailed' }}</p></div>
    <div class="actions">
        <a class="btn" href="{{ route('ops.receipts.index') }}">All receipts</a>
        @if (in_array('payments.record', $opsAbilities ?? []))
            <form method="POST" action="{{ route('ops.receipts.email', $receipt->hashed_id) }}">@csrf<button class="btn">Email to customer</button></form>
        @endif
    </div>
</div>
@include('ops::receipts._document')
@endsection

{{-- Client portal --}}
@section('body')
<div class="pcx">
    <div class="head no-print"><div><h1>Official receipt {{ $receipt->receipt_number }}</h1></div><a class="btn" href="{{ route('client.ops.receipts.index') }}">All receipts</a></div>
    @include('ops::receipts._document')
</div>
@endsection
