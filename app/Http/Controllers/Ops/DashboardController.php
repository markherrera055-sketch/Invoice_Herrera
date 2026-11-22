<?php

namespace App\Http\Controllers\Ops;

use App\Models\Invoice;
use App\Models\Ops\BillingJob;
use App\Models\Ops\IntegrationEvent;
use App\Models\Ops\OpsNotification;
use App\Services\Ops\BillingMetrics;
use Illuminate\Http\Request;

class DashboardController extends OpsController
{
    public function index(Request $request)
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);

        $cid = $this->companyId();
        $metrics = BillingMetrics::forRange($this->company(), $request->input('from'), $request->input('to') ?: null);
        $days = $metrics->from()->diffInDays($metrics->to());
        $canBilling = $this->can('billing.view');

        return view('ops::dashboard', [
            'metrics' => $metrics,
            'kpis' => $metrics->kpis(),
            'aging' => $canBilling ? $metrics->aging() : null,
            'trend' => $canBilling ? $metrics->trend($days > 92 ? 'month' : ($days > 31 ? 'week' : 'day')) : null,
            'topBalances' => $canBilling ? $metrics->topBalances() : [],
            'approvedJobs' => $this->can('quotes.manage') || $this->can('invoices.generate')
                ? BillingJob::query()->forCompany($cid)->whereIn('status', ['awaiting_approval', 'approved'])->with('client')->orderByDesc('updated_at')->limit(8)->get()
                : collect(),
            'overdueInvoices' => $canBilling
                ? Invoice::query()->where('company_id', $cid)->where('is_deleted', false)->whereIn('status_id', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL])
                    ->where('due_date', '<', now()->toDateString())->with('client')->orderBy('due_date')->limit(8)->get()
                : collect(),
            'failedEvents' => $this->can('integrations.view') ? IntegrationEvent::query()->forCompany($cid)->where('status', 'failed')->count() : null,
        ]);
    }

    public function notifications()
    {
        $items = OpsNotification::query()
            ->forCompany($this->companyId())
            ->where('channel', 'database')
            ->where('recipient_type', 'user')
            ->where('recipient_id', $this->user()->id)
            ->orderByDesc('id')
            ->paginate(30);

        return view('ops::notifications', ['items' => $items]);
    }

    public function markRead()
    {
        OpsNotification::query()
            ->forCompany($this->companyId())
            ->where('channel', 'database')
            ->where('recipient_type', 'user')
            ->where('recipient_id', $this->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return $this->done('All notifications marked as read.');
    }
}
