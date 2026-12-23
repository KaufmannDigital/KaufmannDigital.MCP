<?php

declare(strict_types=1);

namespace KaufmannDigital\MCP\Utility;

use Neos\Flow\Annotations as Flow;

/**
 * Downloads remote files for upload_asset in a restricted way:
 *
 * - only the configured URL schemes (default: http, https) are accepted, so stream wrappers like
 *   file://, resource://, php:// or phar:// can never be used to read local data
 * - the host is resolved up front and requests to loopback, private, link-local, CGNAT, multicast and
 *   other reserved addresses are rejected (unless allowPrivateNetworks is enabled)
 * - the connection is pinned to the verified IP address (Host header + TLS peer name are kept), so a
 *   second DNS lookup cannot switch to an internal address (DNS rebinding)
 * - redirects are followed manually, every hop is validated again
 * - the response size is limited
 *
 * @Flow\Scope("singleton")
 */
class UrlImportGuard
{
    protected const DEFAULTS = [
        'allowedSchemes' => ['http', 'https'],
        'allowPrivateNetworks' => false,
        'maxRedirects' => 5,
        'maxFileSize' => 104857600,
        'timeout' => 30,
    ];

    /**
     * IPv4 ranges which must not be reached from the server (CIDR notation).
     */
    protected const BLOCKED_IPV4_RANGES = [
        '0.0.0.0/8',        // "this" network
        '10.0.0.0/8',       // private
        '100.64.0.0/10',    // carrier-grade NAT
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local, incl. cloud metadata endpoints
        '172.16.0.0/12',    // private
        '192.0.0.0/24',     // IETF protocol assignments
        '192.0.2.0/24',     // documentation
        '192.88.99.0/24',   // 6to4 relay anycast
        '192.168.0.0/16',   // private
        '198.18.0.0/15',    // benchmarking
        '198.51.100.0/24',  // documentation
        '203.0.113.0/24',   // documentation
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved, incl. broadcast
    ];

    /**
     * IPv6 ranges which must not be reached from the server (CIDR notation).
     */
    protected const BLOCKED_IPV6_RANGES = [
        '::/128',           // unspecified
        '::1/128',          // loopback
        '100::/64',         // discard
        '2001:db8::/32',    // documentation
        'fc00::/7',         // unique local
        'fe80::/10',        // link-local
        'fec0::/10',        // site-local (deprecated)
        'ff00::/8',         // multicast
    ];

    /**
     * IPv6 ranges embedding an IPv4 address in their last 32 bits; the embedded address is checked as IPv4.
     */
    protected const IPV4_EMBEDDING_IPV6_RANGES = [
        '::ffff:0:0/96',    // IPv4-mapped
        '::/96',            // IPv4-compatible (deprecated)
        '64:ff9b::/96',     // NAT64
    ];

    /**
     * @Flow\InjectConfiguration(path="urlImport")
     * @var array<string, mixed>|null
     */
    protected $configuration;

    /**
     * Downloads $url to $targetPathAndFilename.
     *
     * @return array{finalUrl: string, contentType: string|null, size: int}
     * @throws \InvalidArgumentException if the URL (or a redirect target) is not allowed or the download fails
     */
    public function download(string $url, string $targetPathAndFilename): array
    {
        $maxRedirects = max(0, (int)$this->getSetting('maxRedirects'));
        $currentUrl = $url;

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $target = $this->assertUrlAllowed($currentUrl);
            [$stream, $statusCode, $headers] = $this->openStream($target);

            try {
                if ($statusCode >= 300 && $statusCode < 400) {
                    $location = $headers['location'] ?? null;
                    if ($location === null || $location === '') {
                        throw new \InvalidArgumentException(sprintf('Redirect (HTTP %d) without Location header from %s', $statusCode, $currentUrl), 1766490001);
                    }
                    $currentUrl = $this->resolveLocation($currentUrl, $location);
                    continue;
                }
                if ($statusCode < 200 || $statusCode >= 300) {
                    throw new \InvalidArgumentException(sprintf('Download failed with HTTP status %d: %s', $statusCode, $currentUrl), 1766490002);
                }

                $size = $this->copyLimited($stream, $targetPathAndFilename, $headers);
                $contentType = isset($headers['content-type']) ? trim(explode(';', $headers['content-type'])[0]) : null;

                return ['finalUrl' => $currentUrl, 'contentType' => $contentType ?: null, 'size' => $size];
            } finally {
                fclose($stream);
            }
        }

        throw new \InvalidArgumentException(sprintf('Too many redirects (more than %d) for %s', $maxRedirects, $url), 1766490003);
    }

    /**
     * Validates scheme and host of $url and resolves the host to an address that may be contacted.
     *
     * @return array{scheme: string, host: string, port: int, path: string, ip: string}
     * @throws \InvalidArgumentException if the URL is not allowed
     */
    public function assertUrlAllowed(string $url): array
    {
        $scheme = preg_match('#^([a-z][a-z0-9+.\-]*):#i', $url, $matches) === 1 ? strtolower($matches[1]) : '';
        $allowedSchemes = array_map('strtolower', (array)$this->getSetting('allowedSchemes'));
        if (!in_array($scheme, $allowedSchemes, true) || !in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException(sprintf(
                'URL scheme "%s" is not allowed. Allowed schemes: %s. Local files can only be imported by absolute path from the configured localImportBasePath.',
                $scheme,
                implode(', ', array_intersect($allowedSchemes, ['http', 'https']))
            ), 1766490005);
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new \InvalidArgumentException('Invalid URL: ' . $url, 1766490004);
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        $ips = $this->resolveHost($host);
        if ($ips === []) {
            throw new \InvalidArgumentException('Host could not be resolved: ' . $host, 1766490006);
        }

        if (!$this->getSetting('allowPrivateNetworks')) {
            foreach ($ips as $ip) {
                if ($this->isBlockedIp($ip)) {
                    throw new \InvalidArgumentException(sprintf(
                        'URL host "%s" resolves to an internal or reserved address (%s). Imports from internal networks are disabled (setting KaufmannDigital.MCP.urlImport.allowPrivateNetworks).',
                        $host,
                        $ip
                    ), 1766490007);
                }
            }
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'path' => $path, 'ip' => $ips[0]];
    }

    /**
     * Whether $ip lies in a loopback, private, link-local or otherwise reserved range.
     * Unparseable input is treated as blocked.
     */
    public function isBlockedIp(string $ip): bool
    {
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return true;
        }

        if (strlen($binary) === 4) {
            return $this->matchesAnyRange($binary, self::BLOCKED_IPV4_RANGES);
        }

        foreach (self::IPV4_EMBEDDING_IPV6_RANGES as $range) {
            if ($this->matchesRange($binary, $range)) {
                return $this->matchesAnyRange(substr($binary, 12, 4), self::BLOCKED_IPV4_RANGES);
            }
        }

        return $this->matchesAnyRange($binary, self::BLOCKED_IPV6_RANGES);
    }

    /**
     * @return string[] all IPv4 and IPv6 addresses of $host (or $host itself if it is an IP literal)
     */
    protected function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip'])) {
                    $ips[] = $record['ip'];
                } elseif (isset($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }
        if ($ips === []) {
            // Fallback for hosts only resolvable via /etc/hosts or the system resolver
            $ips = @gethostbynamel($host) ?: [];
        }

        return array_values(array_unique($ips));
    }

    /**
     * Opens an HTTP(S) stream to the verified IP address, without following redirects.
     *
     * @param array{scheme: string, host: string, port: int, path: string, ip: string} $target
     * @return array{0: resource, 1: int, 2: array<string, string>} stream, status code, lower-cased response headers
     */
    protected function openStream(array $target)
    {
        $ipHost = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
        $defaultPort = $target['scheme'] === 'https' ? 443 : 80;
        $hostHeader = $target['host'] . ($target['port'] !== $defaultPort ? ':' . $target['port'] : '');
        $requestUrl = $target['scheme'] . '://' . $ipHost . ':' . $target['port'] . $target['path'];

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "Host: {$hostHeader}\r\nUser-Agent: KaufmannDigital.MCP\r\nAccept: */*\r\n",
                'follow_location' => 0,
                'max_redirects' => 1,
                'ignore_errors' => true,
                'timeout' => (float)$this->getSetting('timeout'),
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                // Verify the certificate against the requested host name, not the pinned IP
                'peer_name' => $target['host'],
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $http_response_header = [];
        $stream = @fopen($requestUrl, 'rb', false, $context);
        if ($stream === false) {
            $error = error_get_last()['message'] ?? 'unknown error';
            throw new \InvalidArgumentException(sprintf('Could not download %s://%s%s: %s', $target['scheme'], $hostHeader, $target['path'], $error), 1766490008);
        }

        $metaData = stream_get_meta_data($stream);
        $rawHeaders = $metaData['wrapper_data'] ?? $http_response_header;
        [$statusCode, $headers] = $this->parseResponseHeaders(is_array($rawHeaders) ? $rawHeaders : []);

        return [$stream, $statusCode, $headers];
    }

    /**
     * @param string[] $rawHeaders
     * @return array{0: int, 1: array<string, string>}
     */
    protected function parseResponseHeaders(array $rawHeaders): array
    {
        $statusCode = 0;
        $headers = [];
        foreach ($rawHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $matches) === 1) {
                // A new status line starts a new header block (e.g. after "100 Continue")
                $statusCode = (int)$matches[1];
                $headers = [];
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
            }
        }
        return [$statusCode, $headers];
    }

    /**
     * @param resource $stream
     * @param array<string, string> $headers
     */
    protected function copyLimited($stream, string $targetPathAndFilename, array $headers): int
    {
        $maxFileSize = (int)$this->getSetting('maxFileSize');
        if ($maxFileSize > 0 && isset($headers['content-length']) && (int)$headers['content-length'] > $maxFileSize) {
            throw new \InvalidArgumentException(sprintf('File is too large (%d bytes, maximum %d bytes)', (int)$headers['content-length'], $maxFileSize), 1766490009);
        }

        $target = @fopen($targetPathAndFilename, 'wb');
        if ($target === false) {
            throw new \InvalidArgumentException('Could not write temporary file: ' . $targetPathAndFilename, 1766490010);
        }

        $size = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new \InvalidArgumentException('Reading the download failed', 1766490011);
                }
                $size += strlen($chunk);
                if ($maxFileSize > 0 && $size > $maxFileSize) {
                    throw new \InvalidArgumentException(sprintf('File is too large (more than %d bytes)', $maxFileSize), 1766490012);
                }
                fwrite($target, $chunk);
            }
        } catch (\Throwable $e) {
            fclose($target);
            @unlink($targetPathAndFilename);
            throw $e;
        }
        fclose($target);

        return $size;
    }

    /**
     * Resolves a (possibly relative) Location header against the URL of the redirecting response.
     */
    protected function resolveLocation(string $baseUrl, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $location) === 1) {
            return $location;
        }

        $base = parse_url($baseUrl);
        $scheme = $base['scheme'] ?? 'https';
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }

        $authority = $scheme . '://' . ($base['host'] ?? '') . (isset($base['port']) ? ':' . $base['port'] : '');
        if (str_starts_with($location, '/')) {
            return $authority . $location;
        }

        $basePath = $base['path'] ?? '/';
        $directory = substr($basePath, 0, (int)strrpos($basePath, '/') + 1) ?: '/';
        return $authority . $directory . $location;
    }

    protected function getSetting(string $name): mixed
    {
        $configuration = is_array($this->configuration) ? $this->configuration : [];
        return $configuration[$name] ?? self::DEFAULTS[$name];
    }

    /**
     * @param string[] $ranges
     */
    protected function matchesAnyRange(string $binaryIp, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if ($this->matchesRange($binaryIp, $range)) {
                return true;
            }
        }
        return false;
    }

    protected function matchesRange(string $binaryIp, string $cidr): bool
    {
        [$subnet, $prefixLength] = explode('/', $cidr, 2);
        $binarySubnet = inet_pton($subnet);
        if ($binarySubnet === false || strlen($binarySubnet) !== strlen($binaryIp)) {
            return false;
        }

        $prefixLength = (int)$prefixLength;
        $fullBytes = intdiv($prefixLength, 8);
        $remainingBits = $prefixLength % 8;

        if (strncmp($binaryIp, $binarySubnet, $fullBytes) !== 0) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }

        $mask = 0xff & (0xff << (8 - $remainingBits));
        return (ord($binaryIp[$fullBytes]) & $mask) === (ord($binarySubnet[$fullBytes]) & $mask);
    }
}
