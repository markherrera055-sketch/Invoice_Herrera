@extends('ops::layouts.app')
@section('title', 'Register Customer')

@section('content')
<div class="page-head">
    <div><h1>Register customer</h1><p>Details are validated and checked against existing customers (email, phone, similar name + address) before a new billing account is created.</p></div>
    <a class="btn" href="{{ route('ops.customers.index') }}">Back to customers</a>
</div>

@if ($candidates)
<div class="card mb">
    <div class="card-head"><h2>Possible existing customers</h2><small>Open the right profile instead of creating a duplicate</small></div>
    <div class="table-wrap"><table class="t">
        <thead><tr><th>Customer</th><th>Email / phone</th><th>Why it matched</th><th></th></tr></thead>
        <tbody>
        @foreach ($candidates as $c)
            <tr>
                <td><strong>{{ $c['name'] }}</strong></td>
                <td>{{ $c['email'] }}<br><small>{{ $c['phone'] }}</small></td>
                <td>{!! $c['strength'] === 'strong' ? '<span class="badge b-bad">Strong</span>' : '<span class="badge b-warn">Possible</span>' !!} {{ implode(', ', $c['reasons']) }}</td>
                <td><a class="btn btn-sm" href="{{ route('ops.customers.show', \App\Services\Ops\BillingPayloads::id($c['client_id'])) }}">Open profile</a></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
</div>
@endif

<div class="card">
    <form method="POST" action="{{ route('ops.customers.store') }}" class="card-body">
        @csrf
        <div class="form-row">
            <div class="field"><label for="customer_name">Customer / company name</label><input id="customer_name" name="customer_name" value="{{ old('customer_name') }}" required maxlength="150"></div>
            <div class="field"><label for="email">Email</label><input id="email" type="email" name="email" value="{{ old('email') }}" maxlength="191"></div>
            <div class="field"><label for="phone">Mobile / phone</label><input id="phone" type="tel" name="phone" value="{{ old('phone') }}" placeholder="0917 123 4567" maxlength="30"></div>
        </div>
        <div class="field"><label for="address">Address</label><input id="address" name="address" value="{{ old('address') }}" maxlength="191"></div>
        <p class="muted">An email or a phone number is required so invoices, receipts and reminders can reach the customer.</p>
        @if ($candidates)
            <label class="check"><input type="checkbox" name="force_create" value="1"> I checked the matches above: this is a different customer, create a new account</label>
        @endif
        <button class="btn btn-primary">Check and register</button>
    </form>
</div>
@endsection
