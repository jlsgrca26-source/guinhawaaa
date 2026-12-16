<?php

declare(strict_types=1);

namespace Guinhawa;

/**
 * Reads every module back out of MySQL in the exact shape the existing React
 * pages already consume. The API returns this snapshot after each successful
 * write, so the browser mirror always matches the database.
 */
final class StateRepository
{
    public static function snapshot(array $user, bool $includeAudit = false): array
    {
        $products = self::products();
        $customers = self::customers();
        $suppliers = self::suppliers();
        $sales = self::sales();
        $orders = self::orders();
        $heldOrders = self::heldOrders();
        $ledger = self::inventoryLedger();
        $stockMoves = $ledger['stockMoves'];
        $deliveries = $ledger['deliveries'];
        $issues = $ledger['issues'];
        $attendance = self::attendance($user);

        $auditLogs = [];
        if ($includeAudit || ($user['role'] ?? '') === 'admin') {
            $auditLogs = self::auditLogs();
        }

        return [
            'products' => $products['active'],
            'archivedProducts' => $products['archived'],
            'catalog_version' => 2,
            'catalog_imported_at' => '',
            'catalog_source' => 'Pet_Product_Price_List.xlsx',
            'customers' => $customers,
            'suppliers' => $suppliers,
            'supplierDeliveries' => $deliveries,
            'orders' => $orders,
            'stockMoves' => $stockMoves,
            'sales' => $sales,
            'heldOrders' => $heldOrders,
            'inventoryIssues' => $issues,
            'productBatches' => self::batches(),
            'attendance' => $attendance,
            'auditLogs' => $auditLogs,
            'settings' => self::settings(),
        ];
    }

    private static function products(): array
    {
        $rows = Database::fetchAll('SELECT * FROM ' . Schema::t('products') . ' ORDER BY id ASC');
        if (!$rows) {
            return ['active' => [], 'archived' => []];
        }

        $variantRows = Database::fetchAll(
            'SELECT v.*, v.quantity AS stock
             FROM ' . Schema::t('product_variants') . ' v
             ORDER BY v.product_id ASC, v.variant_key ASC',
        );

        $variantsByProduct = [];
        foreach ($variantRows as $variant) {
            $variantsByProduct[(int) $variant['product_id']][] = [
                'key' => $variant['variant_key'],
                'label' => $variant['label'],
                'unit' => $variant['unit'],
                'unit_raw' => $variant['unit_raw'],
                'price' => (float) $variant['price'],
                'stock' => (float) $variant['stock'],
                'minimum' => (float) $variant['minimum'],
                'assumed' => (bool) $variant['assumed'],
                'unit_verified' => (bool) $variant['unit_verified'],
            ];
        }

        $active = [];
        $archived = [];

        foreach ($rows as $row) {
            $variants = $variantsByProduct[(int) $row['id']] ?? [];
            if (!$variants) {
                // A product with no selling unit cannot be shown or sold.
                continue;
            }
            $primary = $variants[0];
            $product = [
                'id' => (int) $row['id'],
                'sku' => $row['sku'],
                'barcode' => $row['barcode'] ?? '',
                'name' => $row['name'],
                'category' => $row['category'],
                'subcategory' => $row['subcategory'],
                'brand' => $row['brand'],
                'description' => $row['description'] ?? '',
                'variants' => $variants,
                'price' => $primary['price'],
                'unit' => $primary['unit'],
                'stock' => $primary['stock'],
                'minimum' => (float) $row['minimum'],
                'cost' => (float) ($row['cost'] ?? 0),
                'sack_weight_kg' => (float) ($row['sack_weight_kg'] ?? 0),
                'awaiting_stock' => (bool) $row['awaiting_stock'],
                'manufactured_date' => $row['manufactured_date'] ?? '',
                'expiration_date' => $row['expiration_date'] ?? '',
                'received_date' => $row['received_date'] ?? '',
                'supplier' => $row['supplier'],
                'image' => $row['image'],
                'review' => $row['review'],
                'notes' => $row['notes'] ?? '',
                'source' => $row['source'],
                'sheet_row' => $row['sheet_row'] !== null ? (int) $row['sheet_row'] : null,
                'updated' => self::dateLabel($row['updated_at']),
                'archived' => (bool) $row['archived'],
            ];

            if ((bool) $row['archived']) {
                $product['archived_at'] = self::dateLabel($row['archived_at']);
                $product['archive_reason'] = $row['archived_reason'] ?? '';
                $archived[] = $product;
            } else {
                $active[] = $product;
            }
        }

        return ['active' => $active, 'archived' => $archived];
    }

    /** Immutable received-lot history, with an expiry flag per lot. */
    private static function batches(): array
    {
        $rows = Database::fetchAll(
            'SELECT b.*, p.name AS product_name
             FROM product_batches b
             LEFT JOIN ' . Schema::t('products') . ' p ON p.id = b.product_id
             ORDER BY b.id DESC',
        );

        return array_map(static function (array $row): array {
            $expiry = $row['expiration_date'] ?? null;
            $state = 'none';
            if ($expiry) {
                $days = (int) ((strtotime($expiry) - strtotime(date('Y-m-d'))) / 86400);
                $state = $days < 0 ? 'expired' : ($days <= 30 ? 'near' : 'fresh');
            }
            return [
                'id' => (int) $row['id'],
                'product_id' => (int) $row['product_id'],
                'product_name' => $row['product_name'] ?? '',
                'variant' => $row['variant_key'],
                'batch_no' => $row['batch_no'],
                'quantity' => (float) $row['quantity'],
                'received_date' => $row['received_date'] ?? '',
                'expiration_date' => $expiry ?? '',
                'supplier' => $row['supplier_name'],
                'reference' => $row['reference'],
                'expiry_state' => $state,
                'created_at' => str_replace('T', ' ', (string) $row['created_at']),
            ];
        }, $rows);
    }

    private static function customers(): array
    {
        $rows = Database::fetchAll('SELECT * FROM ' . Schema::t('customers') . ' ORDER BY id ASC');
        return array_map(static fn (array $row) => [
            'id' => $row['code'],
            'name' => $row['name'],
            'contact' => $row['contact'],
            'email' => $row['email'] ?? '',
            'address' => $row['address'],
            'orders' => (int) $row['orders_count'],
            'status' => $row['status'],
            'last' => $row['last_order'] ?: '—',
        ], $rows);
    }

    private static function suppliers(): array
    {
        $rows = Database::fetchAll('SELECT * FROM ' . Schema::t('suppliers') . ' ORDER BY id ASC');
        return array_map(static fn (array $row) => [
            'id' => $row['code'],
            'name' => $row['name'],
            'contact' => $row['contact'],
            'email' => $row['email'] ?? '',
            'address' => $row['address'],
        ], $rows);
    }

    private static function sales(): array
    {
        $rows = Database::fetchAll(
            'SELECT id, order_no AS receipt_no, customer, customer_phone, customer_id,
                    COALESCE(legacy_order_type, "Walk-in") AS order_type,
                    subtotal, discount, total, payment_method, amount_tendered, change_due,
                    CASE status
                        WHEN "completed" THEN "Paid"
                        WHEN "paid" THEN "Paid"
                        WHEN "pending" THEN "Pending"
                        WHEN "cancelled" THEN "Cancelled"
                        WHEN "refunded" THEN "Refunded"
                        WHEN "void" THEN "Void"
                        ELSE status
                    END AS status,
                    cashier, staff_code AS staff_id, transaction_id,
                    order_date AS sale_date, created_at
             FROM ' . Schema::t('orders') . '
             WHERE source = "sales"
             ORDER BY order_date DESC, created_at DESC, id DESC',
        );
        if (!$rows) {
            return [];
        }

        $itemRows = Database::fetchAll(
            'SELECT id, order_id AS sale_id, product_id, variant_key, product_name,
                    category, quantity, price, total, unit
             FROM ' . Schema::t('order_items') . '
             ORDER BY id ASC',
        );
        $itemsBySale = [];
        foreach ($itemRows as $item) {
            $itemsBySale[(int) $item['sale_id']][] = [
                'product_id' => $item['product_id'] !== null ? (int) $item['product_id'] : null,
                'variant' => $item['variant_key'],
                'product' => $item['product_name'],
                'category' => $item['category'],
                'quantity' => (float) $item['quantity'],
                'price' => (float) $item['price'],
                'total' => (float) $item['total'],
                'unit' => $item['unit'],
            ];
        }

        return array_map(static fn (array $row) => [
            'id' => (int) $row['id'],
            'receipt_no' => $row['receipt_no'],
            'customer' => $row['customer'],
            'customer_phone' => $row['customer_phone'] ?? '',
            'customer_id' => $row['customer_id'] ?? '',
            'order_type' => $row['order_type'] ?? 'Walk-in',
            'subtotal' => (float) $row['subtotal'],
            'discount' => (float) $row['discount'],
            'total' => (float) $row['total'],
            'payment_method' => $row['payment_method'],
            'amount_tendered' => (float) $row['amount_tendered'],
            'change_due' => (float) $row['change_due'],
            'status' => $row['status'],
            'cashier' => $row['cashier'],
            'staff_id' => $row['staff_id'],
            'transaction_id' => $row['transaction_id'] ?? '',
            'date' => self::dateLabel($row['sale_date']),
            'sale_date' => self::isoDate($row['sale_date']),
            'created_at' => str_replace('T', ' ', (string) $row['created_at']),
            'items' => $itemsBySale[(int) $row['id']] ?? [],
        ], $rows);
    }

    private static function orders(): array
    {
        $rows = Database::fetchAll(
            'SELECT o.id, o.order_no, o.customer, o.customer_phone, o.customer_id,
                    i.product_id, i.product_name AS product, i.variant_key,
                    i.quantity, i.unit, i.price AS unit_price, i.total,
                    o.status, o.message, o.order_date, o.created_at
             FROM ' . Schema::t('orders') . ' o
             LEFT JOIN ' . Schema::t('order_items') . ' i ON i.order_id = o.id
             WHERE o.source = "orders"
             ORDER BY o.id ASC',
        );
        return array_map(static fn (array $row) => [
            'id' => (int) $row['id'],
            'order_no' => $row['order_no'] ?? '',
            'customer' => $row['customer'],
            'customer_phone' => $row['customer_phone'] ?? '',
            'customer_id' => $row['customer_id'] ?? '',
            'product_id' => $row['product_id'] !== null ? (int) $row['product_id'] : null,
            'product' => $row['product'] ?? '',
            'variant' => $row['variant_key'] ?? 'A',
            'quantity' => (float) ($row['quantity'] ?? 0),
            'unit' => $row['unit'] ?? 'Units',
            'unit_price' => (float) ($row['unit_price'] ?? 0),
            'total' => (float) ($row['total'] ?? 0),
            'status' => $row['status'],
            'message' => $row['message'] ?? '',
            'date' => self::dateLabel($row['order_date']),
            'created_at' => str_replace('T', ' ', (string) $row['created_at']),
        ], $rows);
    }

    private static function heldOrders(): array
    {
        $rows = Database::fetchAll(
            'SELECT id, order_no AS hold_no, discount, payment_method,
                    COALESCE(legacy_order_type, "Walk-in") AS order_type,
                    amount_tendered, cashier, created_at, hold_date
             FROM ' . Schema::t('orders') . '
             WHERE status = "held"
             ORDER BY id DESC',
        );
        if (!$rows) {
            return [];
        }

        $itemRows = Database::fetchAll(
            'SELECT i.* FROM ' . Schema::t('order_items') . ' i
             JOIN ' . Schema::t('orders') . ' o ON o.id = i.order_id
             WHERE o.status = "held"
             ORDER BY i.id ASC',
        );
        $itemsByOrder = [];
        foreach ($itemRows as $item) {
            $itemsByOrder[(int) $item['order_id']][] = [
                'productId' => $item['product_id'] !== null ? (int) $item['product_id'] : null,
                'variant' => $item['variant_key'],
                'name' => $item['product_name'],
                'category' => $item['category'],
                'unit' => $item['unit'],
                'qty' => (float) $item['quantity'],
                'price' => (float) $item['price'],
            ];
        }

        return array_map(static function (array $row) use ($itemsByOrder): array {
            return [
                'id' => (int) $row['id'],
                'hold_no' => $row['hold_no'],
                'items' => $itemsByOrder[(int) $row['id']] ?? [],
                'discount' => (float) $row['discount'],
                'payment_method' => $row['payment_method'],
                'order_type' => $row['order_type'] ?? 'Walk-in',
                'amount_tendered' => $row['amount_tendered'],
                'cashier' => $row['cashier'],
                'created_at' => str_replace('T', ' ', (string) $row['created_at']),
                'date' => self::dateLabel($row['hold_date']),
            ];
        }, $rows);
    }

    /** Read inventory_transactions once and derive movements, deliveries, and issues. */
    private static function inventoryLedger(): array
    {
        $rows = Database::fetchAll(
            'SELECT t.id, t.movement_date, t.created_at, t.product_name, t.product_id,
                    t.variant_key, t.unit, t.transaction_type, t.quantity,
                    t.previous_stock, t.new_stock, t.user_label, t.reference, t.remarks,
                    t.is_delivery, t.supplier_name, sup.code AS supplier_code
             FROM ' . Schema::t('inventory_transactions') . ' t
             LEFT JOIN ' . Schema::t('suppliers') . ' sup ON sup.id = t.supplier_id
             ORDER BY t.id DESC',
        );

        $stockMoves = [];
        $deliveries = [];
        $issues = [];

        foreach ($rows as $row) {
            $type = (string) $row['transaction_type'];
            $action = match ($type) {
                'stock_in' => 'Stock In',
                'sale' => 'Stock Out',
                'damaged' => 'Damaged',
                'expired' => 'Expired',
                default => 'Stock Out',
            };
            $date = self::dateLabel($row['movement_date']);
            $productId = $row['product_id'] !== null ? (int) $row['product_id'] : null;
            $qty = (float) $row['quantity'];

            $stockMoves[] = [
                'id' => (int) $row['id'],
                'date' => $date,
                'time' => date('h:i A', strtotime((string) $row['created_at'])),
                'product' => $row['product_name'],
                'product_id' => $productId,
                'variant' => $row['variant_key'],
                'unit' => $row['unit'],
                'action' => $action,
                'quantity' => $qty,
                'previous' => (float) $row['previous_stock'],
                'next' => (float) $row['new_stock'],
                'user' => $row['user_label'],
                'reference' => $row['reference'],
                'remarks' => $row['remarks'],
            ];

            if (!empty($row['is_delivery'])) {
                $deliveries[] = [
                    'id' => (int) $row['id'],
                    'supplier_id' => $row['supplier_code'] ?? '',
                    'supplier' => $row['supplier_name'],
                    'product_id' => $productId,
                    'product' => $row['product_name'],
                    'variant' => $row['variant_key'],
                    'quantity' => $qty,
                    'unit' => $row['unit'],
                    'date' => $date,
                    'reference' => $row['reference'],
                    'user' => $row['user_label'],
                    'remarks' => $row['remarks'],
                ];
            }

            if ($type === 'damaged' || $type === 'expired') {
                $issues[] = [
                    'id' => 'ISS-' . $row['id'],
                    'product_id' => $productId,
                    'product' => $row['product_name'],
                    'variant' => $row['variant_key'],
                    'unit' => $row['unit'],
                    'quantity' => $qty,
                    'reason' => $action,
                    'date' => $date,
                    'staff_id' => $row['user_label'],
                    'reference' => $row['reference'],
                    'remarks' => $row['remarks'],
                ];
            }
        }

        return [
            'stockMoves' => $stockMoves,
            'deliveries' => $deliveries,
            'issues' => $issues,
        ];
    }

    private static function attendance(array $user): array
    {
        if (($user['role'] ?? '') === 'admin') {
            $rows = Database::fetchAll('SELECT * FROM ' . Schema::t('attendance') . ' ORDER BY work_date DESC, employee_name ASC');
        } else {
            $rows = Database::fetchAll(
                'SELECT * FROM ' . Schema::t('attendance') . ' WHERE employee_code = ? ORDER BY work_date DESC',
                [$user['code']],
            );
        }

        return array_map(static fn (array $row) => [
            'id' => (int) $row['id'],
            'date' => $row['work_date'],
            'code' => $row['employee_code'],
            'name' => $row['employee_name'],
            'in' => $row['clock_in'] ? substr((string) $row['clock_in'], 0, 5) : '',
            'out' => $row['clock_out'] ? substr((string) $row['clock_out'], 0, 5) : '',
            'hours' => (float) $row['hours'],
            'status' => $row['status'] ?? '',
            'note' => $row['note'] ?? '',
        ], $rows);
    }

    private static function auditLogs(): array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM ' . Schema::t('audit_logs') . '
             WHERE category = "business"
             ORDER BY id DESC LIMIT 1000',
        );
        return array_map(static fn (array $row) => [
            'id' => 'AUD-' . $row['id'],
            'action' => $row['action'],
            'details' => $row['details'],
            'user' => $row['actor'],
            'date' => self::dateLabel($row['created_at']),
            'time' => date('h:i A', strtotime((string) $row['created_at'])),
        ], $rows);
    }

    private static function settings(): array
    {
        $row = Database::fetchOne('SELECT * FROM ' . Schema::t('settings') . ' WHERE id = 1 LIMIT 1');
        if (!$row) {
            return [
                'store_name' => 'Guinhawa Poultry Supply',
                'owner' => '',
                'email' => '',
                'phone' => '',
                'address' => '',
                'business_hours' => '',
                'description' => '',
                'receipt_footer' => '',
                'low_stock_threshold' => 10,
                'currency' => 'PHP',
                'date_format' => 'MMM DD, YYYY',
                'email_notifications' => true,
                'inventory_alerts' => true,
                'order_notifications' => true,
                'gcash_qr' => '',
            ];
        }

        return [
            'store_name' => $row['store_name'],
            'owner' => $row['owner'] ?? '',
            'email' => $row['email'],
            'phone' => $row['phone'],
            'address' => $row['address'],
            'business_hours' => $row['business_hours'],
            'description' => $row['description'],
            'receipt_footer' => $row['receipt_footer'] ?? '',
            'low_stock_threshold' => (int) $row['low_stock_threshold'],
            'currency' => $row['currency'],
            'date_format' => $row['date_format'],
            'email_notifications' => (bool) $row['email_notifications'],
            'inventory_alerts' => (bool) $row['inventory_alerts'],
            'order_notifications' => (bool) $row['order_notifications'],
            'gcash_qr' => $row['gcash_qr'] ?? '',
        ];
    }

    public static function dateLabel(mixed $value): string
    {
        if (!$value) {
            return '';
        }
        $timestamp = strtotime((string) $value);
        return $timestamp ? date('M j Y', $timestamp) : (string) $value;
    }

    public static function isoDate(mixed $value): string
    {
        if (!$value) {
            return '';
        }
        $timestamp = strtotime((string) $value);
        return $timestamp ? date('Y-m-d', $timestamp) : (string) $value;
    }
}
