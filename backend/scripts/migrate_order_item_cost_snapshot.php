<?php
/**
 * Add nullable historical cost snapshot columns to order_items.
 *
 * Keeps all historical sales rows untouched (NULL cost snapshot means legacy
 * sale without a captured point-in-time cost), while new POS checkouts record
 * exact variant/unit cost at the time of sale.
 *
 *   C:\xampp\php\php.exe backend\scripts\migrate_order_item_cost_snapshot.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This migration script can only be run from the command line.\n");
}

require __DIR__ . '/../bootstrap.php';

use Guinhawa\Schema;

$targetDb = null;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--db=')) {
        $targetDb = trim(substr($arg, 5));
    }
}

$dbCfg = $config['db'];
$dbName = $targetDb ?: $dbCfg['name'];
$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $dbCfg['host'],
    (int) $dbCfg['port'],
    $dbName,
    $dbCfg['charset'] ?? 'utf8mb4',
);
$pdo = new PDO($dsn, $dbCfg['user'], $dbCfg['password'] ?? '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$table = Schema::t('order_items');

$hasColumn = static function (string $col) use ($pdo, $dbName, $table): bool {
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
    );
    $st->execute([$dbName, $table, $col]);
    return (int) $st->fetchColumn() > 0;
};

try {
    if (!$hasColumn('unit_cost_at_sale')) {
        $pdo->exec(
            "ALTER TABLE `{$table}`
             ADD COLUMN unit_cost_at_sale DECIMAL(12,2) NULL DEFAULT NULL AFTER total",
        );
        echo "[add]  {$dbName}.{$table}.unit_cost_at_sale\n";
    } else {
        echo "[skip] {$dbName}.{$table}.unit_cost_at_sale already exists.\n";
    }

    if (!$hasColumn('line_cost_basis')) {
        $pdo->exec(
            "ALTER TABLE `{$table}`
             ADD COLUMN line_cost_basis VARCHAR(32) NULL DEFAULT NULL AFTER unit_cost_at_sale",
        );
        echo "[add]  {$dbName}.{$table}.line_cost_basis\n";
    } else {
        echo "[skip] {$dbName}.{$table}.line_cost_basis already exists.\n";
    }

    echo "Order item cost snapshot migration complete on {$dbName}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Migration failed on {$dbName}: {$error->getMessage()}\n");
    exit(1);
}
