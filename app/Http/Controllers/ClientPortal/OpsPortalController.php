<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Models\ClientContact;
use App\Models\Ops\Receipt;
use App\Utils\Traits\MakesHash;

/**
 * Official receipts in the existing Invoice Ninja client portal. Quotation
 * approval, invoices and online payment use the portal's own pages.
 *
 * IDOR protection: every query is constrained to the contact's own client.
 */
class OpsPortalController extends Controller
{
    use MakesHash;

    private function contact(): ClientContact
    {
        return auth()->guard('contact')->user();
    }

    public function receipts()
    {
        $c = $this->contact();

        return view('ops::portal.receipts', [
            'receipts' => Receipt::query()->where('company_id', $c->company_id)->where('client_id', $c->client_id)->with('payment.invoices')->orderByDesc('id')->paginate(20),
        ]);
    }

    public function showReceipt(string $id)
    {
        $c = $this->contact();
        $pk = $this->decodePrimaryKey($id, true);
        abort_unless(is_numeric($pk), 404);

        $receipt = Receipt::query()->where('company_id', $c->company_id)->where('client_id', $c->client_id)->whereKey($pk)->firstOrFail();
        $receipt->load(['client.contacts', 'payment.invoices', 'company']);

        return view('ops::receipts.show', ['receipt' => $receipt, 'layout' => 'portal']);
    }
}
