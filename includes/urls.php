<?php

require_once __DIR__ . '/../config/app.php';

function cvcarts_clean_route_path(string $path): string {
    $suffixOffset = strcspn($path, '?#');
    $routePath = substr($path, 0, $suffixOffset);
    $suffix = substr($path, $suffixOffset);
    $routePath = '/' . ltrim($routePath, '/');

    if (preg_match('~/index\.php$~i', $routePath)) {
        $routePath = substr($routePath, 0, -strlen('/index.php'));
        if ($routePath === '') {
            $routePath = '/';
        } else {
            $routePath .= '/';
        }
    } elseif (preg_match('~\.php$~i', $routePath)) {
        $routePath = substr($routePath, 0, -4);
    }

    return $routePath . $suffix;
}

function cvcarts_url(string $path): string {
    return CVCARTS_BASE_PATH . cvcarts_clean_route_path($path);
}

function cvcarts_absolute_url(string $path): string {
    $baseUrlParts = parse_url(CVCARTS_BASE_URL);
    if (!is_array($baseUrlParts) || !isset($baseUrlParts['scheme'], $baseUrlParts['host'])) {
        throw new RuntimeException('APP_BASE_URL must contain a valid scheme and host.');
    }

    $origin = strtolower((string)$baseUrlParts['scheme']) . '://' . $baseUrlParts['host'];
    if (isset($baseUrlParts['port'])) {
        $origin .= ':' . (int)$baseUrlParts['port'];
    }

    return $origin . cvcarts_url($path);
}

function cvcarts_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function cvcarts_public_head_tags(string $title, string $description, string $path): string {
    $safeTitle = cvcarts_h($title);
    $safeDescription = cvcarts_h($description);
    $canonicalUrl = cvcarts_h(cvcarts_absolute_url($path));
    $imageUrl = cvcarts_h(cvcarts_absolute_url('/assets/images/logo.png'));

    return '<title>' . $safeTitle . '</title>' . PHP_EOL
        . '<meta name="description" content="' . $safeDescription . '">' . PHP_EOL
        . '<link rel="canonical" href="' . $canonicalUrl . '">' . PHP_EOL
        . '<meta property="og:type" content="website">' . PHP_EOL
        . '<meta property="og:site_name" content="CVCarts">' . PHP_EOL
        . '<meta property="og:title" content="' . $safeTitle . '">' . PHP_EOL
        . '<meta property="og:description" content="' . $safeDescription . '">' . PHP_EOL
        . '<meta property="og:url" content="' . $canonicalUrl . '">' . PHP_EOL
        . '<meta property="og:image" content="' . $imageUrl . '">' . PHP_EOL
        . '<meta name="twitter:card" content="summary">' . PHP_EOL
        . '<meta name="twitter:title" content="' . $safeTitle . '">' . PHP_EOL
        . '<meta name="twitter:description" content="' . $safeDescription . '">' . PHP_EOL
        . '<meta name="twitter:image" content="' . $imageUrl . '">';
}
