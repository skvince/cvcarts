<?php

require_once __DIR__ . '/includes/urls.php';
http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
$loginUrl = htmlspecialchars(cvcarts_url('/auth/login.php'), ENT_QUOTES, 'UTF-8');
$logoUrl = htmlspecialchars(cvcarts_url('/assets/images/logo.png'), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Page Not Found | CVCarts</title>
    <style>
        :root { color-scheme: light; font-family: Arial, Helvetica, sans-serif; color: #173e2d; background: #eef8f0; }
        * { box-sizing: border-box; }
        body { min-height: 100vh; margin: 0; display: grid; place-items: center; padding: 24px; }
        main { width: min(100%, 520px); padding: 42px 32px; border: 1px solid #dfe8e1; border-radius: 20px; background: #fff; box-shadow: 0 16px 48px rgba(13, 66, 41, .12); text-align: center; }
        img { width: min(240px, 70%); height: auto; }
        h1 { margin: 26px 0 8px; color: #0d4229; font-size: clamp(26px, 7vw, 36px); }
        p { color: #52677e; line-height: 1.6; }
        a { display: inline-block; margin-top: 16px; padding: 12px 20px; border-radius: 8px; background: #168653; color: #fff; font-weight: 700; text-decoration: none; }
        a:focus-visible { outline: 3px solid #0d4229; outline-offset: 3px; }
    </style>
</head>
<body>
    <main>
        <img src="<?= $logoUrl ?>" alt="CVCarts">
        <h1>We couldn't find that page</h1>
        <p>The address may be incorrect, or the page may have moved.</p>
        <a href="<?= $loginUrl ?>">Go to CVCarts sign in</a>
    </main>
</body>
</html>
