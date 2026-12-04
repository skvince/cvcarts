<?php

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

function cvcarts_env(string $name, string $default = ''): string {
    $value = getenv($name);
    if ($value !== false && $value !== '') {
        return (string)$value;
    }

    foreach ([$_ENV, $_SERVER] as $source) {
        if (isset($source[$name]) && is_scalar($source[$name]) && (string)$source[$name] !== '') {
            return (string)$source[$name];
        }
    }

    return $default;
}

$envPath = dirname(__DIR__) . '/.env';
if (is_file($envPath)) {
    $environment = parse_ini_file($envPath, false, INI_SCANNER_RAW);
    if ($environment === false) {
        error_log('CVCarts could not parse the application environment file.');
        throw new RuntimeException('Unable to parse the application environment file.');
    }

    foreach ($environment as $name => $value) {
        if (cvcarts_env((string)$name) === '') {
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }
}

$appEnv = strtolower(trim(cvcarts_env('APP_ENV', 'production')));
$isProduction = $appEnv !== 'development' && $appEnv !== 'local';
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('display_startup_errors', $isProduction ? '0' : '1');

if ($isProduction) {
    $appKey = cvcarts_env('APP_KEY');
    if (strlen($appKey) < 32 || str_starts_with(strtolower($appKey), 'replace_with_')) {
        error_log('CVCarts production requires a unique APP_KEY of at least 32 characters.');
        throw new RuntimeException('Production requires a unique APP_KEY of at least 32 characters.');
    }
}

if (!defined('CVCARTS_APP_ENV')) {
    define('CVCARTS_APP_ENV', $appEnv);
}

if (!defined('CVCARTS_BASE_URL')) {
    $configuredBaseUrl = trim(cvcarts_env('APP_BASE_URL'));
    if ($isProduction) {
        $baseUrlParts = $configuredBaseUrl !== '' ? parse_url($configuredBaseUrl) : false;
        if (!is_array($baseUrlParts)
            || strtolower((string)($baseUrlParts['scheme'] ?? '')) !== 'https'
            || trim((string)($baseUrlParts['host'] ?? '')) === ''
            || filter_var($configuredBaseUrl, FILTER_VALIDATE_URL) === false
            || isset($baseUrlParts['user'])
            || isset($baseUrlParts['pass'])
            || isset($baseUrlParts['query'])
            || isset($baseUrlParts['fragment'])) {
            error_log('CVCarts production requires APP_BASE_URL to be a canonical HTTPS URL without credentials, query, or fragment.');
            throw new RuntimeException('Production requires a canonical HTTPS APP_BASE_URL.');
        }
    }
    $configuredBaseUrl = rtrim($configuredBaseUrl, '/');
    if ($configuredBaseUrl === '' || preg_match('/^https?:\/\/(?:localhost|127\.0\.0\.1)(?:[:\/]|$)/i', $configuredBaseUrl) === 1) {
        $isHttps = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
        $hostValue = $isProduction
            ? trim((string)($_SERVER['SERVER_NAME'] ?? ''))
            : trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost'));
        $host = preg_match('/^[A-Za-z0-9.\-\[\]:]+$/D', $hostValue) === 1 ? $hostValue : 'localhost';
        $documentRoot = str_replace('\\', '/', realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '');
        $projectDirectory = str_replace('\\', '/', realpath(dirname(__DIR__)) ?: dirname(__DIR__));
        $basePath = '';
        if ($documentRoot !== '' && stripos($projectDirectory, $documentRoot) === 0) {
            $basePath = substr($projectDirectory, strlen($documentRoot));
            $basePath = $basePath === false ? '' : '/' . ltrim(str_replace('\\', '/', $basePath), '/');
            $basePath = rtrim($basePath, '/');
        }
        $configuredBaseUrl = ($isHttps ? 'https://' : 'http://') . $host . $basePath;
    }
    define('CVCARTS_BASE_URL', rtrim($configuredBaseUrl, '/'));
}

if (!defined('CVCARTS_ADMIN_EMAIL')) {
    define('CVCARTS_ADMIN_EMAIL', strtolower(trim(cvcarts_env('ADMIN_EMAIL'))));
}

if (!defined('CVCARTS_BASE_PATH')) {
    $basePath = parse_url(CVCARTS_BASE_URL, PHP_URL_PATH);
    define('CVCARTS_BASE_PATH', is_string($basePath) ? rtrim($basePath, '/') : '');
}
