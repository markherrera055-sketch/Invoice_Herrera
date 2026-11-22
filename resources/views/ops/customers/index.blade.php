@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@section('title', 'Customer Accounts')

@section('content')
<div class="page-head">
    <div><h1>Customer accounts</h1><p>Invoice Ninja clients with their billing balance.</p></div>
    <div class="actions">
        <a class="btn" href="{{ route('ops.customers.index', ['view' => 'duplicates']) }}">Find duplicate profiles</a>
        @if (in_array('customers.manage', $opsAbilities))<a class="btn btn-primary" href="{{ route('ops.customers.create') }}">Register customer</a>@endif
    </div>
</div>
<div class="tabs">
    <a href="{{ route('ops.customers.index') }}" class="{{ request('view') !== 'balance' ? 'active' : '' }}">All customers</a>
    <a href="{{ route('ops.customers.index', ['view' => 'balance']) }}" class="{{ request('view') === 'balance' ? 'active' : '' }}">With outstanding balance</a>
</div>
<div class="card">
    <div class="card-head"><form method="GET" class="filters"><input type="hidden" name="view" value="{{ request('view') }}"><div class="field"><input type="search" name="q" value="{{ request('q') }}" placeholder="Name, number, email or phone" aria-label="Search"></div><button class="btn">Search</button></form></div>
    <div class="table-wrap"><table class="t">
        <thead><tr><th>Customer</th><th>Primary contact</th><th>Phone</th><th class="num">Balance</th><th class="num">Paid to date</th></tr></thead>
        <tbody>
        @forelse ($clients as $c)
            @php $pc = $c->contacts->first(); @endphp
            <tr>
                <td><a class="row-link" href="{{ route('ops.customers.show', $c->hashed_id) }}">{{ $c->present()->name() }}</a><br><small>#{{ $c->number }}</small></td>
                <td>{{ trim(($pc->first_name ?? '') . ' ' . ($pc->last_name ?? '')) }}<br><small>{{ $pc->email ?? '' }}</small></td>
                <td>{{ $c->phone ?: ($pc->phone ?? '—') }}</td>
                <td class="num">{{ OpsUi::money($c->balance) }}</td>
                <td class="num">{{ OpsUi::money($c->paid_to_date) }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="empty">No customers match.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $clients->links('ops::partials.pagination') }}
</div>
@endsection
