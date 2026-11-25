<?php

namespace App\Services\Ops\Akaunting;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * HTTP client for the Akaunting 3.2.x REST API, following the agreed contract:
 *
 *  - HTTP Basic auth with a dedicated API user, plus X-Company and
 *    Accept: application/json on every request (never ?company_id=).
 *  - Permission scopes on every request: contacts* -> search=type:customer,
 *    documents* (including a document's transactions) -> search=type:invoice.
 *  - Resources come wrapped in "data"; errors as {message, status_code, errors}.
 *    Lookups that match nothing may answer HTTP 500 "No query results".
 *
 * Security: HTTPS, or plain http only to a localhost test instance or to the
 * local end of the SSH tunnel (AKAUNTING_SSH_TUNNEL=true; the tunnel encrypts
 * everything that leaves the billing host). Certificate verification on,
 * redirects not followed (credentials are never replayed elsewhere), the API
 * Key and API Token only in the Authorization header, never in a URL, an
 * exception or a log.
 */
class AkauntingClient
{
    private const SCOPES = [
        'contacts' => 'type:customer',
        'documents' => 'type:invoice',
    ];

    private const LOOPBACK = ['localhost', '127.0.0.1', '::1', '[::1]'];

    /**
     * Local ends of the SSH tunnel. host.docker.internal is the billing host as
     * seen from the app container (compose extra_hosts: host-gateway); the tunnel
     * listens there on the Docker bridge address, which is not reachable from
     * outside the host. Traffic beyond the host travels inside SSH.
     */
    private const TUNNEL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]', 'host.docker.internal'];

    public function __construct(private array $config) {}

    public function viaTunnel(): bool
    {
        return (bool) ($this->config['ssh_tunnel'] ?? false);
    }

    /** Running inside a Docker container (where 127.0.0.1 is not the EC2 host). */
    private function inContainer(): bool
    {
        return (bool) ($this->config['in_container'] ?? file_exists('/.dockerenv'));
    }

    /**
     * Health check of the shared contract, read-only:
     *  1. GET /api/ping: tunnel up, Akaunting answering, Basic credentials accepted
     *  2. GET /api/contacts?search=type:customer&limit=1 with X-Company: the API user
     *     may use that company (ping alone does not prove company access).
     */
    public function healthCheck(): array
    {
        $this->get('ping');

        return $this->companyCheck();
    }

    /**
     * Read-only company-scoped request (contacts, customer scope, one row). When a
     * row comes back, its company_id must be the X-Company we sent.
     *
     * @return array{company_id:int, verified_rows:int} verified_rows 0 = access accepted, no data to compare
     */
    public function companyCheck(): array
    {
        $expected = (int) ($this->config['company_id'] ?? 0);
        $rows = (array) ($this->get('contacts', ['limit' => 1])['data'] ?? []);
        $ids = collect($rows)->pluck('company_id')->filter(fn ($v) => $v !== null)->map(fn ($v) => (int) $v)->unique()->values();

        if ($ids->isNotEmpty() && $ids->all() !== [$expected]) {
            throw new AkauntingException("GET /api/contacts: Akaunting answered with data of company #{$ids->implode(', #')}, not company #{$expected} named in X-Company; check AKAUNTING_COMPANY_ID with the Akaunting administrator.", false, null, [], null, [], AkauntingException::KIND_FORBIDDEN);
        }

        return ['company_id' => $expected, 'verified_rows' => $ids->isNotEmpty() ? count($rows) : 0];
    }

    /** Host header sent on every request (null: derived from the URL). */
    public function hostHeader(): ?string
    {
        return trim((string) ($this->config['host_header'] ?? '')) ?: null;
    }

    /** host:port the HTTP requests connect to (the local tunnel end in tunnel mode). */
    public function endpoint(): string
    {
        $url = $this->baseUrl();
        $scheme = Str::lower((string) parse_url($url, PHP_URL_SCHEME));

        return parse_url($url, PHP_URL_HOST) . ':' . (parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));
    }

    public static function fromConfig(): self
    {
        return new self((array) config('pcfix.akaunting'));
    }

    /** API root without a trailing "/api" (AKAUNTING_BASE_URL may be given either way). */
    public function baseUrl(): string
    {
        $url = rtrim((string) ($this->config['base_url'] ?? ''), '/');

        return Str::endsWith(Str::lower($url), '/api') ? substr($url, 0, -4) : $url;
    }

    /** @return string[] problems with the connection settings; empty when usable */
    public function configurationErrors(): array
    {
        $c = $this->config;
        $errors = [];

        if (! ($c['enabled'] ?? false)) {
            $errors[] = 'AKAUNTING_ENABLED is not true.';
        }

        $url = $this->baseUrl();
        $scheme = Str::lower((string) parse_url($url, PHP_URL_SCHEME));
        $host = Str::lower((string) parse_url($url, PHP_URL_HOST));

        if ($url === '') {
            $errors[] = 'AKAUNTING_BASE_URL is not set.';
        } elseif (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array($scheme, ['https', 'http'], true)) {
            $errors[] = 'AKAUNTING_BASE_URL is not a valid URL.';
        } elseif (parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_QUERY) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null) {
            $errors[] = 'AKAUNTING_BASE_URL must not contain credentials, a query string or a fragment (the API Key and API Token are sent only in the Authorization header).';
        } elseif ($this->viaTunnel() && ! in_array($host, self::TUNNEL_HOSTS, true)) {
            $errors[] = 'AKAUNTING_SSH_TUNNEL is true, so AKAUNTING_BASE_URL must point at the local end of the SSH tunnel (http://host.docker.internal:18080/api from the app container, or http://127.0.0.1:18080/api on the host itself), never at the Akaunting server directly.';
        } elseif ($this->viaTunnel() && in_array($host, self::LOOPBACK, true) && $this->inContainer()) {
            // The shared contract's http://127.0.0.1:18080/api is the EC2 host's view of the tunnel.
            $errors[] = 'AKAUNTING_BASE_URL points at ' . $host . ', but billing runs inside a Docker container, where that address is the container itself, not the EC2 host running the SSH tunnel. Use http://host.docker.internal:18080/api (the same tunnel listener, reached through the Docker gateway).';
        } elseif ($scheme !== 'https' && ! in_array($host, $this->viaTunnel() ? self::TUNNEL_HOSTS : self::LOOPBACK, true)) {
            $errors[] = 'AKAUNTING_BASE_URL must use https://, or http:// to the local end of the SSH tunnel with AKAUNTING_SSH_TUNNEL=true (Basic credentials are never sent over plain HTTP across a network; http is otherwise only allowed for a localhost test instance).';
        }

        $hostHeader = trim((string) ($c['host_header'] ?? ''));

        if ($hostHeader !== '' && ! preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?|\[[0-9A-Fa-f:.]+\])(?::\d{1,5})?$/D', $hostHeader)) {
            $errors[] = 'AKAUNTING_HOST_HEADER must be a bare host name or IP, optionally with :port (e.g. 52.63.128.244), without scheme, path or spaces.';
        } elseif ($hostHeader === '' && $this->viaTunnel()) {
            $errors[] = 'AKAUNTING_HOST_HEADER must be set with the SSH tunnel (agreed value: 52.63.128.244). Akaunting rejects the tunnel address "' . $this->endpoint() . '" as an untrusted host.';
        }

        if (blank($c['username'] ?? null) || blank($c['password'] ?? null)) {
            $errors[] = 'AKAUNTING_API_KEY and AKAUNTING_API_TOKEN must be set (older names: AKAUNTING_USERNAME and AKAUNTING_PASSWORD).';
        } elseif (str_contains((string) $c['username'], ':')) {
            // RFC 7617: the Basic auth user-id ends at the first colon (the password may contain colons).
            $errors[] = 'AKAUNTING_API_KEY (the integration user\'s email) must not contain ":".';
        }

        if (! ctype_digit((string) ($c['company_id'] ?? '')) || (int) $c['company_id'] < 1) {
            $errors[] = 'AKAUNTING_COMPANY_ID must be the numeric Akaunting company id.';
        }

        return $errors;
    }

    public function assertConfigured(): void
    {
        if ($errors = $this->configurationErrors()) {
            throw AkauntingException::config(implode(' ', $errors));
        }
    }

    /** @param string|null $search extra search terms, appended to the mandatory scope */
    public function get(string $path, array $query = [], ?string $search = null): array
    {
        return $this->send('GET', $path, $query, null, $search);
    }

    public function post(string $path, array $body): array
    {
        return $this->send('POST', $path, [], $body);
    }

    public function put(string $path, array $body): array
    {
        return $this->send('PUT', $path, [], $body);
    }

    /** GET a resource that may not exist: null instead of a not-found exception. */
    public function find(string $path): ?array
    {
        try {
            return $this->get($path)['data'] ?? null;
        } catch (AkauntingException $e) {
            if ($e->isNotFound()) {
                return null;
            }

            throw $e;
        }
    }

    /** All rows of a list endpoint (follows pagination, bounded). */
    public function all(string $path, ?string $search = null, int $maxPages = 20): array
    {
        $rows = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $res = $this->get($path, ['limit' => 100, 'page' => $page], $search);
            $rows = array_merge($rows, (array) ($res['data'] ?? []));

            if ($page >= (int) ($res['meta']['last_page'] ?? 1)) {
                break;
            }
        }

        return $rows;
    }

    /** Quote a value for Akaunting's search string syntax. */
    public static function term(string $field, string $value): string
    {
        return $field . ':"' . str_replace('"', '', $value) . '"';
    }

    private function scopeFor(string $path): ?string
    {
        return self::SCOPES[Str::before(ltrim($path, '/'), '/')] ?? null;
    }

    private function send(string $method, string $path, array $query = [], ?array $body = null, ?string $search = null): array
    {
        $this->assertConfigured();

        $c = $this->config;
        $path = ltrim($path, '/');

        if ($scope = $this->scopeFor($path)) {
            $query['search'] = trim($scope . ' ' . (string) $search);
        } elseif ($search) {
            $query['search'] = $search;
        }

        $url = $this->baseUrl() . '/api/' . $path;
        $label = $method . ' /api/' . $path;

        $headers = [
            'X-Company' => (string) $c['company_id'],
            'Accept' => 'application/json',
        ];

        if ($host = $this->hostHeader()) {
            // Connect to the tunnel end, but present Akaunting's own (trusted) host name.
            $headers['Host'] = $host;
        }

        $request = Http::withBasicAuth((string) $c['username'], (string) $c['password'])
            ->withHeaders($headers)
            ->withOptions(['allow_redirects' => false, 'verify' => true])
            ->connectTimeout(min(10, max(1, (int) ($c['timeout'] ?? 30))))
            ->timeout(max(1, (int) ($c['timeout'] ?? 30)));

        $withQuery = $query ? $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $url;

        try {
            $response = match ($method) {
                'GET' => $request->get($withQuery),
                'POST' => $request->asJson()->post($withQuery, $body ?? []),
                'PUT' => $request->asJson()->put($withQuery, $body ?? []),
            };
        } catch (ConnectionException $e) {
            // No connection is kept between requests: every call opens a new one, so
            // once the tunnel is back the next attempt (outbox back-off) just works.
            throw $this->connectionFailure($label, $e);
        }

        return $this->handle($label, $response);
    }

    /**
     * Transport failures, all retryable. In tunnel mode they are told apart by
     * cURL error number:
     *  - 7 refused: nothing listens on the local tunnel end, so the tunnel is down
     *  - 52/55/56 no response: ssh accepted the connection but could not reach
     *    Akaunting behind it, or the tunnel dropped during the request (a write may
     *    have been applied; the lookup before create adopts it on retry)
     *  - 28 timeout, 6 name not resolved
     */
    private function connectionFailure(string $label, ConnectionException $e): AkauntingException
    {
        $code = preg_match('/cURL error (\d+)/', $e->getMessage(), $m) ? (int) $m[1] : 0;
        $endpoint = $this->endpoint();
        $tunnel = $this->viaTunnel();
        $timeout = max(1, (int) ($this->config['timeout'] ?? 30));

        [$kind, $text] = match (true) {
            $code === 28 => [AkauntingException::KIND_TIMEOUT, "connection timed out (limit {$timeout}s)" . ($tunnel ? '; the SSH tunnel may be stalled or Akaunting is slow' : '')],
            $code === 7 && $tunnel => [AkauntingException::KIND_TUNNEL_UNAVAILABLE, "SSH tunnel unavailable: nothing accepted the connection at {$endpoint}; check the akaunting-tunnel service on the billing host"],
            $code === 6 && $tunnel => [AkauntingException::KIND_TUNNEL_UNAVAILABLE, 'SSH tunnel unavailable: cannot resolve ' . parse_url($this->baseUrl(), PHP_URL_HOST) . '; the app service needs extra_hosts "host.docker.internal:host-gateway"'],
            in_array($code, [52, 55, 56], true) && $tunnel => [AkauntingException::KIND_API_UNAVAILABLE, "Akaunting API unavailable through the SSH tunnel: {$endpoint} accepted the connection but no HTTP response came back (Akaunting is down behind the tunnel, or the tunnel dropped mid-request)"],
            in_array($code, [52, 55, 56], true) => [AkauntingException::KIND_API_UNAVAILABLE, "Akaunting API unavailable: the connection to {$endpoint} closed without an HTTP response"],
            default => [AkauntingException::KIND_API_UNAVAILABLE, "connection to {$endpoint} failed"],
        };

        // The cURL message names the URL only; credentials travel in a header and are redacted anyway.
        $text = "{$label}: {$text} (" . Str::limit($this->redact($e->getMessage()), 200) . ')';

        return new AkauntingException($text, true, null, [], null, [], $kind);
    }

    /** Remove the API Key, API Token and their Basic encoding from text that may be stored or logged. */
    private function redact(string $text): string
    {
        $key = (string) ($this->config['username'] ?? '');
        $token = (string) ($this->config['password'] ?? '');
        $secrets = array_filter([$key !== '' && $token !== '' ? base64_encode($key . ':' . $token) : '', $token, $key], fn ($s) => strlen($s) >= 4);

        return $secrets ? str_replace($secrets, '[redacted]', $text) : $text;
    }

    private function handle(string $label, Response $response): array
    {
        $status = $response->status();

        if ($response->successful()) {
            return $status === 204 ? [] : (array) ($response->json() ?? []);
        }

        $json = (array) ($response->json() ?? []);
        $message = (string) ($json['message'] ?? '');
        $errors = (array) ($json['errors'] ?? []);

        if ($message === '') {
            $message = Str::limit(trim(strip_tags((string) $response->body())), 200) ?: 'no response body';
        }

        $detail = collect($errors)->map(fn ($m, $f) => $f . ': ' . implode(' ', (array) $m))->take(5)->implode('; ');
        $text = $this->redact("{$label} -> HTTP {$status}: " . Str::limit($message, 300) . ($detail !== '' ? " [{$detail}]" : ''));

        // Laravel's trusted-hosts check: Akaunting refuses the Host header (configuration, not transient).
        $untrustedHost = (bool) preg_match('/Untrusted Host|Bad hostname|Invalid Host/i', $message);

        $retryable = match (true) {
            $untrustedHost => false,
            $response->redirect() => false,
            in_array($status, [401, 403], true) => false,
            in_array($status, [408, 429], true) => true,
            $status >= 500 => ! str_contains($message, 'No query results'),
            default => false, // 4xx validation / not found
        };

        $kind = match (true) {
            $status === 401 => AkauntingException::KIND_AUTH_FAILED,
            $status === 403 => AkauntingException::KIND_FORBIDDEN,
            in_array($status, [502, 503, 504], true) => AkauntingException::KIND_API_UNAVAILABLE,
            default => null,
        };

        if ($untrustedHost) {
            $text .= ' (Akaunting does not trust the Host header ' . ($this->hostHeader() ?? $this->endpoint()) . ': set AKAUNTING_HOST_HEADER to the host Akaunting trusts, agreed 52.63.128.244)';
        } elseif ($response->redirect()) {
            $text .= ' (redirect not followed: check AKAUNTING_BASE_URL)';
        } elseif ($status === 401) {
            $text .= ' (Akaunting rejected the credentials: check AKAUNTING_API_KEY / AKAUNTING_API_TOKEN, or the older AKAUNTING_USERNAME / AKAUNTING_PASSWORD)';
        } elseif ($status === 403) {
            $text .= ' (the API user lacks a permission, e.g. read-api, or AKAUNTING_COMPANY_ID is not one of its companies)';
        } elseif ($kind === AkauntingException::KIND_API_UNAVAILABLE) {
            $text .= ' (Akaunting API unavailable; retried automatically)';
        }

        throw new AkauntingException($text, $retryable, $status, $errors, null, [], $kind);
    }
}
