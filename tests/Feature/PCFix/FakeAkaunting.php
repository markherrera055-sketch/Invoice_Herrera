<?php

namespace Tests\Feature\PCFix;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * In-memory stand-in for the Akaunting 3.2.4 API following the agreed contract:
 *  - every contacts / documents request must carry its permission scope
 *    (search=type:customer / type:invoice) or it is refused with 403
 *  - list endpoints filter on reference / order_number from the search string
 *  - 201 + {data} on create, 422 {message, errors} on validation (unique
 *    document_number, unique transaction number, email)
 *  - HTTP 500 "No query results" when a lookup by number finds nothing
 *  - totals recalculated from items, discounts, taxes (Akaunting tax rates) and extras
 *  - over-payments refused (HTTP 500, as Akaunting's job exception)
 *  - no catalogue item creation, no deletes (the connector must never use them)
 */
class FakeAkaunting
{
    public array $contacts = [];
    public array $documents = [];
    public array $transactions = [];
    public array $taxes = [];

    /** @var array<int, array{0:string,1:string,2:int|string,3:array}> [method, path regex, status|'timeout', body] */
    public array $failures = [];

    public bool $rejectEmails = false;

    /** Added to every computed document total (simulates a calculation difference). */
    public float $amountSkew = 0.0;

    public array $violations = [];

    /**
     * Simulated SSH tunnel state: null = up; 'down' = nothing listens on the local
     * end (connection refused); 'remote_down' = the tunnel accepts the connection
     * but Akaunting behind it does not answer (empty reply).
     */
    public ?string $tunnel = null;

    /** When set, any other Host header is refused like Laravel's trusted-hosts check (HTTP 500 "Untrusted Host"). */
    public ?string $trustedHost = null;

    /** Company of the current request (X-Company); stamped on created records as company_id. */
    private int $company = 0;

    /** Read-only lookups used by `pcfix:akaunting check`: [path => [id => name]] */
    public array $lookups = [
        'categories' => [3 => 'Repair services'],
        'accounts' => [1 => 'Cash on hand', 2 => 'BDO', 3 => 'GCash', 4 => 'Maya'],
        'items' => [21 => 'Labor', 22 => 'SSD 512GB'],
    ];

    private int $seq = 100;

    /** @param string $host host[:port] the fake answers on, e.g. the local tunnel end "host.docker.internal:18080" */
    public static function install(string $host = 'akaunting.pcfix.test'): self
    {
        $fake = new self();
        $fake->taxes = [
            7 => ['id' => 7, 'name' => 'VAT', 'rate' => 12.0, 'type' => 'normal', 'enabled' => true],
            8 => ['id' => 8, 'name' => 'VAT incl', 'rate' => 12.0, 'type' => 'inclusive', 'enabled' => true],
        ];

        Http::fake([$host . '/*' => fn (Request $r) => $fake->handle($r)]);

        return $fake;
    }

    public function failNext(string $method, string $pathRegex, int|string $status, array $body = ['message' => 'Server Error']): void
    {
        $this->failures[] = [$method, $pathRegex, $status, $body];
    }

    public function handle(Request $r)
    {
        $host = parse_url($r->url(), PHP_URL_HOST) . ':' . parse_url($r->url(), PHP_URL_PORT);

        if ($this->tunnel === 'down') {
            return Http::failedConnection("cURL error 7: Failed to connect to {$host} after 0 ms: Couldn't connect to server");
        }

        if ($this->tunnel === 'remote_down') {
            return Http::failedConnection('cURL error 52: Empty reply from server');
        }

        $sentHost = $r->header('Host')[0] ?? '';

        if ($this->trustedHost !== null && $sentHost !== $this->trustedHost) {
            return Http::response(['message' => 'Untrusted Host "' . $sentHost . '".', 'status_code' => 500], 500);
        }

        $this->company = (int) ($r->header('X-Company')[0] ?? 0);
        $method = $r->method();
        $parts = parse_url($r->url());
        $path = trim(substr($parts['path'], strlen('/api/')), '/');
        parse_str($parts['query'] ?? '', $query);
        $search = (string) ($query['search'] ?? '');
        $body = in_array($method, ['POST', 'PUT'], true) ? $r->data() : [];

        foreach ($this->failures as $i => [$m, $re, $status, $payload]) {
            if ($m === $method && preg_match($re, $path)) {
                unset($this->failures[$i]);

                if ($status === 'dropped') {
                    // The tunnel drops after Akaunting applied the request: the write
                    // exists, the response is lost (cURL 56 on the billing side).
                    $this->handle($r);

                    return Http::failedConnection('cURL error 56: Recv failure: Connection reset by peer');
                }

                return $status === 'timeout'
                    ? Http::failedConnection('cURL error 28: Operation timed out after 30001 milliseconds')
                    : Http::response($payload, $status);
            }
        }

        $seg = explode('/', $path);
        $scope = ['contacts' => 'type:customer', 'documents' => 'type:invoice'][$seg[0]] ?? null;

        if ($scope && ! str_contains($search, $scope)) {
            $this->violations[] = "{$method} {$path} without {$scope}";

            return Http::response(['message' => 'This action is unauthorized.', 'status_code' => 403], 403);
        }

        if ($method === 'DELETE') {
            $this->violations[] = "DELETE {$path}";

            return Http::response(['message' => 'not allowed in tests'], 405);
        }

        return match (true) {
            $path === 'ping' => Http::response(['status' => 'ok']),
            in_array($seg[0], ['categories', 'accounts', 'items'], true) && isset($seg[1]) => isset($this->lookups[$seg[0]][(int) $seg[1]])
                ? Http::response(['data' => ['id' => (int) $seg[1], 'name' => $this->lookups[$seg[0]][(int) $seg[1]]]])
                : $this->noQueryResults($seg[0], $seg[1]),
            $seg[0] === 'taxes' && isset($seg[1]) => isset($this->taxes[(int) $seg[1]]) ? Http::response(['data' => $this->taxes[(int) $seg[1]]]) : $this->noQueryResults('Setting\\Tax', $seg[1]),
            $seg[0] === 'contacts' => $this->contacts($method, $seg[1] ?? null, $body, $search),
            $seg[0] === 'documents' && isset($seg[2]) => $this->transactions($method, (int) $seg[1], $seg[3] ?? null, $body),
            $seg[0] === 'documents' => $this->documents($method, $seg[1] ?? null, $body, $search),
            default => Http::response(['message' => 'Not found'], 404),
        };
    }

    private static function term(string $search, string $field): ?string
    {
        return preg_match('/' . $field . ':"([^"]*)"/', $search, $m) ? $m[1] : null;
    }

    private function contacts(string $method, ?string $id, array $body, string $search)
    {
        if ($method === 'GET' && $id === null) {
            $ref = self::term($search, 'reference');

            return Http::response(['data' => array_values(array_filter($this->contacts, fn ($c) => $ref === null || ($c['reference'] ?? null) === $ref)), 'meta' => ['last_page' => 1]]);
        }

        if ($method === 'GET') {
            return isset($this->contacts[(int) $id]) ? Http::response(['data' => $this->contacts[(int) $id]]) : $this->noQueryResults('Common\\Contact', $id);
        }

        if (! empty($body['email'])) {
            if ($this->rejectEmails) {
                return Http::response(['message' => 'The given data was invalid.', 'errors' => ['email' => ['The email must be a valid email address.']], 'status_code' => 422], 422);
            }
        }

        if (empty($body['name'])) {
            return Http::response(['message' => 'The given data was invalid.', 'errors' => ['name' => ['The name field is required.']], 'status_code' => 422], 422);
        }

        if ($method === 'PUT') {
            if (! isset($this->contacts[(int) $id])) {
                return Http::response(['message' => 'No query results for model [App\\Models\\Common\\Contact].', 'status_code' => 404], 404);
            }

            $this->contacts[(int) $id] = array_merge(['id' => (int) $id], $body);

            return Http::response(['data' => $this->contacts[(int) $id]]);
        }

        return $this->created($this->contacts, $body);
    }

    private function documents(string $method, ?string $id, array $body, string $search)
    {
        if ($method === 'GET' && $id === null) {
            $ref = self::term($search, 'order_number');

            return Http::response(['data' => array_values(array_map(fn ($d) => $this->resource($d), array_filter($this->documents, fn ($d) => $ref === null || ($d['order_number'] ?? null) === $ref))), 'meta' => ['last_page' => 1]]);
        }

        if ($method === 'GET') {
            $d = is_numeric($id) ? ($this->documents[(int) $id] ?? null) : collect($this->documents)->firstWhere('document_number', $id);

            return $d ? Http::response(['data' => $this->resource($d)]) : $this->noQueryResults('Document\\Document', $id);
        }

        $dupe = collect($this->documents)->first(fn ($d) => $d['document_number'] === ($body['document_number'] ?? null) && (string) $d['id'] !== (string) $id);

        if ($dupe) {
            return Http::response(['message' => 'The given data was invalid.', 'errors' => ['document_number' => ['The document number has already been taken.']], 'status_code' => 422], 422);
        }

        foreach ((array) ($body['items'] ?? []) as $item) {
            foreach ((array) ($item['tax_ids'] ?? []) as $taxId) {
                if (! isset($this->taxes[(int) $taxId])) {
                    return Http::response(['message' => 'Attempt to read property "rate" on null', 'status_code' => 500], 500);
                }
            }
        }

        $body = array_merge($body, $this->calculate($body));

        if ($method === 'PUT') {
            if (! isset($this->documents[(int) $id])) {
                return Http::response(['message' => 'No query results for model [App\\Models\\Document\\Document].', 'status_code' => 404], 404);
            }

            $this->documents[(int) $id] = array_merge(['id' => (int) $id, 'company_id' => $this->company], $body);

            return Http::response(['data' => $this->resource($this->documents[(int) $id])]);
        }

        $id = ++$this->seq;
        $this->documents[$id] = array_merge(['id' => $id, 'company_id' => $this->company], $body);

        return Http::response(['data' => $this->resource($this->documents[$id])], 201);
    }

    private function transactions(string $method, int $documentId, ?string $id, array $body)
    {
        if (! isset($this->documents[$documentId])) {
            return $this->noQueryResults('Document\\Document', (string) $documentId);
        }

        if ($method === 'GET') {
            return Http::response(['data' => array_values($this->transactionsOf($documentId))]);
        }

        $dupe = collect($this->transactions)->first(fn ($t) => $t['number'] === ($body['number'] ?? null) && (string) $t['id'] !== (string) $id);

        if ($dupe) {
            return Http::response(['message' => 'The given data was invalid.', 'errors' => ['number' => ['The number has already been taken.']], 'status_code' => 422], 422);
        }

        $paid = array_sum(array_column(array_filter($this->transactionsOf($documentId), fn ($t) => (string) $t['id'] !== (string) $id), 'amount'));

        if (round((float) $body['amount'], 2) > round($this->documents[$documentId]['amount'] - $paid, 2)) {
            return Http::response(['message' => 'The amount is higher than the remaining payment.', 'status_code' => 500], 500);
        }

        $body['document_id'] = $documentId;

        if ($method === 'PUT') {
            if (! isset($this->transactions[(int) $id])) {
                return $this->noQueryResults('Banking\\Transaction', $id);
            }

            $this->transactions[(int) $id] = array_merge(['id' => (int) $id, 'company_id' => $this->company], $body);

            return Http::response(['data' => $this->transactions[(int) $id]], 201);
        }

        return $this->created($this->transactions, $body);
    }

    private function transactionsOf(int $documentId): array
    {
        return array_filter($this->transactions, fn ($t) => (int) $t['document_id'] === $documentId);
    }

    /** Document as the API returns it (items, totals and transactions wrapped in "data"). */
    private function resource(array $d): array
    {
        $tx = array_values($this->transactionsOf((int) $d['id']));
        $paid = array_sum(array_column($tx, 'amount'));
        $status = $paid <= 0 ? ($d['status'] ?? 'sent') : (round($paid, 2) >= round($d['amount'], 2) ? 'paid' : 'partial');

        return array_merge($d, [
            'status' => $status,
            'items' => ['data' => array_values((array) ($d['items'] ?? []))],
            'totals' => ['data' => $d['_totals'] ?? []],
            'transactions' => ['data' => $tx],
        ]);
    }

    private function created(array &$store, array $body)
    {
        $id = ++$this->seq;
        $store[$id] = array_merge(['id' => $id, 'company_id' => $this->company], $body);

        return Http::response(['data' => $store[$id]], 201);
    }

    private function noQueryResults(string $model, ?string $id)
    {
        return Http::response(['message' => "No query results for model [App\\Models\\{$model}] {$id}", 'status_code' => 500], 500);
    }

    /** Akaunting-style recalculation: line discounts, global discount, line taxes (Akaunting rates), extras. */
    public function calculate(array $doc): array
    {
        $lines = [];

        foreach ((array) ($doc['items'] ?? []) as $i) {
            $gross = (float) $i['price'] * (float) $i['quantity'];
            $net = $gross;

            if (! empty($i['discount'])) {
                $net -= ($i['discount_type'] ?? '') === 'percentage' ? $gross * $i['discount'] / 100 : (float) $i['discount'];
            }

            $lines[] = ['gross' => $gross, 'net' => $net, 'item' => $i];
        }

        $sub = array_sum(array_column($lines, 'net'));
        $itemDiscount = array_sum(array_column($lines, 'gross')) - $sub;
        $globalDiscount = 0.0;
        $tax = 0.0;

        foreach ($lines as $l) {
            $net = $l['net'];

            if (! empty($doc['discount'])) {
                $d = ($doc['discount_type'] ?? '') === 'percentage' ? $net * $doc['discount'] / 100 : ($sub > 0 ? $doc['discount'] * $net / $sub : 0);
                $globalDiscount += $d;
                $net -= $d;
            }

            foreach ((array) ($l['item']['tax_ids'] ?? []) as $taxId) {
                $tax += $net * $this->taxes[(int) $taxId]['rate'] / 100;
            }
        }

        $extras = 0.0;

        foreach ((array) ($doc['totals'] ?? []) as $t) {
            $extras += ($t['operator'] ?? 'addition') === 'subtraction' ? -$t['amount'] : $t['amount'];
        }

        $total = round($sub - $globalDiscount + $tax + $extras + $this->amountSkew, 2);
        $totals = [['code' => 'sub_total', 'amount' => round($sub, 2)]];

        if ($itemDiscount > 0) {
            $totals[] = ['code' => 'item_discount', 'amount' => round($itemDiscount, 2)];
        }

        if ($globalDiscount > 0) {
            $totals[] = ['code' => 'discount', 'amount' => round($globalDiscount, 2)];
        }

        if ($tax > 0) {
            $totals[] = ['code' => 'tax', 'name' => 'VAT', 'amount' => round($tax, 2)];
        }

        $totals[] = ['code' => 'total', 'amount' => $total];

        return ['amount' => $total, '_totals' => $totals];
    }

    public function count(string $method, string $pathRegex): int
    {
        return collect(Http::recorded())->filter(function ($pair) use ($method, $pathRegex) {
            [$req] = $pair;
            $path = trim(substr(parse_url($req->url(), PHP_URL_PATH), strlen('/api/')), '/');

            return $req->method() === $method && preg_match($pathRegex, $path);
        })->count();
    }
}
