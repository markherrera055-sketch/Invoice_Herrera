@extends('ops::layouts.app')
@section('title', 'Open Billing Job')

@section('content')
<div class="page-head">
    <div><h1>Open billing job</h1><p>Normally the service system opens billing jobs through the API. Use this form for walk-ins or when the service system is unavailable. Re-using a service reference returns the existing job.</p></div>
    <a class="btn" href="{{ route('ops.jobs.index') }}">Back</a>
</div>
<div class="card">
    <form method="POST" action="{{ route('ops.jobs.store') }}" class="card-body">
        @csrf
        <div class="form-row">
            <div class="field">
                <label for="client">Customer</label>
                <select id="client" name="client" required>
                    <option value="">Select customer…</option>
                    @foreach ($clients as $c)
                        <option value="{{ $c->hashed_id }}" @selected(old('client', $selected) === $c->hashed_id)>{{ $c->name ?: 'Client #' . $c->number }} (#{{ $c->number }})</option>
                    @endforeach
                </select>
                <small class="muted">New customer? <a href="{{ route('ops.customers.create') }}">Register them first</a> (duplicate check).</small>
            </div>
            <div class="field">
                <label for="external_system">Source system</label>
                <select id="external_system" name="external_system">
                    @foreach (config('pcfix.external_systems') as $s)<option value="{{ $s }}" @selected(old('external_system', 'service') === $s)>{{ ucfirst($s) }}</option>@endforeach
                </select>
            </div>
            <div class="field">
                <label for="external_reference">Service job reference</label>
                <input id="external_reference" name="external_reference" value="{{ old('external_reference') }}" maxlength="100" placeholder="e.g. RJ-2026-00042">
                <small class="muted">Leave empty to number it automatically (manual job).</small>
            </div>
        </div>
        <div class="field"><label for="title">Title</label><input id="title" name="title" value="{{ old('title') }}" required maxlength="191" placeholder="e.g. Lenovo ThinkPad E14 - no power"></div>
        <div class="field"><label for="description">Notes</label><textarea id="description" name="description" maxlength="2000">{{ old('description') }}</textarea></div>
        <button class="btn btn-primary">Open billing job</button>
    </form>
</div>
@endsection
