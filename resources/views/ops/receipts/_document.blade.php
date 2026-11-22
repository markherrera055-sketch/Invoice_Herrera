{{-- Printable official receipt. Props: $receipt (with client.contacts, payment.invoices, company) --}}
@php
    use App\Services\Ops\OpsUi;
    $payment = $receipt->payment;
    $company = $receipt->company;
    $amount = (float) $receipt->amount;
    $words = null;
    if (class_exists(\NumberFormatter::class)) {
        $fmt = new \NumberFormatter('en', \NumberFormatter::SPELLOUT);
        $whole = (int) floor($amount);
        $cents = (int) round(($amount - $whole) * 100);
        $words = ucfirst($fmt->format($whole)) . ($cents ? ' and ' . str_pad((string) $cents, 2, '0', STR_PAD_LEFT) . '/100' : ' only');
    }
@endphp
<div class="receipt-doc" style="max-width:720px;margin:0 auto;background:#fff;border:1px solid #d9dde3;border-radius:8px;padding:28px;color:#16191f">
    <div style="display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;border-bottom:2px solid #16191f;padding-bottom:14px;margin-bottom:16px">
        <div>
            <div style="font-size:20px;font-weight:700">{{ $company->present()->name() }}</div>
            <div style="font-size:12.5px;color:#4b5260">{!! $company->present()->address() !!}{{ $company->settings->phone ?? '' }}</div>
        </div>
        <div style="text-align:right">
            <div style="font-size:13px;letter-spacing:.08em;font-weight:700">OFFICIAL RECEIPT</div>
            <div style="font-size:20px;font-weight:700" class="mono">{{ $receipt->receipt_number }}</div>
            <div style="font-size:12.5px;color:#4b5260">Issued {{ $receipt->issued_at?->format('F j, Y g:i A') }}</div>
        </div>
    </div>

    <table style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:16px">
        <tr><td style="padding:4px 0;color:#4b5260;width:170px">Received from</td><td style="padding:4px 0"><strong>{{ $receipt->client?->present()->name() }}</strong> (#{{ $receipt->client?->number }})</td></tr>
        <tr><td style="padding:4px 0;color:#4b5260">The sum of</td><td style="padding:4px 0"><strong>{{ OpsUi::money($amount, $receipt->currency_id) }}</strong>@if ($words)<br><small>{{ $words }}</small>@endif</td></tr>
        <tr><td style="padding:4px 0;color:#4b5260">Payment date</td><td style="padding:4px 0">{{ $payment?->date ? \Illuminate\Support\Carbon::parse($payment->date)->format('F j, Y') : '—' }}</td></tr>
        <tr><td style="padding:4px 0;color:#4b5260">Payment method</td><td style="padding:4px 0">{{ $payment?->translatedType() ?: '—' }}@if ($payment?->transaction_reference) · Ref <span class="mono">{{ $payment->transaction_reference }}</span>@endif</td></tr>
        <tr><td style="padding:4px 0;color:#4b5260">Payment no.</td><td style="padding:4px 0">{{ $payment?->number }}</td></tr>
    </table>

    <table style="width:100%;border-collapse:collapse;font-size:13.5px">
        <thead><tr style="background:#f4f6f8"><th style="text-align:left;padding:8px">Applied to invoice</th><th style="text-align:right;padding:8px">Amount applied</th><th style="text-align:right;padding:8px">Remaining balance</th></tr></thead>
        <tbody>
        @forelse ($payment?->invoices ?? [] as $inv)
            <tr><td style="padding:8px;border-bottom:1px solid #e3e6eb">{{ $inv->number }}</td><td style="padding:8px;border-bottom:1px solid #e3e6eb;text-align:right">{{ OpsUi::money($inv->pivot->amount, $receipt->currency_id) }}</td><td style="padding:8px;border-bottom:1px solid #e3e6eb;text-align:right">{{ OpsUi::money($inv->balance, $receipt->currency_id) }}</td></tr>
        @empty
            <tr><td colspan="3" style="padding:8px;color:#4b5260">Unapplied payment (credit on account)</td></tr>
        @endforelse
        </tbody>
    </table>

    <p style="font-size:12px;color:#4b5260;margin:18px 0 0">This receipt was issued automatically by the PCFix billing system when the payment was recorded.</p>
</div>
<div class="no-print" style="text-align:center;margin-top:14px"><button type="button" class="btn" onclick="window.print()">Print receipt</button></div>
