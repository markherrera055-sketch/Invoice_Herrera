@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@use('App\Models\Ops\BillingJob')
@section('title', 'Billing Jobs')

@section('content')
<div class="page-head">
    <div><h1>Billing jobs</h1><p>The billing side of each service job: quotation → digital approval → (service work in the service system) → completion → invoice → payment.</p></div>
    @if (in_array('quotes.manage', $opsAbilities))<a class="btn btn-primary" href="{{ route('ops.jobs.create') }}">Open billing job</a>@endif
</div>

<div class="tabs">
    <a href="{{ route('ops.jobs.index') }}" class="{{ ! $status ? 'active' : '' }}">All <small>{{ $counts->sum() }}</small></a>
    @foreach (BillingJob::STATUSES as $k => $label)
        <a href="{{ route('ops.jobs.index', ['status' => $k]) }}" class="{{ $status === $k ? 'active' : '' }}">{{ $label }} <small>{{ $counts[$k] ?? 0 }}</small></a>
    @endforeach
</div>

<div class="card">
    <div class="card-head">
        <form method="GET" class="filters"><input type="hidden" name="status" value="{{ $status }}"><div class="field"><input type="search" name="q" value="{{ request('q') }}" placeholder="Job no., service ref, title, customer" aria-label="Search"></div><button class="btn">Search</button></form>
    </div>
    <div class="table-wrap"><table class="t">
        <thead><tr><th>Job</th><th>Customer</th><th>Service reference</th><th>Status</th><th>Invoice</th><th>Updated</th></tr></thead>
        <tbody>
        @forelse ($jobs as $job)
            <tr>
                <td><a class="row-link" href="{{ route('ops.jobs.show', $job->hashed_id) }}">{{ $job->job_number }}</a><br><small>{{ \Illuminate\Support\Str::limit($job->title, 50) }}</small></td>
                <td>{{ $job->client?->present()->name() }}</td>
                <td><span class="mono">{{ $job->external_reference }}</span><br><small>{{ ucfirst($job->external_system) }} system</small></td>
                <td>{!! OpsUi::badge($job->status, $job->statusLabel()) !!}</td>
                <td>@if ($job->invoice){{ $job->invoice->number }}<br>{!! OpsUi::invoiceStatus($job->invoice) !!}@else — @endif</td>
                <td><small>{{ $job->updated_at?->diffForHumans() }}</small></td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">No billing jobs in this view. Jobs are opened by the service system through the API, or here for walk-in customers.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $jobs->links('ops::partials.pagination') }}
</div>
@endsection
