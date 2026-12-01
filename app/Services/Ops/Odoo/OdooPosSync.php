<?php

namespace App\Services\Ops\Odoo;

use App\Events\Invoice\InvoiceWasCreated;
use App\Factory\InvoiceFactory;
use App\Models\Client;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Invoice;
use App\Repositories\InvoiceRepository;
use App\Services\Ops\CustomerMatcher;
use App\Services\Ops\PaymentRecorder;
use App\Utils\Ninja;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class OdooPosSync
{
    private const ORDER_STATES = ['paid', 'done', 'invoiced'];

    public function __construct(private OdooXmlRpcClient $client)
    {
    }

    public function check(?int $localCompanyId = null): array
    {
        $version = $this->client->connect();
        $models = $this->client->inspectModels();
        $odooCompany = $this->resolveOdooCompany($models);
        $company = $this->resolveInvoiceNinjaCompany($localCompanyId);
        $userId = $this->companyUserId($company);
        $checkpointCreated = $this->ensureCheckpoint($company, $odooCompany['id']);

        return [
            'version' => (string) ($version['server_version'] ?? 'unknown'),
            'models' => $models,
            'odoo_company' => $odooCompany,
            'invoice_ninja_company' => $company,
            'user_id' => $userId,
            'checkpoint_created' => $checkpointCreated,
        ];
    }

    public function sync(bool $dryRun = false, ?int $localCompanyId = null): array
    {
        $this->client->connect();
        $models = $this->client->inspectModels();
        $odooCompany = $this->resolveOdooCompany($models);
        $company = $this->resolveInvoiceNinjaCompany($localCompanyId);
        $userId = $this->companyUserId($company);

        if (config('pcfix.akaunting.enabled') && ! config('pcfix.odoo.akaunting_duplicate_check_confirmed')) {
            throw new OdooException('Akaunting is enabled. Confirm that it does not independently import these Odoo POS transactions before synchronizing.');
        }

        $checkpointCreated = $this->ensureCheckpoint($company, $odooCompany['id'], $dryRun);

        if ($checkpointCreated) {
            return ['baseline_created' => ! $dryRun, 'ready' => 0, 'imported' => 0, 'unchanged' => 0, 'quarantined' => 0, 'failed' => 0];
        }

        $settings = (array) config('pcfix.odoo');
        $lockKey = 'pcfix-odoo:' . hash('sha256', implode('|', [
            $settings['database'] ?? '',
            $odooCompany['id'],
            $company->id,
        ]));

        try {
            return Cache::lock($lockKey, 300)->block(2, function () use ($dryRun, $company, $userId, $odooCompany, $models, $settings) {
                return $this->runBatch($dryRun, $company, $userId, $odooCompany, $models, $settings);
            });
        } catch (LockTimeoutException) {
            throw new OdooException('Another Odoo POS synchronization is already running.', true);
        }
    }

    public function status(): array
    {
        $counts = DB::table('ops_odoo_orders')
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return [
            'enabled' => (bool) config('pcfix.odoo.enabled'),
            'url' => (string) config('pcfix.odoo.url'),
            'database' => (string) config('pcfix.odoo.database'),
            'checkpoints' => DB::table('ops_odoo_checkpoints')->orderBy('id')->get(),
            'orders' => $counts,
            'payments' => DB::table('ops_odoo_payments')->select('status', DB::raw('COUNT(*) as total'))->groupBy('status')->pluck('total', 'status')->all(),
        ];
    }

    private function runBatch(bool $dryRun, Company $company, int $userId, array $odooCompany, array $models, array $settings): array
    {
        $checkpoint = $this->checkpoint($company, $odooCompany['id']);
        $cursorDate = $checkpoint->cursor_write_date;
        $cursorId = (int) $checkpoint->cursor_order_id;
        $summary = ['baseline_created' => false, 'ready' => 0, 'imported' => 0, 'unchanged' => 0, 'quarantined' => 0, 'failed' => 0];
        $limit = max(1, min(500, (int) ($settings['batch_size'] ?? 100)));

        while (true) {
            $domain = [
                '&',
                ['company_id', '=', (int) $odooCompany['id']],
                '&',
                ['state', 'in', self::ORDER_STATES],
                '|',
                ['write_date', '>', $cursorDate],
                '&',
                ['write_date', '=', $cursorDate],
                ['id', '>', $cursorId],
            ];
            $orders = $this->client->executeKw('pos.order', 'search_read', [$domain], [
                'fields' => $this->availableFields($models, 'pos.order', [
                    'id', 'name', 'state', 'date_order', 'company_id', 'currency_id', 'lines', 'payment_ids',
                    'amount_total', 'amount_paid', 'partner_id', 'pos_reference', 'write_date', 'amount_return',
                    'refunded_order_id',
                ]),
                'limit' => $limit,
                'order' => 'write_date asc, id asc',
            ]);

            if (! is_array($orders) || $orders === []) {
                break;
            }

            foreach ($orders as $order) {
                try {
                    $prepared = $this->prepareOrder($order, $company, $odooCompany, $models);
                    $existing = $this->orderRow($company, $odooCompany['id'], (int) $order['id']);

                    if ($existing && (int) $existing->company_id !== (int) $company->id) {
                        $summary['quarantined']++;
                        Log::warning('Odoo POS order is already mapped to a different Invoice Ninja company.', [
                            'invoice_ninja_company_id' => $company->id,
                            'existing_invoice_ninja_company_id' => $existing->company_id,
                            'odoo_company_id' => $odooCompany['id'],
                            'odoo_order_id' => $order['id'] ?? null,
                        ]);

                        if (! $dryRun) {
                            $this->advanceCheckpoint($company, $odooCompany['id'], $order);
                            $cursorDate = (string) $order['write_date'];
                            $cursorId = (int) $order['id'];
                        }

                        continue;
                    }

                    if ($existing && in_array($existing->status, ['imported', 'quarantined', 'needs_review'], true)) {
                        if ($existing->status === 'imported' && $existing->payload_hash !== $prepared['payload_hash']) {
                            if (! $dryRun) {
                                DB::table('ops_odoo_orders')->where('id', $existing->id)->update([
                                    'status' => 'needs_review',
                                    'last_error' => 'The Odoo order changed after it was imported. Review the existing invoice; it was not overwritten.',
                                    'updated_at' => now(),
                                ]);
                            }
                            $summary['quarantined']++;
                        } else {
                            $summary['unchanged']++;
                        }

                        if (! $dryRun) {
                            $this->advanceCheckpoint($company, $odooCompany['id'], $order);
                            $cursorDate = (string) $order['write_date'];
                            $cursorId = (int) $order['id'];
                        }

                        continue;
                    }

                    if ($dryRun) {
                        $this->previewCustomer($company, $userId, $prepared);
                        $summary['ready']++;
                    } else {
                        $this->importOrder($company, $userId, $odooCompany, $prepared);
                        $this->advanceCheckpoint($company, $odooCompany['id'], $order);
                        $cursorDate = (string) $order['write_date'];
                        $cursorId = (int) $order['id'];
                        $summary['imported']++;
                    }
                } catch (OdooQuarantineException $e) {
                    $summary['quarantined']++;

                    if (! $dryRun) {
                        $this->storeOrderFailure($company, $odooCompany['id'], $order, 'quarantined', $e->getMessage());
                        $this->advanceCheckpoint($company, $odooCompany['id'], $order);
                        $cursorDate = (string) $order['write_date'];
                        $cursorId = (int) $order['id'];
                    }
                } catch (Throwable $e) {
                    $summary['failed']++;

                    if (! $dryRun) {
                        $this->storeOrderFailure($company, $odooCompany['id'], $order, 'failed', 'Import attempt failed. See Laravel logs for the order ID.');
                    }

                    Log::error('Odoo POS synchronization failed for an order.', [
                        'company_id' => $company->id,
                        'odoo_company_id' => $odooCompany['id'],
                        'odoo_order_id' => $order['id'] ?? null,
                        'exception' => $e::class,
                    ]);

                    return $summary;
                }
            }

            if ($dryRun || count($orders) < $limit) {
                break;
            }

            $checkpoint = $this->checkpoint($company, $odooCompany['id']);
            $cursorDate = $checkpoint->cursor_write_date;
            $cursorId = (int) $checkpoint->cursor_order_id;
        }

        if (! $dryRun) {
            DB::table('ops_odoo_checkpoints')->where('id', $checkpoint->id)->update([
                'last_sync_at' => now(),
                'last_error' => $summary['failed'] ? 'One or more order imports failed; they will be retried.' : null,
                'updated_at' => now(),
            ]);
        }

        return $summary;
    }

    private function prepareOrder(array $order, Company $company, array $odooCompany, array $models): array
    {
        $orderId = (int) ($order['id'] ?? 0);

        if ($orderId < 1 || (int) $this->many2oneId($order['company_id'] ?? null) !== (int) $odooCompany['id']) {
            throw new OdooQuarantineException('The order has an invalid ID or belongs to a different Odoo company.');
        }

        if (isset($order['refunded_order_id']) && $this->many2oneId($order['refunded_order_id'])) {
            throw new OdooQuarantineException('Refund orders require manual credit/refund handling and were not invoiced.');
        }

        $orderLineIds = array_values(array_filter(array_map('intval', (array) ($order['lines'] ?? []))));
        $paymentIds = array_values(array_filter(array_map('intval', (array) ($order['payment_ids'] ?? []))));

        if (! $orderLineIds) {
            throw new OdooQuarantineException('The completed order has no order lines.');
        }

        $lines = $this->readRecords('pos.order.line', $orderLineIds, $models, [
            'id', 'order_id', 'product_id', 'qty', 'price_unit', 'discount', 'price_subtotal',
            'price_subtotal_incl', 'tax_ids', 'full_product_name',
        ]);
        $payments = $this->readRecords('pos.payment', $paymentIds, $models, [
            'id', 'pos_order_id', 'amount', 'payment_method_id', 'payment_date', 'is_change',
            'transaction_id', 'payment_ref_no', 'name',
        ]);

        if (count($lines) !== count($orderLineIds) || count($payments) !== count($paymentIds)) {
            throw new OdooQuarantineException('Odoo did not return every linked order line or payment.');
        }

        foreach ($lines as $line) {
            if ((int) $this->many2oneId($line['order_id'] ?? null) !== $orderId) {
                throw new OdooQuarantineException('An order line is linked to a different POS order.');
            }
        }

        foreach ($payments as $payment) {
            if ((int) $this->many2oneId($payment['pos_order_id'] ?? null) !== $orderId) {
                throw new OdooQuarantineException('A payment is linked to a different POS order.');
            }
        }

        $productIds = [];
        $taxIds = [];

        foreach ($lines as $line) {
            $productId = $this->many2oneId($line['product_id'] ?? null);
            if ($productId) {
                $productIds[] = $productId;
            }
            $taxIds = array_merge($taxIds, array_map('intval', (array) ($line['tax_ids'] ?? [])));
        }

        $products = $this->indexById($this->readRecords('product.product', array_values(array_unique($productIds)), $models, [
            'id', 'name', 'display_name', 'default_code',
        ]));
        $taxes = $this->indexById($this->readRecords('account.tax', array_values(array_unique($taxIds)), $models, [
            'id', 'name', 'amount', 'amount_type', 'price_include', 'include_base_amount',
        ]));

        foreach ($taxIds as $taxId) {
            if (! isset($taxes[$taxId])) {
                throw new OdooQuarantineException('Odoo did not return an applied tax record.');
            }
        }

        $currencyId = $this->many2oneId($order['currency_id'] ?? null);
        if (! $currencyId) {
            throw new OdooQuarantineException('The order has no currency.');
        }
        $currencies = $this->indexById($this->readRecords('res.currency', [$currencyId], $models, [
            'id', 'name', 'rounding', 'decimal_places',
        ]));
        $sourceCurrency = $currencies[$currencyId] ?? null;
        if (! $sourceCurrency) {
            throw new OdooQuarantineException('Odoo did not return the order currency.');
        }

        $precision = max(0, min(6, (int) ($sourceCurrency['decimal_places'] ?? 2)));
        $companyCurrencyId = (int) ($company->settings->currency_id ?? 0);
        $companyCurrency = $companyCurrencyId ? Currency::query()->find($companyCurrencyId) : null;

        if (! $companyCurrency || strtoupper((string) $companyCurrency->code) !== strtoupper((string) $sourceCurrency['name'])) {
            throw new OdooQuarantineException('The Odoo order currency does not match the Invoice Ninja company currency.');
        }

        $lineItems = [];
        $lineGross = 0.0;
        $inclusiveModes = [];

        foreach ($lines as $line) {
            $productId = $this->many2oneId($line['product_id'] ?? null);
            $product = $productId ? ($products[$productId] ?? null) : null;
            $quantity = (float) ($line['qty'] ?? 0);
            $price = (float) ($line['price_unit'] ?? 0);
            $discount = (float) ($line['discount'] ?? 0);

            if (! $product || $quantity <= 0 || $price < 0 || $discount < 0 || $discount > 100) {
                throw new OdooQuarantineException('A POS line contains an unsupported product, quantity, price, or discount.');
            }

            $lineTaxIds = array_values(array_unique(array_map('intval', (array) ($line['tax_ids'] ?? []))));
            if (count($lineTaxIds) > 3) {
                throw new OdooQuarantineException('An order line has more than three taxes, which Invoice Ninja cannot represent.');
            }

            $item = (array) \App\Factory\InvoiceItemFactory::create();
            $item['product_key'] = trim((string) ($product['default_code'] ?? '')) ?: 'ODOO-' . $productId;
            $item['notes'] = trim((string) ($line['full_product_name'] ?? ''))
                ?: trim((string) ($product['display_name'] ?? $product['name'] ?? ''));
            if ($item['notes'] === '') {
                throw new OdooQuarantineException('A POS product has no printable name.');
            }
            $item['cost'] = $price;
            $item['quantity'] = $quantity;
            $item['discount'] = $discount;
            $item['is_amount_discount'] = false;

            foreach ($lineTaxIds as $index => $taxId) {
                $tax = $taxes[$taxId];
                $type = (string) ($tax['amount_type'] ?? '');
                $priceInclude = (bool) ($tax['price_include'] ?? false);

                if ($type !== 'percent' || (bool) ($tax['include_base_amount'] ?? false)) {
                    throw new OdooQuarantineException('Only non-compounding percentage taxes are supported; this tax needs manual review.');
                }

                $inclusiveModes[] = $priceInclude;
                $slot = $index + 1;
                $name = trim((string) ($tax['name'] ?? ''));
                if ($name === '' || strlen($name) > 50) {
                    throw new OdooQuarantineException('An applied tax has an empty or overlong name.');
                }
                $item["tax_name{$slot}"] = $name;
                $item["tax_rate{$slot}"] = (float) $tax['amount'];
            }

            $lineItems[] = $item;
            $lineGross += (float) ($line['price_subtotal_incl'] ?? 0);
        }

        if (count(array_unique($inclusiveModes, SORT_REGULAR)) > 1) {
            throw new OdooQuarantineException('The order mixes tax-inclusive and tax-exclusive lines.');
        }

        $total = (float) ($order['amount_total'] ?? 0);
        if ($total < 0 || $total === 0.0 || ! $this->sameMoney($lineGross, $total, $precision)) {
            throw new OdooQuarantineException('The order total does not reconcile with its taxed order lines.');
        }

        $partnerId = $this->many2oneId($order['partner_id'] ?? null);
        $partner = $partnerId ? $this->readRecords('res.partner', [$partnerId], $models, [
            'id', 'name', 'email', 'phone', 'street', 'street2', 'city', 'zip', 'vat',
        ])[0] ?? null : null;
        if ($partnerId && ! $partner) {
            throw new OdooQuarantineException('Odoo did not return the order customer.');
        }
        $customer = $this->customerData($partner, $partnerId);

        $methodIds = [];
        foreach ($payments as $payment) {
            $methodId = $this->many2oneId($payment['payment_method_id'] ?? null);
            if ($methodId) {
                $methodIds[] = $methodId;
            }
        }
        $paymentMethods = $this->indexById($this->readRecords('pos.payment.method', array_values(array_unique($methodIds)), $models, [
            'id', 'name', 'type', 'is_cash_count',
        ]));
        $paymentResult = $this->preparePayments($payments, $paymentMethods, $total, (float) ($order['amount_paid'] ?? 0), $precision, $odooCompany, $order);

        $orderFingerprint = $order;
        unset($orderFingerprint['write_date']);
        usort($lines, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);
        usort($payments, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);
        $payloadHash = hash('sha256', (string) json_encode([
            'order' => $orderFingerprint,
            'lines' => $lines,
            'payments' => $payments,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return [
            'order' => $order,
            'order_id' => $orderId,
            'reference' => trim((string) ($order['pos_reference'] ?? '')) ?: trim((string) ($order['name'] ?? '')),
            'date' => $this->dateOnly((string) ($order['date_order'] ?? '')),
            'total' => round($total, $precision),
            'precision' => $precision,
            'currency_code' => strtoupper((string) $sourceCurrency['name']),
            'line_items' => $lineItems,
            'inclusive_taxes' => $inclusiveModes[0] ?? false,
            'customer' => $customer,
            'payments' => $paymentResult,
            'payload_hash' => $payloadHash,
        ];
    }

    private function preparePayments(array $payments, array $methods, float $total, float $reportedPaid, int $precision, array $odooCompany, array $order): array
    {
        $sum = 0.0;
        $actual = [];
        $changeByMethod = [];
        $mapping = [];

        foreach ($payments as $payment) {
            $paymentId = (int) ($payment['id'] ?? 0);
            $amount = (float) ($payment['amount'] ?? 0);
            $sum += $amount;
            $methodId = $this->many2oneId($payment['payment_method_id'] ?? null);
            $method = $methodId ? ($methods[$methodId] ?? null) : null;

            if (! $method && $amount != 0.0) {
                throw new OdooQuarantineException('A POS payment has no accessible payment method.');
            }

            $methodType = (string) ($method['type'] ?? '');
            if ($methodType === 'pay_later') {
                $mapping[$paymentId] = ['status' => 'not_received', 'method' => null, 'amount' => $amount];
                continue;
            }

            $methodKey = $this->paymentMethodKey($methodId, (string) ($method['name'] ?? ''));
            if ($amount != 0.0 && ! $methodKey) {
                throw new OdooQuarantineException('POS payment method "' . trim((string) ($method['name'] ?? 'unknown')) . '" has no safe Invoice Ninja payment mapping.');
            }

            if (! $methodKey) {
                $mapping[$paymentId] = ['status' => 'zero', 'method' => null, 'amount' => 0.0];
                continue;
            }

            $isChange = (bool) ($payment['is_change'] ?? false);
            if ($amount < 0 && ! $isChange) {
                throw new OdooQuarantineException('A negative POS payment is a refund or adjustment and requires manual review.');
            }
            if ($isChange && ($amount > 0 || $methodKey !== 'cash')) {
                throw new OdooQuarantineException('A POS change line is inconsistent or is not a cash change.');
            }

            if ($isChange) {
                $changeByMethod[$methodKey] = ($changeByMethod[$methodKey] ?? 0.0) + abs($amount);
                $mapping[$paymentId] = ['status' => 'change', 'method' => $methodKey, 'amount' => $amount];
                continue;
            }

            if ($amount < 0) {
                throw new OdooQuarantineException('A POS payment amount is negative.');
            }

            $actual[] = [
                'source_payment_id' => $paymentId,
                'source_payment' => $payment,
                'method' => $methodKey,
                'amount' => $amount,
                'source_payment_ids' => [$paymentId],
            ];
            $mapping[$paymentId] = ['status' => 'recorded', 'method' => $methodKey, 'amount' => $amount];
        }

        $tolerance = $this->moneyTolerance($precision);
        if (! $this->sameMoney($sum, $reportedPaid, $precision)) {
            throw new OdooQuarantineException('The Odoo amount paid does not reconcile with its POS payment records.');
        }

        foreach ($changeByMethod as $methodKey => $change) {
            $target = null;
            for ($index = count($actual) - 1; $index >= 0; $index--) {
                if ($actual[$index]['method'] === $methodKey) {
                    $target = $index;
                    break;
                }
            }
            if ($target === null || $actual[$target]['amount'] + $tolerance < $change) {
                throw new OdooQuarantineException('Cash change cannot be reconciled with a positive cash payment.');
            }
            $actual[$target]['amount'] -= $change;
            foreach ($mapping as $sourceId => $item) {
                if ($item['status'] === 'change' && $item['method'] === $methodKey) {
                    $actual[$target]['source_payment_ids'][] = (int) $sourceId;
                }
            }
        }

        $paidAmount = array_sum(array_column($actual, 'amount'));
        if ($paidAmount > $total + $tolerance) {
            throw new OdooQuarantineException('Recorded POS payments exceed the order total.');
        }
        if ($paidAmount > $total && $actual) {
            $last = array_key_last($actual);
            $actual[$last]['amount'] -= ($paidAmount - $total);
        }

        foreach ($actual as &$entry) {
            $entry['amount'] = round((float) $entry['amount'], $precision);
            if ($entry['amount'] < 0) {
                throw new OdooQuarantineException('POS payment rounding produced a negative received amount.');
            }
            if ($entry['amount'] === 0.0) {
                foreach ($entry['source_payment_ids'] as $sourcePaymentId) {
                    if (($mapping[$sourcePaymentId]['status'] ?? null) === 'recorded') {
                        $mapping[$sourcePaymentId]['status'] = 'no_net_payment';
                    }
                }
            }
            $entry['date'] = $this->dateOnly((string) ($entry['source_payment']['payment_date'] ?? $order['date_order'] ?? ''));
            $entry['reference'] = $this->paymentReference($odooCompany['id'], (int) $order['id'], (int) $entry['source_payment_id']);
            $entry['notes'] = $this->paymentNotes($entry['source_payment']);
        }
        unset($entry);

        return ['entries' => $actual, 'mapping' => $mapping, 'total' => array_sum(array_column($actual, 'amount'))];
    }

    private function importOrder(Company $company, int $userId, array $odooCompany, array $prepared): void
    {
        DB::transaction(function () use ($company, $userId, $odooCompany, $prepared) {
            $existing = $this->orderRow($company, $odooCompany['id'], $prepared['order_id'], true);
            if ($existing && $existing->status === 'imported') {
                return;
            }

            $client = $this->resolveCustomer($company, $userId, $odooCompany, $prepared['customer'], false);
            $clientCurrencyId = (int) ($client->currency_id ?: $company->settings->currency_id);
            $clientCurrency = $clientCurrencyId ? Currency::query()->find($clientCurrencyId) : null;
            if (! $clientCurrency || strtoupper((string) $clientCurrency->code) !== $prepared['currency_code']) {
                throw new OdooQuarantineException('The mapped Invoice Ninja customer uses a different currency.');
            }

            $reference = $prepared['reference'] ?: 'Odoo POS order ' . $prepared['order_id'];
            $invoice = app(InvoiceRepository::class)->save([
                'client_id' => $client->id,
                'line_items' => $prepared['line_items'],
                'date' => $prepared['date'],
                'po_number' => mb_substr($reference, 0, 180),
                'private_notes' => 'Imported from Odoo POS. Source: ' . $this->sourceLabel($odooCompany) . '; order ID: ' . $prepared['order_id'] . '; reference: ' . $reference,
                'uses_inclusive_taxes' => $prepared['inclusive_taxes'],
            ], InvoiceFactory::create($company->id, $userId));

            if (! $invoice) {
                throw new OdooException('Invoice Ninja did not create the POS invoice.', true);
            }

            $invoice = $invoice->service()->fillDefaults()->save();
            if (! $this->sameMoney((float) $invoice->amount, $prepared['total'], $prepared['precision'])) {
                throw new OdooQuarantineException('Invoice Ninja calculated a different total than Odoo; the invoice was rolled back.');
            }
            $invoice = $invoice->service()->markSent()->save();
            event(new InvoiceWasCreated($invoice, $invoice->company, Ninja::eventVars($userId)));

            $paymentMap = [];
            foreach ($prepared['payments']['entries'] as $entry) {
                $invoice = $invoice->fresh();
                if ((float) $entry['amount'] <= 0) {
                    continue;
                }
                if ((float) $entry['amount'] > (float) $invoice->balance + $this->moneyTolerance($prepared['precision'])) {
                    throw new OdooQuarantineException('The mapped POS payments exceed the Invoice Ninja invoice balance.');
                }

                $user = $company->users()->find($userId);
                if (! $user) {
                    throw new OdooException('The Invoice Ninja invoice owner could not be loaded.');
                }

                [$payment, $created] = app(PaymentRecorder::class)->record($invoice, $user, [
                    'amount' => $entry['amount'],
                    'amount_precision' => $prepared['precision'],
                    'method' => $entry['method'],
                    'transaction_reference' => $entry['reference'],
                    'date' => $entry['date'],
                    'notes' => $entry['notes'],
                    'email_receipt' => false,
                ]);
                if (! $created && ! $payment->invoices->contains('id', $invoice->id)) {
                    throw new OdooQuarantineException('An Odoo payment reference already belongs to a different Invoice Ninja invoice.');
                }

                foreach ($entry['source_payment_ids'] as $sourcePaymentId) {
                    $paymentMap[$sourcePaymentId] = $payment->id;
                }
            }

            foreach ($prepared['payments']['mapping'] as $sourcePaymentId => $paymentInfo) {
                $now = now();
                DB::table('ops_odoo_payments')->updateOrInsert([
                    'company_id' => $company->id,
                    'odoo_database' => (string) config('pcfix.odoo.database'),
                    'odoo_company_id' => $odooCompany['id'],
                    'odoo_payment_id' => (int) $sourcePaymentId,
                ], [
                    'odoo_order_id' => $prepared['order_id'],
                    'invoice_id' => $invoice->id,
                    'payment_id' => $paymentMap[$sourcePaymentId] ?? null,
                    'payment_method' => $paymentInfo['method'],
                    'amount' => $paymentInfo['amount'],
                    'status' => $paymentInfo['status'],
                    'updated_at' => $now,
                    'created_at' => $now,
                ]);
            }

            $now = now();
            DB::table('ops_odoo_orders')->updateOrInsert([
                'company_id' => $company->id,
                'odoo_database' => (string) config('pcfix.odoo.database'),
                'odoo_company_id' => $odooCompany['id'],
                'odoo_order_id' => $prepared['order_id'],
            ], [
                'source_reference' => mb_substr($prepared['reference'], 0, 191),
                'invoice_id' => $invoice->id,
                'client_id' => $client->id,
                'total' => $prepared['total'],
                'payload_hash' => $prepared['payload_hash'],
                'status' => 'imported',
                'last_error' => null,
                'processed_at' => $now,
                'updated_at' => $now,
                'created_at' => $now,
            ]);
        });
    }

    private function resolveCustomer(Company $company, int $userId, array $odooCompany, array $customer, bool $preview): ?Client
    {
        $partnerId = (int) $customer['partner_id'];
        $mapping = DB::table('ops_odoo_customers')
            ->where('company_id', $company->id)
            ->where('odoo_database', (string) config('pcfix.odoo.database'))
            ->where('odoo_company_id', $odooCompany['id'])
            ->where('odoo_partner_id', $partnerId)
            ->first();

        if ($mapping) {
            $client = Client::query()->where('company_id', $company->id)->where('is_deleted', false)->find($mapping->client_id);
            if (! $client) {
                throw new OdooQuarantineException('The existing Odoo customer mapping points to a missing or deleted Invoice Ninja customer.');
            }
            return $client;
        }

        $matcher = app(CustomerMatcher::class);
        if ($preview) {
            if ($partnerId === 0) {
                return null;
            }
            $candidates = $matcher->findCandidates($company->id, $customer['email'], $customer['phone'], $customer['customer_name'], $customer['address']);
            $match = $matcher->autoMatch($candidates);
            if ($match) {
                return Client::query()->where('company_id', $company->id)->where('is_deleted', false)->find($match['client_id']);
            }
            if ($candidates) {
                throw new OdooQuarantineException('Customer matching is ambiguous; no customer will be created or overwritten.');
            }
            return null;
        }

        $result = $matcher->resolve(
            $company,
            $userId,
            [
                'customer_name' => $customer['customer_name'],
                'email' => $customer['email'],
                'phone' => $customer['phone'],
                'address' => $customer['address'],
            ],
            $partnerId === 0,
        );

        if ($result['status'] === 'review' || ! $result['client']) {
            throw new OdooQuarantineException('Customer matching is ambiguous; no customer was created or overwritten.');
        }

        $now = now();
        DB::table('ops_odoo_customers')->insertOrIgnore([
            'company_id' => $company->id,
            'odoo_database' => (string) config('pcfix.odoo.database'),
            'odoo_company_id' => $odooCompany['id'],
            'odoo_partner_id' => $partnerId,
            'client_id' => $result['client']->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $result['client'];
    }

    private function previewCustomer(Company $company, int $userId, array $prepared): void
    {
        $customer = $prepared['customer'];
        if ($customer['partner_id'] === 0) {
            return;
        }

        // A missing mapping is expected on first import. Check for ambiguity without writing.
        $odooCompanyId = $this->many2oneId($prepared['order']['company_id'] ?? null);
        $client = $this->resolveCustomer($company, $userId, ['id' => $odooCompanyId], $customer, true);
        if ($client) {
            $currencyId = (int) ($client->currency_id ?: $company->settings->currency_id);
            $currency = $currencyId ? Currency::query()->find($currencyId) : null;
            if (! $currency || strtoupper((string) $currency->code) !== $prepared['currency_code']) {
                throw new OdooQuarantineException('The mapped Invoice Ninja customer uses a different currency.');
            }
        }
    }

    private function customerData(?array $partner, ?int $partnerId): array
    {
        if (! $partnerId) {
            return [
                'partner_id' => 0,
                'customer_name' => (string) config('pcfix.odoo.walk_in_name', 'Odoo POS Walk-in Customer'),
                'email' => null,
                'phone' => null,
                'address' => null,
            ];
        }

        $name = trim((string) ($partner['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
            throw new OdooQuarantineException('The Odoo customer has an invalid or overlong name.');
        }
        $email = trim((string) ($partner['email'] ?? ''));
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new OdooQuarantineException('The Odoo customer has an invalid email address.');
        }
        $address = array_values(array_filter([
            trim((string) ($partner['street'] ?? '')),
            trim((string) ($partner['street2'] ?? '')),
            trim((string) ($partner['city'] ?? '')),
            trim((string) ($partner['zip'] ?? '')),
        ]));
        $addressText = mb_substr(implode(', ', $address), 0, 191);

        return [
            'partner_id' => $partnerId,
            'customer_name' => $name,
            'email' => $email !== '' ? $email : null,
            'phone' => trim((string) ($partner['phone'] ?? '')) ?: null,
            'address' => $addressText !== '' ? $addressText : null,
        ];
    }

    private function paymentMethodKey(?int $methodId, string $name): ?string
    {
        $map = [];
        foreach (explode(',', (string) config('pcfix.odoo.payment_method_map', '')) as $pair) {
            if (preg_match('/^\s*(\d+)\s*:\s*([a-z_]+)\s*$/i', $pair, $matches)) {
                $map[(int) $matches[1]] = strtolower($matches[2]);
            }
        }

        $key = $methodId ? ($map[$methodId] ?? null) : null;
        if ($key === null) {
            $value = mb_strtolower($name);
            $key = match (true) {
                str_contains($value, 'gcash') => 'gcash',
                str_contains($value, 'maya') => 'maya',
                str_contains($value, 'cash') => 'cash',
                str_contains($value, 'check') || str_contains($value, 'cheque') => 'check',
                str_contains($value, 'bank') || str_contains($value, 'transfer') => 'bank_transfer',
                str_contains($value, 'card') || str_contains($value, 'credit') || str_contains($value, 'debit') => 'card',
                default => null,
            };
        }

        return $key && isset(config('pcfix.payment_methods')[$key]) ? $key : null;
    }

    private function paymentReference(int $odooCompanyId, int $orderId, int $paymentId): string
    {
        $dbHash = strtoupper(substr(hash('sha256', (string) config('pcfix.odoo.database')), 0, 8));

        return "ODOO-{$dbHash}-{$odooCompanyId}-{$orderId}-{$paymentId}";
    }

    private function paymentNotes(array $payment): string
    {
        $refs = array_filter([
            (string) ($payment['name'] ?? ''),
            (string) ($payment['transaction_id'] ?? ''),
            (string) ($payment['payment_ref_no'] ?? ''),
        ]);

        return 'Odoo POS payment ' . implode(' / ', $refs);
    }

    private function readRecords(string $model, array $ids, array $models, array $wantedFields): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (! $ids) {
            return [];
        }
        $fields = $this->availableFields($models, $model, $wantedFields);
        $rows = $this->client->executeKw($model, 'read', [$ids], ['fields' => $fields]);

        return is_array($rows) ? $rows : [];
    }

    private function availableFields(array $models, string $model, array $wanted): array
    {
        return array_values(array_filter($wanted, fn ($field) => isset($models[$model][$field])));
    }

    private function indexById(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            if (isset($row['id'])) {
                $indexed[(int) $row['id']] = $row;
            }
        }

        return $indexed;
    }

    private function many2oneId(mixed $value): ?int
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function dateOnly(string $value): string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}:\d{2})?/', $value)) {
            throw new OdooQuarantineException('A POS transaction has an invalid date.');
        }

        return substr($value, 0, 10);
    }

    private function sameMoney(float $left, float $right, int $precision): bool
    {
        return round($left, $precision) === round($right, $precision);
    }

    private function moneyTolerance(int $precision): float
    {
        return (10 ** -$precision) + 0.0000001;
    }

    private function orderRow(Company $company, int $odooCompanyId, int $orderId, bool $lock = false): ?object
    {
        $query = DB::table('ops_odoo_orders')
            ->where('odoo_database', (string) config('pcfix.odoo.database'))
            ->where('odoo_company_id', $odooCompanyId)
            ->where('odoo_order_id', $orderId);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function storeOrderFailure(Company $company, int $odooCompanyId, array $order, string $status, string $error): void
    {
        $now = now();
        DB::table('ops_odoo_orders')->updateOrInsert([
            'company_id' => $company->id,
            'odoo_database' => (string) config('pcfix.odoo.database'),
            'odoo_company_id' => $odooCompanyId,
            'odoo_order_id' => (int) ($order['id'] ?? 0),
        ], [
            'source_reference' => mb_substr((string) ($order['pos_reference'] ?? $order['name'] ?? ''), 0, 191),
            'status' => $status,
            'last_error' => mb_substr($error, 0, 1000),
            'updated_at' => $now,
            'created_at' => $now,
        ]);

        Log::warning('Odoo POS order requires review.', [
            'invoice_ninja_company_id' => $company->id,
            'odoo_company_id' => $odooCompanyId,
            'odoo_order_id' => $order['id'] ?? null,
            'status' => $status,
            'reason' => $error,
        ]);
    }

    private function ensureCheckpoint(Company $company, int $odooCompanyId, bool $dryRun = false): bool
    {
        $query = DB::table('ops_odoo_checkpoints')
            ->where('company_id', $company->id)
            ->where('odoo_database', (string) config('pcfix.odoo.database'))
            ->where('odoo_company_id', $odooCompanyId);

        if ($query->exists()) {
            return false;
        }

        if ($dryRun) {
            return true;
        }

        $now = now();
        $inserted = DB::table('ops_odoo_checkpoints')->insertOrIgnore([
            'company_id' => $company->id,
            'odoo_database' => (string) config('pcfix.odoo.database'),
            'odoo_company_id' => $odooCompanyId,
            'cursor_write_date' => now('UTC')->format('Y-m-d H:i:s'),
            'cursor_order_id' => 0,
            'activated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $inserted === 1;
    }

    private function checkpoint(Company $company, int $odooCompanyId): object
    {
        return DB::table('ops_odoo_checkpoints')
            ->where('company_id', $company->id)
            ->where('odoo_database', (string) config('pcfix.odoo.database'))
            ->where('odoo_company_id', $odooCompanyId)
            ->firstOrFail();
    }

    private function advanceCheckpoint(Company $company, int $odooCompanyId, array $order): void
    {
        $this->ensureCheckpoint($company, $odooCompanyId);
        DB::transaction(function () use ($company, $odooCompanyId, $order) {
            $checkpoint = $this->checkpoint($company, $odooCompanyId);
            $writeDate = (string) ($order['write_date'] ?? '');
            $orderId = (int) ($order['id'] ?? 0);
            if ($writeDate === '') {
                throw new OdooException('Odoo returned an order without write_date.', true);
            }

            if ($writeDate > $checkpoint->cursor_write_date
                || ($writeDate === $checkpoint->cursor_write_date && $orderId > (int) $checkpoint->cursor_order_id)) {
                DB::table('ops_odoo_checkpoints')->where('id', $checkpoint->id)->update([
                    'cursor_write_date' => $writeDate,
                    'cursor_order_id' => $orderId,
                    'updated_at' => now(),
                ]);
            }
        });
    }

    private function resolveOdooCompany(array $models): array
    {
        $configuredId = trim((string) config('pcfix.odoo.company_id'));
        $domain = $configuredId !== '' ? [['id', '=', (int) $configuredId]] : [];
        $companies = $this->client->executeKw('res.company', 'search_read', [$domain], [
            'fields' => $this->availableFields($models, 'res.company', ['id', 'name']),
            'limit' => $configuredId !== '' ? 1 : 2,
            'order' => 'id asc',
        ]);

        if (! is_array($companies) || count($companies) !== 1) {
            throw new OdooException($configuredId !== ''
                ? 'ODOO_COMPANY_ID is not accessible to the Odoo API user.'
                : 'Set ODOO_COMPANY_ID: the Odoo user can access zero or multiple companies.');
        }

        return ['id' => (int) $companies[0]['id'], 'name' => (string) $companies[0]['name']];
    }

    private function resolveInvoiceNinjaCompany(?int $companyId): Company
    {
        $companyId ??= (int) config('pcfix.odoo.invoice_ninja_company_id') ?: null;
        if ($companyId) {
            $company = Company::query()->find($companyId);
            if (! $company) {
                throw new OdooException("Invoice Ninja company #{$companyId} was not found.");
            }
            return $company;
        }

        $companies = Company::query()->orderBy('id')->limit(2)->get();
        if ($companies->count() !== 1) {
            throw new OdooException('Set ODOO_INVOICE_NINJA_COMPANY_ID or pass --company when Invoice Ninja has multiple companies.');
        }

        return $companies->first();
    }

    private function companyUserId(Company $company): int
    {
        $userId = (int) $company->users()->orderBy('users.id')->value('users.id');
        if ($userId < 1) {
            throw new OdooException('The Invoice Ninja company has no user that can own imported invoices.');
        }

        return $userId;
    }

    private function sourceLabel(array $odooCompany): string
    {
        return (string) config('pcfix.odoo.database') . '/' . $odooCompany['id'];
    }
}
