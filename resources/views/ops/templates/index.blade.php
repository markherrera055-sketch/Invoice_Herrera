@extends('ops::layouts.app')
@use('App\Services\Ops\OpsUi')
@section('title', 'Quotation Templates')

@section('content')
<div class="page-head">
    <div><h1>Quotation templates</h1><p>Standardized line items, notes, terms and validity, so the same service is always quoted the same way. Used in the console and by the service system through the API.</p></div>
    <a class="btn btn-primary" href="{{ route('ops.templates.create') }}">New template</a>
</div>
<div class="card">
    <div class="table-wrap"><table class="t">
        <thead><tr><th>Template</th><th>Category</th><th>Lines</th><th class="num">Total</th><th>Valid for</th><th>Status</th><th></th></tr></thead>
        <tbody>
        @forelse ($templates as $t)
            <tr>
                <td><strong>{{ $t->name }}</strong>@if ($t->description)<br><small>{{ \Illuminate\Support\Str::limit($t->description, 80) }}</small>@endif</td>
                <td>{{ $t->category ?: '—' }}</td>
                <td><small>{{ collect($t->lines)->map(fn ($l) => rtrim(rtrim(number_format((float) $l['quantity'], 2), '0'), '.') . '× ' . \Illuminate\Support\Str::limit($l['notes'] ?: $l['product_key'], 30))->implode(', ') }}</small></td>
                <td class="num">{{ OpsUi::money($t->total()) }}</td>
                <td>{{ $t->valid_days ? $t->valid_days . ' days' : '—' }}</td>
                <td>{!! $t->is_active ? '<span class="badge b-good">Active</span>' : '<span class="badge">Inactive</span>' !!}</td>
                <td><a class="btn btn-sm" href="{{ route('ops.templates.edit', $t->hashed_id) }}">Edit</a></td>
            </tr>
        @empty
            <tr><td colspan="7" class="empty">No templates yet. Create one per common service (e.g. diagnostics, OS reinstall, screen replacement).</td></tr>
        @endforelse
        </tbody>
    </table></div>
</div>
@endsection
