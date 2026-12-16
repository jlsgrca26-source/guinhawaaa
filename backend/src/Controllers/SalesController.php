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

final class SalesController
{
    public static function checkout(): never
    {
        // Only cashiers can create sales. Admins retain read-only transaction
        // access (receipts, status updates and CSV export).
        $actor = Auth::requireRole(['counter-staff']);
        $body = Http::body();

        $transactionId = Validator::optionalText($body['transaction_id'] ?? '', 'Transaction ID', 80);
        if ($transactionId !== '') {
            $prior = Database::fetchOne(
                'SELECT id FROM ' . Schema::t('orders') . '
                 WHERE source = "sales" AND transaction_id = ? LIMIT 1',
                [$transactionId],
            );
            if ($prior) {
                $state = StateRepository::snapshot($actor);
                Http::json(['state' => $state, 'sale' => self::findSale($state, (int) $prior['id'])]);
            }
        }

        $lines = self::normaliseLines($body['items'] ?? []);
        if (!$lines) {
            throw new HttpException('Your cart is empty. Add at least one product.', 422, 'VALIDATION');
        }

        $paymentMethod = Validator::text($body['payment_method'] ?? '', 'Payment method', 1, 20);
        if (!in_array($paymentMethod, Validator::PAYMENT_METHODS, true)) {
            throw new HttpException('Please choose a valid payment method.', 422, 'VALIDATION');
        }

        $paymentStatus = (array_key_exists('status', $body) && $body['status'] !== '' && $body['status'] !== null)
            ? Validator::text($body['status'], 'Payment status', 1, 20)
            : 'Completed';
        if (!in_array($paymentStatus, ['Completed', 'Pending'], true)) {
            throw new HttpException('Choose Paid or Pending as the payment status.', 422, 'VALIDATION');
        }
        if ($paymentMethod === 'GCash') {
            $paymentStatus = 'Pending';
        }
        $saleStatus = $paymentStatus === 'Pending' ? 'pending' : 'completed';
        $legacyStatus = $paymentStatus === 'Pending' ? 'Pending' : 'Paid';

        $customer = Validator::optionalText($body['customer'] ?? '', 'Customer', 160) ?: 'Walk-in Customer';
        $customerPhone = Validator::contact($body['customer_phone'] ?? '');
        $customerId = Validator::optionalText($body['customer_id'] ?? '', 'Customer ID', 20);
        $orderType = (array_key_exists('order_type', $body) && $body['order_type'] !== '' && $body['order_type'] !== null)
            ? Validator::text($body['order_type'], 'Order type', 1, 20)
            : 'Walk-in';
        if (!in_array($orderType, Validator::ORDER_TYPES, true)) {
            throw new HttpException('Choose a valid order type.', 422, 'VALIDATION');
        }
        $discount = Validator::number($body['discount'] ?? 0, 'Discount', 0, 9999999999.99);
        $amountTendered = $body['amount_tendered'] ?? null;
        $today = date('Y-m-d');

        $openedSacks = [];
        $saleId = Database::transaction(function () use ($lines, $paymentMethod, $paymentStatus, $saleStatus, $legacyStatus, $orderType, $customer, $customerPhone, $customerId, $discount, $transactionId, $actor, $today, $amountTendered, &$openedSacks): int {
            $lockedVariants = [];
            $stockPools = [];
            $loadVariant = static function (int $productId, string $variantKey) use (&$lockedVariants, &$stockPools): ?array {
                $poolKey = $productId . ':' . $variantKey;
                if (!array_key_exists($poolKey, $lockedVariants)) {
                    $variant = Inventory::variant($productId, $variantKey, true);
                    $lockedVariants[$poolKey] = $variant;
                    if ($variant) {
                        $stockPools[$poolKey] = (float) $variant['stock'];
                    }
                }
                return $lockedVariants[$poolKey];
            };

            // Lock variants and validate product eligibility first, keeping explicit
            // whole-sack reservations ahead of kg auto-opening so a post-sale or
            // shortfall sack open never steals a sack the customer is buying whole.
            $sackIndices = [];
            $otherIndices = [];
            foreach ($lines as $idx => $line) {
                $variant = $loadVariant($line['product_id'], $line['variant']);
                if (!$variant) {
                    throw new HttpException('One of the products in the cart no longer exists.', 404, 'NOT_FOUND');
                }
                if ((int) $variant['archived'] === 1) {
                    throw new HttpException("{$variant['product_name']} is archived and cannot be sold.", 422, 'VALIDATION');
                }
                if (!empty($variant['expiration_date']) && $variant['expiration_date'] < $today) {
                    throw new HttpException("{$variant['product_name']} has expired and cannot be sold.", 422, 'VALIDATION');
                }

                $soldQuantity = (float) $line['quantity'];
                $soldUnit = (string) $variant['unit'];
                if (Inventory::isSackUnit($soldUnit)) {
                    if (round($soldQuantity) !== $soldQuantity) {
                        throw new HttpException('Sacks must be sold in whole numbers.', 422, 'VALIDATION');
                    }
                    $sackIndices[] = $idx;
                } else {
                    $otherIndices[] = $idx;
                }

                $kgKey = Inventory::kgVariantKey($line['product_id']);
                if ($kgKey !== null) {
                    $loadVariant($line['product_id'], $kgKey);
                }
                $sackKey = Inventory::sackVariantKey($line['product_id']);
                if ($sackKey !== null) {
                    $loadVariant($line['product_id'], $sackKey);
                }
            }

            $priced = [];
            $preOpenSacks = [];
            $kgDepletedCandidates = [];
            $subtotal = 0.0;

            foreach (array_merge($sackIndices, $otherIndices) as $idx) {
                $line = $lines[$idx];
                $poolKey = $line['product_id'] . ':' . $line['variant'];
                $variant = $lockedVariants[$poolKey];
                $soldQuantity = (float) $line['quantity'];
                $soldUnit = (string) $variant['unit'];
                $sackWeight = (float) ($variant['sack_weight_kg'] ?? 0);

                $deductVariant = (string) $line['variant'];
                $deductQuantity = $soldQuantity;
                $deductUnit = $soldUnit;
                $available = (float) ($stockPools[$poolKey] ?? 0.0);

                if (Inventory::isSackUnit($soldUnit)) {
                    // Prefer dedicated sealed-sack stock; fall back to pooled kg
                    // only for legacy products whose sack stock is empty (0).
                    if ($available <= 0.000001 && $sackWeight > 0) {
                        $kgKey = Inventory::kgVariantKey($line['product_id']);
                        if ($kgKey !== null) {
                            $kgPoolKey = $line['product_id'] . ':' . $kgKey;
                            $kgVariant = $lockedVariants[$kgPoolKey] ?? null;
                            if ($kgVariant) {
                                $deductVariant = $kgKey;
                                $deductQuantity = round($soldQuantity * $sackWeight, 3);
                                $deductUnit = (string) $kgVariant['unit'];
                                $available = (float) ($stockPools[$kgPoolKey] ?? 0.0);
                            }
                        }
                    }
                } elseif (Inventory::isKgUnit($soldUnit)) {
                    if ($deductQuantity > $available + 0.000001 && $sackWeight > 0) {
                        $sackKey = Inventory::sackVariantKey($line['product_id']);
                        if ($sackKey !== null) {
                            $sackPoolKey = $line['product_id'] . ':' . $sackKey;
                            $sacksAvailable = (float) ($stockPools[$sackPoolKey] ?? 0.0);
                            $shortfall = $deductQuantity - $available;
                            $sacksNeeded = (int) ceil(($shortfall - 0.000001) / $sackWeight);
                            if ($sacksNeeded >= 1 && $sacksAvailable + 0.000001 >= $sacksNeeded) {
                                $preOpenSacks[$idx] = $sacksNeeded;
                                $stockPools[$sackPoolKey] = max(0.0, round($sacksAvailable - $sacksNeeded, 3));
                                $available = round($available + $sacksNeeded * $sackWeight, 3);
                                $stockPools[$poolKey] = $available;
                            }
                        }
                    }
                    $kgDepletedCandidates[$line['product_id']] = [
                        'kg_key' => $deductVariant,
                        'sack_weight' => $sackWeight,
                    ];
                }

                $deductPoolKey = $line['product_id'] . ':' . $deductVariant;
                if ($deductQuantity > $available + 0.000001) {
                    $message = $deductUnit !== $soldUnit && Inventory::isSackUnit($soldUnit)
                        ? 'Only ' . self::trimNumber($available) . " kg of {$variant['product_name']} are available"
                            . ' (1 sack = ' . self::trimNumber($sackWeight) . ' kg).'
                        : 'Only ' . self::trimNumber($available) . " {$deductUnit} of {$variant['product_name']} are available.";
                    throw new HttpException($message, 422, 'INSUFFICIENT_STOCK');
                }

                $next = max(0.0, round($available - $deductQuantity, 3));
                $stockPools[$deductPoolKey] = $next;

                $lineTotal = round($variant['price'] * $soldQuantity, 2);
                $subtotal += $lineTotal;
                $costInfo = Inventory::resolveVariantUnitCost(
                    (float) ($variant['product_cost'] ?? 0),
                    $sackWeight,
                    $line['variant'],
                    $soldUnit,
                    null,
                    $line['product_id'],
                );
                $priced[$idx] = [
                    'product_id' => $line['product_id'],
                    'variant' => $line['variant'],
                    'product' => $variant['product_name'],
                    'category' => $variant['category'],
                    'unit' => $soldUnit,
                    'quantity' => $soldQuantity,
                    'price' => (float) $variant['price'],
                    'total' => $lineTotal,
                    'unit_cost_at_sale' => $costInfo['unit_cost'],
                    'line_cost_basis' => $costInfo['basis'],
                    'stock' => $available,
                    'next' => $next,
                    'deduct_variant' => $deductVariant,
                    'deduct_quantity' => $deductQuantity,
                    'deduct_unit' => $deductUnit,
                ];
            }
            ksort($priced);

            // Auto-open 1 sack for any retail kg item that reached 0 after the sale.
            $postOpenProducts = [];
            foreach ($kgDepletedCandidates as $pid => $info) {
                $kgPoolKey = $pid . ':' . $info['kg_key'];
                $remainingKg = (float) ($stockPools[$kgPoolKey] ?? 0.0);
                if ($remainingKg <= 0.000001 && $info['sack_weight'] > 0) {
                    $sackKey = Inventory::sackVariantKey($pid);
                    if ($sackKey !== null) {
                        $sackPoolKey = $pid . ':' . $sackKey;
                        if (($stockPools[$sackPoolKey] ?? 0.0) >= 1.0 - 0.000001) {
                            $postOpenProducts[] = $pid;
                            $stockPools[$sackPoolKey] = max(0.0, round($stockPools[$sackPoolKey] - 1, 3));
                            $stockPools[$kgPoolKey] = round($remainingKg + $info['sack_weight'], 3);
                        }
                    }
                }
            }

            $subtotal = round($subtotal, 2);
            if ($discount > $subtotal) {
                throw new HttpException('Discount cannot be higher than the subtotal.', 422, 'VALIDATION');
            }
            $total = round($subtotal - $discount, 2);

            $tendered = $paymentStatus === 'Pending' ? 0.0 : $total;
            if ($paymentStatus !== 'Pending' && $paymentMethod === 'Cash') {
                $tendered = ($total <= 0.0 && ($amountTendered === null || $amountTendered === ''))
                    ? 0.0
                    : Validator::number($amountTendered, 'Cash amount received', 0, 9999999999.99);
                if ($tendered < $total) {
                    throw new HttpException('The amount received is lower than the amount due.', 422, 'VALIDATION');
                }
            }

            $receiptNo = Inventory::nextSaleNumber();
            $transaction = $transactionId !== '' ? $transactionId : 'TXN-' . bin2hex(random_bytes(8));

            Database::execute(
                'INSERT INTO ' . Schema::t('orders') . '
                    (order_no, order_type, status, source, legacy_order_type, legacy_status,
                     customer, customer_phone, customer_id, subtotal, discount, total, payment_method,
                     amount_tendered, change_due, cashier, user_id, staff_code,
                     transaction_id, order_date)
                 VALUES (?, ?, ?, "sales", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE())',
                [
                    $receiptNo,
                    $orderType === 'Online' ? 'online' : 'pos',
                    $saleStatus,
                    $orderType,
                    $legacyStatus,
                    $customer,
                    $customerPhone,
                    $customerId !== '' ? $customerId : null,
                    $subtotal,
                    $discount,
                    $total,
                    $paymentMethod,
                    $tendered,
                    $paymentStatus === 'Pending' ? 0.0 : round($tendered - $total, 2),
                    $actor['name'],
                    (int) $actor['id'],
                    $actor['code'],
                    $transaction,
                ],
            );
            $saleId = Database::lastId();

            foreach ($priced as $line) {
                Database::execute(
                    'INSERT INTO ' . Schema::t('order_items') . '
                        (order_id, product_id, variant_key, product_name, category, unit, quantity, price, total, unit_cost_at_sale, line_cost_basis)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $saleId,
                        $line['product_id'],
                        $line['variant'],
                        $line['product'],
                        $line['category'],
                        $line['unit'],
                        $line['quantity'],
                        $line['price'],
                        $line['total'],
                        $line['unit_cost_at_sale'],
                        $line['line_cost_basis'],
                    ],
                );
            }

            // Apply stock deductions in the exact same order used by $stockPools
            // (whole sacks before retail/kg auto-opens and legacy kg fallbacks) so
            // Inventory::openSack() never gets overwritten by a stale $line['next'].
            foreach (array_merge($sackIndices, $otherIndices) as $idx) {
                $line = $priced[$idx];
                if (!empty($preOpenSacks[$idx])) {
                    $openedSacks[] = Inventory::openSack(
                        $line['product_id'],
                        (int) $preOpenSacks[$idx],
                        $actor,
                        "Auto-opened for {$receiptNo}",
                    );
                }

                $next = $line['next'];
                Inventory::setStock($line['product_id'], $line['deduct_variant'], $next);
                Database::execute(
                    'UPDATE ' . Schema::t('products') . ' SET awaiting_stock = 0 WHERE id = ?',
                    [$line['product_id']],
                );

                $remarks = "{$customer} · {$orderType} · {$paymentMethod} sale";
                if ($paymentStatus === 'Pending') {
                    $remarks .= ' (payment pending)';
                }
                if ($line['deduct_variant'] !== $line['variant']) {
                    $remarks .= " ({$line['quantity']} {$line['unit']} deducted as "
                        . self::trimNumber($line['deduct_quantity']) . " {$line['deduct_unit']})";
                }

                Inventory::recordMovement(
                    $receiptNo,
                    $line['product_id'],
                    $line['deduct_variant'],
                    $line['product'],
                    $line['deduct_unit'],
                    'Sale',
                    $line['deduct_quantity'],
                    $line['stock'],
                    $next,
                    $remarks,
                    $actor,
                    ['customer' => $customer, 'reason' => $orderType],
                );
            }

            foreach ($postOpenProducts as $pid) {
                $openedSacks[] = Inventory::openSack(
                    $pid,
                    1,
                    $actor,
                    "Auto-opened when retail kg reached 0 on {$receiptNo}",
                );
            }

            Auth::businessAudit(
                $paymentStatus === 'Pending' ? 'Sale Pending Payment' : 'Sale Completed',
                "{$receiptNo}: ₱" . number_format($total, 2) . " via {$paymentMethod}",
                $actor,
            );

            return $saleId;
        });

        $state = StateRepository::snapshot($actor);
        Http::json([
            'state' => $state,
            'sale' => self::findSale($state, $saleId),
            'opened_sacks' => $openedSacks,
        ], 201);
    }

    public static function hold(): never
    {
        // Held orders are a POS feature and stay cashier-only.
        $actor = Auth::requireRole(['counter-staff']);
        $body = Http::body();
        $items = $body['items'] ?? [];
        if (!is_array($items) || !$items) {
            throw new HttpException('Add at least one product before suspending the order.', 422, 'VALIDATION');
        }
        if (count($items) > 200) {
            throw new HttpException('That cart is too large to suspend.', 422, 'VALIDATION');
        }

        $clean = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $variant = strtoupper(Validator::optionalText($item['variant'] ?? 'A', 'Variant', 10) ?: 'A');
            if (!in_array($variant, ['A', 'B'], true)) {
                throw new HttpException('Choose a valid selling unit.', 422, 'VALIDATION');
            }
            $clean[] = [
                'id' => Validator::integer($item['id'] ?? 0, 'Cart product'),
                'variant' => $variant,
                'name' => Validator::text($item['name'] ?? '', 'Cart product name', 1, 190),
                'category' => Validator::optionalText($item['category'] ?? '', 'Category', 60),
                'image' => Validator::imageReference($item['image'] ?? '', 'Product image'),
                'price' => Validator::number($item['price'] ?? 0, 'Price', 0, 9999999999.99),
                'stock' => Validator::quantity($item['stock'] ?? 0, 'Stock', 0, 999999999.999),
                'unit' => Validator::text($item['unit'] ?? 'Units', 'Unit', 1, 40),
                'sack_weight_kg' => Validator::quantity($item['sack_weight_kg'] ?? 0, 'Sack weight', 0, 1000),
                'qty' => Validator::quantity($item['qty'] ?? 0, 'Quantity', 0.01, 100000),
                'key' => Validator::optionalText($item['key'] ?? '', 'Cart key', 60),
            ];
        }

        if (!$clean) {
            throw new HttpException('Add at least one valid product before suspending the order.', 422, 'VALIDATION');
        }

        $paymentMethod = (array_key_exists('payment_method', $body) && $body['payment_method'] !== '' && $body['payment_method'] !== null)
            ? Validator::text($body['payment_method'], 'Payment method', 1, 20)
            : 'Cash';
        if (!in_array($paymentMethod, Validator::PAYMENT_METHODS, true)) {
            throw new HttpException('Please choose a valid payment method.', 422, 'VALIDATION');
        }

        $orderType = (array_key_exists('order_type', $body) && $body['order_type'] !== '' && $body['order_type'] !== null)
            ? Validator::text($body['order_type'], 'Order type', 1, 20)
            : 'Walk-in';
        if (!in_array($orderType, Validator::ORDER_TYPES, true)) {
            throw new HttpException('Choose a valid order type.', 422, 'VALIDATION');
        }

        $discount = Validator::number($body['discount'] ?? 0, 'Discount', 0, 9999999999.99);
        $tendered = Validator::optionalText($body['amount_tendered'] ?? '', 'Amount tendered', 40);
        $holdNo = Inventory::nextHoldNumber();

        $orderId = 0;
        Database::transaction(function () use ($holdNo, $clean, $discount, $paymentMethod, $orderType, $tendered, $actor, &$orderId): void {
            Database::execute(
                'INSERT INTO ' . Schema::t('orders') . '
                    (order_no, order_type, status, source, legacy_order_type, customer,
                     discount, payment_method, amount_tendered, cashier, user_id, staff_code,
                     order_date, hold_date)
                 VALUES (?, ?, "held", "held_orders", ?, "Walk-in Customer", ?, ?, ?, ?, ?, ?, CURDATE(), CURDATE())',
                [
                    $holdNo,
                    $orderType === 'Online' ? 'online' : 'pos',
                    $orderType,
                    $discount,
                    $paymentMethod,
                    $tendered,
                    $actor['name'],
                    (int) $actor['id'],
                    $actor['code'],
                ],
            );
            $orderId = Database::lastId();

            foreach ($clean as $item) {
                Database::execute(
                    'INSERT INTO ' . Schema::t('order_items') . '
                        (order_id, product_id, variant_key, product_name, category, unit, quantity, price, total)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $orderId,
                        $item['id'],
                        $item['variant'],
                        $item['name'],
                        $item['category'],
                        $item['unit'],
                        $item['qty'],
                        $item['price'],
                        round($item['qty'] * $item['price'], 2),
                    ],
                );
            }
        });

        $state = StateRepository::snapshot($actor);
        $held = null;
        foreach ($state['heldOrders'] as $order) {
            if ((int) $order['id'] === $orderId) {
                $held = $order;
                break;
            }
        }

        Http::json(['state' => $state, 'held' => $held], 201);
    }

    public static function setStatus(int $id): never
    {
        $actor = Auth::requireRole(['admin', 'counter-staff']);
        $body = Http::body();
        $status = Validator::text($body['status'] ?? '', 'Sale status', 1, 20);

        $stored = [
            'Completed' => 'completed',
            'Paid' => 'completed',
            'Pending' => 'pending',
            'Cancelled' => 'cancelled',
            'Refunded' => 'refunded',
            'Void' => 'void',
        ];
        if (!isset($stored[$status])) {
            throw new HttpException('Choose a valid sale status.', 422, 'VALIDATION');
        }
        $nextStatus = $stored[$status];

        Database::transaction(static function () use ($id, $status, $nextStatus, $actor): void {
            $sale = Database::fetchOne(
                'SELECT * FROM ' . Schema::t('orders') . ' WHERE source = "sales" AND id = ? LIMIT 1 FOR UPDATE',
                [$id],
            );
            if (!$sale) {
                throw new HttpException('That sale no longer exists.', 404, 'NOT_FOUND');
            }
            if ($actor['role'] !== 'admin' && (string) $sale['staff_code'] !== (string) $actor['code']) {
                throw new HttpException('You can only update your own sales.', 403, 'FORBIDDEN');
            }

            $prevStatus = strtolower((string) ($sale['status'] ?? ''));
            if ($prevStatus === $nextStatus) {
                return;
            }

            $wasActive = in_array($prevStatus, ['completed', 'pending'], true);
            $willBeActive = in_array($nextStatus, ['completed', 'pending'], true);

            if ($wasActive !== $willBeActive) {
                $movements = Database::fetchAll(
                    'SELECT product_id, variant_key, unit, quantity
                     FROM ' . Schema::t('inventory_transactions') . '
                     WHERE reference = ? AND transaction_type = "sale" AND product_id IS NOT NULL
                     ORDER BY id ASC',
                    [$sale['order_no']],
                );
                if (!$movements) {
                    $movements = Database::fetchAll(
                        'SELECT product_id, variant_key, unit, quantity
                         FROM ' . Schema::t('order_items') . '
                         WHERE order_id = ? AND product_id IS NOT NULL
                         ORDER BY id ASC',
                        [$id],
                    );
                }

                $deltas = [];
                foreach ($movements as $row) {
                    $pid = (int) $row['product_id'];
                    $vkey = strtoupper((string) ($row['variant_key'] ?: 'A'));
                    $qty = (float) $row['quantity'];
                    if ($pid <= 0 || $qty <= 0) {
                        continue;
                    }
                    $poolKey = $pid . ':' . $vkey;
                    if (!isset($deltas[$poolKey])) {
                        $deltas[$poolKey] = [
                            'product_id' => $pid,
                            'variant_key' => $vkey,
                            'quantity' => 0.0,
                        ];
                    }
                    $deltas[$poolKey]['quantity'] = round($deltas[$poolKey]['quantity'] + $qty, 3);
                }

                foreach ($deltas as $entry) {
                    $variant = Inventory::variant($entry['product_id'], $entry['variant_key'], true);
                    if (!$variant) {
                        continue;
                    }
                    $previousStock = (float) $variant['stock'];
                    if (!$willBeActive) {
                        // Sale voided or refunded: return deducted inventory and log adjustment.
                        $nextStock = round($previousStock + $entry['quantity'], 3);
                        Inventory::setStock($entry['product_id'], $entry['variant_key'], $nextStock);
                        Inventory::recordMovement(
                            Inventory::nextReference('RET'),
                            $entry['product_id'],
                            $entry['variant_key'],
                            (string) $variant['product_name'],
                            (string) $variant['unit'],
                            'Adjustment',
                            $entry['quantity'],
                            $previousStock,
                            $nextStock,
                            "Returned from {$status} sale {$sale['order_no']}",
                            $actor,
                            ['customer' => (string) ($sale['customer'] ?? ''), 'reason' => $status],
                        );
                    } else {
                        // Sale reinstated to active: verify available stock and deduct again.
                        if ($entry['quantity'] > $previousStock + 0.000001) {
                            throw new HttpException(
                                "Cannot mark {$sale['order_no']} as {$status}: only " . self::trimNumber($previousStock) . " {$variant['unit']} of {$variant['product_name']} available.",
                                422,
                                'INSUFFICIENT_STOCK',
                            );
                        }
                        $nextStock = max(0.0, round($previousStock - $entry['quantity'], 3));
                        Inventory::setStock($entry['product_id'], $entry['variant_key'], $nextStock);
                        Inventory::recordMovement(
                            Inventory::nextReference('SALE'),
                            $entry['product_id'],
                            $entry['variant_key'],
                            (string) $variant['product_name'],
                            (string) $variant['unit'],
                            'Sale',
                            $entry['quantity'],
                            $previousStock,
                            $nextStock,
                            "Reinstated {$sale['order_no']} to {$status}",
                            $actor,
                            ['customer' => (string) ($sale['customer'] ?? ''), 'reason' => $status],
                        );
                    }
                }
            }

            if ($prevStatus === 'pending' && $nextStatus === 'completed') {
                Database::execute(
                    'UPDATE ' . Schema::t('orders') . ' SET status = ?, amount_tendered = total, change_due = 0 WHERE id = ?',
                    [$nextStatus, $id],
                );
            } else {
                Database::execute(
                    'UPDATE ' . Schema::t('orders') . ' SET status = ? WHERE id = ?',
                    [$nextStatus, $id],
                );
            }
            Auth::businessAudit('Sale Status Updated', "{$sale['order_no']} marked {$status}", $actor);
        });

        Http::json(['state' => StateRepository::snapshot($actor)]);
    }

    public static function removeHeld(int $id): never
    {
        $actor = Auth::requireRole(['admin', 'counter-staff']);
        Database::transaction(static function () use ($id, $actor): void {
            $held = Database::fetchOne(
                'SELECT id, staff_code FROM ' . Schema::t('orders') . ' WHERE id = ? AND status = "held" AND source = "held_orders" LIMIT 1 FOR UPDATE',
                [$id],
            );
            if (!$held) {
                throw new HttpException('Held order not found.', 404, 'NOT_FOUND');
            }
            if ($actor['role'] !== 'admin' && (string) ($held['staff_code'] ?? '') !== (string) $actor['code']) {
                throw new HttpException('You can only delete your own held orders.', 403, 'FORBIDDEN');
            }
            Database::execute(
                'DELETE FROM ' . Schema::t('order_items') . ' WHERE order_id = ?',
                [$id],
            );
            Database::execute(
                'DELETE FROM ' . Schema::t('orders') . ' WHERE id = ? AND status = "held" AND source = "held_orders"',
                [$id],
            );
        });
        Http::json(['state' => StateRepository::snapshot($actor)]);
    }

    /** @return array<int, array{product_id:int,variant:string,quantity:float}> */
    private static function normaliseLines(mixed $items): array
    {
        if (!is_array($items) || !$items) {
            return [];
        }
        if (count($items) > 200) {
            throw new HttpException('That cart is too large to process.', 422, 'VALIDATION');
        }

        $grouped = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $productId = Validator::integer($item['product_id'] ?? 0, 'Product');
            $variant = strtoupper(Validator::optionalText($item['variant'] ?? 'A', 'Selling unit', 10) ?: 'A');
            if (!in_array($variant, ['A', 'B'], true)) {
                throw new HttpException('Choose a valid selling unit.', 422, 'VALIDATION');
            }
            $quantity = Validator::quantity($item['quantity'] ?? 0, 'Quantity', 0.01, 100000);
            $key = $productId . ':' . $variant;
            if (isset($grouped[$key])) {
                $grouped[$key]['quantity'] += $quantity;
            } else {
                $grouped[$key] = [
                    'product_id' => $productId,
                    'variant' => $variant,
                    'quantity' => $quantity,
                ];
            }
        }

        return array_values(array_map(static function (array $line): array {
            $line['quantity'] = round($line['quantity'], 3);
            return $line;
        }, $grouped));
    }

    private static function findSale(array $state, int $saleId): ?array
    {
        foreach ($state['sales'] as $sale) {
            if ((int) $sale['id'] === $saleId) {
                return $sale;
            }
        }
        return null;
    }

    private static function isSackUnit(string $unit): bool
    {
        return Inventory::isSackUnit($unit);
    }

    private static function trimNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
