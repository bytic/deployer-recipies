<?php

declare(strict_types=1);

/* (c) David Jordan / CyberDuck <david@cyber-duck.co.uk>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Deployer;

use Deployer\Utility\Httpie;

/*
 * Cloudflare configuration array keys:
 *   - service_key (string)  — Cloudflare service key (X-Auth-User-Service-Key)
 *   - api_token   (string)  — Bearer token
 *   - email       (string)  — Account e-mail (used with api_key)
 *   - api_key     (string)  — Global API key (used with email)
 *   - domain      (string|string[]) — Comma-separated zone names or an array
 *   - domains     (string|string[]) — Same format, takes precedence over domain
 */
set('cloudflare', []);

desc('Clear Cloudflare cache');
task('deploy:cloudflare', static function (): void {
    $config = get('cloudflare', []);
    if (!is_array($config)) {
        throw new \UnexpectedValueException('Cloudflare configuration must be an array.');
    }

    $domains = $config['domains'] ?? $config['domain'] ?? [];
    $config = array_filter($config, static fn ($value) => is_string($value) && $value !== '');
    $authHeaders = match (true) {
        isset($config['service_key']) => ['X-Auth-User-Service-Key' => $config['service_key']],
        isset($config['api_token']) => ['Authorization' => 'Bearer ' . $config['api_token']],
        isset($config['email'], $config['api_key']) => [
            'X-Auth-Key' => $config['api_key'],
            'X-Auth-Email' => $config['email'],
        ],
        default => throw new \RuntimeException('Cloudflare: provide a service_key, api_token, or email + api_key.'),
    };

    if (is_string($domains)) {
        $domains = explode(',', $domains);
    }
    if (!is_array($domains) || $domains === []) {
        throw new \RuntimeException('Cloudflare: set a domain or a list of domains.');
    }
    foreach ($domains as $domain) {
        if (!is_string($domain) || trim($domain) === '') {
            throw new \RuntimeException('Cloudflare: each domain must be a non-empty string.');
        }
    }

    $zonesUrl = 'https://api.cloudflare.com/client/v4/zones';

    $send = static function (Httpie $request, string $operation) use ($authHeaders): array {
        foreach ($authHeaders as $name => $value) {
            $request->header($name, $value);
        }

        $response = $request->send();
        $status = $response->status();
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException("Cloudflare: $operation returned HTTP $status.");
        }

        $data = $response->json();
        if (!is_array($data) || ($data['success'] ?? false) !== true || !empty($data['errors'])) {
            throw new \RuntimeException("Cloudflare: $operation failed.");
        }

        return $data;
    };

    foreach (array_unique(array_map(static fn (string $name) => strtolower(trim($name)), $domains)) as $domain) {
        // Httpie sets CURLOPT_POSTFIELDS even on GET, which defaults to form encoding.
        $lookup = Httpie::get($zonesUrl)
            ->header('Content-Type', 'application/json')
            ->query(['name' => $domain]);
        $zones = $send($lookup, "zone lookup for $domain");
        $zoneId = $zones['result'][0]['id'] ?? null;
        if (!is_string($zoneId) || $zoneId === '') {
            throw new \RuntimeException('Cloudflare: no zone was found for domain "' . $domain . '".');
        }

        $send(
            Httpie::post($zonesUrl . '/' . rawurlencode($zoneId) . '/purge_cache')
                ->jsonBody(['purge_everything' => true]),
            "cache purge for $domain"
        );
    }
});
