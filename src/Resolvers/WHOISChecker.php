<?php
// WHOISChecker - public facade for the WHOISDIG lookup engine

namespace WhoisDig\Resolvers;

use WhoisDig\Utils\Cache;
use WhoisDig\Utils\CircuitBreaker;
use WhoisDig\Clients\RdapClient;
use WhoisDig\Clients\WhoisClient;

class WHOISChecker
{
    private $service;

    public function __construct()
    {
        $cache = new Cache();
        $cb = new CircuitBreaker();
        $iana = new IanaResolver($cache);
        $whoisClient = new WhoisClient($cb);
        $rdapClient = new RdapClient($cb);
        $this->service = new WhoisService($cache, $iana, $whoisClient, $rdapClient);
    }

    public function lookup($target, $refresh = false)
    {
        try {
            return $this->service->lookup($target, $refresh);
        } catch (\Exception $e) {
            if (function_exists('logActivity')) {
                logActivity('Lookup error: ' . $e->getMessage(), 'ERROR');
            }
            return [
                'success' => false,
                'error' => 'The lookup could not be completed. Please try again later.',
                'domain' => is_string($target) ? mb_substr(trim($target), 0, 253) : ''
            ];
        }
    }
}
