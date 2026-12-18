<?php
// config/app.php - Global configuration, autoloader and shared helpers

spl_autoload_register(function ($class) {
    if (strpos($class, 'WhoisDig\\') === 0) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 9)) . '.php';
        if (file_exists($file)) {
            require $file;
        }
    }
});

/**
 * Read an integer setting from the environment with a safe default and range.
 */
function envInt($name, $default, $min, $max)
{
    $raw = getenv($name);
    if ($raw === false || $raw === '' || !is_numeric($raw)) {
        return $default;
    }
    return max($min, min($max, (int) $raw));
}

// Public-instance limits (override with environment variables).
define('MAX_DOMAINS_BULK', envInt('WHOISDIG_MAX_BULK', 100, 1, 500));
define('RATE_LIMIT_MAX', envInt('WHOISDIG_RATE_LIMIT', 300, 1, 100000));
define('RATE_LIMIT_WINDOW', envInt('WHOISDIG_RATE_WINDOW', 3600, 60, 86400));
define('MAX_FILE_SIZE', 5 * 1024 * 1024); // 5MB
$baseStorageDir = defined('TEST_STORAGE_DIR') ? TEST_STORAGE_DIR : __DIR__ . '/../storage/';
$baseStorageDir = \WhoisDig\Utils\SystemHelper::normalizePath($baseStorageDir);
define('UPLOAD_DIR', $baseStorageDir . 'uploads/');
define('LOG_DIR', $baseStorageDir . 'logs/');
define('CACHE_DIR', $baseStorageDir . 'cache/');

// Ensure storage directories exist (fresh containers and volume mounts)
foreach ([UPLOAD_DIR, LOG_DIR, CACHE_DIR] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

// CORS Headers — restrict origin for production, use '*' for public API
define('CORS_ORIGIN', getenv('WHOISDIG_CORS_ORIGIN') ?: '*');
header('Access-Control-Allow-Origin: ' . CORS_ORIGIN);
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Activity logging
function logActivity($message, $type = 'INFO')
{
    // Strip control characters so user input cannot forge extra log lines.
    $message = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', ' ', (string) $message);
    $message = mb_substr($message, 0, 4000);
    $timestamp = date('Y-m-d H:i:s');
    $logFile = LOG_DIR . 'activity.log';

    if (!is_dir(LOG_DIR)) {
        mkdir(LOG_DIR, 0755, true);
    }

    $logMessage = "[$timestamp] [$type] $message\n";
    file_put_contents($logFile, $logMessage, FILE_APPEND);
}

/**
 * Resolve the client IP used for rate limiting.
 *
 * Behind a reverse proxy (nginx, Cloudflare, Render) REMOTE_ADDR is the proxy,
 * so every visitor would share one bucket. Set WHOISDIG_TRUSTED_PROXY_HEADER
 * (e.g. CF-Connecting-IP or X-Forwarded-For) only when the app is reachable
 * exclusively through that proxy; otherwise the header can be spoofed.
 */
function clientIp()
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $header = getenv('WHOISDIG_TRUSTED_PROXY_HEADER');

    if ($header) {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', trim($header)));
        if (!empty($_SERVER[$key])) {
            $candidate = trim(explode(',', $_SERVER[$key])[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
    }

    return $remote;
}

/**
 * File-based sliding-window rate limiter.
 *
 * $cost lets bulk requests consume one unit per domain, so a single bulk call
 * cannot be used to fire hundreds of upstream WHOIS queries for free.
 */
function checkRateLimit($identifier, $maxRequests = null, $timeWindow = null, $cost = 1)
{
    $maxRequests = $maxRequests ?? RATE_LIMIT_MAX;
    $timeWindow = $timeWindow ?? RATE_LIMIT_WINDOW;
    $cost = max(1, (int) $cost);

    $file = LOG_DIR . 'ratelimit_' . md5($identifier) . '.txt';
    $now = time();

    // Garbage Collection (1% chance)
    if (rand(1, 100) === 1) {
        $files = glob(LOG_DIR . 'ratelimit_*.txt');
        foreach ($files as $f) {
            if (filemtime($f) < ($now - $timeWindow - 3600)) {
                @unlink($f);
            }
        }
    }

    // Atomic read-modify-write with exclusive lock using cross-platform SystemHelper
    $fp = \WhoisDig\Utils\SystemHelper::acquireLock($file, 'c+', 5000);

    if (!$fp) {
        // Can't acquire file handle after timeout — allow request to proceed (fail-open)
        return ['limited' => false, 'remaining' => $maxRequests];
    }

    try {
        $raw = stream_get_contents($fp);
        $data = $raw ? json_decode($raw, true) : [];

        // Guard against corrupt JSON
        if (!is_array($data) || !isset($data['requests'])) {
            $data = ['requests' => []];
        }

        // Clean old requests
        $data['requests'] = array_values(array_filter($data['requests'], function ($time) use ($now, $timeWindow) {
            return $time > ($now - $timeWindow);
        }));

        if (count($data['requests']) + $cost > $maxRequests) {
            $remaining = max(0, $maxRequests - count($data['requests']));
            if (empty($data['requests'])) {
                // The request alone is larger than the whole budget.
                return ['limited' => true, 'retry_after' => $timeWindow, 'remaining' => $remaining];
            }
            // Wait until enough old entries expire to fit this request.
            $sorted = $data['requests'];
            sort($sorted);
            $needed = count($sorted) + $cost - $maxRequests;
            $freeAt = $sorted[min($needed, count($sorted)) - 1] + $timeWindow;

            return ['limited' => true, 'retry_after' => max(1, $freeAt - $now), 'remaining' => $remaining];
        }

        for ($i = 0; $i < $cost; $i++) {
            $data['requests'][] = $now;
        }

        // Truncate + rewind before write to prevent leftover data
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data));
        fflush($fp);

        $remaining = $maxRequests - count($data['requests']);
        return ['limited' => false, 'remaining' => $remaining];
    } finally {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

