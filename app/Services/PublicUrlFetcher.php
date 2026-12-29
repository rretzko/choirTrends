<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Fetches a web page a user gave us, refusing anything that is not a public web address
 * (internal hosts, private networks, the Lambda runtime, cloud metadata, other ports).
 * Each request is pinned to the address that was checked, and every redirect is checked again.
 */
class PublicUrlFetcher
{
    private const MAX_REDIRECTS = 3;

    private const TIMEOUT_SECONDS = 30;

    /** @var array<string, int> */
    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    /**
     * @throws RuntimeException when the address is not allowed or cannot be reached
     */
    public function get(string $url): Response
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $port, $ip] = $this->checkedTarget($url);

            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]],
                ])
                ->get($url);

            if (! $response->redirect()) {
                return $response;
            }

            $location = $response->header('Location');

            if ($location === '') {
                return $response;
            }

            $url = $this->absoluteUrl($location, $url);
        }

        throw new RuntimeException('Too many redirects.');
    }

    /**
     * @return array{0: string, 1: int, 2: string} host, port and the public IP address to connect to
     */
    public function checkedTarget(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (! isset(self::DEFAULT_PORTS[$scheme]) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Only public http and https web addresses can be read.');
        }

        $port = (int) ($parts['port'] ?? self::DEFAULT_PORTS[$scheme]);

        if ($port !== self::DEFAULT_PORTS[$scheme]) {
            throw new RuntimeException('Only public http and https web addresses can be read.');
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolveHost($host);

        if ($addresses === []) {
            throw new RuntimeException("The web address {$host} could not be found.");
        }

        foreach ($addresses as $address) {
            if (! $this->isPublicAddress($address)) {
                throw new RuntimeException('Only public http and https web addresses can be read.');
            }
        }

        return [$host, $port, $addresses[0]];
    }

    /**
     * @return list<string> the IPv4 addresses the host name resolves to
     */
    public function resolveHost(string $host): array
    {
        $addresses = gethostbynamel($host);

        return $addresses === false ? [] : array_values($addresses);
    }

    public function isPublicAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        $long = ip2long($ip);

        /** Carrier-grade NAT (100.64.0.0/10) and benchmarking (198.18.0.0/15) are not covered by the PHP flags. */
        return ! ($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255'))
            && ! ($long >= ip2long('198.18.0.0') && $long <= ip2long('198.19.255.255'));
    }

    private function absoluteUrl(string $location, string $base): string
    {
        if (parse_url($location, PHP_URL_SCHEME) !== null) {
            return $location;
        }

        $baseParts = parse_url($base);
        $origin = ($baseParts['scheme'] ?? 'https').'://'.($baseParts['host'] ?? '');

        if (str_starts_with($location, '//')) {
            return ($baseParts['scheme'] ?? 'https').':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $path = $baseParts['path'] ?? '/';

        return $origin.substr($path, 0, (int) strrpos($path, '/') + 1).$location;
    }
}
