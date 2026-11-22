@extends('ops::layouts.app')
@section('title', $template->exists ? 'Edit Template' : 'New Template')

@section('content')
<div class="page-head">
    <div><h1>{{ $template->exists ? 'Edit quotation template' : 'New quotation template' }}</h1><p>Changes apply to new quotations only; issued quotations keep their original lines.</p></div>
    <a class="btn" href="{{ route('ops.templates.index') }}">Back</a>
</div>
<div class="card">
    <form method="POST" action="{{ $template->exists ? route('ops.templates.update', $template->hashed_id) : route('ops.templates.store') }}" class="card-body">
        @csrf
        @if ($template->exists) @method('PUT') @endif
        <div class="form-row">
            <div class="field"><label for="name">Name</label><input id="name" name="name" value="{{ old('name', $template->name) }}" required maxlength="150" placeholder="e.g. Laptop OS reinstall"></div>
            <div class="field"><label for="category">Category</label><input id="category" name="category" value="{{ old('category', $template->category) }}" maxlength="100" placeholder="e.g. Software"></div>
            <div class="field"><label for="valid_days">Valid for (days)</label><input id="valid_days" type="number" min="1" max="365" name="valid_days" value="{{ old('valid_days', $template->valid_days) }}"></div>
        </div>
        <div class="field"><label for="description">Internal description</label><input id="description" name="description" value="{{ old('description', $template->description) }}" maxlength="1000"></div>
        <div class="field"><label>Line items</label>
            @include('ops::partials.line_editor', ['products' => $products, 'rows' => $template->lines ?? [], 'prefill' => true])
        </div>
        <div class="form-row">
            <div class="field"><label for="public_notes">Notes shown on the quotation</label><textarea id="public_notes" name="public_notes" maxlength="2000">{{ old('public_notes', $template->public_notes) }}</textarea></div>
            <div class="field"><label for="terms">Terms</label><textarea id="terms" name="terms" maxlength="2000">{{ old('terms', $template->terms) }}</textarea></div>
        </div>
        <input type="hidden" name="is_active" value="0">
        <label class="check"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $template->is_active))> Active (available when preparing quotations)</label>
        <button class="btn btn-primary">Save template</button>
    </form>
</div>
@endsection
