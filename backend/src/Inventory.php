<?php

declare(strict_types=1);

namespace Guinhawa;

final class Inventory
{
    public static function nextReference(string $prefix): string
    {
        $row = Database::fetchOne(
            "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(reference, '-', -1) AS UNSIGNED)), 0) + 1 AS next_number
             FROM " . Schema::t('inventory_transactions') . "
             WHERE reference LIKE ?",
            [$prefix . '-%'],
        );
        return sprintf('%s-%03d', $prefix, (int) $row['next_number']);
    }

    public static function nextSaleNumber(): string
    {
        $row = Database::fetchOne(
            "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(order_no, '-', -1) AS UNSIGNED)), 0) + 1 AS next_number
             FROM " . Schema::t('orders') . "
             WHERE order_no LIKE 'RCP-%'",
        );
        return sprintf('RCP-%03d', (int) $row['next_number']);
    }

    public static function nextHoldNumber(): string
    {
        $row = Database::fetchOne(
            "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(order_no, '-', -1) AS UNSIGNED)), 0) + 1 AS next_number
             FROM " . Schema::t('orders') . "
             WHERE order_no LIKE 'HLD-%'",
        );
        return sprintf('HLD-%03d', (int) $row['next_number']);
    }

    /** Next SUP-001 / CUS-001 style code for a partner table. */
    public static function nextCode(string $table, string $prefix): string
    {
        $allowed = ['suppliers', 'customers'];
        if (!in_array($table, $allowed, true)) {
            throw new \InvalidArgumentException('Unsupported code table.');
        }
        $row = Database::fetchOne('SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM ' . Schema::t($table));
        return sprintf('%s-%03d', $prefix, (int) $row['next_id']);
    }

    public static function product(int $id, bool $lock = false): array
    {
        $sql = 'SELECT * FROM ' . Schema::t('products') . ' WHERE id = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
        $row = Database::fetchOne($sql, [$id]);
        if (!$row) {
            throw new HttpException('Product not found.', 404, 'NOT_FOUND');
        }
        return $row;
    }

    /**
     * Product + variant + current stock, locked for the duration of a movement
     * transaction. Current stock now lives in `product_variants.quantity`.
     */
    public static function variant(int $productId, string $variantKey, bool $lock = false): ?array
    {
        $sql = 'SELECT p.id AS product_id, p.name AS product_name, p.category, p.archived,
                       p.expiration_date, p.sack_weight_kg, p.cost AS product_cost,
                       v.variant_key, v.unit, v.price, v.unit_verified,
                       v.quantity AS stock
                FROM ' . Schema::t('products') . ' p
                JOIN ' . Schema::t('product_variants') . ' v ON v.product_id = p.id
                WHERE p.id = ? AND v.variant_key = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
        return Database::fetchOne($sql, [$productId, $variantKey]);
    }

    public static function resolveVariantKey(int $productId, string $requested, string $movementUnit = ''): string
    {
        $requested = strtoupper(trim($requested));
        if ($requested === 'A' || $requested === 'B') {
            return $requested;
        }
        if ($movementUnit !== '') {
            $row = Database::fetchOne(
                'SELECT variant_key FROM ' . Schema::t('product_variants') . '
                 WHERE product_id = ? AND LOWER(unit) = LOWER(?) LIMIT 1',
                [$productId, $movementUnit],
            );
            if ($row) {
                return $row['variant_key'];
            }
        }
        return 'A';
    }

    public static function isSackUnit(string $unit): bool
    {
        return (bool) preg_match('/^(sack|sacks|bag|bags)$/i', trim($unit));
    }

    public static function isKgUnit(string $unit): bool
    {
        return in_array(strtolower(trim($unit)), ['kg', 'kilo', 'kilos', 'kilogram', 'kilograms'], true);
    }

    /**
     * Resolve reliable unit cost for a selling variant without guessing across
     * unverified unit conversions.
     *
     * @param array<string, array{unit:string}>|null $variantsByKey Optional map ['A' => ['unit' => ...], ...]
     * @return array{unit_cost: float|null, basis: string}
     */
    public static function resolveVariantUnitCost(
        float $productCost,
        float $sackWeightKg,
        string $variantKey,
        string $variantUnit,
        ?array $variantsByKey = null,
        ?int $productId = null,
    ): array {
        if ($productCost <= 0.0001) {
            return ['unit_cost' => null, 'basis' => 'missing_cost'];
        }

        $key = strtoupper(trim($variantKey)) === 'B' ? 'B' : 'A';
        if ($variantsByKey === null && $productId !== null && $productId > 0) {
            $rows = Database::fetchAll(
                'SELECT variant_key, unit FROM ' . Schema::t('product_variants') . ' WHERE product_id = ?',
                [$productId],
            );
            $variantsByKey = [];
            foreach ($rows as $r) {
                $variantsByKey[strtoupper((string) $r['variant_key'])] = ['unit' => (string) $r['unit']];
            }
        }

        if ($key === 'A' || empty($variantsByKey['A'])) {
            return ['unit_cost' => round($productCost, 2), 'basis' => 'exact_primary'];
        }

        $primaryUnit = (string) ($variantsByKey['A']['unit'] ?? '');
        if ($sackWeightKg > 0.0) {
            if (self::isKgUnit($primaryUnit) && self::isSackUnit($variantUnit)) {
                return ['unit_cost' => round($productCost * $sackWeightKg, 2), 'basis' => 'derived_sack_weight'];
            }
            if (self::isSackUnit($primaryUnit) && self::isKgUnit($variantUnit)) {
                return ['unit_cost' => round($productCost / $sackWeightKg, 2), 'basis' => 'derived_sack_weight'];
            }
        }

        if (strtolower(trim($primaryUnit)) === strtolower(trim($variantUnit)) && trim($variantUnit) !== '') {
            return ['unit_cost' => round($productCost, 2), 'basis' => 'exact_primary'];
        }

        return ['unit_cost' => null, 'basis' => 'unverified_unit'];
    }

    /** The kilogram selling unit that backs sack stock, when one exists. */
    public static function kgVariantKey(int $productId): ?string
    {
        $row = Database::fetchOne(
            'SELECT variant_key FROM ' . Schema::t('product_variants') . '
             WHERE product_id = ?
               AND LOWER(TRIM(unit)) IN ("kg", "kilo", "kilos", "kilogram", "kilograms")
             ORDER BY variant_key ASC LIMIT 1',
            [$productId],
        );
        return $row ? (string) $row['variant_key'] : null;
    }

    /** The whole-sack selling unit for a product, when one exists. */
    public static function sackVariantKey(int $productId): ?string
    {
        $row = Database::fetchOne(
            'SELECT variant_key FROM ' . Schema::t('product_variants') . '
             WHERE product_id = ?
               AND LOWER(TRIM(unit)) IN ("sack", "sacks", "bag", "bags")
             ORDER BY variant_key ASC LIMIT 1',
            [$productId],
        );
        return $row ? (string) $row['variant_key'] : null;
    }

    /**
     * Convert one or more sealed sacks into open retail kilogram stock.
     * Must be called inside an active Database::transaction().
     *
     * @return array{
     *   product_id:int,
     *   product_name:string,
     *   sacks_opened:int,
     *   kg_added:float,
     *   sack_unit:string,
     *   kg_unit:string,
     *   previous_sacks:float,
     *   next_sacks:float,
     *   previous_kg:float,
     *   next_kg:float
     * }
     */
    public static function openSack(
        int $productId,
        int $sacksCount,
        array $actor,
        string $reasonNote = '',
        ?float $kgPerSackOverride = null,
    ): array {
        if ($sacksCount < 1) {
            throw new HttpException('Open at least 1 sack at a time.', 422, 'VALIDATION');
        }

        $product = self::product($productId, true);
        if ((int) $product['archived'] === 1) {
            throw new HttpException('Archived products cannot have sacks opened.', 422, 'VALIDATION');
        }

        $configuredWeight = (float) ($product['sack_weight_kg'] ?? 0);
        $sackWeight = ($kgPerSackOverride !== null && $kgPerSackOverride > 0)
            ? round($kgPerSackOverride, 3)
            : $configuredWeight;
        if ($sackWeight <= 0) {
            throw new HttpException(
                "Enter the kg per sack on {$product['name']} before opening a sack.",
                422,
                'VALIDATION',
            );
        }

        if ($kgPerSackOverride !== null && $kgPerSackOverride > 0 && abs($configuredWeight - $sackWeight) > 0.0001) {
            Database::execute(
                'UPDATE ' . Schema::t('products') . ' SET sack_weight_kg = ? WHERE id = ?',
                [$sackWeight, $productId],
            );
        }

        $sackKey = self::sackVariantKey($productId);
        $kgKey = self::kgVariantKey($productId);
        if ($sackKey === null || $kgKey === null) {
            throw new HttpException(
                "{$product['name']} needs both a Sack/Bag unit and a Kilogram unit to open sacks.",
                422,
                'VALIDATION',
            );
        }

        $sackVariant = self::variant($productId, $sackKey, true);
        $kgVariant = self::variant($productId, $kgKey, true);
        if (!$sackVariant || !$kgVariant) {
            throw new HttpException('Product selling units could not be loaded.', 404, 'NOT_FOUND');
        }

        $prevSacks = (float) $sackVariant['stock'];
        if ($prevSacks + 0.000001 < $sacksCount) {
            throw new HttpException(
                "No sealed {$sackVariant['unit']} of {$product['name']} are available to open.",
                422,
                'INSUFFICIENT_STOCK',
            );
        }

        $prevKg = (float) $kgVariant['stock'];
        $kgAdded = round($sacksCount * $sackWeight, 3);
        $nextSacks = max(0.0, round($prevSacks - $sacksCount, 3));
        $nextKg = round($prevKg + $kgAdded, 3);

        self::setStock($productId, $sackKey, $nextSacks);
        self::setStock($productId, $kgKey, $nextKg);
        Database::execute(
            'UPDATE ' . Schema::t('products') . ' SET awaiting_stock = 0 WHERE id = ?',
            [$productId],
        );

        $reference = self::nextReference('OS');
        $noteSuffix = $reasonNote !== '' ? " · {$reasonNote}" : '';
        $kgLabel = rtrim(rtrim(number_format($kgAdded, 3, '.', ''), '0'), '.');

        self::recordMovement(
            $reference,
            $productId,
            $sackKey,
            $product['name'],
            $sackVariant['unit'],
            'Stock Out',
            (float) $sacksCount,
            $prevSacks,
            $nextSacks,
            "Opened {$sacksCount} {$sackVariant['unit']} (+{$kgLabel} {$kgVariant['unit']} retail){$noteSuffix}",
            $actor,
            ['reason' => 'Usage'],
        );

        self::recordMovement(
            $reference . '-KG',
            $productId,
            $kgKey,
            $product['name'],
            $kgVariant['unit'],
            'Stock In',
            $kgAdded,
            $prevKg,
            $nextKg,
            "From {$sacksCount} opened {$sackVariant['unit']}{$noteSuffix}",
            $actor,
        );

        Auth::businessAudit(
            'Sack Opened',
            "{$product['name']}: opened {$sacksCount} {$sackVariant['unit']} (+{$kgLabel} {$kgVariant['unit']})",
            $actor,
        );

        return [
            'product_id' => $productId,
            'product_name' => $product['name'],
            'sacks_opened' => $sacksCount,
            'kg_added' => $kgAdded,
            'sack_unit' => $sackVariant['unit'],
            'kg_unit' => $kgVariant['unit'],
            'previous_sacks' => $prevSacks,
            'next_sacks' => $nextSacks,
            'previous_kg' => $prevKg,
            'next_kg' => $nextKg,
        ];
    }

    public static function setStock(int $productId, string $variantKey, float $quantity): void
    {
        Database::execute(
            'INSERT INTO ' . Schema::t('product_variants') . '
                (product_id, variant_key, label, unit, quantity, stock_updated_at)
             VALUES (?, ?, "Price A", "Units", ?, NOW())
             ON DUPLICATE KEY UPDATE quantity = VALUES(quantity), stock_updated_at = NOW()',
            [$productId, $variantKey, $quantity],
        );
    }

    /** Insert a movement row and return its id. */
    public static function recordMovement(
        string $reference,
        int $productId,
        string $variantKey,
        string $productName,
        string $unit,
        string $action,
        float $quantity,
        float $previous,
        float $next,
        string $remarks,
        array $actor,
        array $extra = [],
    ): int {
        [$type, $direction] = self::movementType($action, $next, $previous);

        Database::execute(
            'INSERT INTO ' . Schema::t('inventory_transactions') . '
                (legacy_source, transaction_type, direction, reference, product_id, variant_key,
                 product_name, unit, quantity, previous_stock, new_stock, supplier_id, supplier_name,
                 is_delivery, customer, reason, remarks, user_label, actor_id, actor_type, movement_date)
             VALUES ("application", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE())',
            [
                $type,
                $direction,
                $reference,
                $productId,
                $variantKey,
                $productName,
                $unit,
                $quantity,
                $previous,
                $next,
                $extra['supplier_id'] ?? null,
                (string) ($extra['supplier_name'] ?? ''),
                (int) ($extra['is_delivery'] ?? 0),
                (string) ($extra['customer'] ?? ''),
                (string) ($extra['reason'] ?? ''),
                mb_substr($remarks, 0, 500),
                $actor['name'] ?? 'System',
                self::actorId($actor),
                $actor['type'] ?? null,
            ],
        );
        return Database::lastId();
    }

    /**
     * Append a received stock lot. Batches are never overwritten, so earlier
     * receipts and their expiry dates stay auditable.
     */
    public static function recordBatch(
        int $productId,
        string $variantKey,
        float $quantity,
        ?string $receivedDate,
        ?string $expirationDate,
        string $supplierName,
        string $reference,
        ?int $movementId = null,
        string $batchNo = '',
    ): void {
        if ($quantity <= 0) {
            return;
        }
        Database::execute(
            'INSERT INTO product_batches
                (product_id, variant_key, batch_no, quantity, received_date, expiration_date,
                 supplier_name, reference, movement_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $productId,
                $variantKey,
                mb_substr($batchNo, 0, 60),
                $quantity,
                $receivedDate,
                $expirationDate,
                mb_substr($supplierName, 0, 160),
                mb_substr($reference, 0, 40),
                $movementId,
            ],
        );
    }

    /** @return array{0: string, 1: string} */
    private static function movementType(string $action, float $next, float $previous): array
    {
        return match ($action) {
            'Stock In' => ['stock_in', 'in'],
            'Damaged' => ['damaged', 'out'],
            'Expired' => ['expired', 'out'],
            'Adjustment' => ['adjustment', $next >= $previous ? 'in' : 'out'],
            'Sale' => ['sale', 'out'],
            default => ['stock_out', 'out'],
        };
    }

    private static function actorId(array $actor): ?int
    {
        if (empty($actor['id'])) {
            return null;
        }
        $id = (int) $actor['id'];
        $row = Database::fetchOne(
            'SELECT id FROM ' . Schema::t('users') . ' WHERE id = ? LIMIT 1',
            [$id],
        );
        return $row ? $id : null;
    }
}
