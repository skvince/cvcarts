<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/migrations.php';

if (!$pdo instanceof PDO) {
    fwrite(STDERR, "CVCarts migration stopped: the database connection is unavailable.\n");
    exit(1);
}

cvcarts_migrate($pdo);
fwrite(STDOUT, "CVCarts database migrations completed.\n");
