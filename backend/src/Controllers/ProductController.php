<?php

declare(strict_types=1);

namespace Guinhawa\Controllers;

use Guinhawa\Auth;
use Guinhawa\Database;
use Guinhawa\Http;
use Guinhawa\HttpException;
use Guinhawa\Inventory;
use Guinhawa\Schema;
use Guinhawa\StateRepository;
use Guinhawa\Validator;

final class ProductController
{
    public static function index(): never
    {
        $user = Auth::requireUser();
        Http::json(['state' => StateRepository::snapshot($user)]);
    }

    public static function store(): never
    {
        $actor = Auth::requireRole(['admin', 'inventory-staff']);
        $body = Http::body();

        $name = Validator::text($body['name'] ?? '', 'Product name', 1, 190);
        $category = Validator::category($body['category'] ?? '');
        $variants = self::variantsFrom($body, null, true);
        $minimum = Validator::quantity($body['minimum'] ?? 0, 'Minimum stock', 0, 999999999.999);
        $cost = Validator::number($body['cost'] ?? 0, 'Unit cost', 0, 9999999999.99);
        $sackWeight = Validator::quantity($body['sack_weight_kg'] ?? 0, 'Sack weight', 0, 1000);
        $image = Validator::imageReference($body['image'] ?? '', 'Product image');
        $manufacturedDate = Validator::date($body['manufactured_date'] ?? '', 'Manufacture date');
        $receivedDate = Validator::date($body['received_date'] ?? '', 'Date item received');
        $expirationDate = Validator::date($body['expiration_date'] ?? '', 'Expiration date');
        Validator::productDateOrder($manufacturedDate, $receivedDate, $expirationDate);
        $batchNo = Validator::optionalText($body['batch_no'] ?? '', 'Batch number', 60) ?: 'INITIAL';
        $review = 'Listed';
        if (array_key_exists('review', $body) && $body['review'] !== '' && $body['review'] !== null) {
            $review = Validator::text($body['review'], 'Review status', 1, 20);
            if (!in_array($review, ['Listed', 'Verify'], true)) {
                throw new HttpException('Review status must be Listed or Verify.', 422, 'VALIDATION');
            }
        }

        $productId = Database::transaction(function () use ($actor, $body, $name, $category, $variants, $minimum, $cost, $sackWeight, $image, $manufacturedDate, $receivedDate, $expirationDate, $batchNo, $review): int {
            $nextIdRow = Database::fetchOne('SELECT COALESCE(MAX(id), 0) + 1 AS next_id FROM ' . Schema::t('products'));
            $nextId = (int) $nextIdRow['next_id'];
            $sku = Validator::optionalText($body['sku'] ?? '', 'SKU', 40);
            if ($sku === '') {
                $sku = 'GPS-' . str_pad((string) (2000 + $nextId), 4, '0', STR_PAD_LEFT);
            }
            $barcode = Validator::optionalText($body['barcode'] ?? '', 'Barcode', 80);
            self::assertUniqueIdentifiers($sku, $barcode);
            $total = array_sum(array_column($variants, 'stock'));

            Database::execute(
                'INSERT INTO ' . Schema::t('products') . '
                    (sku, barcode, name, category, subcategory, brand, description, minimum, cost, sack_weight_kg,
                     manufactured_date, expiration_date, received_date, supplier, image, review, notes, source, sheet_row, awaiting_stock)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $sku,
                    $barcode !== '' ? $barcode : null,
                    $name,
                    $category,
                    Validator::optionalText($body['subcategory'] ?? '', 'Subcategory', 120),
                    Validator::optionalText($body['brand'] ?? '', 'Brand', 120),
                    Validator::optionalText($body['description'] ?? '', 'Description', 5000),
                    $minimum,
                    $cost,
                    $sackWeight,
                    $manufacturedDate,
                    $expirationDate,
                    $receivedDate,
                    Validator::optionalText($body['supplier'] ?? '', 'Supplier', 160),
                    $image,
                    $review,
                    Validator::optionalText($body['notes'] ?? '', 'Notes', 5000),
                    Validator::optionalText($body['source'] ?? '', 'Source', 160) ?: 'Manual entry',
                    isset($body['sheet_row']) && $body['sheet_row'] !== '' ? Validator::integer($body['sheet_row'], 'Sheet row', 1, 2147483647) : null,
                    $total <= 0 ? 1 : 0,
                ],
            );

            $productId = Database::lastId();

            foreach ($variants as $variant) {
                self::insertVariant($productId, $variant);
                Inventory::setStock($productId, $variant['key'], $variant['stock']);
                if ($variant['stock'] > 0) {
                    $reference = Inventory::nextReference('SI');
                    $movementId = Inventory::recordMovement(
                        $reference,
                        $productId,
                        $variant['key'],
                        $name,
                        $variant['unit'],
                        'Stock In',
                        $variant['stock'],
                        0,
                        $variant['stock'],
                        'Initial product stock',
                        $actor,
                    );
                    Inventory::recordBatch(
                        $productId,
                        $variant['key'],
                        $variant['stock'],
                        $receivedDate,
                        $expirationDate,
                        Validator::optionalText($body['supplier'] ?? '', 'Supplier', 160),
                        $reference,
                        $movementId,
                        $batchNo,
                    );
                }
            }

            Auth::businessAudit('Product Added', "{$name} added to the catalogue", $actor);
            return $productId;
        });

        $product = Database::fetchOne('SELECT * FROM ' . Schema::t('products') . ' WHERE id = ? LIMIT 1', [$productId]);
        Http::json([
            'state' => StateRepository::snapshot($actor),
            'product' => $product,
        ], 201);
    }

    public static function update(int $id): never
    {
        $actor = Auth::requireRole(['admin', 'inventory-staff']);
        $body = Http::body();
        $product = Inventory::product($id);

        $name = array_key_exists('name', $body)
            ? Validator::text($body['name'], 'Product name', 1, 190)
            : $product['name'];
        $category = array_key_exists('category', $body)
            ? Validator::category($body['category'])
            : $product['category'];

        $existingVariants = self::variantsOf($id);
        $variants = self::variantsFrom($body, $existingVariants, false);

        $minimum = array_key_exists('minimum', $body)
            ? Validator::quantity($body['minimum'], 'Minimum stock', 0, 999999999.999)
            : (float) $product['minimum'];
        $cost = array_key_exists('cost', $body)
            ? Validator::number($body['cost'], 'Unit cost', 0, 9999999999.99)
            : (float) ($product['cost'] ?? 0);
        $sackWeight = array_key_exists('sack_weight_kg', $body)
            ? Validator::quantity($body['sack_weight_kg'], 'Sack weight', 0, 1000)
            : (float) ($product['sack_weight_kg'] ?? 0);
        $image = array_key_exists('image', $body)
            ? Validator::imageReference($body['image'], 'Product image')
            : $product['image'];

        $stockChanged = false;
        foreach ($variants as $variant) {
            $before = $existingVariants[$variant['key']] ?? null;
            if (!$before || (float) $before['stock'] !== (float) $variant['stock']) {
                $stockChanged = true;
            }
        }

        Database::transaction(function () use ($actor, $body, $product, $id, $name, $category, $variants, $minimum, $cost, $sackWeight, $image, $existingVariants, &$stockChanged): void {
            $sku = array_key_exists('sku', $body)
                ? Validator::optionalText($body['sku'], 'SKU', 40)
                : $product['sku'];
            if ($sku === '') {
                $sku = $product['sku'];
            }
            $barcode = array_key_exists('barcode', $body)
                ? Validator::optionalText($body['barcode'], 'Barcode', 80)
                : (string) ($product['barcode'] ?? '');
            self::assertUniqueIdentifiers($sku, $barcode, $id);

            $total = array_sum(array_column($variants, 'stock'));

            $fields = [
                'sku = ?',
                'barcode = ?',
                'name = ?',
                'category = ?',
                'minimum = ?',
                'cost = ?',
                'sack_weight_kg = ?',
                'image = ?',
            ];
            $params = [
                $sku,
                $barcode !== '' ? $barcode : null,
                $name,
                $category,
                $minimum,
                $cost,
                $sackWeight,
                $image,
            ];

            $optional = [
                'subcategory' => ['Subcategory', 120],
                'brand' => ['Brand', 120],
                'description' => ['Description', 5000],
                'supplier' => ['Supplier', 160],
                'notes' => ['Notes', 5000],
                'source' => ['Source', 160],
            ];
            foreach ($optional as $field => [$label, $max]) {
                if (array_key_exists($field, $body)) {
                    $fields[] = "{$field} = ?";
                    $params[] = Validator::optionalText($body[$field], $label, $max);
                }
            }
            $hasDateUpdate = array_key_exists('expiration_date', $body)
                || array_key_exists('manufactured_date', $body)
                || array_key_exists('received_date', $body);
            $nextExpiration = array_key_exists('expiration_date', $body)
                ? Validator::date($body['expiration_date'], 'Expiration date')
                : ($product['expiration_date'] ?: null);
            $nextManufactured = array_key_exists('manufactured_date', $body)
                ? Validator::date($body['manufactured_date'], 'Manufacture date')
                : ($product['manufactured_date'] ?: null);
            $nextReceived = array_key_exists('received_date', $body)
                ? Validator::date($body['received_date'], 'Date item received')
                : ($product['received_date'] ?: null);
            if ($hasDateUpdate) {
                Validator::productDateOrder($nextManufactured, $nextReceived, $nextExpiration);
            }
            if (array_key_exists('expiration_date', $body)) {
                $fields[] = 'expiration_date = ?';
                $params[] = $nextExpiration;
            }
            if (array_key_exists('manufactured_date', $body)) {
                $fields[] = 'manufactured_date = ?';
                $params[] = $nextManufactured;
            }
            if (array_key_exists('received_date', $body)) {
                $fields[] = 'received_date = ?';
                $params[] = $nextReceived;
            }
            if (array_key_exists('review', $body)) {
                $review = Validator::text($body['review'], 'Review status', 1, 20);
                if (!in_array($review, ['Listed', 'Verify'], true)) {
                    throw new HttpException('Review status must be Listed or Verify.', 422, 'VALIDATION');
                }
                $fields[] = 'review = ?';
                $params[] = $review;
            }
            if (array_key_exists('sheet_row', $body)) {
                $fields[] = 'sheet_row = ?';
                $params[] = $body['sheet_row'] === '' || $body['sheet_row'] === null
                    ? null
                    : Validator::integer($body['sheet_row'], 'Sheet row', 1, 2147483647);
            }
            if ($total > 0) {
                $fields[] = 'awaiting_stock = 0';
            }

            $params[] = $id;
            Database::execute('UPDATE ' . Schema::t('products') . ' SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);

            $kept = [];
            foreach ($variants as $variant) {
                $kept[] = $variant['key'];
                $before = $existingVariants[$variant['key']] ?? null;
                $previous = $before ? (float) $before['stock'] : 0.0;

                if ($before) {
                    Database::execute(
                        'UPDATE ' . Schema::t('product_variants') . '
                         SET label = ?, unit = ?, unit_raw = ?, price = ?, minimum = ?, assumed = ?, unit_verified = ?
                         WHERE product_id = ? AND variant_key = ?',
                        [
                            $variant['label'],
                            $variant['unit'],
                            $variant['unit_raw'],
                            $variant['price'],
                            $variant['minimum'],
                            $variant['assumed'] ? 1 : 0,
                            $variant['unit_verified'] ? 1 : 0,
                            $id,
                            $variant['key'],
                        ],
                    );
                } else {
                    self::insertVariant($id, $variant);
                }
                Inventory::setStock($id, $variant['key'], $variant['stock']);

                if ($previous !== (float) $variant['stock']) {
                    Inventory::recordMovement(
                        Inventory::nextReference('ADJ'),
                        $id,
                        $variant['key'],
                        $name,
                        $variant['unit'],
                        'Adjustment',
                        abs($variant['stock'] - $previous),
                        $previous,
                        $variant['stock'],
                        'Manual inventory update',
                        $actor,
                    );
                }
            }

            foreach ($existingVariants as $key => $old) {
                if (!in_array($key, $kept, true)) {
                    Database::execute(
                        'DELETE FROM ' . Schema::t('product_variants') . ' WHERE product_id = ? AND variant_key = ?',
                        [$id, $key],
                    );
                }
            }

            Auth::businessAudit(
                $stockChanged ? 'Product Stock Adjusted' : 'Product Edited',
                $stockChanged ? "{$name} stock updated" : "{$name} information updated",
                $actor,
            );
        });

        $fresh = Database::fetchOne('SELECT * FROM ' . Schema::t('products') . ' WHERE id = ? LIMIT 1', [$id]);
        Http::json(['state' => StateRepository::snapshot($actor), 'product' => $fresh]);
    }

    /**
     * Secure multipart image upload. The returned web path is stored in
     * products.image by the normal product create/edit endpoints.
     */
    public static function uploadImage(): never
    {
        Auth::requireRole(['admin', 'inventory-staff']);

        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            Http::error('Choose an image to upload.', 422, 'VALIDATION');
        }
        $file = $_FILES['image'];
        if (is_array($file['error'])) {
            Http::error('Upload only one image at a time.', 422, 'VALIDATION');
        }
        $errors = [
            UPLOAD_ERR_INI_SIZE => 'The image exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'The image is too large.',
            UPLOAD_ERR_PARTIAL => 'The image was only partially uploaded.',
            UPLOAD_ERR_NO_FILE => 'Choose an image to upload.',
        ];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            Http::error($errors[$file['error']] ?? 'The image could not be uploaded.', 422, 'VALIDATION');
        }
        if ($file['size'] <= 0 || $file['size'] > 2 * 1024 * 1024) {
            Http::error('Images must be non-empty and 2 MB or smaller.', 422, 'VALIDATION');
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            Http::error('Invalid upload request.', 400, 'BAD_REQUEST');
        }

        $info = @getimagesize($file['tmp_name']);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($extensions[$mime])) {
            Http::error('Only PNG, JPG and WebP images are allowed.', 422, 'VALIDATION');
        }

        global $config;
        $base = rtrim((string) ($config['app_base_path'] ?? '/guinhawa_system'), '/');
        $directory = dirname(__DIR__, 3) . '/assets/uploads/products';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            Http::error('The upload folder could not be prepared.', 500, 'SERVER_ERROR');
        }

        $filename = 'product-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . $extensions[$mime];
        if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
            Http::error('The uploaded image could not be saved.', 500, 'SERVER_ERROR');
        }

        Http::json([
            'ok' => true,
            'path' => $base . '/assets/uploads/products/' . $filename,
            'filename' => $filename,
        ], 201);
    }

    public static function archive(int $id): never
    {
        $actor = Auth::requireRole(['admin', 'inventory-staff']);
        $product = Inventory::product($id);

        if ((int) $product['archived'] === 0) {
            Database::execute(
                "UPDATE " . Schema::t('products') . " SET archived = 1, archived_at = NOW(), archived_reason = 'Removed from the active catalogue' WHERE id = ?",
                [$id],
            );
            Auth::businessAudit('Product Archived', "{$product['name']} archived (history preserved)", $actor);
        }

        $archived = Database::fetchOne('SELECT * FROM ' . Schema::t('products') . ' WHERE id = ? LIMIT 1', [$id]);
        Http::json(['state' => StateRepository::snapshot($actor), 'product' => $archived]);
    }

    public static function restore(int $id): never
    {
        $actor = Auth::requireRole(['admin', 'inventory-staff']);
        $product = Inventory::product($id);

        Database::execute(
            'UPDATE ' . Schema::t('products') . ' SET archived = 0, archived_at = NULL, archived_reason = NULL WHERE id = ?',
            [$id],
        );
        Auth::businessAudit('Product Restored', "{$product['name']} restored to the catalogue", $actor);

        Http::json(['state' => StateRepository::snapshot($actor)]);
    }

    private static function variantsOf(int $productId): array
    {
        $rows = Database::fetchAll(
            'SELECT v.*, v.quantity AS stock
             FROM ' . Schema::t('product_variants') . ' v
             WHERE v.product_id = ? ORDER BY v.variant_key ASC',
            [$productId],
        );

        $variants = [];
        foreach ($rows as $row) {
            $variants[$row['variant_key']] = [
                'key' => $row['variant_key'],
                'label' => $row['label'],
                'unit' => $row['unit'],
                'unit_raw' => $row['unit_raw'],
                'price' => (float) $row['price'],
                'stock' => (float) $row['stock'],
                'minimum' => (float) $row['minimum'],
                'assumed' => (bool) $row['assumed'],
                'unit_verified' => (bool) $row['unit_verified'],
            ];
        }
        return $variants;
    }

    /**
     * Accepts either the full Products form (price_a/unit_a/...) or the
     * Inventory form (a `variants` array). Existing variants are preserved
     * when an update only sends the fields it changed.
     */
    private static function variantsFrom(array $body, ?array $existing, bool $creating): array
    {
        if (isset($body['variants']) && is_array($body['variants'])) {
            $raw = array_values($body['variants']);
        } elseif (!$creating && !array_key_exists('price_a', $body) && !array_key_exists('unit_a', $body)) {
            $raw = array_values($existing ?? []);
            if (!$raw) {
                throw new HttpException('A product needs at least one selling unit.', 422, 'VALIDATION');
            }
            return array_map(static fn (array $variant) => $variant, $raw);
        } else {
            $raw = [[
                'key' => 'A',
                'label' => 'Price A',
                'unit' => $body['unit_a'] ?? ($existing['A']['unit'] ?? 'Units'),
                'unit_raw' => $body['unit_a_raw'] ?? ($existing['A']['unit_raw'] ?? ''),
                'price' => $body['price_a'] ?? 0,
                'stock' => $body['stock_a'] ?? 0,
                'minimum' => $existing['A']['minimum'] ?? 0,
                'assumed' => $existing['A']['assumed'] ?? false,
                'unit_verified' => $body['unit_a_verified'] ?? true,
            ]];

            $hasSecond = array_key_exists('price_b', $body)
                ? ($body['price_b'] !== '' && $body['price_b'] !== null)
                : isset($existing['B']);

            if ($hasSecond) {
                $raw[] = [
                    'key' => 'B',
                    'label' => 'Price B',
                    'unit' => $body['unit_b'] ?? ($existing['B']['unit'] ?? 'Sacks'),
                    'unit_raw' => $body['unit_b_raw'] ?? ($existing['B']['unit_raw'] ?? ''),
                    'price' => $body['price_b'] ?? 0,
                    'stock' => $body['stock_b'] ?? 0,
                    'minimum' => $existing['B']['minimum'] ?? 0,
                    'assumed' => $existing['B']['assumed'] ?? false,
                    'unit_verified' => $body['unit_b_verified'] ?? true,
                ];
            }
        }

        $variants = [];
        $unitsSeen = [];
        foreach ($raw as $index => $variant) {
            $key = strtoupper(trim((string) ($variant['key'] ?? ($index === 0 ? 'A' : 'B'))));
            if (!in_array($key, ['A', 'B'], true) || isset($variants[$key])) {
                throw new HttpException('Each product may have one Price A and one Price B.', 422, 'VALIDATION');
            }
            $unit = Validator::unit($variant['unit'] ?? 'Units');
            $unitKey = mb_strtolower($unit);
            if (isset($unitsSeen[$unitKey])) {
                throw new HttpException('Price A and Price B cannot use the same selling unit.', 422, 'VALIDATION');
            }
            $unitsSeen[$unitKey] = true;

            $verifiedRaw = $variant['unit_verified'] ?? true;
            $verified = !in_array(strtolower((string) $verifiedRaw), ['no', 'false', '0', 'unverified'], true);

            $variants[$key] = [
                'key' => $key,
                'label' => $key === 'A' ? 'Price A' : 'Price B',
                'unit' => $unit,
                'unit_raw' => Validator::optionalText($variant['unit_raw'] ?? '', 'Unit note', 80),
                'price' => Validator::number($variant['price'] ?? 0, 'Price ' . $key, 0, 9999999999.99),
                'stock' => Validator::quantity($variant['stock'] ?? 0, 'Stock ' . $key, 0, 999999999.999),
                'minimum' => Validator::quantity($variant['minimum'] ?? 0, 'Minimum stock', 0, 999999999.999),
                'assumed' => (bool) ($variant['assumed'] ?? false),
                'unit_verified' => $verified,
            ];
        }

        if (!isset($variants['A'])) {
            throw new HttpException('Price A and Unit A are required.', 422, 'VALIDATION');
        }

        ksort($variants);
        return array_values($variants);
    }

    private static function insertVariant(int $productId, array $variant): void
    {
        Database::execute(
            'INSERT INTO ' . Schema::t('product_variants') . '
                (product_id, variant_key, label, unit, unit_raw, price, minimum, assumed, unit_verified)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $productId,
                $variant['key'],
                $variant['label'],
                $variant['unit'],
                $variant['unit_raw'],
                $variant['price'],
                $variant['minimum'],
                $variant['assumed'] ? 1 : 0,
                $variant['unit_verified'] ? 1 : 0,
            ],
        );
    }

    private static function assertUniqueIdentifiers(string $sku, string $barcode, ?int $ignoreId = null): void
    {
        $sql = 'SELECT id, sku, barcode FROM ' . Schema::t('products') . ' WHERE ';
        $params = [];
        if ($ignoreId !== null) {
            $sql .= 'id <> ? AND ';
            $params[] = $ignoreId;
        }
        $sql .= '(sku = ?' . ($barcode !== '' ? ' OR barcode = ?' : '') . ') LIMIT 1';
        $params[] = $sku;
        if ($barcode !== '') {
            $params[] = $barcode;
        }

        $existing = Database::fetchOne($sql, $params);
        if ($existing) {
            if (strcasecmp($existing['sku'], $sku) === 0) {
                throw new HttpException('SKU is already assigned to another product.', 409, 'CONFLICT');
            }
            throw new HttpException('Barcode is already assigned to another product.', 409, 'CONFLICT');
        }
    }
}
