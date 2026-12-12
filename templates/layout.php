<?php
use Fms\Auth;
use Fms\Http;

$role = Auth::role();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$nav = match ($role) {
    'Owner' => [
        '/owner/materials' => '📦 Raw Material',
        '/owner/products' => '🧱 Products',
        '/owner/payments' => '💰 Payments',
        '/owner/workers' => '👷 Manage Workers',
        '/owner/reports' => '📄 Reports',
    ],
    'Manager' => [
        '/factory/production' => 'Record production',
        '/factory/usage' => 'Material usage',
    ],
    'Sales Person' => [
        '/sales/new' => '🛒 New Sale',
        '/sales/customers' => '👥 Customers',
        '/sales/products' => '📦 Products',
        '/sales/history' => '📋 Sales History',
        '/sales/returns' => '↩ Returns',
    ],
    'Administrator' => [
        '/admin/users' => '👥 Manage Users',
        '/admin/accounts' => '🔑 Admin Accounts',
        '/admin/reports' => '📄 Reports',
        '/admin/backup' => '💾 Backup',
    ],
    default => [],
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= Http::e($title ?? 'Factory Management System') ?></title>
    <link rel="stylesheet" href="<?= Http::e(Http::url('/assets/app.css')) ?>">
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<?php if ($nav === []): ?>
<main id="main" class="auth-shell">
    <?php foreach (Http::flashes() as $flash): ?>
        <div class="alert <?= Http::e($flash['type']) ?>"<?= in_array($flash['type'], ['success', 'deleted'], true) ? ' data-auto-dismiss' : '' ?> role="status"><?= Http::e($flash['message']) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
</main>
<?php else: ?>
<div class="shell">
    <aside class="sidebar" aria-label="Sections">
        <div class="brand">
            <strong>Factory Management</strong>
            <span><?= Http::e($role) ?></span>
        </div>
        <?php foreach ($nav as $href => $label): ?>
            <a href="<?= Http::e(Http::url($href)) ?>"<?= rtrim($path, '/') === rtrim(Http::basePath() . $href, '/') ? ' aria-current="page"' : '' ?>><?= Http::e($label) ?></a>
        <?php endforeach; ?>
        <form method="post" action="<?= Http::e(Http::url('/logout')) ?>">
            <?= Http::csrfField() ?>
            <button class="linkish" type="submit"><span aria-hidden="true">⏻</span><span>Log out</span></button>
        </form>
    </aside>
    <div class="workspace">
        <header class="topbar">
            <div>
                <button class="menu-toggle" type="button" data-menu aria-expanded="false">Menu</button>
                <h1><?= Http::e($title ?? '') ?></h1>
            </div>
            <p class="who"><?= Http::e(Auth::user()['name'] ?? Auth::username()) ?></p>
        </header>
        <main id="main">
            <?php foreach (Http::flashes() as $flash): ?>
                <div class="alert <?= Http::e($flash['type']) ?>"<?= in_array($flash['type'], ['success', 'deleted'], true) ? ' data-auto-dismiss' : '' ?> role="status"><?= Http::e($flash['message']) ?></div>
            <?php endforeach; ?>
            <?= $content ?>
            <?php if ($role === 'Sales Person' && rtrim($path, '/') !== rtrim(Http::basePath() . '/sales', '/')): ?>
                <p class="page-back"><a class="button secondary" href="<?= Http::e(Http::url('/sales')) ?>">Back</a></p>
            <?php endif; ?>
        </main>
    </div>
</div>
<?php endif; ?>
<script src="<?= Http::e(Http::url('/assets/app.js')) ?>"></script>
</body>
</html>
