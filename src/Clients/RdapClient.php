<?php
namespace WhoisDig\Clients;

use WhoisDig\Utils\CircuitBreaker;
use WhoisDig\Utils\Metrics;
use WhoisDig\Utils\TargetValidator;

class RdapClient
{
    private $circuitBreaker;

    public function __construct(CircuitBreaker $cb)
    {
        $this->circuitBreaker = $cb;
    }

    public function query($domain, $rdapServer = null)
    {
        // Default fallback: rdap.org (last resort only)
        if (!$rdapServer) {
            $rdapServer = 'https://rdap.org/';
        }

        // Protocol safety: RDAP client must ONLY receive HTTP(S) URLs
        if (strpos($rdapServer, 'http://') !== 0 && strpos($rdapServer, 'https://') !== 0) {
            throw new \Exception("RdapClient received non-HTTP value: $rdapServer");
        }

        // If it's the raw rdap.org, we trust it, else check circuit breaker
        $host = parse_url($rdapServer, PHP_URL_HOST);
        if (!$host) {
            throw new \Exception("RdapClient received a URL without a host.");
        }

        // SSRF guard: RDAP base URLs can come from WHOIS referral lines, so never
        // let them point at private, loopback or link-local addresses.
        if (empty(TargetValidator::resolvePublicIps($host))) {
            throw new \Exception("RDAP server $host does not resolve to a public address.");
        }

        if (!$this->circuitBreaker->isAvailable($host)) {
            throw new \Exception("RDAP server $host is temporarily blacklisted.");
        }

        $base = rtrim($rdapServer, '/');
        
        $isIP = filter_var($domain, FILTER_VALIDATE_IP);
        $entityType = $isIP ? 'ip' : 'domain';
        
        // BUG-5 FIX: Use regex to strip any existing entity type segment, then append the correct one.
        // This prevents double /domain or /ip when base URL has an unexpected structure.
        $base = preg_replace('#/(domain|ip)$#', '', $base);
        // $domain is already validated (hostname or IP literal), so it is safe in a path.
        $url = $base . '/' . $entityType . '/' . $domain;
        
        $start = microtime(true);
        $ch = curl_init($url);
        
        // Headers needed by some RDAP servers
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/rdap+json',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
        ]);
        
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3); // Fast timeout for quick fallback
        // Only HTTP(S), including on redirects
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'http,https');
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS_STR, 'http,https');
        } else {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        $duration = round((microtime(true) - $start) * 1000);

        if ($httpCode >= 200 && $httpCode < 300) {
            $this->circuitBreaker->recordSuccess($host);
            Metrics::record('rdap_success', $url, $duration);
            $decoded = json_decode($response, true);
            if (!is_array($decoded)) {
                throw new \Exception("RDAP Error: invalid JSON from $host");
            }
            return $decoded;
        }

        if ($httpCode === 404) {
            $this->circuitBreaker->recordSuccess($host); // Server is fine, just unregistered domain
            Metrics::record('rdap_not_found', $url, $duration);
            return ['errorCode' => 404, 'title' => 'Not Found', 'events' => []];
        }

        $this->circuitBreaker->recordFailure($host);
        Metrics::record('rdap_failure', "URL: $url | Code: $httpCode | Err: $error", $duration);
        throw new \Exception("RDAP Error: HTTP $httpCode");
    }
}
