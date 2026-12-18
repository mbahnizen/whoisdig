<?php
namespace WhoisDig\Utils;

/**
 * Normalizes and strictly validates user-supplied lookup targets.
 *
 * Every value that reaches a WHOIS socket, an RDAP URL or a DNS query must pass
 * through here first. Anything that is not a well-formed public hostname or a
 * valid IP address is rejected, which rules out CRLF injection into port 43
 * queries and path manipulation in RDAP URLs.
 */
class TargetValidator
{
    const MAX_HOSTNAME_LENGTH = 253;
    const MAX_LABEL_LENGTH = 63;

    /**
     * Normalize a raw input string.
     *
     * Accepts what people usually paste: surrounding whitespace, a scheme
     * (https://), a path, a query string, a port or a trailing dot.
     *
     * @param mixed $input
     * @return string Lowercased host-like value (may still be invalid)
     */
    public static function normalize($input)
    {
        if (!is_string($input)) {
            return '';
        }

        $value = trim($input);
        if ($value === '' || strlen($value) > 2048) {
            return '';
        }

        $value = mb_strtolower($value, 'UTF-8');

        // Strip a URL scheme such as https:// or ftp://
        $value = preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $value);

        // Strip userinfo (user:pass@host)
        if (($at = strrpos(strtok($value, '/?#'), '@')) !== false) {
            $value = substr($value, $at + 1);
        }

        // Strip path, query and fragment
        $value = preg_split('#[/?\#]#', $value, 2)[0];

        // Bracketed IPv6, optionally with a port: [2001:db8::1]:443
        if (preg_match('/^\[([0-9a-f:.]+)\](?::\d+)?$/', $value, $m)) {
            return $m[1];
        }

        // Plain IPv6 stays as is; otherwise strip a trailing :port
        if (substr_count($value, ':') === 1) {
            $value = preg_replace('/:\d+$/', '', $value);
        }

        return rtrim($value, '.');
    }

    /**
     * Validate a lookup target for WHOIS/RDAP.
     *
     * @param mixed $input
     * @return array|null ['type' => 'ip'|'domain', 'display' => string, 'ascii' => string]
     */
    public static function parse($input, $allowUnderscore = false)
    {
        $value = self::normalize($input);
        if ($value === '') {
            return null;
        }

        if (filter_var($value, FILTER_VALIDATE_IP)) {
            return ['type' => 'ip', 'display' => $value, 'ascii' => $value];
        }

        $ascii = self::toAscii($value);
        if ($ascii === null || !self::isValidHostname($ascii, $allowUnderscore)) {
            return null;
        }

        return ['type' => 'domain', 'display' => $value, 'ascii' => $ascii];
    }

    /**
     * Convert an internationalized domain name to its ASCII (punycode) form.
     */
    public static function toAscii($value)
    {
        if (mb_detect_encoding($value, 'ASCII', true) !== false) {
            return $value;
        }

        if (!function_exists('idn_to_ascii')) {
            return null;
        }

        $ascii = defined('INTL_IDNA_VARIANT_UTS46')
            ? idn_to_ascii($value, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46)
            : idn_to_ascii($value);

        return $ascii === false ? null : strtolower($ascii);
    }

    /**
     * RFC 1035 style hostname check on the ASCII form.
     * Requires at least two labels and an alphabetic (or punycode) TLD.
     */
    public static function isValidHostname($host, $allowUnderscore = false)
    {
        if (!is_string($host) || $host === '' || strlen($host) > self::MAX_HOSTNAME_LENGTH) {
            return false;
        }

        $labels = explode('.', $host);
        if (count($labels) < 2) {
            return false;
        }

        $labelPattern = $allowUnderscore
            ? '/^[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?$/'
            : '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

        foreach ($labels as $label) {
            if (strlen($label) > self::MAX_LABEL_LENGTH || !preg_match($labelPattern, $label)) {
                return false;
            }
        }

        $tld = end($labels);
        return (bool) preg_match('/^(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/', $tld);
    }

    /**
     * Validate a public suffix supplied for the TLD availability check (e.g. "com", "co.id").
     */
    public static function isValidSuffix($suffix)
    {
        return is_string($suffix)
            && (bool) preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)?$/', $suffix)
            && (bool) preg_match('/(?:^|\.)(?:[a-z]{2,63}|xn--[a-z0-9-]+)$/', $suffix);
    }

    /**
     * True when the IP address is publicly routable (not private, loopback,
     * link-local or otherwise reserved). Used to block SSRF via referrals.
     */
    public static function isPublicIp($ip)
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Resolve a hostname to public IP addresses only.
     *
     * @return string[] Public IPv4/IPv6 addresses (empty when none are public)
     */
    public static function resolvePublicIps($host)
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublicIp($host) ? [$host] : [];
        }

        $ips = @gethostbynamel($host) ?: [];
        if (empty($ips) && function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_AAAA) ?: [];
            foreach ($records as $r) {
                if (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }

        return array_values(array_filter($ips, [self::class, 'isPublicIp']));
    }
}
