@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@section('title', 'Akaunting Sync')

@section('content')
@php
    $labels_status = ['synced' => 'Synced', 'mismatch' => 'Mismatch', 'needs_review' => 'Needs review', 'failed' => 'Failed', 'pending' => 'Pending', 'skipped' => 'Skipped', 'reviewed' => 'Reviewed'];
    $canManage = in_array('integrations.manage', $opsAbilities);
@endphp
<div class="page-head">
    <div><h1>Akaunting sync</h1><p>One-way copy of customers, issued invoices and successful payments to Akaunting. Billing stays the source of truth; nothing is deleted or cancelled in Akaunting automatically. Refunds, voids, deletions, credit notes, overpayments and value mismatches stop for manual review. Backfill with <span class="mono">php artisan pcfix:akaunting backfill</span>.</p></div>
    @if ($canManage && ! $problems)
        <form method="POST" action="{{ route('ops.akaunting.check') }}">@csrf<button class="btn">Test connection</button></form>
    @endif
</div>

<div class="grid g-3 mb">
    <div class="card stat">
        <div class="label">Connection</div>
        <div class="value" style="font-size:15px">{!! ! $enabled ? '<span class="badge">Disabled</span>' : ($problems ? '<span class="badge b-bad">Not configured</span>' : '<span class="badge b-good">Configured</span>') !!}</div>
        <div class="sub">{{ $host ?: 'AKAUNTING_BASE_URL not set' }} · company {{ $companyRemote ?: '?' }}<br>Last successful sync: {{ $lastSync ? \Illuminate\Support\Carbon::parse($lastSync)->diffForHumans() : 'never' }}</div>
    </div>
    <div class="card stat">
        <div class="label">Needs attention</div>
        <div class="value">{{ ($counts['failed'] ?? 0) + ($counts['mismatch'] ?? 0) + ($counts['needs_review'] ?? 0) }}</div>
        <div class="sub">{{ $counts['failed'] ?? 0 }} failed · {{ $counts['mismatch'] ?? 0 }} mismatch · {{ $counts['needs_review'] ?? 0 }} review · {{ $counts['pending'] ?? 0 }} pending</div>
    </div>
    <div class="card stat">
        <div class="label">By record type (synced / attention)</div>
        <div class="sub" style="font-size:13px">
            @foreach ($entities as $key => $label)
                {{ $label }}: {{ $byEntity[$key]['synced'] ?? 0 }} / {{ ($byEntity[$key]['failed'] ?? 0) + ($byEntity[$key]['mismatch'] ?? 0) + ($byEntity[$key]['needs_review'] ?? 0) }}<br>
            @endforeach
        </div>
    </div>
</div>

@if ($enabled && $problems)
    <div class="alert alert-warn">@foreach ($problems as $p)<div>{{ $p }}</div>@endforeach</div>
@endif

<div class="tabs">
    <a href="{{ route('ops.akaunting.index', array_filter(['entity' => request('entity')])) }}" class="{{ ! request('status') ? 'active' : '' }}">All</a>
    <a href="{{ route('ops.akaunting.index', array_filter(['status' => 'attention', 'entity' => request('entity')])) }}" class="{{ request('status') === 'attention' ? 'active' : '' }}">Needs attention</a>
    @foreach ($labels_status as $k => $label)
        <a href="{{ route('ops.akaunting.index', array_filter(['status' => $k, 'entity' => request('entity')])) }}" class="{{ request('status') === $k ? 'active' : '' }}">{{ $label }} <small>{{ $counts[$k] ?? 0 }}</small></a>
    @endforeach
</div>
<div class="tabs">
    @foreach (['' => 'All records'] + $entities as $k => $label)
        <a href="{{ route('ops.akaunting.index', array_filter(['entity' => $k, 'status' => request('status')])) }}" class="{{ (string) request('entity') === (string) $k ? 'active' : '' }}">{{ $label }}</a>
    @endforeach
</div>

<div class="card">
    <div class="table-wrap"><table class="t">
        <thead><tr><th>Record</th><th>Akaunting</th><th>Status</th><th>Attempts</th><th>Last attempt</th><th></th></tr></thead>
        <tbody>
        @forelse ($links as $l)
            <tr>
                <td>{{ $labels[$l->id] ?? $l->local_key }}<br><small class="mono">{{ $l->entity }} · {{ $l->local_key }}</small></td>
                <td class="mono">{{ $l->remote_id ? '#' . $l->remote_id : '—' }}@if ($l->remote_number)<br><small>{{ $l->remote_number }}</small>@endif @if ($l->external_ref)<br><small>{{ $l->external_ref }}</small>@endif</td>
                <td>{!! OpsUi::badge($l->status, $labels_status[$l->status] ?? null) !!}
                    @if ($l->last_error)<br><small>{{ \Illuminate\Support\Str::limit($l->last_error, 220) }}</small>@endif
                    @if (! empty($l->details['differences']))<br><small><b>Differences:</b> {{ implode(' · ', $l->details['differences']) }}</small>@endif
                </td>
                <td>{{ $l->attempts }}</td>
                <td><small>{{ ($l->last_attempt_at ?? $l->synced_at)?->format('M j, g:i A') ?? '—' }}</small>@if ($l->synced_at)<br><small>synced {{ $l->synced_at->diffForHumans() }}</small>@endif</td>
                <td>
                    @if ($canManage && ! $problems && $l->entity !== 'credit' && in_array($l->status, ['failed', 'pending', 'mismatch', 'needs_review', 'skipped', 'reviewed']))
                        <form method="POST" action="{{ route('ops.akaunting.retry', $l->hashed_id) }}">@csrf<button class="btn btn-sm">Retry</button></form>
                    @endif
                    @if ($canManage && in_array($l->status, ['mismatch', 'needs_review']))
                        <form method="POST" action="{{ route('ops.akaunting.reviewed', $l->hashed_id) }}" style="margin-top:4px">@csrf<button class="btn btn-sm">Mark reviewed</button></form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">Nothing synced yet. Records appear here when customers, issued invoices and payments are sent to Akaunting.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    {{ $links->links('ops::partials.pagination') }}
</div>
@endsection
