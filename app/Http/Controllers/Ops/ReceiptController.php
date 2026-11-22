<?php

namespace App\Http\Controllers\Ops;

use App\Models\Ops\Receipt;
use App\Services\Ops\ReceiptService;
use Illuminate\Http\Request;

/**
 * Official receipts register + printable receipt.
 */
class ReceiptController extends OpsController
{
    public function index(Request $request)
    {
        $request->validate(['q' => 'nullable|string|max:100', 'from' => 'nullable|date', 'to' => 'nullable|date']);

        $query = Receipt::query()->forCompany($this->companyId())->with(['client', 'payment']);

        if ($q = $request->input('q')) {
            $query->where(fn ($w) => $w->where('receipt_number', 'like', "%{$q}%")->orWhereHas('client', fn ($c) => $c->where('name', 'like', "%{$q}%"))
                ->orWhereHas('payment', fn ($p) => $p->where('number', 'like', "%{$q}%")->orWhere('transaction_reference', 'like', "%{$q}%")));
        }

        if ($from = $request->input('from')) {
            $query->where('issued_at', '>=', \Illuminate\Support\Carbon::parse($from)->startOfDay());
        }

        if ($to = $request->input('to')) {
            $query->where('issued_at', '<=', \Illuminate\Support\Carbon::parse($to)->endOfDay());
        }

        return view('ops::receipts.index', ['receipts' => $query->orderByDesc('id')->paginate(30)->withQueryString()]);
    }

    public function show(string $id)
    {
        $receipt = Receipt::forCompanyOrFail($this->companyId(), $id);
        $receipt->load(['client.contacts', 'payment.invoices', 'company']);

        return view('ops::receipts.show', ['receipt' => $receipt, 'layout' => 'ops::layouts.app']);
    }

    public function email(string $id, ReceiptService $receipts)
    {
        $receipt = Receipt::forCompanyOrFail($this->companyId(), $id);
        $receipts->resend($receipt);

        return $this->done($receipt->fresh()->emailed_at ? "Receipt {$receipt->receipt_number} emailed to the customer." : 'The customer has no email contact.');
    }
}
