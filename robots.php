<?php

require_once __DIR__ . '/includes/urls.php';

header('Content-Type: text/plain; charset=utf-8');

$basePath = rtrim(CVCARTS_BASE_PATH, '/');
$privatePaths = [
    '/admin/',
    '/student/',
    '/api/',
    '/config/',
    '/includes/',
    '/database/',
    '/vendor/',
    '/uploads/',
];

echo "User-agent: *\n";
foreach ($privatePaths as $path) {
    echo 'Disallow: ' . $basePath . $path . "\n";
}
echo 'Sitemap: ' . cvcarts_absolute_url('/sitemap.xml') . "\n";
