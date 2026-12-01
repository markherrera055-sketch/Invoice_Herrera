<?php

namespace Tests\Unit\PCFix;

use App\Services\Ops\Odoo\OdooException;
use App\Services\Ops\Odoo\OdooXmlRpcClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OdooXmlRpcClientTest extends TestCase
{
    private array $settings = [
        'url' => 'https://odoo.example.test',
        'database' => 'freshbite_pos',
        'username' => 'freshbite@pos.local',
        'api_key' => 'test-only-key',
        'ssh_tunnel' => false,
        'timeout' => 3,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_authentication_and_nested_fields_are_decoded(): void
    {
        $fields = '<struct><member><name>company_id</name><value><struct>'
            . '<member><name>type</name><value><string>many2one</string></value></member>'
            . '<member><name>relation</name><value><string>res.company</string></value></member>'
            . '</struct></value></member></struct>';

        Http::fake(function ($request) use ($fields) {
            $document = new \DOMDocument();
            $document->loadXML($request->body(), LIBXML_NONET);
            $method = $document->getElementsByTagName('methodName')->item(0)->textContent;
            $value = match ($method) {
                'version' => '<struct><member><name>server_version</name><value><string>18.0+e</string></value></member></struct>',
                'authenticate' => '<int>7</int>',
                'execute_kw' => $fields,
            };

            return Http::response($this->response($value), 200, ['Content-Type' => 'text/xml']);
        });

        $client = new OdooXmlRpcClient($this->settings);
        $version = $client->connect();
        $metadata = $client->executeKw('pos.order', 'fields_get');

        $this->assertSame('18.0+e', $version['server_version']);
        $this->assertSame('many2one', $metadata['company_id']['type']);
        $this->assertSame('res.company', $metadata['company_id']['relation']);
        Http::assertSentCount(3);
    }

    public function test_transient_http_failure_is_retried_before_authentication(): void
    {
        $versionAttempts = 0;
        Http::fake(function ($request) use (&$versionAttempts) {
            $document = new \DOMDocument();
            $document->loadXML($request->body(), LIBXML_NONET);
            $method = $document->getElementsByTagName('methodName')->item(0)->textContent;

            if ($method === 'version' && ++$versionAttempts === 1) {
                return Http::response('temporarily unavailable', 503);
            }

            $value = $method === 'version'
                ? '<struct><member><name>server_version</name><value><string>18.0+e</string></value></member></struct>'
                : '<int>7</int>';

            return Http::response($this->response($value), 200, ['Content-Type' => 'text/xml']);
        });

        (new OdooXmlRpcClient($this->settings))->connect();

        $this->assertSame(2, $versionAttempts);
        Http::assertSentCount(3);
    }

    public function test_public_plain_http_is_refused_before_sending_credentials(): void
    {
        $settings = array_replace($this->settings, [
            'url' => 'http://13.54.198.229:8069',
            'ssh_tunnel' => false,
        ]);

        try {
            (new OdooXmlRpcClient($settings))->connect();
            $this->fail('Public plain HTTP must be rejected before credentials are sent.');
        } catch (OdooException $e) {
            $this->assertStringContainsString('Plain HTTP is blocked', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_private_docker_gateway_requires_explicit_ssh_tunnel_setting(): void
    {
        $settings = array_replace($this->settings, [
            'url' => 'http://172.18.0.1:18069',
            'ssh_tunnel' => true,
        ]);
        $this->assertSame([], (new OdooXmlRpcClient($settings))->configurationErrors());

        $settings['ssh_tunnel'] = false;
        $this->assertContains(
            'Plain HTTP is blocked for Odoo credentials. Use verified HTTPS or an SSH tunnel exposed only on a private host.',
            (new OdooXmlRpcClient($settings))->configurationErrors()
        );
    }

    private function response(string $value): string
    {
        return '<?xml version="1.0"?><methodResponse><params><param><value>'
            . $value
            . '</value></param></params></methodResponse>';
    }
}
