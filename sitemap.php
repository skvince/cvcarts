<?php

require_once __DIR__ . '/includes/urls.php';

header('Content-Type: application/xml; charset=utf-8');

$publicPaths = [
    '/auth/login.php',
    '/auth/register.php',
    '/auth/forgot-password.php',
];
?>
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<?php foreach ($publicPaths as $path): ?>
    <url><loc><?= htmlspecialchars(cvcarts_absolute_url($path), ENT_XML1 | ENT_QUOTES, 'UTF-8') ?></loc></url>
<?php endforeach; ?>
</urlset>
