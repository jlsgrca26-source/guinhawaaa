<?php
/**
 * Idempotent development & demonstration database seeder for Guinhawa Poultry Supply.
 *
 * Targets a dedicated development database (`guinhawa_dev_db` by default) and
 * refuses to run against the live `guinhawa_db` database to protect genuine
 * business records.
 *
 * Usage:
 *   C:\xampp\php\php.exe backend\scripts\seed_dev_data.php
 *   C:\xampp\php\php.exe backend\scripts\seed_dev_data.php --db=guinhawa_dev_db
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This seed script can only be run from the command line.\n");
}

date_default_timezone_set('Asia/Manila');

$config = require __DIR__ . '/../config/config.php';

$targetDb = getenv('GUINHAWA_DEV_DB_NAME') ?: 'guinhawa_dev_db';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--db=')) {
        $targetDb = trim(substr($arg, 5));
    }
}

if (!preg_match('/^[a-zA-Z0-9_]+$/', $targetDb)) {
    fwrite(STDERR, "Invalid database name: {$targetDb}\n");
    exit(1);
}

// Safety guard: only permit clearly marked dev/test databases.
if (!preg_match('/(?:_dev|_test|dev_db|test_db)$/i', $targetDb)) {
    fwrite(
        STDERR,
        "Refusing to seed '{$targetDb}'. Target database name must end with '_dev', '_test', 'dev_db', or 'test_db'.\n"
    );
    exit(1);
}

$db = $config['db'];
$serverDsn = sprintf('mysql:host=%s;port=%d;charset=%s', $db['host'], $db['port'], $db['charset']);

try {
    $pdo = new PDO($serverDsn, $db['user'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $pdo->exec(
        "CREATE DATABASE IF NOT EXISTS `{$targetDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    );
    $pdo->exec("USE `{$targetDb}`");

    // Ensure canonical schema exists in the dev database without dropping anything.
    $schemaSql = file_get_contents(__DIR__ . '/../schema.sql');
    if ($schemaSql === false) {
        throw new RuntimeException('Unable to read backend/schema.sql');
    }
    // Strip SQL line comments before splitting statements so leading comment
    // headers never cause the first CREATE TABLE statement to be skipped.
    $cleanSql = preg_replace('/^\s*--.*$/m', '', $schemaSql) ?? $schemaSql;
    $statements = array_filter(
        array_map('trim', preg_split('/;\s*(?:\r?\n|$)/', $cleanSql) ?: []),
        static fn (string $stmt): bool => $stmt !== '',
    );
    foreach ($statements as $stmt) {
        $pdo->exec($stmt);
    }

    $pdo->beginTransaction();

    // 1. Store settings
    $pdo->exec(
        'INSERT IGNORE INTO settings
            (id, store_name, owner, email, phone, address, business_hours, receipt_footer, low_stock_threshold)
         VALUES
            (1, "Guinhawa Poultry Supply (Dev)", "Juan Dela Cruz", "dev-store@guinhawa.local", "0917-555-0100",
             "Guinhawa, Malolos, Bulacan", "8:00 AM - 5:00 PM", "Thank you for supporting local poultry farmers!", 10)'
    );

    // 2. Users (Admin, Inventory Staff, Cashier)
    $users = [
        ['admin', 'active', 'devadmin', 'DEV-ADM-01', null, 'Dev Administrator', 'devadmin@guinhawa.local'],
        ['inventory-staff', 'active', 'devinventory', 'DEV-INV-01', 'STF-901', 'Maria Santos', 'devinv@guinhawa.local'],
        ['cashier', 'active', 'devcashier', 'DEV-CSH-01', 'STF-902', 'Pedro Reyes', 'devcashier@guinhawa.local'],
    ];
    $userIds = [];
    $defaultHash = password_hash('GuinhawaDev#2026', PASSWORD_DEFAULT);

    foreach ($users as [$role, $status, $username, $empCode, $staffCode, $fullName, $email]) {
        $existing = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $existing->execute([$username]);
        $row = $existing->fetch();
        if ($row) {
            $userIds[$username] = (int) $row['id'];
            continue;
        }
        $ins = $pdo->prepare(
            'INSERT INTO users
                (role, status, username, employee_code, staff_code, full_name, email, email_verified,
                 email_verified_at, password_hash, must_change_password, date_joined)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1, NOW(), ?, 0, CURDATE())'
        );
        $ins->execute([$role, $status, $username, $empCode, $staffCode, $fullName, $email, $defaultHash]);
        $userIds[$username] = (int) $pdo->lastInsertId();
    }

    // 3. Categories
    $categories = [
        ['Feeds', 1],
        ['Vitamins', 2],
        ['Supplements', 3],
        ['Medicine', 4],
        ['Accessories', 5],
        ['Egg Trays', 6],
    ];
    $catStmt = $pdo->prepare('INSERT IGNORE INTO product_categories (name, sort_order, active) VALUES (?, ?, 1)');
    foreach ($categories as [$catName, $sortOrder]) {
        $catStmt->execute([$catName, $sortOrder]);
    }

    // 4. Suppliers
    $suppliers = [
        ['SUP-DEV-001', 'Bulacan Feedmills Corp.', '0917-220-1001', 'orders@bulacanfeeds.example', 'Malolos, Bulacan'],
        ['SUP-DEV-002', 'AgriVet Poultry Solutions', '0917-220-1002', 'sales@agrivet.example', 'Plaridel, Bulacan'],
        ['SUP-DEV-003', 'San Miguel Agri Supply', '0917-220-1003', 'supply@sanmiguelagri.example', 'Baliwag, Bulacan'],
        ['SUP-DEV-004', 'Guinhawa Hatchery & Trays', '0917-220-1004', 'trays@guinhawahatchery.example', 'Guiguinto, Bulacan'],
    ];
    $supplierIds = [];
    foreach ($suppliers as [$code, $name, $contact, $email, $address]) {
        $sel = $pdo->prepare('SELECT id FROM suppliers WHERE code = ? LIMIT 1');
        $sel->execute([$code]);
        $row = $sel->fetch();
        if ($row) {
            $supplierIds[$code] = (int) $row['id'];
            continue;
        }
        $ins = $pdo->prepare('INSERT INTO suppliers (code, name, contact, email, address) VALUES (?, ?, ?, ?, ?)');
        $ins->execute([$code, $name, $contact, $email, $address]);
        $supplierIds[$code] = (int) $pdo->lastInsertId();
    }

    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
    $daysFromToday = static fn (int $offset): string => $today->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');

    // 5. Realistic poultry supply products — each with a distinct expiry date
    // covering expired (< 0), near-expiry (1..30 days), and fresh (> 30 days).
    // Feed costs use net sack cost after a PHP 100 supplier discount; kilogram
    // retail prices add PHP 15/kg and sack wholesale prices add PHP 100/sack.
    $products = [
        [
            'sku' => 'DEV-FD-001',
            'name' => 'Integra 1000 Chick Booster',
            'category' => 'Feeds',
            'cost' => 33.60,
            'min' => 10,
            'sack_kg' => 50.0,
            'supplier_code' => 'SUP-DEV-001',
            'received' => $daysFromToday(-28),
            'expiry' => $daysFromToday(14), // near expiry
            'variants' => [
                ['A', 'Kilograms', 48.60, 18.0, 10],
                ['B', 'Sacks', 1780.00, 12.0, 4],
            ],
            'image' => 'feed-sack.svg',
        ],
        [
            'sku' => 'DEV-FD-002',
            'name' => 'Layer Mash 16% Crumble',
            'category' => 'Feeds',
            'cost' => 28.40,
            'min' => 10,
            'sack_kg' => 50.0,
            'supplier_code' => 'SUP-DEV-001',
            'received' => $daysFromToday(-18),
            'expiry' => $daysFromToday(95), // fresh
            'variants' => [
                ['A', 'Kilograms', 43.40, 26.0, 10],
                ['B', 'Sacks', 1520.00, 15.0, 5],
            ],
            'image' => 'feed-sack.svg',
        ],
        [
            'sku' => 'DEV-FD-003',
            'name' => 'Broiler Finisher Pellets',
            'category' => 'Feeds',
            'cost' => 30.20,
            'min' => 8,
            'sack_kg' => 50.0,
            'supplier_code' => 'SUP-DEV-003',
            'received' => $daysFromToday(-14),
            'expiry' => $daysFromToday(140), // fresh
            'variants' => [
                ['A', 'Kilograms', 45.20, 0.0, 10], // 0 kg retail, sealed sacks available
                ['B', 'Sacks', 1610.00, 9.0, 4],
            ],
            'image' => 'feed-sack.svg',
        ],
        [
            'sku' => 'DEV-FD-004',
            'name' => 'Cracked Corn Mix 25kg',
            'category' => 'Feeds',
            'cost' => 31.20,
            'min' => 8,
            'sack_kg' => 25.0,
            'supplier_code' => 'SUP-DEV-003',
            'received' => $daysFromToday(-22),
            'expiry' => $daysFromToday(22), // near expiry
            'variants' => [
                ['A', 'Kilograms', 46.20, 12.5, 8],
                ['B', 'Sacks', 880.00, 10.0, 4],
            ],
            'image' => 'feed-sack.svg',
        ],
        [
            'sku' => 'DEV-VT-001',
            'name' => 'Electrolyte Poultry Powder 100g',
            'category' => 'Vitamins',
            'cost' => 45.00,
            'min' => 12,
            'sack_kg' => 0.0,
            'supplier_code' => 'SUP-DEV-002',
            'received' => $daysFromToday(-90),
            'expiry' => $daysFromToday(-8), // expired
            'variants' => [['A', 'Packs', 70.00, 9.0, 12]],
            'image' => 'vitamins.svg',
        ],
        [
            'sku' => 'DEV-VT-002',
            'name' => 'Vetracin Gold Poultry Sachet',
            'category' => 'Vitamins',
            'cost' => 22.00,
            'min' => 15,
            'sack_kg' => 0.0,
            'supplier_code' => 'SUP-DEV-002',
            'received' => $daysFromToday(-35),
            'expiry' => $daysFromToday(7), // near expiry
            'variants' => [['A', 'Packs', 35.00, 32.0, 15]],
            'image' => 'vitamins.svg',
        ],
        [
            'sku' => 'DEV-SP-001',
            'name' => 'Calcium + D3 Shell Booster 1L',
            'category' => 'Supplements',
            'cost' => 195.00,
            'min' => 6,
            'sack_kg' => 0.0,
            'supplier_code' => 'SUP-DEV-002',
            'received' => $daysFromToday(-10),
            'expiry' => $daysFromToday(210), // fresh
            'variants' => [['A', 'Bottles', 280.00, 14.0, 6]],
            'image' => 'vitamins.svg',
        ],
        [
            'sku' => 'DEV-SP-002',
            'name' => 'Probiotic Gut Guard 500g',
            'category' => 'Supplements',
            'cost' => 160.00,
            'min' => 8,
            'sack_kg' => 0.0,
            'supplier_code' => 'SUP-DEV-002',
            'received' => $daysFromToday(-60),
            'expiry' => $daysFromToday(-3), // expired
            'variants' => [['A', 'Packs', 235.00, 5.0, 8]],
            'image' => 'vitamins.svg',
        ],
        [
            'sku' => 'DEV-MD-001',
            'name' => 'Coccidiostat Oral Solution 250mL',
            'category' => 'Medicine',
            'cost' => 210.00,
            'min' => 5,
            'sack_kg' => 0.0,
            'supplier_code' => 'SUP-DEV-002',
            'received' => $daysFromToday(-12),
            'expiry' => $daysFromToday(185), // fresh
            'variants' => [['A', 'Bottles', 310.00, 11.0, 5]],
            'image' => 'vitamins.svg',
        ],
        [
            'sku' => 'DEV-MD-002',
            'name' => 'Respiratory Poultry Drops 60mL',
            'category' => 'Medicine',
            'cost' => 95.00,
            'min' => 8,
            'sack_kg' => 0.0,
            'supplier_code' => 'SUP-DEV-002',
            'received' => $daysFromToday(-20),
            'expiry' => $daysFromToday(28), // near expiry
            'variants' => [['A', 'Bottles', 145.00, 7.0, 8]],
            'image' => 'vitamins.svg',
        ],
        [
            'sku' => 'DEV-AC-001',
            'name' => 'Automatic Bell Drinker 4L',
            'category' => 'Accessories',
            'cost' => 185.00,
            'min' => 6,
            'sack_kg' => 0.0,
            'supplier_code' => 'SUP-DEV-004',
            'received' => $daysFromToday(-7),
            'expiry' => $daysFromToday(365), // fresh (plastic warranty/shelf date)
            'variants' => [['A', 'Pieces', 265.00, 18.0, 6]],
            'image' => 'drinker.svg',
        ],
        [
            'sku' => 'DEV-ET-001',
            'name' => '30-Cell Molded Egg Tray',
            'category' => 'Egg Trays',
            'cost' => 12.00,
            'min' => 40,
            'sack_kg' => 0.0,
            'supplier_code' => 'SUP-DEV-004',
            'received' => $daysFromToday(-5),
            'expiry' => $daysFromToday(450), // fresh
            'variants' => [['A', 'Trays', 20.00, 120.0, 40]],
            'image' => 'egg-tray.svg',
        ],
    ];

    $productIds = [];
    $actorId = $userIds['devadmin'];
    $invActorId = $userIds['devinventory'];
    $cashierId = $userIds['devcashier'];

    foreach ($products as $index => $item) {
        $sel = $pdo->prepare('SELECT id FROM products WHERE sku = ? LIMIT 1');
        $sel->execute([$item['sku']]);
        $existing = $sel->fetch();

        $supplierName = '';
        foreach ($suppliers as [$sCode, $sName]) {
            if ($sCode === $item['supplier_code']) {
                $supplierName = $sName;
                break;
            }
        }
        $supplierId = $supplierIds[$item['supplier_code']] ?? null;

        if ($existing) {
            $productId = (int) $existing['id'];
            $productIds[$item['sku']] = $productId;
            continue;
        }

        $ins = $pdo->prepare(
            'INSERT INTO products
                (sku, name, category, description, minimum, cost, sack_weight_kg,
                 expiration_date, received_date, supplier, supplier_id, image, source, awaiting_stock)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "dev_seed", 0)'
        );
        $ins->execute([
            $item['sku'],
            $item['name'],
            $item['category'],
            'Sample poultry supply record for development testing.',
            $item['min'],
            $item['cost'],
            $item['sack_kg'],
            $item['expiry'],
            $item['received'],
            $supplierName,
            $supplierId,
            $item['image'],
        ]);
        $productId = (int) $pdo->lastInsertId();
        $productIds[$item['sku']] = $productId;

        foreach ($item['variants'] as [$vKey, $unit, $price, $qty, $vMin]) {
            $vLabel = $vKey === 'A' ? 'Price A' : 'Price B';
            $pdo->prepare(
                'INSERT INTO product_variants
                    (product_id, variant_key, label, unit, price, minimum, quantity, stock_updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
            )->execute([$productId, $vKey, $vLabel, $unit, $price, $vMin, $qty]);

            if ($qty > 0) {
                $ref = sprintf('DEV-SI-%03d-%s', $index + 1, $vKey);
                $pdo->prepare(
                    'INSERT IGNORE INTO inventory_transactions
                        (legacy_source, transaction_type, direction, reference, product_id, variant_key,
                         product_name, unit, quantity, previous_stock, new_stock, supplier_id, supplier_name,
                         is_delivery, reason, remarks, user_label, actor_id, actor_type, movement_date)
                     VALUES ("application", "stock_in", "in", ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 1,
                             "Supplier delivery", "Development seed opening lot", "Maria Santos", ?, "employee", ?)'
                )->execute([
                    $ref,
                    $productId,
                    $vKey,
                    $item['name'],
                    $unit,
                    $qty,
                    $qty,
                    $supplierId,
                    $supplierName,
                    $invActorId,
                    $item['received'],
                ]);
                $movementId = (int) $pdo->lastInsertId();

                $pdo->prepare(
                    'INSERT IGNORE INTO product_batches
                        (product_id, variant_key, batch_no, quantity, received_date, expiration_date,
                         supplier_name, reference, movement_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $productId,
                    $vKey,
                    sprintf('LOT-DEV-%03d', $index + 1),
                    $qty,
                    $item['received'],
                    $item['expiry'],
                    $supplierName,
                    $ref,
                    $movementId ?: null,
                ]);
            }
        }
    }

    // 6. Sample POS sales across the last 7 days (Cash & GCash)
    $sampleSales = [
        ['DEV-RCP-001', 'DEV-TXN-001', -6, 'Cash', [
            ['DEV-FD-001', 'A', 'Integra 1000 Chick Booster', 'Feeds', 'Kilograms', 5.0, 48.60],
            ['DEV-ET-001', 'A', '30-Cell Molded Egg Tray', 'Egg Trays', 'Trays', 4.0, 20.00],
        ]],
        ['DEV-RCP-002', 'DEV-TXN-002', -5, 'GCash', [
            ['DEV-FD-002', 'B', 'Layer Mash 16% Crumble', 'Feeds', 'Sacks', 1.0, 1520.00],
        ]],
        ['DEV-RCP-003', 'DEV-TXN-003', -4, 'Cash', [
            ['DEV-SP-001', 'A', 'Calcium + D3 Shell Booster 1L', 'Supplements', 'Bottles', 2.0, 280.00],
            ['DEV-VT-002', 'A', 'Vetracin Gold Poultry Sachet', 'Vitamins', 'Packs', 3.0, 35.00],
        ]],
        ['DEV-RCP-004', 'DEV-TXN-004', -2, 'GCash', [
            ['DEV-FD-004', 'B', 'Cracked Corn Mix 25kg', 'Feeds', 'Sacks', 1.0, 880.00],
            ['DEV-AC-001', 'A', 'Automatic Bell Drinker 4L', 'Accessories', 'Pieces', 2.0, 265.00],
        ]],
        ['DEV-RCP-005', 'DEV-TXN-005', -1, 'Cash', [
            ['DEV-FD-001', 'B', 'Integra 1000 Chick Booster', 'Feeds', 'Sacks', 1.0, 1780.00],
            ['DEV-MD-001', 'A', 'Coccidiostat Oral Solution 250mL', 'Medicine', 'Bottles', 1.0, 310.00],
        ]],
        ['DEV-RCP-006', 'DEV-TXN-006', 0, 'Cash', [
            ['DEV-FD-002', 'A', 'Layer Mash 16% Crumble', 'Feeds', 'Kilograms', 4.5, 43.40],
            ['DEV-ET-001', 'A', '30-Cell Molded Egg Tray', 'Egg Trays', 'Trays', 5.0, 20.00],
        ]],
    ];

    foreach ($sampleSales as [$orderNo, $txnId, $dayOffset, $method, $lines]) {
        $chk = $pdo->prepare('SELECT id FROM orders WHERE order_no = ? LIMIT 1');
        $chk->execute([$orderNo]);
        if ($chk->fetch()) {
            continue;
        }

        $subtotal = 0.0;
        foreach ($lines as $line) {
            $subtotal += round($line[5] * $line[6], 2);
        }
        $orderDate = $daysFromToday($dayOffset);
        $pdo->prepare(
            'INSERT INTO orders
                (order_no, order_type, status, source, legacy_order_type, legacy_status, customer,
                 subtotal, discount, total, payment_method, amount_tendered, change_due,
                 cashier, user_id, staff_code, transaction_id, order_date)
             VALUES (?, "pos", "completed", "sales", "Walk-in", "Paid", "Walk-in Customer",
                     ?, 0, ?, ?, ?, 0, "Pedro Reyes", ?, "DEV-CSH-01", ?, ?)'
        )->execute([$orderNo, $subtotal, $subtotal, $method, $subtotal, $cashierId, $txnId, $orderDate]);
        $orderId = (int) $pdo->lastInsertId();

        foreach ($lines as [$sku, $vKey, $pName, $cat, $unit, $qty, $price]) {
            $pid = $productIds[$sku] ?? null;
            $pdo->prepare(
                'INSERT INTO order_items
                    (order_id, product_id, variant_key, product_name, category, unit, quantity, price, total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$orderId, $pid, $vKey, $pName, $cat, $unit, $qty, $price, round($qty * $price, 2)]);
        }
    }

    // 7. Sample audit logs (business + account) if none exist for dev seed
    $auditCheck = $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE details LIKE '%[dev_seed]%'")->fetchColumn();
    if ((int) $auditCheck === 0) {
        $auditIns = $pdo->prepare(
            'INSERT INTO audit_logs (category, actor, actor_type, actor_id, actor_name, action, details)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $auditIns->execute(['account', 'Dev Administrator', 'admin', $actorId, 'Dev Administrator', 'Seed Initialized', 'Development dataset initialized [dev_seed]']);
        $auditIns->execute(['business', 'Maria Santos', 'employee', $invActorId, 'Maria Santos', 'Stock In', 'Received opening poultry supply batches with expiry dates [dev_seed]']);
        $auditIns->execute(['business', 'Pedro Reyes', 'employee', $cashierId, 'Pedro Reyes', 'Sale Completed', 'DEV-RCP-006 recorded at counter [dev_seed]']);
    }

    $pdo->commit();

    $summary = [
        'database' => $targetDb,
        'products' => (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn(),
        'products_with_expiry' => (int) $pdo->query('SELECT COUNT(*) FROM products WHERE expiration_date IS NOT NULL')->fetchColumn(),
        'batches' => (int) $pdo->query('SELECT COUNT(*) FROM product_batches')->fetchColumn(),
        'suppliers' => (int) $pdo->query('SELECT COUNT(*) FROM suppliers')->fetchColumn(),
        'orders' => (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
        'inventory_transactions' => (int) $pdo->query('SELECT COUNT(*) FROM inventory_transactions')->fetchColumn(),
        'audit_logs' => (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn(),
    ];

    echo "Seed complete:\n" . json_encode($summary, JSON_PRETTY_PRINT) . "\n";
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Seed failed: ' . $error->getMessage() . "\n");
    exit(1);
}
