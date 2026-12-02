<?php
/**
 * Add products.manufactured_date for existing installations.
 *
 * Safe to run repeatedly: it only adds the column when missing.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This migration script can only be run from the command line.\n");
}

require __DIR__ . '/../bootstrap.php';

use Guinhawa\Database;

$column = Database::fetchOne(
    'SELECT COUNT(*) AS total
     FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
    ['products', 'manufactured_date'],
);

if ((int) ($column['total'] ?? 0) > 0) {
    echo "[skip] products.manufactured_date already exists.\n";
    exit(0);
}

Database::execute('ALTER TABLE products ADD COLUMN manufactured_date DATE NULL AFTER sack_weight_kg');
echo "[add]  products.manufactured_date\n";
