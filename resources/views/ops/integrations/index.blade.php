@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@section('title', 'Integration Events')

@section('content')
<div class="page-head">
    <div><h1>Integration events</h1><p>Billing events sent to the other PCFix systems as signed webhooks. Failed deliveries are retried automatically (1, 5, 15, 60, 240 min) by <span class="mono">pcfix:integrations</span>.</p></div>
    <a class="btn" href="{{ route('ops.integrations.api') }}">API reference</a>
</div>

<div class="grid g-3 mb">
    @foreach ($targets as $name => $t)
        <div class="card stat">
            <div class="label">{{ $t['label'] }}</div>
            @if (($t['driver'] ?? null) === 'akaunting')
                <div class="value" style="font-size:15px">{!! config('pcfix.akaunting.enabled') ? '<span class="badge b-good">Enabled</span>' : '<span class="badge">Disabled</span>' !!}</div>
                <div class="sub">REST API sync of {{ implode(', ', $t['events']) }}<br><a href="{{ route('ops.akaunting.index') }}">Akaunting sync status</a> · <span class="mono">AKAUNTING_ENABLED</span></div>
            @else
                <div class="value" style="font-size:15px">{!! $t['url'] ? '<span class="badge b-good">Connected</span>' : '<span class="badge">No URL configured</span>' !!}</div>
                <div class="sub">Events: {{ implode(', ', $t['events']) }}<br><span class="mono">PCFIX_{{ strtoupper($name) }}_WEBHOOK_URL</span></div>
            @endif
        </div>
    @endforeach
</div>
@unless ($signed)<div class="alert alert-warn">Webhooks are not signed. Set <span class="mono">PCFIX_WEBHOOK_SECRET</span> so receiving systems can verify the <span class="mono">X-PCFix-Signature</span> header.</div>@endunless

<div class="tabs">
    <a href="{{ route('ops.integrations.index') }}" class="{{ ! request('status') ? 'active' : '' }}">All</a>
    @foreach (['pending' => 'Pending', 'delivered' => 'Delivered', 'failed' => 'Failed', 'not_configured' => 'No subscriber'] as $k => $label)
        <a href="{{ route('ops.integrations.index', ['status' => $k]) }}" class="{{ request('status') === $k ? 'active' : '' }}">{{ $label }} <small>{{ $counts[$k] ?? 0 }}</small></a>
    @endforeach
</div>

<div class="card">
    <div class="table-wrap"><table class="t">
        <thead><tr><th>Event</th><th>Target</th><th>Status</th><th>Attempts</th><th>Created</th><th></th></tr></thead>
        <tbody>
        @forelse ($events as $e)
            <tr>
                <td><a class="row-link mono" href="{{ route('ops.integrations.show', $e->hashed_id) }}">{{ $e->event }}</a><br><small>{{ $e->subject_type }} #{{ $e->subject_id }}</small></td>
                <td>{{ $targets[$e->target]['label'] ?? ($e->target === 'none' ? '—' : $e->target) }}</td>
                <td>{!! OpsUi::badge($e->status, $e->status === 'not_configured' ? 'No subscriber' : ucfirst($e->status)) !!}@if ($e->last_error)<br><small>{{ \Illuminate\Support\Str::limit($e->last_error, 80) }}</small>@endif</td>
                <td>{{ $e->attempts }}@if ($e->next_attempt_at && $e->status === 'pending')<br><small>next {{ $e->next_attempt_at->diffForHumans() }}</small>@endif</td>
                <td><small>{{ $e->created_at?->format('M j, g:i A') }}</small></td>
                <td>@if (in_array($e->status, ['failed', 'pending']) && ($e->url || \App\Services\Ops\IntegrationHub::driverOf($e->target)) && in_array('integrations.manage', $opsAbilities))<form method="POST" action="{{ route('ops.integrations.retry', $e->hashed_id) }}">@csrf<button class="btn btn-sm">Retry now</button></form>@endif</td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">No events yet. Events are recorded when customers, quotations, invoices, payments and receipts change.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $events->links('ops::partials.pagination') }}
</div>
@endsection
