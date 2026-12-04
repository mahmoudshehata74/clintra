<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;
use RuntimeException;

final class TrustApiProxies extends TrustProxies
{
    protected function proxies(): array
    {
        $proxies = config('deployment.trusted_proxies', []);
        foreach ($proxies as $proxy) {
            $parts = explode('/', $proxy, 2);
            $maximum = str_contains($parts[0], ':') ? 128 : 32;
            if (! filter_var($parts[0], FILTER_VALIDATE_IP) || (isset($parts[1]) && (! ctype_digit($parts[1]) || (int) $parts[1] > $maximum))) {
                throw new RuntimeException('Trusted proxies must be explicit IP addresses or CIDRs.');
            }
        }

        return $proxies;
    }
}
