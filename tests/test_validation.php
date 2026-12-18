<?php

use WhoisDig\Utils\TargetValidator;
use WhoisDig\Parsers\ReferralParser;

test("Validation - Accepts Domains, IPs and Pasted URLs", function() {
    $cases = [
        'example.com' => 'example.com',
        '  Example.COM  ' => 'example.com',
        'https://www.example.co.id/path?q=1#x' => 'www.example.co.id',
        'example.com.' => 'example.com',
        'example.com:8443' => 'example.com',
        'user@mail.example.org' => 'mail.example.org',
        '8.8.8.8' => '8.8.8.8',
        '2001:4860:4860::8888' => '2001:4860:4860::8888',
        '[2001:db8::1]:443' => '2001:db8::1',
    ];
    foreach ($cases as $input => $expected) {
        $parsed = TargetValidator::parse($input);
        assertTrue($parsed !== null, "Should accept: $input");
        assertEquals($expected, $parsed['display'], "Normalized value for: $input");
    }
});

test("Validation - IDN Converted To Punycode", function() {
    $parsed = TargetValidator::parse('bücher.de');
    assertTrue($parsed !== null);
    assertEquals('xn--bcher-kva.de', $parsed['ascii']);
});

test("Validation - Rejects Injection And Malformed Input", function() {
    $bad = [
        '',
        'localhost',
        'example',
        "example.com\r\nhelp",
        '../../etc/passwd',
        'example.com%0d%0a',
        'exa mple.com',
        'example..com',
        '-example.com',
        'example-.com',
        'example.123',
        '"><script>alert(1)</script>.com',
        str_repeat('a', 64) . '.com',
        str_repeat('a.', 130) . 'com',
        ['array.com'],
        null,
    ];
    foreach ($bad as $input) {
        assertTrue(TargetValidator::parse($input) === null, 'Should reject: ' . json_encode($input));
    }
});

test("Validation - Underscore Only Allowed For DNS Lookups", function() {
    assertTrue(TargetValidator::parse('_dmarc.example.com') === null);
    assertTrue(TargetValidator::parse('_dmarc.example.com', true) !== null);
});

test("Validation - Public IP Guard", function() {
    assertTrue(TargetValidator::isPublicIp('8.8.8.8'));
    assertFalse(TargetValidator::isPublicIp('127.0.0.1'));
    assertFalse(TargetValidator::isPublicIp('10.0.0.5'));
    assertFalse(TargetValidator::isPublicIp('169.254.169.254'));
    assertFalse(TargetValidator::isPublicIp('::1'));
    assertEquals([], TargetValidator::resolvePublicIps('127.0.0.1'));
});

test("Validation - WhoisService Rejects Invalid Input Without Network Calls", function() {
    $mockWhois = new MockWhoisClient();
    $mockRdap = new MockRdapClient();
    $service = createTestWhoisService($mockWhois, $mockRdap);

    $result = $service->lookup("evil.com\r\nquery");
    assertFalse($result['success']);
    assertEquals(0, $mockWhois->callCount);
    assertEquals(0, $mockRdap->callCount);
});

test("Validation - Failed Lookups Are Not Cached For The Full TTL", function() {
    $mockWhois = new MockWhoisClient();
    $mockWhois->mockException = new \Exception('timeout');
    $mockRdap = new MockRdapClient();
    $mockRdap->mockException = new \Exception('timeout');
    $service = createTestWhoisService($mockWhois, $mockRdap);

    $first = $service->lookup('flaky-example.com');
    assertFalse($first['success']);

    // Upstream recovers; a forced refresh must see fresh data immediately.
    $mockWhois->mockException = null;
    $mockRdap->mockException = null;
    $mockRdap->mockResponse = [
        'events' => [['eventAction' => 'registration', 'eventDate' => '2020-01-01T00:00:00Z']],
        'entities' => [['roles' => ['registrar'], 'vcardArray' => ['vcard', [['fn', (object) [], 'text', 'Recovered Registrar']]]]],
    ];
    $fresh = $service->lookup('flaky-example.com', true);
    assertTrue($fresh['success']);
    assertEquals('Recovered Registrar', $fresh['registrar']);
});

test("Referral Parser - URL Referral Not Mistaken For Hostname", function() {
    assertEquals('https://rdap.example.net/', ReferralParser::extractServer("Registrar WHOIS Server: https://rdap.example.net/\n"));
    assertEquals('whois.example.net', ReferralParser::extractServer("Registrar WHOIS Server: whois.example.net\n"));
    assertEquals('whois.arin.net', ReferralParser::extractServer("ReferralServer: whois://whois.arin.net\n"));
    assertEquals(null, ReferralParser::extractServer("Domain Name: EXAMPLE.COM\n"));
});

test("Rate Limiter - Bulk Cost Consumes Budget", function() {
    $ip = '198.51.100.' . rand(1, 254);
    $res = checkRateLimit($ip, 10, 60, 8);
    assertFalse($res['limited']);
    assertEquals(2, $res['remaining']);

    $res = checkRateLimit($ip, 10, 60, 5);
    assertTrue($res['limited'], 'A request larger than the remaining budget must be refused');

    $res = checkRateLimit($ip, 10, 60, 2);
    assertFalse($res['limited']);
});
