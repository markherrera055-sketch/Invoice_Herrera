@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@section('title', $event->event)

@section('content')
<div class="page-head">
    <div><h1 class="mono">{{ $event->event }}</h1><p>{!! OpsUi::badge($event->status, ucfirst(str_replace('_', ' ', $event->status))) !!} · target {{ $event->target }} · {{ $event->attempts }} attempt(s)</p></div>
    <div class="actions">
        <a class="btn" href="{{ route('ops.integrations.index') }}">Back</a>
        @if (in_array($event->status, ['failed', 'pending']) && ($event->url || \App\Services\Ops\IntegrationHub::driverOf($event->target)) && in_array('integrations.manage', $opsAbilities))<form method="POST" action="{{ route('ops.integrations.retry', $event->hashed_id) }}">@csrf<button class="btn btn-primary">Retry now</button></form>@endif
    </div>
</div>
<div class="grid g-main">
    <div class="card">
        <div class="card-head"><h2>Payload</h2><small>POST body (JSON)</small></div>
        <div class="card-body"><pre class="mono" style="white-space:pre-wrap;font-size:12px;margin:0">{{ json_encode($event->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre></div>
    </div>
    <div class="card"><div class="card-head"><h2>Delivery</h2></div><div class="card-body">
        <dl class="kv">
            <dt>URL</dt><dd class="mono" style="word-break:break-all">{{ $event->url ?: (\App\Services\Ops\IntegrationHub::driverOf($event->target) ? 'Akaunting REST API' : '—') }}</dd>
            <dt>Delivery id</dt><dd class="mono">{{ $event->uuid }}:{{ $event->target }}</dd>
            <dt>Response</dt><dd>{{ $event->response_code ?: '—' }}</dd>
            <dt>Delivered</dt><dd>{{ $event->delivered_at?->format('M j, Y g:i:s A') ?: '—' }}</dd>
            <dt>Next attempt</dt><dd>{{ $event->next_attempt_at?->format('M j, Y g:i A') ?: '—' }}</dd>
            <dt>Last error</dt><dd>{{ $event->last_error ?: '—' }}</dd>
        </dl>
    </div></div>
</div>
@endsection
