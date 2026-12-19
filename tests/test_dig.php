<?php

use WhoisDig\Resolvers\DigChecker;

test("DigChecker - Reverse names for IPv4 and IPv6 PTR", function() {
    assertEquals('8.8.8.8.in-addr.arpa', DigChecker::reverseName('8.8.8.8'));
    assertEquals('4.3.2.1.in-addr.arpa', DigChecker::reverseName('1.2.3.4'));
    assertEquals(
        '8.8.8.8.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.6.8.4.0.6.8.4.1.0.0.2.ip6.arpa',
        DigChecker::reverseName('2001:4860:4860::8888')
    );
});

test("DigChecker - IP addresses only take PTR", function() {
    $checker = new DigChecker();
    $result = $checker->lookup('8.8.8.8', 'A');
    assertFalse($result['success']);
    assertEquals('An IP address can only be queried with PTR (reverse DNS).', $result['error']);
    assertEquals('8.8.8.8', $result['domain']);
});

/**
 * Call the private DoH response parser with a canned JSON answer.
 */
function digParse(array $data, $type)
{
    $method = new ReflectionMethod(DigChecker::class, 'parseDohResponse');
    $method->setAccessible(true);
    return $method->invoke(new DigChecker(), $data, $type);
}

test("DigChecker - NXDOMAIN is reported and the Authority SOA is not an answer", function() {
    $parsed = digParse([
        'Status' => 3,
        'Authority' => [['name' => 'example.com', 'type' => 6, 'data' => 'ns.example.com. admin.example.com. 1 2 3 4 5']],
    ], 'SOA');
    assertEquals('NXDOMAIN', $parsed['rcode']);
    assertEquals([], $parsed['records']);

    // NODATA: the name exists, but has no SOA of its own
    $parsed = digParse([
        'Status' => 0,
        'Authority' => [['name' => 'example.com', 'type' => 6, 'data' => 'ns.example.com. admin.example.com. 1 2 3 4 5']],
    ], 'SOA');
    assertEquals('NOERROR', $parsed['rcode']);
    assertEquals([], $parsed['records']);
});

test("DigChecker - CNAME targets are kept apart from the requested records", function() {
    $parsed = digParse([
        'Status' => 0,
        'Answer' => [
            ['name' => 'www.example.com', 'type' => 5, 'data' => 'example.com.'],
            ['name' => 'example.com', 'type' => 1, 'data' => '192.0.2.10'],
        ],
    ], 'A');
    assertEquals(['192.0.2.10'], $parsed['records']);
    assertEquals(['example.com.'], $parsed['cname_chain']);

    $parsed = digParse([
        'Status' => 0,
        'Answer' => [['name' => 'www.example.com', 'type' => 5, 'data' => 'example.com.']],
    ], 'CNAME');
    assertEquals(['example.com.'], $parsed['records']);
    assertEquals([], $parsed['cname_chain']);
});

test("DigChecker - ANY answers are labelled with their type", function() {
    $parsed = digParse([
        'Status' => 0,
        'Answer' => [
            ['name' => 'example.com', 'type' => 1, 'data' => '192.0.2.10'],
            ['name' => 'example.com', 'type' => 16, 'data' => 'v=spf1 -all'],
            ['name' => 'example.com', 'type' => 99, 'data' => 'x'],
        ],
    ], 'ANY');
    assertEquals(['A 192.0.2.10', 'TXT "v=spf1 -all"', 'TYPE99 x'], $parsed['records']);
});

// Since dns_get_record cannot be easily mocked in pure PHP without wrappers,
// we will optionally test live DNS resolution if the --live flag is passed.

global $isLive;
if ($isLive) {
    test("DigChecker - Live A Record", function() {
        $checker = new DigChecker();
        $result = $checker->lookup('google.com', 'A');
        assertTrue($result['success']);
        assertTrue(count($result['results']) > 0);
    });

    test("DigChecker - Live MX Record", function() {
        $checker = new DigChecker();
        $result = $checker->lookup('google.com', 'MX');
        assertTrue($result['success']);
        assertTrue(count($result['results']) > 0);
    });
}

test("DigChecker - Rejects Invalid Input Before Any Query", function() {
    $checker = new DigChecker();
    $result = $checker->lookup("example.com\r\nINJECT", 'A');
    assertFalse($result['success']);

    $result = $checker->lookup('example.com', 'AXFR');
    assertFalse($result['success']);
    assertEquals('Unsupported DNS record type.', $result['error']);
    assertEquals('example.com', $result['domain']);
});
