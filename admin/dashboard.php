<?php
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/pages/admin_chrome.php';

cvcarts_require_login('admin');

$db = cvcarts_db();
cvcarts_cleanup_expired_student_registrations($db);
$user = cvcarts_user();

$alerts = cvcarts_admin_alerts($db);
$flashes = cvcarts_get_flash();

/* =========================================
   GLOBAL MONTH AND YEAR FILTER
========================================= */

$currentDate = new DateTimeImmutable('today');
$currentYear = (int)$currentDate->format('Y');
$currentMonth = (int)$currentDate->format('n');

$firstOrderYear = $db->query(
    'SELECT MIN(YEAR(created_at)) FROM orders'
)->fetchColumn();

$firstYear = $firstOrderYear === null
    ? $currentYear
    : min((int)$firstOrderYear, $currentYear);

$monthInput = filter_var(
    $_GET['month'] ?? $currentMonth,
    FILTER_VALIDATE_INT
);

$yearInput = filter_var(
    $_GET['year'] ?? $currentYear,
    FILTER_VALIDATE_INT
);

$selectedMonth = (
    $monthInput !== false &&
    $monthInput >= 1 &&
    $monthInput <= 12
) ? $monthInput : $currentMonth;

$selectedYear = (
    $yearInput !== false &&
    $yearInput >= $firstYear &&
    $yearInput <= $currentYear
) ? $yearInput : $currentYear;

$monthStart = new DateTimeImmutable(
    sprintf('%04d-%02d-01', $selectedYear, $selectedMonth)
);

$monthEnd = $monthStart->modify('+1 month');

$rangeStart = $monthStart->format('Y-m-d H:i:s');
$rangeEnd = $monthEnd->format('Y-m-d H:i:s');

$selectedMonthName = $monthStart->format('F');

/* =========================================
   DASHBOARD STATISTICS
========================================= */

$statsQuery = $db->prepare(
    "SELECT
        COUNT(*) AS total_orders,

        COALESCE(
            SUM(CASE
                WHEN order_status = 'Pending'
                THEN 1 ELSE 0
            END), 0
        ) AS pending_orders
     FROM orders

     WHERE created_at >= :start
       AND created_at < :end"
);

$statsQuery->execute([
    'start' => $rangeStart,
    'end' => $rangeEnd
]);

$monthlyOrderStats = $statsQuery->fetch(PDO::FETCH_ASSOC) ?: [];

$stats = [
    'students' => (int)$db->query(
        "SELECT COUNT(*) FROM users
         WHERE role = 'student'
           AND is_verified = 1
           AND email_verified_at IS NOT NULL
           AND registration_status = 'completed'"
    )->fetchColumn(),

    'products' => (int)$db->query(
        "SELECT COUNT(*) FROM products WHERE is_active = 1 AND deleted_at IS NULL"
    )->fetchColumn(),

    'orders' => (int)($monthlyOrderStats['total_orders'] ?? 0),

    'pending' => (int)($monthlyOrderStats['pending_orders'] ?? 0),

    'verified' => 0,

    'ready' => 0,

    'claimed' => 0,
];

/* VERIFIED PAYMENTS */

$verifiedQuery = $db->prepare(
    "SELECT COUNT(*)
     FROM orders
     WHERE payment_status = 'Paid'
       AND order_status <> 'Cancelled'
       AND verified_at >= :start
       AND verified_at < :end"
);

$verifiedQuery->execute([
    'start' => $rangeStart,
    'end' => $rangeEnd
]);

$stats['verified'] = (int)$verifiedQuery->fetchColumn();

/* READY TO CLAIM */

$readyQuery = $db->prepare(
    "SELECT COUNT(*)
     FROM orders
     WHERE payment_status = 'Paid'
       AND order_status = 'Ready to Claim'
       AND verified_at >= :start
       AND verified_at < :end"
);

$readyQuery->execute([
    'start' => $rangeStart,
    'end' => $rangeEnd
]);

$stats['ready'] = (int)$readyQuery->fetchColumn();

/* CLAIMED ORDERS */

$claimedQuery = $db->prepare(
    "SELECT COUNT(*)
     FROM orders
     WHERE order_status = 'Claimed'
       AND claim_date >= :start
       AND claim_date < :end"
);

$claimedQuery->execute([
    'start' => $rangeStart,
    'end' => $rangeEnd
]);

$stats['claimed'] = (int)$claimedQuery->fetchColumn();

$bestProductsQuery = $db->prepare(
    "SELECT p.name, SUM(oi.quantity) AS quantity_sold, COUNT(DISTINCT o.id) AS order_count
     FROM orders o
     INNER JOIN order_items oi ON oi.order_id = o.id
     INNER JOIN products p ON p.id = oi.product_id
     WHERE o.payment_status = 'Paid'
       AND o.order_status NOT IN ('Cancelled', 'Payment Rejected')
       AND o.created_at >= :start AND o.created_at < :end
     GROUP BY p.id, p.name
     ORDER BY quantity_sold DESC, order_count DESC, p.name ASC
     LIMIT 3"
);
$bestProductsQuery->execute(['start' => $rangeStart, 'end' => $rangeEnd]);
$bestProducts = $bestProductsQuery->fetchAll(PDO::FETCH_ASSOC);

$topBuyersQuery = $db->prepare(
    "SELECT u.first_name, u.middle_name, u.last_name,
            COUNT(o.id) AS orders_placed,
            COALESCE(SUM(item_totals.quantity), 0) AS quantity_purchased,
            COALESCE(SUM(o.total_amount), 0) AS amount_spent
     FROM orders o
     INNER JOIN users u ON u.id = o.user_id AND u.role = 'student'
     LEFT JOIN (
         SELECT order_id, SUM(quantity) AS quantity
         FROM order_items GROUP BY order_id
     ) item_totals ON item_totals.order_id = o.id
     WHERE o.payment_status = 'Paid'
       AND o.order_status NOT IN ('Cancelled', 'Payment Rejected')
       AND o.created_at >= :start AND o.created_at < :end
     GROUP BY u.id, u.first_name, u.middle_name, u.last_name
     ORDER BY amount_spent DESC, orders_placed DESC, quantity_purchased DESC, u.id ASC
     LIMIT 3"
);
$topBuyersQuery->execute(['start' => $rangeStart, 'end' => $rangeEnd]);
$topBuyers = $topBuyersQuery->fetchAll(PDO::FETCH_ASSOC);

$statCards = [
    [
        'label' => 'Total Students',
        'value' => number_format($stats['students']),
        'scope' => '',
        'icon' => 'bi-people',
        'tone' => 'neutral',
    ],
    [
        'label' => 'Total Products',
        'value' => number_format($stats['products']),
        'scope' => '',
        'icon' => 'bi-box-seam',
        'tone' => 'neutral',
    ],
    [
        'label' => 'Total Orders',
        'value' => number_format($stats['orders']),
        'scope' => '',
        'icon' => 'bi-bag-check',
        'tone' => 'neutral',
    ],
    [
        'label' => 'Pending Orders',
        'value' => number_format($stats['pending']),
        'scope' => '',
        'icon' => 'bi-hourglass-split',
        'tone' => 'amber',
    ],
    [
        'label' => 'Ready to Claim',
        'value' => number_format($stats['ready']),
        'scope' => '',
        'icon' => 'bi-box2-heart',
        'tone' => 'blue',
    ],
    [
        'label' => 'Claimed Orders',
        'value' => number_format($stats['claimed']),
        'scope' => '',
        'icon' => 'bi-bag-check-fill',
        'tone' => 'emerald',
    ],
];

?>
<!DOCTYPE html>
<html lang="en" class="admin-responsive">

<head>
    <?= cvcarts_favicon_tags() ?>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>CVCarts | Admin Dashboard</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
        integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
        crossorigin="anonymous">

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet"
        integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+"
        crossorigin="anonymous">

    <link
        rel="stylesheet"
        href="<?php echo cvcarts_h(cvcarts_url('/assets/css/shared/shared.css?v=' . filemtime(__DIR__ . '/../assets/css/shared/shared.css'))); ?>"
    >

    <link
        rel="stylesheet"
        href="<?php echo cvcarts_h(cvcarts_url('/assets/css/admin/dashboard.css?v=' . filemtime(__DIR__ . '/../assets/css/admin/dashboard.css'))); ?>"
    >
</head>

<body class="admin-dashboard-page">

<?php cvcarts_admin_header($user, $alerts); ?>

<div class="app-layout">

    <?php cvcarts_admin_sidebar('dashboard'); ?>

    <main class="main-content">

        <!-- =====================================
             PAGE HEADING
        ====================================== -->

        <div class="page-heading">

            <div class="dashboard-heading-copy">
                <h1>Admin Dashboard</h1>

                <p>
                    Welcome back,
                    <?php
                    echo cvcarts_h(
                        trim($user['first_name'] . ' ' . $user['last_name'])
                    );
                    ?>.
                </p>
            </div>

            <!-- GLOBAL MONTH AND YEAR FILTER -->

            <form
                class="dashboard-filter"
                data-filter-form
                method="get"
                action="<?php echo cvcarts_h(cvcarts_url('/admin/dashboard.php')); ?>"
            >

                <label
                    class="dashboard-filter-field"
                    for="dashboard-month"
                >
                    <span>Month</span>

                    <select
                        class="select-control"
                        id="dashboard-month"
                        name="month"
                    >

                        <?php for ($month = 1; $month <= 12; $month++): ?>

                            <option
                                value="<?php echo $month; ?>"
                                <?php echo $selectedMonth === $month ? 'selected' : ''; ?>
                            >
                                <?php
                                echo cvcarts_h(
                                    date('F', mktime(0, 0, 0, $month, 1))
                                );
                                ?>
                            </option>

                        <?php endfor; ?>

                    </select>
                </label>

                <label
                    class="dashboard-filter-field"
                    for="dashboard-year"
                >
                    <span>Year</span>

                    <select
                        class="select-control"
                        id="dashboard-year"
                        name="year"
                    >

                        <?php for ($year = $currentYear; $year >= $firstYear; $year--): ?>

                            <option
                                value="<?php echo $year; ?>"
                                <?php echo $selectedYear === $year ? 'selected' : ''; ?>
                            >
                                <?php echo $year; ?>
                            </option>

                        <?php endfor; ?>

                    </select>
                </label>

                <div class="filter-actions">
                    <button class="btn" type="submit" data-loading-label="Applying…">Apply Filters</button>
                    <a class="btn btn-secondary" data-filter-reset href="<?php echo cvcarts_h(cvcarts_url('/admin/dashboard.php')); ?>">Reset Filters</a>
                </div>

            </form>

        </div>

        <!-- =====================================
             FLASH ALERTS
        ====================================== -->

        <?php foreach ($flashes as $flash): ?>

            <div
                class="note-box"
                data-app-alert="true"
                data-alert-type="<?php echo cvcarts_h($flash['type']); ?>"
                data-alert-title="<?php
                    echo $flash['type'] === 'error'
                        ? 'Something Went Wrong'
                        : ($flash['type'] === 'warning' ? 'Warning' : 'Success');
                ?>"
                data-alert-message="<?php echo cvcarts_h($flash['message']); ?>"
                role="status"
            >

                <div class="note-icon">✓</div>

                <div>
                    <h3><?php echo cvcarts_h(ucfirst($flash['type'])); ?></h3>

                    <p><?php echo cvcarts_h($flash['message']); ?></p>
                </div>

            </div>

        <?php endforeach; ?>

        <section class="dashboard-statistics" aria-label="Performance metrics">
            <div class="stats-grid">
                <?php foreach ($statCards as $card): ?>
                    <article class="stat-card stat-card-<?php echo cvcarts_h($card['tone']); ?>">
                        <div class="stat-card-heading">
                            <p><?php echo cvcarts_h($card['label']); ?></p>
                            <span class="stat-card-icon" aria-hidden="true">
                                <i class="bi <?php echo cvcarts_h($card['icon']); ?>"></i>
                            </span>
                        </div>
                        <div class="stat-card-value">
                            <h3><?php echo cvcarts_h($card['value']); ?></h3>
                            <?php if ($card['scope'] !== ''): ?>
                                <span class="stat-scope"><?php echo cvcarts_h($card['scope']); ?></span>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>

        <div class="dashboard-content-grid">
            <div class="dashboard-left-column">
                <section class="panel dashboard-panel leaderboard-panel" aria-labelledby="products-ranking-title">
                    <div class="panel-heading dashboard-panel-heading">
                        <div><h2 id="products-ranking-title">Top 3 Best-Selling Products</h2><p><?= cvcarts_h($selectedMonthName . ' ' . $selectedYear) ?></p></div>
                        <span class="panel-heading-icon" aria-hidden="true"><i class="bi bi-trophy"></i></span>
                    </div>
                    <div class="ranking-list">
                        <?php for ($rank = 1; $rank <= 3; $rank++): ?>
                            <?php $product = $bestProducts[$rank - 1] ?? null; ?>
                            <article class="ranking-row <?= $product ? '' : 'ranking-row-empty' ?>">
                                <span class="ranking-badge ranking-badge-<?= $rank ?>">#<?= $rank ?></span>
                                <?php if ($product): ?>
                                    <div class="ranking-main"><strong><?= cvcarts_h($product['name']) ?></strong><span><?= number_format((int)$product['quantity_sold']) ?> items · <?= number_format((int)$product['order_count']) ?> orders</span></div>
                                <?php else: ?>
                                    <div class="ranking-main"><strong><?= $rank === 1 && !$bestProducts ? 'No sales yet' : 'No ranked product' ?></strong><span>For this month</span></div>
                                <?php endif; ?>
                            </article>
                        <?php endfor; ?>
                    </div>
                </section>
            </div>
            <div class="dashboard-right-column">
                <section class="panel dashboard-panel leaderboard-panel" aria-labelledby="buyers-ranking-title">
                    <div class="panel-heading dashboard-panel-heading">
                        <div><h2 id="buyers-ranking-title">Top 3 Student Buyers</h2><p><?= cvcarts_h($selectedMonthName . ' ' . $selectedYear) ?></p></div>
                        <span class="panel-heading-icon" aria-hidden="true"><i class="bi bi-award"></i></span>
                    </div>
                    <div class="ranking-list">
                        <?php for ($rank = 1; $rank <= 3; $rank++): ?>
                            <?php $buyer = $topBuyers[$rank - 1] ?? null; ?>
                            <article class="ranking-row <?= $buyer ? '' : 'ranking-row-empty' ?>">
                                <span class="ranking-badge ranking-badge-<?= $rank ?>">#<?= $rank ?></span>
                                <?php if ($buyer): ?>
                                    <div class="ranking-main">
                                        <strong><?= cvcarts_h(trim($buyer['first_name'] . ' ' . ($buyer['middle_name'] ? $buyer['middle_name'] . ' ' : '') . $buyer['last_name'])) ?></strong>
                                        <span><?= number_format((int)$buyer['orders_placed']) ?> orders · <?= number_format((int)$buyer['quantity_purchased']) ?> items</span>
                                    </div>
                                    <strong class="ranking-total currency-cell"><?= cvcarts_h(cvcarts_format_money((float)$buyer['amount_spent'])) ?></strong>
                                <?php else: ?>
                                    <div class="ranking-main"><strong><?= $rank === 1 && !$topBuyers ? 'No buyers yet' : 'No ranked buyer' ?></strong><span>For this month</span></div>
                                <?php endif; ?>
                            </article>
                        <?php endfor; ?>
                    </div>
                </section>
            </div>
        </div>

    </main>

</div>

</body>
</html>