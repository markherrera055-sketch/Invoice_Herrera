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
 * Security: HTTPS only (plain http is accepted for a localhost test instance
 * only), certificate verification on, redirects not followed (credentials are
 * never replayed elsewhere), credentials never put in exceptions or logs.
 */
class AkauntingClient
{
    private const SCOPES = [
        'contacts' => 'type:customer',
        'documents' => 'type:invoice',
    ];

    public function __construct(private array $config) {}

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
        } elseif ($scheme !== 'https' && ! in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            $errors[] = 'AKAUNTING_BASE_URL must use https:// (Basic credentials are never sent over plain HTTP; http is only allowed for a localhost test instance).';
        }

        if (blank($c['username'] ?? null) || blank($c['password'] ?? null)) {
            $errors[] = 'AKAUNTING_USERNAME and AKAUNTING_PASSWORD must be set.';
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

        $request = Http::withBasicAuth((string) $c['username'], (string) $c['password'])
            ->withHeaders([
                'X-Company' => (string) $c['company_id'],
                'Accept' => 'application/json',
            ])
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
            // Guzzle messages contain the URL only (credentials travel in a header).
            throw new AkauntingException("{$label}: connection failed or timed out (" . Str::limit($e->getMessage(), 200) . ')', true);
        }

        return $this->handle($label, $response);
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
        $text = "{$label} -> HTTP {$status}: " . Str::limit($message, 300) . ($detail !== '' ? " [{$detail}]" : '');

        $retryable = match (true) {
            $response->redirect() => false,
            in_array($status, [401, 403], true) => false,
            in_array($status, [408, 429], true) => true,
            $status >= 500 => ! str_contains($message, 'No query results'),
            default => false, // 4xx validation / not found
        };

        if ($response->redirect()) {
            $text .= ' (redirect not followed: check AKAUNTING_BASE_URL)';
        } elseif ($status === 401) {
            $text .= ' (check AKAUNTING_USERNAME / AKAUNTING_PASSWORD)';
        } elseif ($status === 403) {
            $text .= ' (the API user lacks a permission, e.g. read-api, or AKAUNTING_COMPANY_ID is not one of its companies)';
        }

        throw new AkauntingException($text, $retryable, $status, $errors);
    }
}
