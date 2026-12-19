<?php
// DigChecker - DNS record lookups (DNS-over-HTTPS first, native resolver fallback)

namespace WhoisDig\Resolvers;

use Exception;
use WhoisDig\Utils\TargetValidator;

class DigChecker
{
    public function lookup($target, $recordType = 'A')
    {
        // Underscores are allowed here so service records (_dmarc, _sip._tcp) can be queried.
        $parsed = TargetValidator::parse($target, true);

        if ($parsed === null) {
            return [
                'success' => false,
                'error' => 'Invalid input. Enter a domain name (example.com) or an IP address.',
                'domain' => is_string($target) ? mb_substr(trim($target), 0, 253) : ''
            ];
        }

        $target = $parsed['ascii'];
        $display = $parsed['display'];
        $isIP = $parsed['type'] === 'ip';
        $recordType = is_string($recordType) ? strtoupper(trim($recordType)) : 'A';

        $validRecords = ['A', 'AAAA', 'MX', 'NS', 'CNAME', 'TXT', 'SOA', 'SRV', 'PTR', 'ANY'];

        if (!in_array($recordType, $validRecords, true)) {
            return [
                'success' => false,
                'error' => 'Unsupported DNS record type.',
                'domain' => $target,
                'valid_types' => $validRecords
            ];
        }

        if ($isIP) {
            // An IP address only has reverse (PTR) records.
            if ($recordType !== 'PTR') {
                return [
                    'success' => false,
                    'error' => 'An IP address can only be queried with PTR (reverse DNS).',
                    'domain' => $target
                ];
            }
            $target = self::reverseName($target);
        }

        try {
            $result = $this->executeDig($target, $recordType);
            return [
                'success' => true,
                'domain' => $target,
                'display' => $display,
                'record_type' => $recordType,
                'rcode' => $result['rcode'],
                'results' => $result['records'],
                'cname_chain' => $result['cname_chain'],
                'raw_output' => $result['records']
            ];
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'domain' => $target
            ];
        }
    }

    /**
     * Reverse-lookup name for an IP: 4.3.2.1.in-addr.arpa or nibble format under ip6.arpa.
     */
    public static function reverseName($ip)
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return implode('.', array_reverse(explode('.', $ip))) . '.in-addr.arpa';
        }

        $hex = bin2hex(inet_pton($ip));
        return implode('.', array_reverse(str_split($hex))) . '.ip6.arpa';
    }

    private function executeDig($domain, $recordType)
    {
        try {
            return $this->executeDoh($domain, $recordType);
        } catch (DnsResponseException $dnsError) {
            throw $dnsError;
        } catch (Exception $dohError) {
            if (!function_exists('dns_get_record')) {
                throw $dohError;
            }
        }

        return $this->executeNativeDns($domain, $recordType);
    }

    private function executeDoh($domain, $recordType)
    {
        if (!function_exists('curl_init')) {
            throw new Exception('DNS-over-HTTPS requires the PHP cURL extension.');
        }

        $providers = [
            'https://cloudflare-dns.com/dns-query?name=' . rawurlencode($domain) . '&type=' . rawurlencode($recordType),
            'https://dns.google/resolve?name=' . rawurlencode($domain) . '&type=' . rawurlencode($recordType),
        ];

        $lastError = null;
        $lastStatus = null;
        foreach ($providers as $url) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Accept: application/dns-json',
                'User-Agent: WHOISDIG/0.2 DNS-over-HTTPS'
            ]);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 2);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($response === false || $httpCode < 200 || $httpCode >= 300) {
                $lastError = $curlError ?: "DoH HTTP {$httpCode}";
                continue;
            }

            $data = json_decode($response, true);
            if (!is_array($data)) {
                $lastError = 'Invalid DoH JSON response';
                continue;
            }

            $status = isset($data['Status']) ? (int) $data['Status'] : 0;
            if ($status === 0 || $status === 3) {
                return $this->parseDohResponse($data, $recordType);
            }

            // SERVFAIL, NOTIMP, REFUSED, ...: another resolver may still answer.
            $lastStatus = $status;
            $lastError = self::rcodeName($status);
            continue;
        }

        if ($lastStatus !== null) {
            throw new DnsResponseException(self::rcodeMessage($lastStatus));
        }

        throw new Exception('DNS-over-HTTPS lookup failed' . ($lastError ? ": {$lastError}" : ''));
    }

    private function executeNativeDns($domain, $recordType)
    {
        if ($recordType === 'ANY') {
            throw new Exception('DNS-over-HTTPS is unavailable and ANY cannot be queried natively.');
        }

        // BUG-3 FIX: Validate constant exists before using it
        $constName = 'DNS_' . $recordType;
        if (!defined($constName)) {
            throw new Exception("DNS record type '{$recordType}' is not supported on this platform.");
        }
        $typeConst = constant($constName);
        $records = @dns_get_record($domain, $typeConst);

        if ($records === false) {
            throw new Exception("Native DNS lookup failed");
        }

        $results = [];
        foreach ($records as $r) {
            switch ($r['type']) {
                case 'A':
                    $results[] = $r['ip'];
                    break;
                case 'AAAA':
                    $results[] = $r['ipv6'];
                    break;
                case 'MX':
                    $results[] = $r['pri'] . ' ' . $r['target'];
                    break;
                case 'NS':
                case 'CNAME':
                case 'PTR':
                    $results[] = $r['target'];
                    break;
                case 'TXT':
                    $results[] = '"' . $r['txt'] . '"';
                    break;
                case 'SOA':
                    $results[] = $r['mname'] . ' ' . $r['rname'] . ' ' . $r['serial'];
                    break;
                case 'SRV':
                    $results[] = $r['pri'] . ' ' . $r['weight'] . ' ' . $r['port'] . ' ' . $r['target'];
                    break;
                default:
                    // Try to find any useful field
                    $results[] = json_encode($r);
            }
        }

        return ['rcode' => null, 'records' => $results, 'cname_chain' => []];
    }

    private function parseDohResponse($data, $recordType)
    {
        $status = isset($data['Status']) ? (int) $data['Status'] : 0;
        // Only the Answer section answers the question. Authority (e.g. the parent's SOA
        // on NODATA/NXDOMAIN) is not a record of the queried name.
        $answers = isset($data['Answer']) && is_array($data['Answer']) ? $data['Answer'] : [];

        $expectedType = $this->recordTypeNumber($recordType);
        $records = [];
        $cnameChain = [];

        foreach ($answers as $answer) {
            if (!is_array($answer) || !isset($answer['type'], $answer['data'])) {
                continue;
            }

            $type = (int) $answer['type'];
            $value = trim((string) $answer['data']);
            if ($type === 16 && $value !== '' && $value[0] !== '"') {
                $value = '"' . $value . '"';
            }

            if ($recordType === 'ANY') {
                $records[] = $this->recordTypeName($type) . ' ' . $value;
            } elseif ($type === $expectedType) {
                $records[] = $value;
            } elseif ($type === 5) {
                // Alias followed by the resolver on the way to the requested type
                $cnameChain[] = $value;
            }
        }

        return [
            'rcode' => self::rcodeName($status),
            'records' => array_values(array_unique($records)),
            'cname_chain' => array_values(array_unique($cnameChain)),
        ];
    }

    private function recordTypeName($type)
    {
        $name = array_search($type, [
            'A' => 1, 'NS' => 2, 'CNAME' => 5, 'SOA' => 6, 'PTR' => 12, 'HINFO' => 13, 'MX' => 15,
            'TXT' => 16, 'AAAA' => 28, 'SRV' => 33, 'DS' => 43, 'RRSIG' => 46, 'DNSKEY' => 48,
            'HTTPS' => 65, 'CAA' => 257,
        ], true);

        return $name !== false ? $name : 'TYPE' . $type;
    }

    public static function rcodeName($status)
    {
        $names = [0 => 'NOERROR', 1 => 'FORMERR', 2 => 'SERVFAIL', 3 => 'NXDOMAIN', 4 => 'NOTIMP', 5 => 'REFUSED'];
        return $names[$status] ?? 'RCODE' . (int) $status;
    }

    private static function rcodeMessage($status)
    {
        switch ($status) {
            case 2:
                return 'DNS server failure (SERVFAIL): the domain\'s name servers or DNSSEC are broken.';
            case 4:
                return 'The resolvers do not support this query (NOTIMP).';
            case 5:
                return 'The query was refused by the resolvers (REFUSED).';
            default:
                return 'DNS lookup failed (' . self::rcodeName($status) . ').';
        }
    }

    private function recordTypeNumber($recordType)
    {
        $types = [
            'A' => 1,
            'NS' => 2,
            'CNAME' => 5,
            'SOA' => 6,
            'PTR' => 12,
            'MX' => 15,
            'TXT' => 16,
            'AAAA' => 28,
            'SRV' => 33,
            'ANY' => 255,
        ];

        return $types[$recordType] ?? null;
    }
}

/**
 * A resolver gave a definite error answer (SERVFAIL, NOTIMP, REFUSED): report it
 * instead of falling back to the native resolver.
 */
class DnsResponseException extends Exception
{
}
