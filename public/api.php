<?php
// api.php - JSON API router (single entry point)

require_once __DIR__ . '/../config/app.php';

use WhoisDig\Resolvers\WHOISChecker;
use WhoisDig\Resolvers\DigChecker;
use WhoisDig\Utils\TargetValidator;
use WhoisDig\Utils\TldResolver;

$action = $_GET['action'] ?? $_POST['action'] ?? null;

header('Content-Type: application/json; charset=utf-8');

// Handle Preflight CORS - Handled in config.php

/**
 * Charge $cost units against the caller's rate-limit budget.
 * Sends a 429 response and returns false when the budget is exhausted.
 */
function enforceRateLimit($cost = 1, $domain = null)
{
    $rateCheck = checkRateLimit(clientIp(), null, null, $cost);
    if (!$rateCheck['limited']) {
        return true;
    }

    http_response_code(429);
    header('Retry-After: ' . (int) $rateCheck['retry_after']);
    $retryMin = (int) ceil($rateCheck['retry_after'] / 60);
    echo json_encode([
        'success' => false,
        'domain' => is_string($domain) ? mb_substr($domain, 0, 253) : null,
        'error' => "Rate limit reached. Please try again in {$retryMin} minute(s).",
        'retry_after' => $rateCheck['retry_after'],
    ]);
    return false;
}

/**
 * Read a JSON body and return its "domains" list (strings only, capped).
 */
function readBulkDomains(&$data)
{
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data) || !isset($data['domains']) || !is_array($data['domains'])) {
        return null;
    }

    $domains = array_values(array_filter($data['domains'], 'is_string'));
    return array_slice($domains, 0, MAX_DOMAINS_BULK);
}

try {
    switch ($action) {
        case 'whois-single':
            handleWhoisSingle();
            break;

        case 'whois-bulk':
            handleWhoisBulk();
            break;

        case 'dig':
            handleDig();
            break;

        case 'dig-bulk':
            handleDigBulk();
            break;

        case 'tld-check':
            handleTldCheck();
            break;

        default:
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Unknown action.',
                'available_actions' => ['whois-single', 'whois-bulk', 'dig', 'dig-bulk', 'tld-check']
            ]);
            break;
    }
} catch (Exception $e) {
    // S-3: Log full error internally, return generic message to client
    http_response_code(500);
    logActivity($e->getMessage() . "\n" . $e->getTraceAsString(), 'ERROR');
    echo json_encode([
        'success' => false,
        'error' => 'Internal server error. Please try again later.'
    ]);
}

function handleWhoisSingle()
{
    $domain = $_GET['domain'] ?? $_POST['domain'] ?? null;
    $refresh = filter_var($_GET['refresh'] ?? $_POST['refresh'] ?? false, FILTER_VALIDATE_BOOLEAN);

    if (!is_string($domain) || trim($domain) === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'The domain parameter is required.']);
        return;
    }

    if (!enforceRateLimit(1, $domain)) {
        return;
    }

    // BUG-2 FIX: No more SimpleCache here. All caching is handled by WhoisService.
    // The refresh flag is passed through to skip the internal cache.
    $whois = new WHOISChecker();
    $result = $whois->lookup($domain, $refresh);

    logActivity("WHOIS lookup: $domain - " . ($result['success'] ? 'SUCCESS' : 'FAILED'));
    echo json_encode($result);
    exit;
}

function handleWhoisBulk()
{
    set_time_limit(300); // 5 minute ceiling for bulk
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'This endpoint only accepts POST.']);
        return;
    }

    $domains = readBulkDomains($data);
    if ($domains === null) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Expected a JSON body with a "domains" array.']);
        return;
    }

    if (!enforceRateLimit(count($domains))) {
        return;
    }

    $refresh = filter_var($data['refresh'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $whois = new WHOISChecker();
    $results = [];

    // BUG-2 FIX: No more SimpleCache here. Caching handled by WhoisService.
    foreach ($domains as $domain) {
        $results[] = $whois->lookup($domain, $refresh);
        usleep(100000); // 100ms delay
    }

    logActivity("WHOIS bulk: " . count($domains) . " domains checked");
    echo json_encode([
        'success' => true,
        'total' => count($domains),
        'results' => $results
    ]);
    exit;
}

function handleDig()
{
    $domain = $_GET['domain'] ?? $_POST['domain'] ?? null;
    $type = $_GET['type'] ?? $_POST['type'] ?? 'A';

    if (!is_string($domain) || trim($domain) === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'The domain parameter is required.']);
        return;
    }

    if (!enforceRateLimit(1, $domain)) {
        return;
    }

    $dig = new DigChecker();
    $result = $dig->lookup($domain, $type);

    logActivity("Dig lookup: $domain ($type) - " . ($result['success'] ? 'SUCCESS' : 'FAILED'));
    echo json_encode($result);
}

function handleDigBulk()
{
    set_time_limit(300); // 5 minute ceiling for bulk
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'This endpoint only accepts POST.']);
        return;
    }

    $domains = readBulkDomains($data);
    if ($domains === null) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Expected a JSON body with a "domains" array.']);
        return;
    }

    if (!enforceRateLimit(count($domains))) {
        return;
    }

    $type = is_string($data['type'] ?? null) ? strtoupper($data['type']) : 'A';
    $dig = new DigChecker();
    $results = [];

    foreach ($domains as $domain) {
        $results[] = $dig->lookup($domain, $type);
        usleep(100000); // 100ms delay
    }

    logActivity("Dig bulk: " . count($domains) . " domains checked ($type)");
    echo json_encode([
        'success' => true,
        'total' => count($domains),
        'record_type' => $type,
        'results' => $results
    ]);
    exit;
}

function handleTldCheck()
{
    $domain = $_GET['domain'] ?? null;
    $tlds = $_GET['tlds'] ?? 'com,net,org,id,co.id';

    $labelPattern = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';
    $base = null;

    if (is_string($domain) && is_string($tlds)) {
        $plain = TargetValidator::toAscii(strtolower(trim($domain)));
        if ($plain !== null && preg_match($labelPattern, $plain)) {
            // Bare name such as "example" (what the UI sends)
            $base = $plain;
        } else {
            // Full domain: keep the label left of the registrable suffix (example.co.id -> example)
            $target = TargetValidator::parse($domain);
            if ($target !== null && $target['type'] === 'domain') {
                $ascii = $target['ascii'];
                $suffix = TldResolver::resolve($ascii);
                if ($suffix && substr($ascii, -strlen($suffix) - 1) === '.' . $suffix) {
                    $ascii = substr($ascii, 0, -strlen($suffix) - 1);
                }
                $base = substr($ascii, strrpos('.' . $ascii, '.'));
            }
        }
    }

    if ($base === null || !preg_match($labelPattern, $base)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'A valid domain parameter is required.']);
        return;
    }

    $tldList = array_values(array_unique(array_filter(
        array_map(function ($t) { return strtolower(trim($t, " \t.")); }, explode(',', $tlds)),
        [TargetValidator::class, 'isValidSuffix']
    )));
    $tldList = array_slice($tldList, 0, 10);

    if (empty($tldList)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No valid TLDs supplied.']);
        return;
    }

    if (!enforceRateLimit(count($tldList), $domain)) {
        return;
    }

    $whois = new WHOISChecker();
    $results = [];

    foreach ($tldList as $tld) {
        $fullDomain = $base . '.' . $tld;
        try {
            $result = $whois->lookup($fullDomain, false);
            $isAvailable = null;
            if ($result['success']) {
                if ($result['available'] ?? false) {
                    $isAvailable = true;
                } else {
                    $statusStr = implode(' ', $result['status'] ?? []);
                    $isAvailable = stripos($statusStr, 'not found') !== false;
                }
            }
            $results[] = [
                'tld' => $tld,
                'domain' => $fullDomain,
                'available' => $isAvailable,
                'registrar' => $isAvailable ? null : ($result['registrar'] ?? null),
            ];
        } catch (\Exception $e) {
            $results[] = [
                'tld' => $tld,
                'domain' => $fullDomain,
                'available' => null,
                'error' => 'Lookup failed',
            ];
        }
        usleep(200000); // 200ms delay between checks
    }

    logActivity("TLD check: {$base} across " . count($tldList) . " TLDs");
    echo json_encode([
        'success' => true,
        'base_domain' => $base,
        'results' => $results
    ]);
    exit;
}
