<?php
require __DIR__ . '/../shared/guard.php';

$sourceValue = $_GET['src'] ?? '';
$source = is_string($sourceValue) ? trim($sourceValue) : '';
$nameValue = $_GET['name'] ?? 'Product image';
$name = is_string($nameValue) ? trim($nameValue) : 'Product image';
$scheme = strtolower((string) parse_url($source, PHP_URL_SCHEME));
$sourceIsValid = false;

if (strlen($source) <= 2048 && $source !== '') {
    foreach ([
        \Guinhawa\Web::url('assets/uploads/products/'),
        \Guinhawa\Web::url('shared/assets/products/'),
    ] as $prefix) {
        if (!str_starts_with($source, $prefix)) {
            continue;
        }

        $filename = substr($source, strlen($prefix));
        $sourceIsValid = preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,180}\.(?:png|jpe?g|webp|svg)\z/i', $filename) === 1
            && !str_contains($filename, '..');
        break;
    }

    if (!$sourceIsValid && in_array($scheme, ['http', 'https'], true)) {
        $sourceIsValid = filter_var($source, FILTER_VALIDATE_URL) !== false;
    }
    if (!$sourceIsValid && $scheme === 'blob') {
        $sourceIsValid = preg_match('#\Ablob:https?://[A-Za-z0-9.\-:]+/[A-Za-z0-9-]+\z#i', $source) === 1;
    }
}

if (!$sourceIsValid) {
    \Guinhawa\Web::abort(404, 'Image not found', 'This product image is unavailable.');
}

if (function_exists('mb_substr')) {
    $name = mb_substr($name !== '' ? $name : 'Product image', 0, 120);
} else {
    $name = substr($name !== '' ? $name : 'Product image', 0, 120);
}

$productsPage = 'admin/products.php';
if (($user['role'] ?? '') === 'inventory-staff') {
    $productsPage = 'inventory/products.php';
} elseif (in_array((string) ($user['role'] ?? ''), ['cashier', 'counter-staff'], true)) {
    $productsPage = 'cashier/products.php';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#00291c">
  <title>Product image &middot; Guinhawa Admin</title>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/theme-init.js?v=cleanup-20261122-2')) ?>"></script>
  <link rel="icon" type="image/png" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('assets/images/guinhawa-logo.png')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap5/css/bootstrap.min.css')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap-icons/bootstrap-icons.min.css')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/css/style.css?v=product-image-viewer-20261202-1')) ?>">
</head>
<body class="product-image-viewer-page">
  <main class="product-image-viewer">
    <header class="product-image-viewer__header">
      <a class="btn btn-outline-app" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url($productsPage)) ?>">
        <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to Products
      </a>
      <div class="product-image-viewer__heading">
        <h1>Product image</h1>
        <p><?= \Guinhawa\Web::e($name) ?></p>
      </div>
    </header>
    <section class="product-image-viewer__card" aria-label="Full-size product image">
      <div class="product-image-viewer__stage">
        <img src="<?= \Guinhawa\Web::e($source) ?>" alt="<?= \Guinhawa\Web::e($name) ?>">
      </div>
    </section>
  </main>
</body>
</html>
