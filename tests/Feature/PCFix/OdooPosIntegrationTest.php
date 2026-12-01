<?php

namespace Tests\Feature\PCFix;

use App\Models\Invoice;
use App\Models\Payment;
use App\Services\Ops\Odoo\OdooException;
use App\Services\Ops\Odoo\OdooPosSync as OdooSync;
use App\Services\Ops\Odoo\OdooXmlRpcClient;
use DOMDocument;
use DOMElement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Tests\MockAccountData;
use Tests\TestCase;

class OdooPosIntegrationTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;
    use PCFixTestHelpers;

    private array $odooData = [];

    protected function setUp(): void
    {
        parent::setUp();
        Session::start();
        Model::reguard();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->makeTestData();
        $companyCurrencyId = (int) ($this->company->settings->currency_id ?? 0);
        if (! $companyCurrencyId || ! \App\Models\Currency::query()->find($companyCurrencyId)) {
            $settings = $this->company->settings;
            $settings->currency_id = \App\Models\Currency::query()->where('code', 'USD')->firstOrFail()->id;
            $this->company->settings = $settings;
            $this->company->save();
        }
        config([
            'pcfix.integrations.deliver_immediately' => false,
            'pcfix.integrations.targets.service.url' => null,
            'pcfix.integrations.targets.accounting.url' => null,
            'pcfix.integrations.targets.sales.url' => null,
            'pcfix.akaunting.enabled' => false,
        ]);
        Http::preventStrayRequests();
        $this->setOdooConfig();
    }

    public function test_credentials_are_never_sent_to_public_plain_http(): void
    {
        Http::fake();
        $client = new OdooXmlRpcClient([
            'url' => 'http://13.54.198.229:8069',
            'database' => 'freshbite_pos',
            'username' => 'freshbite@pos.local',
            'api_key' => 'test-only-key',
            'ssh_tunnel' => false,
            'timeout' => 3,
        ]);

        try {
            $client->connect();
            $this->fail('Public plain HTTP should be refused before making an XML-RPC request.');
        } catch (OdooException $e) {
            $this->assertStringContainsString('Plain HTTP is blocked', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_xmlrpc_authentication_and_nested_fields_get_are_decoded(): void
    {
        $this->fakeOdoo();
        $client = new OdooXmlRpcClient(config('pcfix.odoo'));

        $version = $client->connect();
        $models = $client->inspectModels();

        $this->assertSame('18.0+e', $version['server_version']);
        $this->assertArrayHasKey('pos.order', $models);
        $this->assertSame('integer', $models['pos.order']['id']['type']);
        $this->assertSame('many2one', $models['pos.order']['company_id']['type']);
        $this->assertSame('res.company', $models['pos.order']['company_id']['relation']);
    }

    public function test_discount_tax_payment_and_duplicate_imports_use_native_billing_records(): void
    {
        $this->fakeOdoo();
        $sync = app(OdooSync::class);
        $check = $sync->check($this->company->id);
        $this->assertTrue($check['checkpoint_created']);

        $beforeClients = \App\Models\Client::query()->where('company_id', $this->company->id)->count();
        $preview = $sync->sync(true, $this->company->id);
        $this->assertSame(1, $preview['ready']);
        $this->assertSame($beforeClients, \App\Models\Client::query()->where('company_id', $this->company->id)->count());
        $this->assertSame(0, Invoice::query()->where('company_id', $this->company->id)->where('po_number', 'POS/001')->count());

        config(['pcfix.odoo.enabled' => true]);
        $first = $sync->sync(false, $this->company->id);
        $this->assertSame(1, $first['imported']);

        $invoice = Invoice::query()->where('company_id', $this->company->id)->where('po_number', 'POS/001')->firstOrFail();
        $this->assertSame(Invoice::STATUS_PAID, (int) $invoice->status_id);
        $this->assertEqualsWithDelta(201.60, (float) $invoice->amount, 0.001);
        $this->assertSame('2026-12-01', $invoice->date);
        $this->assertStringContainsString('POS/001', $invoice->private_notes);

        $payment = Payment::query()->where('company_id', $this->company->id)
            ->where('transaction_reference', 'like', 'ODOO-%-50-1001-701')
            ->firstOrFail();
        $this->assertSame(Payment::STATUS_COMPLETED, (int) $payment->status_id);
        $this->assertEqualsWithDelta(201.60, (float) $payment->amount, 0.001);
        $this->assertSame('2026-12-01', $payment->date);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('ops_odoo_orders')->where('odoo_order_id', 1001)->count());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('ops_odoo_payments')->where('odoo_payment_id', 701)->count());
        $customerMapping = \Illuminate\Support\Facades\DB::table('ops_odoo_customers')->where('odoo_partner_id', 900)->first();
        $this->assertSame($invoice->client_id, $customerMapping->client_id);

        $retry = $sync->sync(false, $this->company->id);
        $this->assertSame(1, $retry['unchanged']);
        $this->assertSame(1, Invoice::query()->where('company_id', $this->company->id)->where('po_number', 'POS/001')->count());
        $this->assertSame(1, Payment::query()->where('company_id', $this->company->id)->where('transaction_reference', 'like', 'ODOO-%-50-1001-701')->count());
        $this->assertFalse((bool) config('pcfix.akaunting.enabled'));
    }

    public function test_refunds_and_currency_mismatches_are_quarantined_without_creating_invoices(): void
    {
        $this->odooData = $this->fixtureData();
        $this->odooData['order']['refunded_order_id'] = [999, 'POS/ORIGINAL'];
        $this->fakeOdoo();
        $sync = app(OdooSync::class);
        $sync->check($this->company->id);
        $refundPreview = $sync->sync(true, $this->company->id);
        $this->assertSame(1, $refundPreview['quarantined']);
        $this->assertSame(0, Invoice::query()->where('company_id', $this->company->id)->where('po_number', 'POS/001')->count());

        $this->odooData = $this->fixtureData();
        $this->odooData['currency']['name'] = 'EUR';
        $this->fakeOdoo();
        $currencyPreview = $sync->sync(true, $this->company->id);
        $this->assertSame(1, $currencyPreview['quarantined']);
        $this->assertSame(0, Invoice::query()->where('company_id', $this->company->id)->where('po_number', 'POS/001')->count());
    }

    public function test_partial_payments_remain_partial_and_cash_change_is_netted(): void
    {
        $this->odooData = $this->fixtureData();
        $this->odooData['order']['amount_paid'] = 100.0;
        $this->odooData['payment']['amount'] = 100.0;
        $this->fakeOdoo();
        $sync = app(OdooSync::class);
        $sync->check($this->company->id);
        config(['pcfix.odoo.enabled' => true]);
        $partial = $sync->sync(false, $this->company->id);

        $this->assertSame(1, $partial['imported']);
        $partialInvoice = Invoice::query()->where('company_id', $this->company->id)->where('po_number', 'POS/001')->firstOrFail();
        $this->assertSame(Invoice::STATUS_PARTIAL, (int) $partialInvoice->status_id);
        $this->assertEqualsWithDelta(100.0, (float) $partialInvoice->paid_to_date, 0.001);

        $this->odooData = $this->fixtureData();
        $this->odooData['order']['payment_ids'] = [701, 702];
        $this->odooData['payments'] = [
            $this->odooData['payment'],
            array_replace($this->odooData['payment'], [
                'id' => 702,
                'amount' => -8.4,
                'is_change' => true,
                'name' => 'Cash change',
            ]),
        ];
        $this->odooData['payments'][0]['amount'] = 210.0;
        $this->odooData['order']['id'] = 1002;
        $this->odooData['order']['name'] = 'POS/002';
        $this->odooData['order']['pos_reference'] = 'POS/002';
        $this->odooData['order']['write_date'] = now('UTC')->addMinutes(2)->format('Y-m-d H:i:s');
        $this->odooData['order']['lines'] = [3002];
        $this->odooData['order']['payment_ids'] = [711, 712];
        $this->odooData['line']['id'] = 3002;
        $this->odooData['line']['order_id'] = [1002, 'POS/002'];
        $this->odooData['payments'][0]['id'] = 711;
        $this->odooData['payments'][0]['pos_order_id'] = [1002, 'POS/002'];
        $this->odooData['payments'][1]['id'] = 712;
        $this->odooData['payments'][1]['pos_order_id'] = [1002, 'POS/002'];
        $this->fakeOdoo();
        $changeResult = $sync->sync(false, $this->company->id);

        $this->assertSame(1, $changeResult['imported']);
        $changeInvoice = Invoice::query()->where('company_id', $this->company->id)->where('po_number', 'POS/002')->firstOrFail();
        $this->assertSame(Invoice::STATUS_PAID, (int) $changeInvoice->status_id);
        $this->assertEqualsWithDelta(201.6, (float) $changeInvoice->amount, 0.001);
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('ops_odoo_payments')
            ->whereIn('odoo_payment_id', [711, 712])
            ->whereNotNull('payment_id')
            ->count());
    }

    public function test_cancelled_orders_are_not_previewed_or_imported(): void
    {
        $this->odooData = $this->fixtureData();
        $this->odooData['order']['state'] = 'cancel';
        $this->fakeOdoo();
        $sync = app(OdooSync::class);
        $sync->check($this->company->id);

        $result = $sync->sync(true, $this->company->id);

        $this->assertSame(0, $result['ready']);
        $this->assertSame(0, $result['imported']);
        $this->assertSame(0, Invoice::query()->where('company_id', $this->company->id)->where('po_number', 'POS/001')->count());
    }

    public function test_authentication_failure_is_reported_without_echoing_the_api_key(): void
    {
        $this->fakeOdoo(false);
        $client = new OdooXmlRpcClient(config('pcfix.odoo'));

        try {
            $client->connect();
            $this->fail('Authentication should fail for a rejected API key.');
        } catch (OdooException $e) {
            $this->assertSame('Odoo authentication failed. Verify the database, username, and API key.', $e->getMessage());
            $this->assertStringNotContainsString('test-only-key', $e->getMessage());
        }
    }

    public function test_akaunting_must_be_confirmed_not_to_import_the_same_pos_transactions(): void
    {
        $this->fakeOdoo();
        config([
            'pcfix.akaunting.enabled' => true,
            'pcfix.odoo.akaunting_duplicate_check_confirmed' => false,
        ]);

        try {
            app(OdooSync::class)->sync(true, $this->company->id);
            $this->fail('Sync should require an explicit duplicate-import check when Akaunting is enabled.');
        } catch (OdooException $e) {
            $this->assertStringContainsString('Confirm that it does not independently import', $e->getMessage());
        }

        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('ops_odoo_checkpoints')->count());
    }

    private function setOdooConfig(): void
    {
        $this->odooData = $this->fixtureData();
        config(['pcfix.odoo' => array_replace(config('pcfix.odoo'), [
            'url' => 'https://odoo.example.test',
            'database' => 'freshbite_pos',
            'username' => 'freshbite@pos.local',
            'api_key' => 'test-only-key',
            'enabled' => false,
            'sync_interval' => 5,
            'company_id' => '50',
            'invoice_ninja_company_id' => null,
            'ssh_tunnel' => false,
            'timeout' => 3,
            'batch_size' => 100,
            'payment_method_map' => '',
        ])]);
    }

    private function fixtureData(): array
    {
        $currencyId = (int) ($this->company->settings->currency_id ?? 0);
        $currency = $currencyId ? \App\Models\Currency::query()->find($currencyId) : null;
        $currency ??= \App\Models\Currency::query()->where('code', 'USD')->firstOrFail();

        return [
            'order' => [
                'id' => 1001,
                'name' => 'POS/001',
                'pos_reference' => 'POS/001',
                'state' => 'paid',
                'date_order' => '2026-12-01 10:15:00',
                'write_date' => now('UTC')->addMinute()->format('Y-m-d H:i:s'),
                'company_id' => [50, 'Freshbite'],
                'currency_id' => [$currencyId ?: $currency->id, $currency->code],
                'partner_id' => [900, 'POS Customer'],
                'lines' => [3001],
                'payment_ids' => [701],
                'amount_total' => 201.60,
                'amount_paid' => 201.60,
                'refunded_order_id' => false,
            ],
            'line' => [
                'id' => 3001,
                'order_id' => [1001, 'POS/001'],
                'product_id' => [4001, 'Coffee Beans'],
                'qty' => 2.0,
                'price_unit' => 100.0,
                'discount' => 10.0,
                'price_subtotal' => 180.0,
                'price_subtotal_incl' => 201.60,
                'tax_ids' => [6001],
                'full_product_name' => 'Coffee Beans',
            ],
            'payment' => [
                'id' => 701,
                'pos_order_id' => [1001, 'POS/001'],
                'amount' => 201.60,
                'payment_method_id' => [8001, 'Cash'],
                'payment_date' => '2026-12-01 10:15:00',
                'is_change' => false,
                'transaction_id' => 'TX-POS-701',
                'payment_ref_no' => 'REF-701',
                'name' => 'Cash',
            ],
            'partner' => [
                'id' => 900,
                'name' => 'POS Customer',
                'email' => 'odoo.customer@example.test',
                'phone' => '+1 555 0100',
                'street' => '1 Market Street',
                'street2' => '',
                'city' => 'Sydney',
                'zip' => '2000',
                'vat' => '',
            ],
            'product' => [
                'id' => 4001,
                'name' => 'Coffee Beans',
                'display_name' => 'Coffee Beans',
                'default_code' => 'COFFEE',
            ],
            'tax' => [
                'id' => 6001,
                'name' => 'GST',
                'amount' => 12.0,
                'amount_type' => 'percent',
                'price_include' => false,
                'include_base_amount' => false,
            ],
            'method' => [
                'id' => 8001,
                'name' => 'Cash',
                'type' => 'cash',
                'is_cash_count' => true,
            ],
            'currency' => [
                'id' => $currencyId ?: $currency->id,
                'name' => $currency->code,
                'rounding' => 10 ** -$currency->precision,
                'decimal_places' => $currency->precision,
            ],
        ];
    }

    private function fakeOdoo(bool $authenticate = true): void
    {
        $fields = [
            'pos.order' => ['id', 'name', 'state', 'date_order', 'company_id', 'currency_id', 'lines', 'payment_ids', 'amount_total', 'amount_paid', 'partner_id', 'pos_reference', 'write_date', 'amount_return', 'refunded_order_id'],
            'pos.order.line' => ['id', 'order_id', 'product_id', 'qty', 'price_unit', 'discount', 'price_subtotal', 'price_subtotal_incl', 'tax_ids', 'full_product_name'],
            'pos.payment' => ['id', 'pos_order_id', 'amount', 'payment_method_id', 'payment_date', 'is_change', 'transaction_id', 'payment_ref_no', 'name'],
            'pos.payment.method' => ['id', 'name', 'type', 'is_cash_count'],
            'res.partner' => ['id', 'name', 'email', 'phone', 'street', 'street2', 'city', 'zip', 'vat'],
            'product.product' => ['id', 'name', 'display_name', 'default_code'],
            'account.tax' => ['id', 'name', 'amount', 'amount_type', 'price_include', 'include_base_amount'],
            'res.currency' => ['id', 'name', 'rounding', 'decimal_places'],
            'res.company' => ['id', 'name'],
        ];

        Http::fake(function ($request) use ($authenticate, $fields) {
            $document = new DOMDocument();
            $document->loadXML($request->body(), LIBXML_NONET);
            $method = $document->getElementsByTagName('methodName')->item(0)?->textContent;
            $params = [];
            foreach ($document->getElementsByTagName('param') as $param) {
                $value = null;
                foreach ($param->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->tagName === 'value') {
                        $value = $this->decodeXmlValue($child);
                        break;
                    }
                }
                $params[] = $value;
            }

            if ($method === 'version') {
                return $this->xmlResponse(['server_version' => '18.0+e', 'server_version_info' => [18, 0, 0, 'final', 0, '']]);
            }
            if ($method === 'authenticate') {
                return $this->xmlResponse($authenticate ? 7 : false);
            }
            if ($method !== 'execute_kw') {
                return $this->xmlResponse(null, 500);
            }

            $model = $params[3] ?? '';
            $operation = $params[4] ?? '';
            $arguments = $params[5] ?? [];
            $keywords = $params[6] ?? [];
            $fieldsForModel = $fields[$model] ?? [];

            if ($operation === 'fields_get') {
                $result = [];
                foreach ($fieldsForModel as $field) {
                    $result[$field] = [
                        'type' => match ($field) {
                            'id' => 'integer',
                            'company_id', 'currency_id', 'partner_id', 'product_id', 'order_id', 'pos_order_id', 'payment_method_id' => 'many2one',
                            'lines', 'payment_ids', 'tax_ids' => 'one2many',
                            default => 'char',
                        },
                        'relation' => $field === 'company_id' ? 'res.company' : '',
                    ];
                }
                return $this->xmlResponse($result);
            }
            if ($operation === 'search_count') {
                return $this->xmlResponse(1);
            }
            if ($model === 'res.company' && $operation === 'search_read') {
                return $this->xmlResponse([['id' => 50, 'name' => 'Freshbite']]);
            }
            if ($model === 'pos.order' && $operation === 'search_read') {
                return $this->xmlResponse(in_array($this->odooData['order']['state'], ['paid', 'done', 'invoiced'], true)
                    ? [$this->odooData['order']]
                    : []);
            }

            $rows = match ($model) {
                'pos.order.line' => [$this->odooData['line']],
                'pos.payment' => $this->odooData['payments'] ?? [$this->odooData['payment']],
                'pos.payment.method' => [$this->odooData['method']],
                'res.partner' => [$this->odooData['partner']],
                'product.product' => [$this->odooData['product']],
                'account.tax' => [$this->odooData['tax']],
                'res.currency' => [$this->odooData['currency']],
                default => [],
            };
            $ids = $arguments[0] ?? [];
            $rows = array_values(array_filter($rows, fn ($row) => in_array((int) $row['id'], array_map('intval', $ids), true)));

            if (isset($keywords['fields'])) {
                $allowed = array_flip($keywords['fields']);
                $rows = array_map(fn ($row) => array_intersect_key($row, $allowed), $rows);
            }

            return $this->xmlResponse($rows);
        });
    }

    private function xmlResponse(mixed $value, int $status = 200)
    {
        return Http::response(
            '<?xml version="1.0"?><methodResponse><params><param>' . $this->encodeXmlValue($value) . '</param></params></methodResponse>',
            $status,
            ['Content-Type' => 'text/xml']
        );
    }

    private function encodeXmlValue(mixed $value): string
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                $members = '';
                foreach ($value as $item) {
                    $members .= $this->encodeXmlValue($item);
                }
                return '<value><array><data>' . $members . '</data></array></value>';
            }
            $members = '';
            foreach ($value as $name => $item) {
                $members .= '<member><name>' . htmlspecialchars((string) $name, ENT_XML1) . '</name>' . $this->encodeXmlValue($item) . '</member>';
            }
            return '<value><struct>' . $members . '</struct></value>';
        }
        if ($value === null) {
            return '<value><nil/></value>';
        }
        if (is_bool($value)) {
            return '<value><boolean>' . ($value ? '1' : '0') . '</boolean></value>';
        }
        if (is_int($value)) {
            return '<value><int>' . $value . '</int></value>';
        }
        if (is_float($value)) {
            return '<value><double>' . $value . '</double></value>';
        }
        return '<value><string>' . htmlspecialchars((string) $value, ENT_XML1 | ENT_COMPAT, 'UTF-8') . '</string></value>';
    }

    private function decodeXmlValue(DOMElement $value): mixed
    {
        foreach ($value->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            if ($child->tagName === 'array') {
                $items = [];
                foreach ($child->getElementsByTagName('data')->item(0)?->childNodes ?? [] as $item) {
                    if ($item instanceof DOMElement && $item->tagName === 'value') {
                        $items[] = $this->decodeXmlValue($item);
                    }
                }
                return $items;
            }
            if ($child->tagName === 'struct') {
                $items = [];
                foreach ($child->childNodes as $member) {
                    if (! $member instanceof DOMElement || $member->tagName !== 'member') {
                        continue;
                    }
                    $name = $member->getElementsByTagName('name')->item(0)?->textContent;
                    $nested = $member->getElementsByTagName('value')->item(0);
                    if ($name !== null && $nested instanceof DOMElement) {
                        $items[$name] = $this->decodeXmlValue($nested);
                    }
                }
                return $items;
            }
            return match ($child->tagName) {
                'int', 'i4', 'i8' => (int) $child->textContent,
                'double' => (float) $child->textContent,
                'boolean' => $child->textContent === '1',
                'nil' => null,
                default => $child->textContent,
            };
        }
        return $value->textContent;
    }
}
