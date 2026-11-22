<?php

namespace App\Http\Controllers\Ops;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\Ops\BillingJob;
use App\Models\Ops\Receipt;
use App\Services\Ops\BillingMetrics;
use App\Services\Ops\CustomerMatcher;
use App\Utils\Traits\MakesHash;
use Illuminate\Http\Request;

/**
 * Customer billing accounts (Invoice Ninja clients): validated registration
 * with duplicate checking, account view (balance, aging, quotes, invoices,
 * payments, receipts, billing jobs) and a duplicate-profile finder.
 */
class CustomerController extends OpsController
{
    use MakesHash;

    public function index(Request $request, CustomerMatcher $matcher)
    {
        $request->validate(['q' => 'nullable|string|max:100', 'view' => 'nullable|in:all,duplicates,balance']);

        $cid = $this->companyId();

        if ($request->input('view') === 'duplicates') {
            return view('ops::customers.duplicates', ['groups' => $this->duplicateGroups($cid, $matcher)]);
        }

        $query = Client::query()->where('company_id', $cid)->where('is_deleted', false)->with('contacts');

        if ($q = $request->input('q')) {
            $query->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")->orWhere('number', 'like', "%{$q}%")
                ->orWhereHas('contacts', fn ($c) => $c->where('email', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")->orWhere('first_name', 'like', "%{$q}%")->orWhere('last_name', 'like', "%{$q}%")));
        }

        if ($request->input('view') === 'balance') {
            $query->where('balance', '>', 0)->orderByDesc('balance');
        } else {
            $query->orderBy('name');
        }

        return view('ops::customers.index', ['clients' => $query->paginate(30)->withQueryString()]);
    }

    public function create()
    {
        return view('ops::customers.create', ['candidates' => session('candidates', [])]);
    }

    public function store(Request $request, CustomerMatcher $matcher)
    {
        $data = $request->validate(CustomerMatcher::rules() + ['force_create' => 'nullable|boolean']);

        $result = $matcher->resolve($this->company(), $this->user()->id, $data, $request->boolean('force_create'));

        return match ($result['status']) {
            'matched' => redirect()->route('ops.customers.show', $result['client']->hashed_id)
                ->with('ops_success', 'This customer already exists (' . implode(', ', $result['candidates'][0]['reasons']) . '). No duplicate was created.'),
            'review' => back()->withInput()->with('candidates', $result['candidates'])
                ->withErrors(['customer_name' => 'Possible existing customer found. Open the matching profile, or confirm that this is a different customer.']),
            default => redirect()->route('ops.customers.show', $result['client']->hashed_id)->with('ops_success', "Customer {$result['client']->present()->name()} registered."),
        };
    }

    public function show(string $client)
    {
        $id = $this->decodePrimaryKey($client, true);
        abort_unless(is_numeric($id), 404);

        $cid = $this->companyId();
        $client = Client::query()->where('company_id', $cid)->whereKey($id)->with('contacts')->firstOrFail();
        $canBilling = $this->can('billing.view');

        return view('ops::customers.show', [
            'client' => $client,
            'canBilling' => $canBilling,
            'aging' => $canBilling ? BillingMetrics::forRange($this->company())->aging($client->id) : null,
            'jobs' => BillingJob::query()->forCompany($cid)->where('client_id', $client->id)->with('invoice')->orderByDesc('id')->limit(20)->get(),
            'quotes' => Quote::query()->where('company_id', $cid)->where('client_id', $client->id)->where('is_deleted', false)->orderByDesc('id')->limit(15)->get(),
            'invoices' => $canBilling ? Invoice::query()->where('company_id', $cid)->where('client_id', $client->id)->where('is_deleted', false)->orderByDesc('date')->orderByDesc('id')->limit(20)->get() : collect(),
            'payments' => $canBilling ? Payment::query()->where('company_id', $cid)->where('client_id', $client->id)->where('is_deleted', false)->orderByDesc('date')->orderByDesc('id')->limit(20)->get() : collect(),
            'receipts' => $canBilling ? Receipt::query()->forCompany($cid)->where('client_id', $client->id)->get()->keyBy('payment_id') : collect(),
        ]);
    }

    /**
     * Groups of existing client profiles that look like the same customer.
     */
    private function duplicateGroups(int $cid, CustomerMatcher $matcher): array
    {
        $groups = [];
        $seen = [];

        $clients = Client::query()->where('company_id', $cid)->where('is_deleted', false)->with('contacts')->limit(2000)->get();

        $byKey = [];

        foreach ($clients as $client) {
            foreach ($client->contacts as $contact) {
                if ($contact->email) {
                    $byKey['email:' . strtolower(trim($contact->email))][$client->id] = $client;
                }

                if ($tail = $matcher->phoneTail($contact->phone)) {
                    $byKey['phone:' . $tail][$client->id] = $client;
                }
            }

            if ($tail = $matcher->phoneTail($client->phone)) {
                $byKey['phone:' . $tail][$client->id] = $client;
            }

            $name = $matcher->normaliseName($client->name);

            if (strlen($name) >= 4) {
                $byKey['name:' . $name][$client->id] = $client;
            }
        }

        foreach ($byKey as $key => $members) {
            if (count($members) < 2) {
                continue;
            }

            $ids = array_keys($members);
            sort($ids);
            $sig = implode(',', $ids);

            if (isset($seen[$sig])) {
                $groups[$seen[$sig]]['reasons'][] = $key;

                continue;
            }

            $seen[$sig] = count($groups);
            $groups[] = ['reasons' => [$key], 'clients' => array_values($members)];
        }

        return $groups;
    }
}
