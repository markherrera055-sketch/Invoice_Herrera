<?php

namespace App\Services\Ops\Odoo;

use DOMDocument;
use DOMElement;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class OdooXmlRpcClient
{
    private const REQUIRED_FIELDS = [
        'pos.order' => ['id', 'name', 'state', 'date_order', 'company_id', 'currency_id', 'lines', 'payment_ids', 'amount_total', 'amount_paid', 'partner_id', 'write_date'],
        'pos.order.line' => ['id', 'order_id', 'product_id', 'qty', 'price_unit', 'discount', 'price_subtotal', 'price_subtotal_incl', 'tax_ids'],
        'pos.payment' => ['id', 'pos_order_id', 'amount', 'payment_method_id', 'payment_date', 'is_change'],
        'pos.payment.method' => ['id', 'name'],
        'res.partner' => ['id', 'name', 'email', 'phone'],
        'product.product' => ['id', 'name'],
        'account.tax' => ['id', 'name', 'amount', 'amount_type', 'price_include'],
        'res.currency' => ['id', 'name', 'rounding'],
        'res.company' => ['id', 'name'],
    ];

    private array $settings;

    private ?int $uid = null;

    private ?array $serverVersion = null;

    public function __construct(?array $settings = null)
    {
        $this->settings = $settings ?? (array) config('pcfix.odoo');
    }

    public function configurationErrors(): array
    {
        $errors = [];
        $url = trim((string) ($this->settings['url'] ?? ''));
        $parts = $url !== '' ? parse_url($url) : false;

        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            $errors[] = 'ODOO_URL must be an absolute HTTPS URL, or a local HTTP SSH-tunnel URL.';
        } elseif (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            $errors[] = 'ODOO_URL must not contain credentials, query parameters, or a fragment.';
        } elseif (strtolower($parts['scheme']) !== 'https') {
            $host = strtolower(trim((string) $parts['host'], '[]'));
            $localHosts = ['localhost', '127.0.0.1', '::1', 'host.docker.internal'];
            $address = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? ip2long($host) : false;
            $privateIpv4 = $address !== false && (
                ($address & 0xFF000000) === 0x0A000000
                || ($address & 0xFFF00000) === 0xAC100000
                || ($address & 0xFFFF0000) === 0xC0A80000
            );

            if (strtolower($parts['scheme']) !== 'http'
                || ! ($this->settings['ssh_tunnel'] ?? false)
                || (! in_array($host, $localHosts, true) && ! $privateIpv4)) {
                $errors[] = 'Plain HTTP is blocked for Odoo credentials. Use verified HTTPS or an SSH tunnel exposed only on a private host.';
            }
        }

        if (trim((string) ($this->settings['database'] ?? '')) === '') {
            $errors[] = 'ODOO_DB is not configured.';
        }

        if (trim((string) ($this->settings['username'] ?? '')) === '') {
            $errors[] = 'ODOO_USERNAME is not configured.';
        }

        if (trim((string) ($this->settings['api_key'] ?? '')) === '') {
            $errors[] = 'ODOO_API_KEY is not configured.';
        }

        return $errors;
    }

    public function connect(): array
    {
        $errors = $this->configurationErrors();

        if ($errors) {
            throw new OdooException(implode(' ', $errors));
        }

        $version = $this->call('common', 'version', []);
        $versionName = (string) ($version['server_version'] ?? '');

        if (! str_starts_with($versionName, '18.0')) {
            throw new OdooException('The configured Odoo endpoint did not identify itself as version 18.0.');
        }

        $uid = $this->call('common', 'authenticate', [
            $this->settings['database'],
            $this->settings['username'],
            $this->settings['api_key'],
            [],
        ]);

        if (! is_int($uid) || $uid <= 0) {
            throw new OdooException('Odoo authentication failed. Verify the database, username, and API key.');
        }

        $this->uid = $uid;
        $this->serverVersion = $version;

        return $version;
    }

    /**
     * Verify the actual model fields and read permissions before a sync can run.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function inspectModels(): array
    {
        $models = [];

        foreach (self::REQUIRED_FIELDS as $model => $requiredFields) {
            $fields = $this->executeKw($model, 'fields_get', [], [
                'attributes' => ['type', 'relation', 'required'],
            ]);

            if (! is_array($fields)) {
                throw new OdooException("Odoo returned invalid field metadata for {$model}.");
            }

            $missing = array_values(array_diff($requiredFields, array_keys($fields)));

            if ($missing) {
                throw new OdooException("Odoo model {$model} is missing required fields: " . implode(', ', $missing) . '.');
            }

            // A zero result is valid; search_count tests access without reading customer or sales data.
            $this->executeKw($model, 'search_count', [[]]);
            $models[$model] = $fields;
        }

        return $models;
    }

    public function serverVersion(): ?array
    {
        return $this->serverVersion;
    }

    public function executeKw(string $model, string $method, array $arguments = [], array $keywords = []): mixed
    {
        if ($this->uid === null) {
            throw new OdooException('Odoo is not authenticated.');
        }

        return $this->call('object', 'execute_kw', [
            $this->settings['database'],
            $this->uid,
            $this->settings['api_key'],
            $model,
            $method,
            $arguments,
            $keywords,
        ]);
    }

    private function call(string $endpoint, string $method, array $parameters): mixed
    {
        $url = rtrim((string) $this->settings['url'], '/') . '/xmlrpc/2/' . $endpoint;
        $body = '<?xml version="1.0"?><methodCall><methodName>' . $this->escape($method) . '</methodName><params>';

        foreach ($parameters as $parameter) {
            $body .= '<param>' . $this->encodeValue($parameter) . '</param>';
        }

        $body .= '</params></methodCall>';

        try {
            $response = Http::retry(3, 250)
                ->timeout(max(1, (int) ($this->settings['timeout'] ?? 20)))
                ->withHeaders(['Accept' => 'text/xml'])
                ->withBody($body, 'text/xml')
                ->post($url);
        } catch (ConnectionException) {
            throw new OdooException('The Odoo XML-RPC endpoint could not be reached.', true);
        }

        if (! $response->successful()) {
            throw new OdooException('The Odoo XML-RPC endpoint returned HTTP ' . $response->status() . '.', $response->serverError());
        }

        $document = new DOMDocument();
        $loaded = $document->loadXML((string) $response->body(), LIBXML_NONET | LIBXML_NOBLANKS);

        if (! $loaded || ! $document->documentElement) {
            throw new OdooException('The Odoo XML-RPC endpoint returned an invalid XML response.', true);
        }

        $root = $document->documentElement;

        if ($root->tagName !== 'methodResponse') {
            throw new OdooException('The Odoo XML-RPC endpoint returned an unexpected response.');
        }

        foreach ($root->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            if ($child->tagName === 'fault') {
                $fault = $child->getElementsByTagName('value')->item(0);
                $decoded = $fault instanceof DOMElement ? $this->decodeValue($fault) : [];
                $code = is_array($decoded) && isset($decoded['faultCode']) ? (int) $decoded['faultCode'] : null;

                throw new OdooException("Odoo XML-RPC call {$method} failed" . ($code !== null ? " (fault {$code})" : '') . '.', false, $code);
            }

            if ($child->tagName === 'params') {
                $value = $child->getElementsByTagName('value')->item(0);

                return $value instanceof DOMElement ? $this->decodeValue($value) : null;
            }
        }

        throw new OdooException('The Odoo XML-RPC response did not contain a result.');
    }

    private function encodeValue(mixed $value): string
    {
        if (is_array($value)) {
            if ($value === []) {
                return '<value><array><data></data></array></value>';
            }

            if (array_is_list($value)) {
                $members = '';

                foreach ($value as $item) {
                    $members .= $this->encodeValue($item);
                }

                return '<value><array><data>' . $members . '</data></array></value>';
            }

            $members = '';

            foreach ($value as $name => $item) {
                $members .= '<member><name>' . $this->escape((string) $name) . '</name>' . $this->encodeValue($item) . '</member>';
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
            return '<value><double>' . rtrim(rtrim(sprintf('%.14F', $value), '0'), '.') . '</double></value>';
        }

        return '<value><string>' . $this->escape((string) $value) . '</string></value>';
    }

    private function decodeValue(DOMElement $value): mixed
    {
        foreach ($value->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            return match ($child->tagName) {
                'int', 'i4', 'i8' => (int) $child->textContent,
                'double' => (float) $child->textContent,
                'boolean' => $child->textContent === '1',
                'nil' => null,
                'array' => $this->decodeArray($child),
                'struct' => $this->decodeStruct($child),
                default => $child->textContent,
            };
        }

        return $value->textContent;
    }

    private function decodeArray(DOMElement $array): array
    {
        $result = [];
        $values = $array->getElementsByTagName('data')->item(0);

        if (! $values) {
            return $result;
        }

        foreach ($values->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'value') {
                $result[] = $this->decodeValue($child);
            }
        }

        return $result;
    }

    private function decodeStruct(DOMElement $struct): array
    {
        $result = [];

        foreach ($struct->childNodes as $member) {
            if (! $member instanceof DOMElement || $member->tagName !== 'member') {
                continue;
            }

            $name = null;
            $value = null;
            foreach ($member->childNodes as $part) {
                if (! $part instanceof DOMElement) {
                    continue;
                }
                if ($part->tagName === 'name') {
                    $name = $part;
                } elseif ($part->tagName === 'value') {
                    $value = $part;
                }
            }

            if ($name && $value instanceof DOMElement) {
                $result[$name->textContent] = $this->decodeValue($value);
            }
        }

        return $result;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }
}
