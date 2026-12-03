<?php
/**
 * Session and role guard for the organized dashboard folders.
 *
 * Every page in admin/, inventory/ and cashier/ starts by including this file.
 * It checks the shared PHP session, forces a temporary password to be replaced,
 * and verifies that the signed-in role may open the requested folder and page.
 */

declare(strict_types=1);

require __DIR__ . '/../backend/bootstrap.php';

use Guinhawa\AccountService;
use Guinhawa\Auth;
use Guinhawa\Web;

Web::boot($config);

$script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
$area = basename(dirname($script));
$page = basename($script, '.php');

$areaRoles = [
    'admin' => ['admin'],
    'inventory' => ['admin', 'inventory-staff'],
    'cashier' => ['cashier', 'counter-staff'],
];

$areaPages = [
    'admin' => [
        'index', 'products', 'product-image', 'inventory', 'stock-in', 'stock-out', 'suppliers',
        'transactions', 'history', 'accounts', 'archived-staff', 'reports', 'settings',
    ],
    'inventory' => [
        'index', 'products', 'inventory', 'stock-in', 'stock-out', 'history',
        'attendance', 'settings',
    ],
    'cashier' => [
        'index', 'sacks', 'products', 'transactions', 'attendance', 'settings',
    ],
];

if (!isset($areaPages[$area]) || !in_array($page, $areaPages[$area], true)) {
    Web::abort(404, 'Page not found', 'That page does not exist.');
}

$user = Auth::user();
if (!$user) {
    if (!AccountService::adminExists()) {
        Web::setupRequired();
    }
    $target = $area . '/' . $page . '.php';
    Web::go(Web::url('login/index.php') . '?expired=1&redirect=' . rawurlencode($target));
}

if (!empty($user['mustChangePassword'])) {
    Web::go(Web::url('login/change-password.php?required=1'));
}

$role = (string) ($user['role'] ?? '');
$allowedRoles = $areaRoles[$area];
if ($area === 'admin' && $page === 'product-image') {
    $allowedRoles = ['admin', 'inventory-staff', 'cashier', 'counter-staff'];
}
if (!in_array($role, $allowedRoles, true)) {
    Web::abort(403, 'Access denied', 'Your account cannot open that page.');
}

// Release the PHP session file lock before rendering HTML so follow-up asset
// and API requests do not wait behind page output.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
