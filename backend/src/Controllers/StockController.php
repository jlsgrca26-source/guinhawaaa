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

final class StockController
{
    public static function stockIn(): never
    {
        $actor = Auth::requireRole(['admin', 'inventory-staff']);
        self::inbound(Http::body(), $actor, false);
        Http::json(['state' => StateRepository::snapshot($actor)]);
    }

    public static function delivery(): never
    {
        $actor = Auth::requireRole(['admin', 'inventory-staff']);
        self::inbound(Http::body(), $actor, true);
        Http::json(['state' => StateRepository::snapshot($actor)]);
    }

    public static function openSack(): never
    {
        $actor = Auth::requireRole(['admin', 'inventory-staff', 'counter-staff']);
        $body = Http::body();
        $productId = Validator::integer($body['product_id'] ?? 0, 'Product');
        $count = isset($body['quantity']) ? Validator::integer($body['quantity'], 'Sacks to open', 1, 1000) : 1;
        $kgPerSack = null;
        if (isset($body['kg_per_sack']) && $body['kg_per_sack'] !== '' && $body['kg_per_sack'] !== null) {
            $kgPerSack = Validator::quantity($body['kg_per_sack'], 'Kg per sack', 0.1, 1000);
        }

        $opened = Database::transaction(static function () use ($productId, $count, $actor, $kgPerSack): array {
            return Inventory::openSack($productId, $count, $actor, 'Opened at counter', $kgPerSack);
        });

        Http::json([
            'state' => StateRepository::snapshot($actor),
            'opened' => $opened,
        ]);
    }

    public static function stockOut(): never
    {
        $actor = Auth::requireRole(['admin', 'inventory-staff']);
        $body = Http::body();

        $productId = Validator::integer($body['product_id'] ?? 0, 'Product');
        $quantity = Validator::quantity($body['quantity'] ?? 0, 'Quantity', 0.01, 999999999.999);
        $reason = Validator::optionalText($body['reason'] ?? 'Customer Order', 'Stock-out reason', 60) ?: 'Customer Order';
        if (!in_array($reason, Validator::STOCK_OUT_REASONS, true)) {
            throw new HttpException('Choose a valid stock-out reason.', 422, 'VALIDATION');
        }
        $variantKey = Inventory::resolveVariantKey(
            $productId,
            Validator::optionalText($body['variant'] ?? '', 'Variant', 10),
            Validator::optionalText($body['movement_unit'] ?? '', 'Unit', 40),
        );
        $customer = Validator::optionalText($body['customer'] ?? '', 'Customer', 160);
        $remarks = Validator::optionalText($body['remarks'] ?? '', 'Remarks', 500);
        $reference = strtoupper(Validator::optionalText($body['reference'] ?? '', 'Reference number', 40));
        $isIssue = in_array($reason, ['Damaged', 'Expired'], true);
        $action = $isIssue ? $reason : 'Stock Out';
        $prefix = $isIssue ? 'ISS' : 'SO';

        Database::transaction(function () use ($productId, $quantity, $reason, $variantKey, $customer, $remarks, $reference, $isIssue, $action, $prefix, $actor): void {
            $product = Inventory::product($productId, true);
            if ((int) $product['archived'] === 1) {
                throw new HttpException('Archived products cannot be issued.', 422, 'VALIDATION');
            }

            $variant = Inventory::variant($productId, $variantKey, true);
            if (!$variant) {
                throw new HttpException('Choose a valid selling unit.', 422, 'VALIDATION');
            }

            $previous = (float) $variant['stock'];
            if ($quantity > $previous) {
                throw new HttpException(
                    'Quantity cannot exceed current stock. Only ' . self::trimNumber($previous) . ' ' . $variant['unit'] . ' available.',
                    422,
                    'INSUFFICIENT_STOCK',
                );
            }

            if ($reference === '') {
                $reference = Inventory::nextReference($prefix);
            } else {
                $duplicate = Database::fetchOne('SELECT id FROM ' . Schema::t('inventory_transactions') . ' WHERE reference = ? LIMIT 1', [$reference]);
                if ($duplicate) {
                    throw new HttpException('That stock movement reference has already been recorded.', 409, 'CONFLICT');
                }
            }

            $next = $previous - $quantity;
            Inventory::setStock($productId, $variantKey, $next);

            $parts = array_filter([
                $customer,
                $reason !== 'Customer Order' ? $reason : '',
                $remarks,
            ], static fn ($part) => $part !== '');
            $movementRemarks = implode(' · ', $parts);

            Inventory::recordMovement(
                $reference,
                $productId,
                $variantKey,
                $product['name'],
                $variant['unit'],
                $action,
                $quantity,
                $previous,
                $next,
                $movementRemarks,
                $actor,
                ['customer' => $customer, 'reason' => $reason],
            );

            Auth::businessAudit(
                $action === 'Stock Out' ? 'Stock Out' : "{$reason} Product",
                "{$product['name']}: -" . self::trimNumber($quantity) . " {$variant['unit']}",
                $actor,
            );
        });

        Http::json(['state' => StateRepository::snapshot($actor)]);
    }

    private static function inbound(array $body, array $actor, bool $isDelivery): void
    {
        $productId = Validator::integer($body['product_id'] ?? 0, 'Product');
        $quantity = Validator::quantity($body['quantity'] ?? 0, 'Quantity', 0.01, 999999999.999);
        $variantKey = Inventory::resolveVariantKey(
            $productId,
            Validator::optionalText($body['variant'] ?? '', 'Variant', 10),
            Validator::optionalText($body['movement_unit'] ?? '', 'Unit', 40),
        );
        $remarks = Validator::optionalText($body['remarks'] ?? '', 'Remarks', 500);
        $reference = strtoupper(Validator::optionalText($body['reference'] ?? '', 'Reference number', 40));
        $supplierCode = Validator::optionalText($body['supplier_id'] ?? '', 'Supplier ID', 40);
        $supplierName = Validator::optionalText($body['supplier'] ?? '', 'Supplier', 160);
        $expirationDate = Validator::date($body['expiration_date'] ?? '', 'Expiration date');
        $receivedDate = Validator::date($body['received_date'] ?? '', 'Date received') ?: date('Y-m-d');
        $batchNo = Validator::optionalText($body['batch_no'] ?? '', 'Batch number', 60);

        if ($isDelivery && $supplierCode === '') {
            throw new HttpException('Please select a supplier.', 422, 'VALIDATION');
        }

        Database::transaction(function () use ($productId, $quantity, $variantKey, $remarks, $reference, $supplierCode, $supplierName, $isDelivery, $actor, $expirationDate, $receivedDate, $batchNo): void {
            $product = Inventory::product($productId, true);
            if ((int) $product['archived'] === 1) {
                throw new HttpException('Archived products cannot receive stock.', 422, 'VALIDATION');
            }

            $variant = Inventory::variant($productId, $variantKey, true);
            if (!$variant) {
                throw new HttpException('Choose a valid selling unit.', 422, 'VALIDATION');
            }

            $supplierId = null;
            $resolvedSupplier = $supplierName;
            if ($supplierCode !== '') {
                $supplier = Database::fetchOne(
                    'SELECT id, name FROM ' . Schema::t('suppliers') . ' WHERE code = ? LIMIT 1',
                    [$supplierCode],
                );
                if (!$supplier) {
                    throw new HttpException('That supplier no longer exists.', 404, 'NOT_FOUND');
                }
                $supplierId = (int) $supplier['id'];
                $resolvedSupplier = $supplier['name'];
            }

            if ($reference === '') {
                $reference = Inventory::nextReference('SI');
            } else {
                $duplicate = Database::fetchOne('SELECT id FROM ' . Schema::t('inventory_transactions') . ' WHERE reference = ? LIMIT 1', [$reference]);
                if ($duplicate) {
                    throw new HttpException('That stock movement reference has already been recorded.', 409, 'CONFLICT');
                }
            }

            $previous = (float) $variant['stock'];
            $next = $previous + $quantity;
            Inventory::setStock($productId, $variantKey, $next);
            Database::execute(
                'UPDATE ' . Schema::t('products') . ' SET awaiting_stock = 0 WHERE id = ?',
                [$productId],
            );

            $movementRemarks = $remarks !== '' ? $remarks : ($resolvedSupplier !== '' ? $resolvedSupplier : 'Stock received');

            $movementId = Inventory::recordMovement(
                $reference,
                $productId,
                $variantKey,
                $product['name'],
                $variant['unit'],
                'Stock In',
                $quantity,
                $previous,
                $next,
                $movementRemarks,
                $actor,
                [
                    'supplier_id' => $supplierId,
                    'supplier_name' => $resolvedSupplier,
                    'is_delivery' => $isDelivery,
                ],
            );

            // Append an immutable lot so earlier receipts keep their own dates.
            Inventory::recordBatch(
                $productId,
                $variantKey,
                $quantity,
                $receivedDate,
                $expirationDate,
                $resolvedSupplier,
                $reference,
                $movementId,
                $batchNo !== '' ? $batchNo : $reference,
            );
            if ($expirationDate !== null) {
                Database::execute(
                    'UPDATE ' . Schema::t('products') . ' SET expiration_date = ?, received_date = ? WHERE id = ?',
                    [$expirationDate, $receivedDate, $productId],
                );
            } else {
                Database::execute(
                    'UPDATE ' . Schema::t('products') . ' SET received_date = ? WHERE id = ?',
                    [$receivedDate, $productId],
                );
            }

            Auth::businessAudit(
                'Stock In',
                "{$product['name']}: +" . self::trimNumber($quantity) . " {$variant['unit']}",
                $actor,
            );
        });
    }

    private static function trimNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
