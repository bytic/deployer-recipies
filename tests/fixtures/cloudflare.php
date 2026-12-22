<?php

declare(strict_types=1);

namespace Deployer\Utility;

const DEPLOYER_VERSION = 'test';

// Keep Httpie's request construction intact and intercept only the cURL transport.
function curl_setopt(\CurlHandle $handle, int $option, mixed $value): bool
{
    $GLOBALS['cloudflareOptions'][$option] = $value;
    return true;
}

function curl_exec(\CurlHandle $handle): string
{
    $GLOBALS['cloudflareRequests'][] = [\curl_getinfo($handle, CURLINFO_EFFECTIVE_URL), $GLOBALS['cloudflareOptions']];
    $GLOBALS['cloudflareOptions'] = [];

    return array_shift($GLOBALS['cloudflareResponses']);
}

function curl_getinfo(\CurlHandle $handle): array
{
    return ['http_code' => 200];
}
