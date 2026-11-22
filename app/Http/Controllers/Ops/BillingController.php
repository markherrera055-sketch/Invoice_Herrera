<?php

namespace App\Http\Controllers\Ops;

use App\Models\Invoice;
use App\Models\Ops\BillingJob;
use App\Services\Ops\BillingMetrics;
use App\Services\Ops\MessengerGateway;
use App\Services\Ops\PaymentRecorder;
use App\Services\Ops\ReminderService;
use App\Services\Ops\SmsGateway;
use App\Utils\Traits\MakesHash;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Payment monitoring dashboard (real-time invoice payment status, receivables
 * aging), payment recording with automatic official receipts, and
 * multi-channel payment reminders.
 */
class BillingController extends OpsController
{
    use MakesHash;

    public function index(Request $request)
    {
        $request->validate(['bucket' => 'nullable|in:unpaid,partial,paid,overdue', 'q' => 'nullable|string|max:100']);

        $cid = $this->companyId();
        $today = now()->toDateString();
        $bucket = $request->input('bucket', 'unpaid');

        $invoices = Invoice::query()->where('company_id', $cid)->where('is_deleted', false)->with('client.contacts');

        match ($bucket) {
            'paid' => $invoices->where('status_id', Invoice::STATUS_PAID),
            'partial' => $invoices->where('status_id', Invoice::STATUS_PARTIAL),
            'overdue' => $invoices->whereIn('status_id', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])->where('due_date', '<', $today),
            default => $invoices->whereIn('status_id', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL]),
        };

        if ($q = $request->input('q')) {
            $invoices->where(fn ($w) => $w->where('number', 'like', "%{$q}%")->orWhere('po_number', 'like', "%{$q}%")->orWhereHas('client', fn ($c) => $c->where('name', 'like', "%{$q}%")));
        }

        $base = Invoice::query()->where('company_id', $cid)->where('is_deleted', false);

        $summary = [
            'unpaid' => (clone $base)->whereIn('status_id', [2, 3])->selectRaw('COUNT(*) c, COALESCE(SUM(balance),0) s')->first(),
            'partial' => (clone $base)->where('status_id', 3)->selectRaw('COUNT(*) c, COALESCE(SUM(balance),0) s')->first(),
            'overdue' => (clone $base)->whereIn('status_id', [2, 3])->where('due_date', '<', $today)->selectRaw('COUNT(*) c, COALESCE(SUM(balance),0) s')->first(),
            'paid' => (clone $base)->where('status_id', 4)->where('updated_at', '>=', now()->startOfMonth())->selectRaw('COUNT(*) c, COALESCE(SUM(amount),0) s')->first(),
        ];

        $page = $bucket === 'paid'
            ? $invoices->orderByDesc('updated_at')->paginate(25)->withQueryString()
            : $invoices->orderByRaw('due_date IS NULL, due_date')->paginate(25)->withQueryString();

        $settings = $this->company()->settings;

        return view('ops::billing.index', [
            'invoices' => $page,
            'bucket' => $bucket,
            'summary' => $summary,
            'aging' => BillingMetrics::forRange($this->company())->aging(),
            'jobsByInvoice' => BillingJob::query()->forCompany($cid)->whereIn('invoice_id', $page->pluck('id'))->get()->keyBy('invoice_id'),
            'methods' => config('pcfix.payment_methods'),
            'automation' => [
                'email_reminders' => (bool) ($settings->enable_reminder1 ?? false) || (bool) ($settings->enable_reminder_endless ?? false),
                'online_receipts' => (bool) ($settings->client_online_payment_notification ?? false),
                'manual_receipts' => (bool) ($settings->client_manual_payment_notification ?? false),
                'receipt_auto_email' => (bool) config('pcfix.receipts.auto_email'),
                'sms' => SmsGateway::isConfigured(),
                'messenger' => MessengerGateway::isConfigured(),
            ],
        ]);
    }

    public function recordPayment(Request $request, string $invoice, PaymentRecorder $recorder)
    {
        $invoice = $this->findInvoice($invoice);

        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:100000000',
            'method' => ['required', Rule::in(array_keys(config('pcfix.payment_methods')))],
            'transaction_reference' => 'nullable|string|max:100',
            'date' => 'nullable|date|before_or_equal:today',
            'notes' => 'nullable|string|max:255',
            'email_receipt' => 'nullable|boolean',
        ]);
        $data['email_receipt'] = $request->boolean('email_receipt', true);

        [$payment, $created] = $recorder->record($invoice, $this->user(), $data);

        $receipt = \App\Models\Ops\Receipt::query()->where('payment_id', $payment->id)->first();

        return $this->done($created
            ? "Payment {$payment->number} recorded on invoice {$invoice->number}. Official receipt {$receipt?->receipt_number} issued" . ($receipt?->emailed_at ? ' and emailed.' : '.')
            : "Reference {$payment->transaction_reference} was already recorded as payment {$payment->number}. No duplicate was created.");
    }

    public function remind(Request $request, string $invoice, ReminderService $reminders)
    {
        $invoice = $this->findInvoice($invoice);
        $data = $request->validate(['channels' => 'required|array|min:1', 'channels.*' => Rule::in(ReminderService::CHANNELS)]);

        abort_unless(in_array((int) $invoice->status_id, [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL], true), 422, 'Only open invoices can be reminded.');

        $result = $reminders->sendNow($invoice, $data['channels'], $this->user());

        $text = collect($result)->map(fn ($status, $channel) => ucfirst($channel) . ': ' . $status)->implode(' · ');

        return $this->done("Reminder for invoice {$invoice->number} — {$text}");
    }

    private function findInvoice(string $hashed): Invoice
    {
        $id = $this->decodePrimaryKey($hashed, true);
        abort_unless(is_numeric($id), 404);

        return Invoice::query()->where('company_id', $this->companyId())->where('is_deleted', false)->whereKey($id)->firstOrFail();
    }
}
