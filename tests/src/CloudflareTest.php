<?php

declare(strict_types=1);

namespace ByTIC\DeployerRecipies\Tests;

use Deployer\Host\Localhost;
use Deployer\Task\Context;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

class CloudflareTest extends AbstractDepCase
{
    protected function load(): void
    {
        require __DIR__ . '/../../common/cloudflare.php';
    }

    public function testMissingCredentialsFailBeforeMakingARequest(): void
    {
        $this->reset();
        $host = new Localhost('test');
        $this->deployer->config->set('cloudflare', []);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cloudflare: provide a service_key, api_token, or email + api_key.');

        $this->deployer->tasks->get('deploy:cloudflare')->run(new Context($host));
    }

    #[RunInSeparateProcess]
    public function testAuthenticatedZoneLookupAndPurge(): void
    {
        require __DIR__ . '/../fixtures/cloudflare.php';
        $GLOBALS['cloudflareResponses'] = [
            '{"success":true,"result":[{"id":"zone123"}]}',
            '{"success":true}',
        ];

        $this->reset();
        $host = new Localhost('test');
        $host->set('cloudflare', ['domain' => 'example.org', 'api_token' => 'test-token']);
        $this->deployer->tasks->get('deploy:cloudflare')->run(new Context($host));

        $requests = $GLOBALS['cloudflareRequests'];
        self::assertCount(2, $requests);
        foreach ($requests as [, $options]) {
            self::assertContains('Authorization: Bearer test-token', $options[CURLOPT_HTTPHEADER]);
        }

        $zones = 'https://api.cloudflare.com/client/v4/zones';
        self::assertSame($zones . '?name=example.org', $requests[0][0]);
        self::assertContains('Content-Type: application/json', $requests[0][1][CURLOPT_HTTPHEADER]);
        self::assertSame('GET', $requests[0][1][CURLOPT_CUSTOMREQUEST]);
        self::assertSame($zones . '/zone123/purge_cache', $requests[1][0]);
        self::assertSame('POST', $requests[1][1][CURLOPT_CUSTOMREQUEST]);
        self::assertJsonStringEqualsJsonString('{"purge_everything":true}', $requests[1][1][CURLOPT_POSTFIELDS]);
    }

    #[RunInSeparateProcess]
    #[TestWith(['domains', ['example.org', 'example.com', 'example.org']])]
    #[TestWith(['domain', 'example.org, example.com, EXAMPLE.ORG'])]
    #[TestWith(['domains', 'example.org,example.com'])]
    #[TestWith(['domain', ['example.org', ' example.com ']])]
    public function testPurgesEachDistinctDomainOnce(string $key, string|array $domains): void
    {
        require __DIR__ . '/../fixtures/cloudflare.php';
        $GLOBALS['cloudflareResponses'] = [
            '{"success":true,"result":[{"id":"first"}]}',
            '{"success":true}',
            '{"success":true,"result":[{"id":"second"}]}',
            '{"success":true}',
        ];

        $this->reset();
        $host = new Localhost('test');
        $host->set('cloudflare', [
            'api_token' => 'test-token',
            $key => $domains,
        ]);
        $this->deployer->tasks->get('deploy:cloudflare')->run(new Context($host));

        $zones = 'https://api.cloudflare.com/client/v4/zones';
        self::assertSame([
            $zones . '?name=example.org',
            $zones . '/first/purge_cache',
            $zones . '?name=example.com',
            $zones . '/second/purge_cache',
        ], array_column($GLOBALS['cloudflareRequests'], 0));
        foreach ($GLOBALS['cloudflareRequests'] as [, $options]) {
            self::assertContains('Authorization: Bearer test-token', $options[CURLOPT_HTTPHEADER]);
        }
    }

    #[RunInSeparateProcess]
    public function testRejectsInvalidListBeforePurging(): void
    {
        require __DIR__ . '/../fixtures/cloudflare.php';
        $this->reset();
        $host = new Localhost('test');
        $host->set('cloudflare', ['api_token' => 'test-token', 'domains' => ['example.org', ' ']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('each domain must be a non-empty string');
        $this->deployer->tasks->get('deploy:cloudflare')->run(new Context($host));
    }
}
