<?php
namespace WhoisDig\Parsers;

class ReferralParser
{
    /**
     * Extracts a referral WHOIS server from a raw text payload.
     * Supports both traditional whois:// and modern HTTPS RDAP URLs.
     * 
     * @param string $raw
     * @return string|null Server hostname or full RDAP URL
     */
    public static function extractServer($raw)
    {
        // RDAP URL referrals first, so an "https://..." value is never mistaken
        // for a hostname called "https".
        $rdapPatterns = [
            '/Whois Server:[ \t]*(https?:\/\/[^\s]+)/i',
            '/ReferralServer:[ \t]*(https?:\/\/[^\s]+)/i',
            '/Registrar WHOIS Server:[ \t]*(https?:\/\/[^\s]+)/i',
        ];

        foreach ($rdapPatterns as $pattern) {
            if (preg_match($pattern, $raw, $matches)) {
                $url = trim($matches[1]);
                if (filter_var($url, FILTER_VALIDATE_URL)) {
                    return $url;
                }
            }
        }

        // Traditional WHOIS referral patterns (hostname only, port suffix dropped)
        $whoisPatterns = [
            '/Registrar WHOIS Server:[ \t]*(?:whois:\/\/)?([a-z0-9][a-z0-9\-\.]*[a-z0-9])/i',
            '/Whois Server:[ \t]*(?:whois:\/\/)?([a-z0-9][a-z0-9\-\.]*[a-z0-9])/i',
            '/ReferralServer:[ \t]*(?:r?whois:\/\/)?([a-z0-9][a-z0-9\-\.]*[a-z0-9])/i',
            '/^refer:[ \t]*(?:whois:\/\/)?([a-z0-9][a-z0-9\-\.]*[a-z0-9])/im',
        ];

        foreach ($whoisPatterns as $pattern) {
            if (preg_match($pattern, $raw, $matches)) {
                $server = strtolower(trim($matches[1]));
                if (strpos($server, '.') !== false) {
                    return $server;
                }
            }
        }

        return null;
    }
}
