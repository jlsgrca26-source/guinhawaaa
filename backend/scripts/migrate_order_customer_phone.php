<?php
/**
 * Add an optional customer phone number to sales and order receipts.
 *
 *   C:\xampp\php\php.exe backend\scripts\migrate_order_customer_phone.php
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

$table = Schema::t('orders');
$hasColumn = static function (string $column) use ($pdo, $dbName, $table): bool {
    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
    );
    $statement->execute([$dbName, $table, $column]);
    return (int) $statement->fetchColumn() > 0;
};

try {
    if (!$hasColumn('customer_phone')) {
        $pdo->exec(
            "ALTER TABLE `{$table}`
             ADD COLUMN customer_phone VARCHAR(40) NULL DEFAULT NULL AFTER customer",
        );
        echo "[add]  {$dbName}.{$table}.customer_phone\n";
    } else {
        echo "[skip] {$dbName}.{$table}.customer_phone already exists.\n";
    }

    echo "Customer phone migration complete on {$dbName}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Migration failed on {$dbName}: {$error->getMessage()}\n");
    exit(1);
}
