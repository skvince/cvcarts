<?php
require __DIR__ . '/../../includes/auth.php';
require __DIR__ . '/../../includes/pages/admin_chrome.php';
require_once __DIR__ . '/../../includes/order_workflows.php';
cvcarts_require_login('admin');

$db = cvcarts_db();
$user = cvcarts_user();
$alerts = cvcarts_admin_alerts($db);
$orderId = filter_var($_GET['order_id'] ?? '', FILTER_VALIDATE_INT);
if (!$orderId || $orderId < 1) {
    cvcarts_flash('error', 'A valid order is required.');
    cvcarts_redirect(cvcarts_url('/admin/order-status/index.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    cvcarts_require_csrf();
    $decision = is_string($_POST['payment_decision'] ?? null) ? $_POST['payment_decision'] : '';
    $result = cvcarts_admin_review_payment(
        $db,
        (int)$orderId,
        (int)$user['id'],
        $decision,
        is_string($_POST['rejection_reason'] ?? null) ? $_POST['rejection_reason'] : ''
    );
    cvcarts_flash($result['success'] ? 'success' : 'error', $result['message']);
    cvcarts_redirect(cvcarts_url('/admin/payment-proof/index.php?order_id=' . (int)$orderId));
}

$query = $db->prepare(
    'SELECT o.*, u.first_name, u.last_name, u.email,
            p.status AS latest_payment_status, p.transaction_reference, p.proof_path, p.submitted_at
     FROM orders o
     INNER JOIN users u ON u.id = o.user_id
     LEFT JOIN payments p ON p.id = (
        SELECT MAX(p2.id) FROM payments p2 WHERE p2.order_id = o.id
     )
     WHERE o.id = :order_id'
);
$query->execute(['order_id' => (int)$orderId]);
$order = $query->fetch(PDO::FETCH_ASSOC);
if (!$order || empty($order['proof_path'])) {
    cvcarts_flash('error', 'Payment proof not found for this order.');
    cvcarts_redirect(cvcarts_url('/admin/order-status/index.php'));
}
$proofUrl = cvcarts_url('/api/payments/proof.php?order_id=' . (int)$orderId);
$backUrl = cvcarts_url('/admin/order-status/index.php?view=' . (int)$orderId);
$flashes = cvcarts_get_flash();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?= cvcarts_favicon_tags() ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CVCarts | Payment Proof</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= cvcarts_h(cvcarts_url('/assets/css/shared/shared.css?v=' . filemtime(__DIR__ . '/../../assets/css/shared/shared.css'))) ?>">
    <link rel="stylesheet" href="<?= cvcarts_h(cvcarts_url('/assets/css/admin/order-details-modal.css')) ?>">
    <style>
        .proof-layout { display:grid; grid-template-columns:minmax(0,1.6fr) minmax(280px,.7fr); gap:18px; }
        .proof-viewer { min-height:480px; display:grid; place-items:center; border:1px solid var(--border); border-radius:12px; background:#f4f8f5; overflow:hidden; }
        .proof-viewer img { display:block; width:100%; max-height:72vh; object-fit:contain; background:#fff; }
        .proof-actions { display:flex; flex-wrap:wrap; gap:8px; margin-top:16px; }
        @media(max-width:900px){ .proof-layout{grid-template-columns:1fr}.proof-viewer{min-height:340px} }
    </style>
</head>
<body>
<?php cvcarts_admin_header($user, $alerts); ?>
<div class="app-layout">
    <?php cvcarts_admin_sidebar('order-status'); ?>
    <main class="main-content">
        <div class="page-heading">
            <div><h1>Payment Proof</h1><p>Review the uploaded proof and transaction details.</p></div>
            <a class="btn btn-secondary" href="<?= cvcarts_h($backUrl) ?>"><i class="bi bi-arrow-left"></i> Back</a>
        </div>
        <?php foreach ($flashes as $flash): ?>
            <div class="flash-message <?= $flash['type'] === 'error' ? 'error' : '' ?>" role="status"><?= cvcarts_h($flash['message']) ?></div>
        <?php endforeach; ?>
        <section class="proof-layout">
            <article class="panel">
                <div class="proof-viewer">
                    <?php if (preg_match('/\.pdf$/i', (string)$order['proof_path'])): ?>
                        <object data="<?= cvcarts_h($proofUrl) ?>" type="application/pdf" style="width:100%;height:72vh"><p><a href="<?= cvcarts_h($proofUrl) ?>" target="_blank" rel="noopener">Open payment proof PDF</a></p></object>
                    <?php else: ?>
                        <img src="<?= cvcarts_h($proofUrl) ?>" alt="Payment proof for <?= cvcarts_h($order['reference_number']) ?>">
                    <?php endif; ?>
                </div>
            </article>
            <aside class="panel">
                <div class="panel-heading"><h2>Transaction Information</h2></div>
                <div class="info-list">
                    <div class="info-row"><strong>Order ID</strong><span><?= cvcarts_h($order['reference_number']) ?></span></div>
                    <div class="info-row"><strong>Customer name</strong><span><?= cvcarts_h(trim($order['first_name'] . ' ' . $order['last_name'])) ?></span></div>
                    <div class="info-row"><strong>Payment method</strong><span><?= cvcarts_h($order['payment_method']) ?></span></div>
                    <div class="info-row"><strong>Payment amount</strong><span><?= cvcarts_format_money((float)$order['total_amount']) ?></span></div>
                    <div class="info-row"><strong>Payment date</strong><span><?= cvcarts_h(date('M j, Y g:i A', strtotime((string)($order['submitted_at'] ?: $order['created_at'])))) ?></span></div>
                    <div class="info-row"><strong>Verification status</strong><span><?= cvcarts_h($order['payment_status']) ?></span></div>
                    <div class="info-row"><strong>Transaction reference</strong><span><?= cvcarts_h($order['transaction_reference'] ?: $order['payment_reference'] ?: 'Not provided') ?></span></div>
                </div>
                <?php if ($order['payment_status'] === 'Pending Verification' && $order['order_status'] === 'Payment Verification'): ?>
                    <form method="post" class="proof-actions">
                        <input type="hidden" name="csrf_token" value="<?= cvcarts_h(cvcarts_csrf_token()) ?>">
                        <input type="hidden" name="payment_decision" value="approve">
                        <button class="btn" type="submit" data-confirm="Approve this payment proof?">Approve</button>
                        <button class="btn btn-danger" type="button" data-modal-open="reject-payment-proof">Reject</button>
                    </form>
                    <dialog id="reject-payment-proof" class="app-modal confirm-dialog">
                        <div class="modal-shell">
                            <header class="modal-header"><div><h2>Reject Payment</h2></div><button class="modal-close" type="button" data-modal-close aria-label="Close">×</button></header>
                            <form method="post" data-modal-form>
                                <div class="modal-body">
                                    <input type="hidden" name="csrf_token" value="<?= cvcarts_h(cvcarts_csrf_token()) ?>">
                                    <input type="hidden" name="payment_decision" value="reject">
                                    <div class="form-field"><label class="form-label" for="proof-rejection-reason">Rejection reason</label><textarea class="form-control" id="proof-rejection-reason" name="rejection_reason" maxlength="500" rows="4" required></textarea></div>
                                </div>
                                <footer class="modal-footer"><button class="btn btn-secondary" type="button" data-modal-close>Cancel</button><button class="btn btn-danger" type="submit">Reject Payment</button></footer>
                            </form>
                        </div>
                    </dialog>
                <?php endif; ?>
            </aside>
        </section>
    </main>
</div>
</body>
</html>
