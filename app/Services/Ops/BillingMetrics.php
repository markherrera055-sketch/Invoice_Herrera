<?php

namespace App\Services\Ops;

use App\Models\Company;
use App\Models\Quote;
use App\Models\Ops\BillingJob;
use App\Models\Ops\Receipt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Billing dashboard and receivables monitoring, computed live from Invoice
 * Ninja's invoices and payments (TO-BE processes 3 and 6).
 *
 * Formulas follow Invoice Ninja's ChartQueries so figures match the native
 * dashboard:
 *  - collected   = SUM(payments.amount - payments.refunded), status 1,4,5,6
 *  - outstanding = SUM(invoices.balance), status sent (2) / partial (3)
 *  - invoiced    = SUM(invoices.amount), status 2,3,4, by invoice date
 * Only the company currency is summed; other currencies are counted separately.
 *
 * Sales analysis, revenue/expense reporting and accounting belong to the sales
 * and accounting systems, which receive every invoice and payment as events.
 */
class BillingMetrics
{
    public const AGING = [
        'current' => 'Not yet due',
        'd1_30' => '1–30 days overdue',
        'd31_60' => '31–60 days overdue',
        'd61_90' => '61–90 days overdue',
        'd90_plus' => 'Over 90 days overdue',
    ];

    private int $currency;

    public function __construct(private Company $company, private Carbon $from, private Carbon $to)
    {
        $this->currency = (int) $company->settings->currency_id;
    }

    public static function forRange(Company $company, ?string $from = null, ?string $to = null): self
    {
        $start = $from ? Carbon::parse($from)->startOfDay() : now()->startOfMonth();
        $end = $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay();

        if ($start->gt($end)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        return new self($company, $start, $end);
    }

    public function from(): Carbon
    {
        return $this->from;
    }

    public function to(): Carbon
    {
        return $this->to;
    }

    private function openInvoices(?int $client_id = null)
    {
        return DB::table('invoices')
            ->join('clients', 'clients.id', '=', 'invoices.client_id')
            ->where('invoices.company_id', $this->company->id)
            ->where('invoices.is_deleted', false)
            ->whereNull('invoices.deleted_at')
            ->where('clients.is_deleted', false)
            ->whereIn('invoices.status_id', [2, 3])
            ->when($client_id, fn ($q) => $q->where('invoices.client_id', $client_id));
    }

    public function kpis(): array
    {
        $cid = $this->company->id;
        [$s, $e] = [$this->from->toDateString(), $this->to->toDateString()];
        $today = now()->toDateString();

        $collected = DB::table('payments')->join('clients', 'clients.id', '=', 'payments.client_id')
            ->where('payments.company_id', $cid)->where('payments.is_deleted', false)->where('clients.is_deleted', false)
            ->whereIn('payments.status_id', [1, 4, 5, 6])->whereBetween('payments.date', [$s, $e])
            ->where('payments.currency_id', $this->currency)
            ->selectRaw('COUNT(*) c, COALESCE(SUM(payments.amount - payments.refunded),0) amount')->first();

        $invoiced = DB::table('invoices')->join('clients', 'clients.id', '=', 'invoices.client_id')
            ->where('invoices.company_id', $cid)->where('invoices.is_deleted', false)->whereNull('invoices.deleted_at')->where('clients.is_deleted', false)
            ->whereIn('invoices.status_id', [2, 3, 4])->whereBetween('invoices.date', [$s, $e])
            ->selectRaw('COUNT(*) c, COALESCE(SUM(invoices.amount),0) amount')->first();

        $outstanding = $this->openInvoices()->selectRaw('COUNT(*) c, COALESCE(SUM(invoices.balance),0) amount')->first();
        $overdue = $this->openInvoices()->whereNotNull('invoices.due_date')->where('invoices.due_date', '<', $today)
            ->selectRaw('COUNT(*) c, COALESCE(SUM(invoices.balance),0) amount')->first();

        $awaiting = Quote::query()->where('company_id', $cid)->where('is_deleted', false)->where('status_id', Quote::STATUS_SENT)
            ->where(fn ($q) => $q->whereNull('due_date')->orWhere('due_date', '>=', $today))
            ->selectRaw('COUNT(*) c, COALESCE(SUM(amount),0) amount')->first();

        return [
            'collected' => round((float) $collected->amount, 2),
            'collected_count' => (int) $collected->c,
            'invoiced' => round((float) $invoiced->amount, 2),
            'invoiced_count' => (int) $invoiced->c,
            'outstanding' => round((float) $outstanding->amount, 2),
            'outstanding_count' => (int) $outstanding->c,
            'overdue' => round((float) $overdue->amount, 2),
            'overdue_count' => (int) $overdue->c,
            'quotes_awaiting' => (int) $awaiting->c,
            'quotes_awaiting_amount' => round((float) $awaiting->amount, 2),
            'jobs_awaiting_approval' => BillingJob::query()->forCompany($cid)->where('status', 'awaiting_approval')->count(),
            'jobs_approved' => BillingJob::query()->forCompany($cid)->where('status', 'approved')->count(),
            'receipts_issued' => Receipt::query()->forCompany($cid)->whereBetween('issued_at', [$this->from, $this->to])->count(),
            'collection_rate' => (float) $invoiced->amount > 0 ? round(100 * (float) $collected->amount / (float) $invoiced->amount, 1) : null,
        ];
    }

    /**
     * Receivables aging by days past the due date (balance and count per bucket).
     *
     * @return array<string, array{label:string, amount:float, count:int}>
     */
    public function aging(?int $client_id = null): array
    {
        $today = now()->toDateString();

        $row = $this->openInvoices($client_id)->selectRaw("
            SUM(CASE WHEN invoices.due_date IS NULL OR invoices.due_date >= ? THEN invoices.balance ELSE 0 END) current_amt,
            SUM(CASE WHEN invoices.due_date IS NULL OR invoices.due_date >= ? THEN 1 ELSE 0 END) current_c,
            SUM(CASE WHEN DATEDIFF(?, invoices.due_date) BETWEEN 1 AND 30 THEN invoices.balance ELSE 0 END) d1_30_amt,
            SUM(CASE WHEN DATEDIFF(?, invoices.due_date) BETWEEN 1 AND 30 THEN 1 ELSE 0 END) d1_30_c,
            SUM(CASE WHEN DATEDIFF(?, invoices.due_date) BETWEEN 31 AND 60 THEN invoices.balance ELSE 0 END) d31_60_amt,
            SUM(CASE WHEN DATEDIFF(?, invoices.due_date) BETWEEN 31 AND 60 THEN 1 ELSE 0 END) d31_60_c,
            SUM(CASE WHEN DATEDIFF(?, invoices.due_date) BETWEEN 61 AND 90 THEN invoices.balance ELSE 0 END) d61_90_amt,
            SUM(CASE WHEN DATEDIFF(?, invoices.due_date) BETWEEN 61 AND 90 THEN 1 ELSE 0 END) d61_90_c,
            SUM(CASE WHEN DATEDIFF(?, invoices.due_date) > 90 THEN invoices.balance ELSE 0 END) d90_plus_amt,
            SUM(CASE WHEN DATEDIFF(?, invoices.due_date) > 90 THEN 1 ELSE 0 END) d90_plus_c
        ", array_fill(0, 10, $today))->first();

        $out = [];

        foreach (self::AGING as $key => $label) {
            $out[$key] = [
                'label' => $label,
                'amount' => round((float) ($row->{$key . '_amt'} ?? 0), 2),
                'count' => (int) ($row->{$key . '_c'} ?? 0),
            ];
        }

        return $out;
    }

    /** Customers with the largest outstanding balances. */
    public function topBalances(int $limit = 8): array
    {
        return DB::table('clients')->where('company_id', $this->company->id)->where('is_deleted', false)->whereNull('deleted_at')
            ->where('balance', '>', 0)->orderByDesc('balance')->limit($limit)
            ->get(['id', 'name', 'balance', 'paid_to_date'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name ?: 'Client #' . $c->id, 'balance' => round((float) $c->balance, 2), 'paid_to_date' => round((float) $c->paid_to_date, 2)])
            ->all();
    }

    /**
     * Invoiced vs collected per period (day | week | month), company currency.
     *
     * @return array<int, array{label:string, a:float, b:float}>
     */
    public function trend(string $grain = 'day'): array
    {
        $cid = $this->company->id;
        [$s, $e] = [$this->from->toDateString(), $this->to->toDateString()];
        $fmt = match ($grain) {
            'week' => '%x-W%v',
            'month' => '%Y-%m',
            default => '%Y-%m-%d',
        };

        $invoiced = collect(DB::select("
            SELECT DATE_FORMAT(invoices.date, '{$fmt}') k, SUM(invoices.amount) amount
            FROM invoices JOIN clients ON clients.id = invoices.client_id
            WHERE invoices.company_id = ? AND invoices.is_deleted = 0 AND invoices.deleted_at IS NULL AND clients.is_deleted = 0
              AND invoices.status_id IN (2,3,4) AND invoices.date BETWEEN ? AND ?
            GROUP BY k", [$cid, $s, $e]))->pluck('amount', 'k');

        $collected = collect(DB::select("
            SELECT DATE_FORMAT(payments.date, '{$fmt}') k, SUM(payments.amount - payments.refunded) amount
            FROM payments JOIN clients ON clients.id = payments.client_id
            WHERE payments.company_id = ? AND payments.is_deleted = 0 AND clients.is_deleted = 0
              AND payments.status_id IN (1,4,5,6) AND payments.date BETWEEN ? AND ? AND payments.currency_id = ?
            GROUP BY k", [$cid, $s, $e, $this->currency]))->pluck('amount', 'k');

        $labels = [];
        $cursor = $this->from->copy();
        $guard = 0;

        while ($cursor->lte($this->to) && $guard++ < 400) {
            $labels[] = match ($grain) {
                'week' => $cursor->format('o-\WW'),
                'month' => $cursor->format('Y-m'),
                default => $cursor->format('Y-m-d'),
            };

            match ($grain) {
                'week' => $cursor->addWeek(),
                'month' => $cursor->addMonthNoOverflow()->startOfMonth(),
                default => $cursor->addDay(),
            };
        }

        return collect(array_unique($labels))->map(fn ($l) => [
            'label' => $l,
            'a' => round((float) ($invoiced[$l] ?? 0), 2),
            'b' => round((float) ($collected[$l] ?? 0), 2),
        ])->values()->all();
    }

    public function currencyCode(): string
    {
        return \App\Models\Currency::find($this->currency)?->code ?? '';
    }
}
