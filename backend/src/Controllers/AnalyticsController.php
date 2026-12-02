<?php

declare(strict_types=1);

namespace Guinhawa\Controllers;

use DateTimeImmutable;
use Guinhawa\Auth;
use Guinhawa\Database;
use Guinhawa\Http;
use Guinhawa\HttpException;
use Guinhawa\Inventory;
use Guinhawa\Schema;
use Guinhawa\Validator;

/**
 * Business intelligence & sales analytics derived from completed POS
 * transactions (`status IN ('completed','paid') AND source = 'sales'`).
 * Cancelled, voided, refunded, and held records are excluded from revenue
 * and profitability figures and reported separately.
 */
final class AnalyticsController
{
    private const COMPLETED = "o.status IN ('completed', 'paid') AND o.source = 'sales'";

    public static function index(): never
    {
        $user = Auth::requireUser();

        $from = Validator::date(Http::query('from'), 'From date') ?: null;
        $to = Validator::date(Http::query('to'), 'To date') ?: null;
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        $includeComparison = Http::query('compare') === '1';
        $includeFull = Http::query('full') === '1' && ($user['role'] ?? '') === 'admin';
        $seasonalMonth = (int) (new DateTimeImmutable('first day of next month'))->format('n');
        if ($includeFull) {
            $seasonalMonth = self::requestedSeasonalMonth();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $period = self::computePeriod($from, $to, $includeFull);

        $payload = [
            'range' => ['from' => $from, 'to' => $to],
            'summary' => self::augmentGlobalSnapshotMetrics($period['summary']),
            'daily' => $period['daily'],
            'payments' => $period['payments'],
            'best_sellers' => $period['products'],
            'categories' => $period['categories'],
        ];

        if ($includeComparison) {
            $prevRange = self::previousPeriodRange($from, $to, $period['summary']);
            $prevPeriod = self::computePeriod($prevRange['from'], $prevRange['to'], false);
            $payload['comparison'] = [
                'range' => $prevRange,
                'summary' => $prevPeriod['summary'],
            ];
        }

        if ($includeFull) {
            $payload['unit_mix'] = $period['unit_mix'];
            $payload['unit_mix_daily'] = $period['unit_mix_daily'];
            $payload['products'] = $period['products'];
            $payload['seasonal_insights'] = self::seasonalProductInsights($seasonalMonth);
            $payload['cashiers'] = $period['cashiers'];
            $payload['inventory_snapshot'] = self::inventorySnapshot($from, $to, $period['products']);
            $payload['sack_openings'] = self::sackOpenings($from, $to);
            $payload['movements'] = self::movements($from, $to);
            $payload['cancelled_transactions'] = self::cancelledTransactions($from, $to);
        }

        Http::json(['analytics' => $payload]);
    }

    private static function requestedSeasonalMonth(): int
    {
        $rawMonth = Http::query('seasonal_month');
        if ($rawMonth === '') {
            return (int) (new DateTimeImmutable('first day of next month'))->format('n');
        }

        $month = filter_var($rawMonth, FILTER_VALIDATE_INT);
        if ($month === false || $month < 1 || $month > 12) {
            throw new HttpException('Forecast month must be between 1 and 12.', 422, 'VALIDATION');
        }

        return $month;
    }

    private static function seasonalProductInsights(int $targetMonth): array
    {
        $monthStart = new DateTimeImmutable('first day of this month');
        $historyStart = $monthStart->modify('-36 months');
        $lastCompleteMonth = $monthStart->modify('-1 month');
        $targetYear = (int) $monthStart->format('Y');
        if ($targetMonth < (int) $monthStart->format('n')) {
            $targetYear++;
        }
        $targetDate = $monthStart->setDate($targetYear, $targetMonth, 1);
        $rows = Database::fetchAll(
            'SELECT i.product_id, i.product_name,
                    COALESCE(NULLIF(i.category, ""), p.category, "Uncategorised") AS category,
                    COALESCE(NULLIF(TRIM(i.unit), ""), "Units") AS sales_unit,
                    YEAR(o.order_date) AS sale_year,
                    MONTH(o.order_date) AS sale_month,
                    SUM(i.quantity) AS quantity
             FROM ' . Schema::t('order_items') . ' i
             JOIN ' . Schema::t('orders') . ' o ON o.id = i.order_id
             LEFT JOIN ' . Schema::t('products') . ' p ON p.id = i.product_id
             WHERE ' . self::COMPLETED . '
               AND i.product_id IS NOT NULL
               AND i.quantity > 0
               AND o.order_date >= ?
               AND o.order_date < ?
             GROUP BY i.product_id, i.product_name,
                      COALESCE(NULLIF(i.category, ""), p.category, "Uncategorised"),
                      COALESCE(NULLIF(TRIM(i.unit), ""), "Units"),
                      YEAR(o.order_date), MONTH(o.order_date)
             ORDER BY sale_year ASC, sale_month ASC',
            [$historyStart->format('Y-m-d'), $monthStart->format('Y-m-d')],
        );

        $products = [];
        foreach ($rows as $row) {
            $productId = (int) $row['product_id'];
            $unit = self::normalizeUnitDisplay((string) $row['sales_unit']);
            $key = $productId . ':' . strtolower($unit);
            $monthIndex = (int) $row['sale_year'] * 12 + (int) $row['sale_month'] - 1;
            if (!isset($products[$key])) {
                $products[$key] = [
                    'product_id' => $productId,
                    'product_name' => (string) $row['product_name'],
                    'category' => (string) $row['category'],
                    'unit' => $unit,
                    'monthly_quantity' => [],
                    'first_month_index' => $monthIndex,
                ];
            }

            $products[$key]['product_name'] = (string) $row['product_name'];
            $products[$key]['category'] = (string) $row['category'];
            $products[$key]['monthly_quantity'][$monthIndex] =
                ($products[$key]['monthly_quantity'][$monthIndex] ?? 0.0) + (float) $row['quantity'];
            $products[$key]['first_month_index'] = min($products[$key]['first_month_index'], $monthIndex);
        }

        $latestMonthIndex = (int) $lastCompleteMonth->format('Y') * 12 + (int) $lastCompleteMonth->format('n') - 1;
        $insights = [];

        foreach ($products as $product) {
            $firstMonthIndex = (int) $product['first_month_index'];
            $historyMonths = max(1, $latestMonthIndex - $firstMonthIndex + 1);
            $seasonalQuantity = 0.0;
            $seasonalPeriods = 0;
            $seasonalSalesPeriods = 0;
            for ($monthIndex = $firstMonthIndex; $monthIndex <= $latestMonthIndex; $monthIndex++) {
                $quantity = (float) ($product['monthly_quantity'][$monthIndex] ?? 0.0);
                if (($monthIndex % 12) + 1 === $targetMonth) {
                    $seasonalQuantity += $quantity;
                    $seasonalPeriods += 1;
                    if ($quantity > 0.0) {
                        $seasonalSalesPeriods += 1;
                    }
                }
            }

            if ($seasonalSalesPeriods < 2) {
                continue;
            }

            $seasonalAverage = $seasonalPeriods > 0 ? $seasonalQuantity / $seasonalPeriods : 0.0;
            if ($seasonalAverage <= 0.0) {
                continue;
            }

            $confidence = $seasonalSalesPeriods >= 3 ? 'high' : 'medium';

            $insights[] = [
                'product_id' => $product['product_id'],
                'product_name' => $product['product_name'],
                'category' => $product['category'],
                'unit' => $product['unit'],
                'forecast_quantity' => round($seasonalAverage, 3),
                'confidence' => $confidence,
                'seasonal_periods' => $seasonalPeriods,
                'seasonal_sales_periods' => $seasonalSalesPeriods,
                'history_months' => $historyMonths,
            ];
        }

        usort($insights, static function (array $a, array $b): int {
            return strcasecmp($a['unit'], $b['unit'])
                ?: $b['forecast_quantity'] <=> $a['forecast_quantity']
                ?: $b['seasonal_sales_periods'] <=> $a['seasonal_sales_periods']
                ?: $a['product_name'] <=> $b['product_name'];
        });

        $recommendations = [];
        $unitCounts = [];
        foreach ($insights as $insight) {
            $unitKey = strtolower($insight['unit']);
            if (($unitCounts[$unitKey] ?? 0) >= 3) {
                continue;
            }
            $unitCounts[$unitKey] = ($unitCounts[$unitKey] ?? 0) + 1;
            $recommendations[] = $insight;
        }

        return [
            'target_month' => $targetDate->format('F'),
            'target_year' => $targetYear,
            'data_through' => $lastCompleteMonth->format('Y-m-t'),
            'history_window_months' => 36,
            'items' => $recommendations,
        ];
    }

    /** @return array{from:?string,to:?string} */
    private static function previousPeriodRange(?string $from, ?string $to, array $currentSummary): array
    {
        if (!$from || !$to) {
            return ['from' => null, 'to' => null];
        }
        $days = max(1, (int) ($currentSummary['calendar_days'] ?? 1));
        $startDt = new DateTimeImmutable($from);
        $prevEnd = $startDt->modify('-1 day');
        $prevStart = $prevEnd->modify('-' . ($days - 1) . ' days');
        return [
            'from' => $prevStart->format('Y-m-d'),
            'to' => $prevEnd->format('Y-m-d'),
        ];
    }

    private static function calendarDays(?string $from, ?string $to, array $dailyMap): int
    {
        if ($from && $to) {
            $s = new DateTimeImmutable($from);
            $e = new DateTimeImmutable($to);
            return max(1, (int) $s->diff($e)->days + 1);
        }
        $dates = array_keys($dailyMap);
        if (count($dates) >= 2) {
            sort($dates);
            $s = new DateTimeImmutable($dates[0]);
            $e = new DateTimeImmutable(end($dates));
            return max(1, (int) $s->diff($e)->days + 1);
        }
        return max(1, count($dates));
    }

    private static function augmentGlobalSnapshotMetrics(array $summary): array
    {
        $row = Database::fetchOne(
            'SELECT
                COALESCE(SUM(CASE WHEN o.order_date = CURDATE() THEN o.total END), 0) AS today_sales,
                COALESCE(SUM(CASE WHEN o.order_date = CURDATE() THEN 1 ELSE 0 END), 0) AS today_transactions,
                COALESCE(SUM(CASE WHEN o.order_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) THEN o.total END), 0) AS week_sales,
                COALESCE(SUM(CASE WHEN YEAR(o.order_date) = YEAR(CURDATE()) AND MONTH(o.order_date) = MONTH(CURDATE()) THEN o.total END), 0) AS month_sales,
                COALESCE(SUM(CASE WHEN YEAR(o.order_date) = YEAR(CURDATE()) THEN o.total END), 0) AS year_sales
             FROM ' . Schema::t('orders') . ' o
             WHERE ' . self::COMPLETED,
        );

        $summary['today_sales'] = round((float) ($row['today_sales'] ?? 0), 2);
        $summary['today_transactions'] = (int) ($row['today_transactions'] ?? 0);
        $summary['week_sales'] = round((float) ($row['week_sales'] ?? 0), 2);
        $summary['month_sales'] = round((float) ($row['month_sales'] ?? 0), 2);
        $summary['year_sales'] = round((float) ($row['year_sales'] ?? 0), 2);
        return $summary;
    }

    /** Compute reconciled period sales, profitability, and breakdowns in one consistent pass. */
    private static function computePeriod(?string $from, ?string $to, bool $includeAdminBreakdowns): array
    {
        $where = self::COMPLETED;
        $params = [];
        if ($from) {
            $where .= ' AND o.order_date >= ?';
            $params[] = $from;
        }
        if ($to) {
            $where .= ' AND o.order_date <= ?';
            $params[] = $to;
        }

        $orders = Database::fetchAll(
            'SELECT o.id, o.order_no, o.order_type, o.legacy_order_type,
                    o.subtotal, o.discount, o.total,
                    COALESCE(NULLIF(o.payment_method, ""), "Cash") AS payment_method,
                    o.cashier, o.staff_code, o.user_id, o.order_date
             FROM ' . Schema::t('orders') . ' o
             WHERE ' . $where . '
             ORDER BY o.order_date ASC, o.id ASC',
            $params,
        );

        if (!$orders) {
            $days = ($from && $to) ? self::calendarDays($from, $to, []) : 0;
            return [
                'summary' => self::emptySummary($days),
                'daily' => [],
                'payments' => [],
                'unit_mix' => self::emptyUnitMix(),
                'unit_mix_daily' => [],
                'categories' => [],
                'products' => [],
                'cashiers' => [],
            ];
        }

        $itemRows = Database::fetchAll(
            'SELECT i.order_id, i.product_id, i.variant_key, i.product_name,
                    COALESCE(NULLIF(i.category, ""), p.category, "Uncategorised") AS category,
                    i.unit, i.quantity, i.price, i.total AS line_gross,
                    i.unit_cost_at_sale, i.line_cost_basis,
                    COALESCE(p.cost, 0) AS catalog_cost,
                    COALESCE(p.sack_weight_kg, 0) AS sack_weight_kg,
                    COALESCE(p.image, "") AS product_image,
                    COALESCE(va.unit, "") AS primary_unit
             FROM ' . Schema::t('order_items') . ' i
             JOIN ' . Schema::t('orders') . ' o ON o.id = i.order_id
             LEFT JOIN ' . Schema::t('products') . ' p ON p.id = i.product_id
             LEFT JOIN ' . Schema::t('product_variants') . ' va ON va.product_id = p.id AND va.variant_key = "A"
             WHERE ' . $where . '
             ORDER BY i.order_id ASC, i.id ASC',
            $params,
        );

        $itemsByOrder = [];
        foreach ($itemRows as $item) {
            $itemsByOrder[(int) $item['order_id']][] = $item;
        }

        $lastSales = [];
        if ($includeAdminBreakdowns) {
            $lastRows = Database::fetchAll(
                'SELECT i.product_id, MAX(o.order_date) AS last_sale_date
                 FROM ' . Schema::t('order_items') . ' i
                 JOIN ' . Schema::t('orders') . ' o ON o.id = i.order_id
                 WHERE ' . self::COMPLETED . ' AND i.product_id IS NOT NULL
                 GROUP BY i.product_id',
            );
            foreach ($lastRows as $lr) {
                $lastSales[(int) $lr['product_id']] = (string) $lr['last_sale_date'];
            }
        }

        $totalOrders = 0;
        $totalLines = 0;
        $grossSalesTotal = 0.0;
        $discountTotal = 0.0;
        $netSalesTotal = 0.0;
        $cogsExact = 0.0;
        $cogsEstimated = 0.0;
        $exactNetSales = 0.0;
        $estimatedNetSales = 0.0;
        $uncoveredNetSales = 0.0;
        $unitTotals = [];

        $dailyMap = [];
        $paymentMap = [];
        $unitMixTotals = self::emptyUnitMix();
        $unitMixDailyMap = [];
        $categoryMap = [];
        $productMap = [];
        $cashierMap = [];

        foreach ($orders as $order) {
            $orderId = (int) $order['id'];
            $date = (string) $order['order_date'];
            $orderTotal = round((float) $order['total'], 2);
            $orderDiscount = round((float) $order['discount'], 2);
            $orderSubtotal = round((float) $order['subtotal'], 2);
            $orderLines = $itemsByOrder[$orderId] ?? [];

            $linesGrossSum = 0.0;
            foreach ($orderLines as $ln) {
                $linesGrossSum += round((float) $ln['line_gross'], 2);
            }
            $orderGross = $orderLines ? round($linesGrossSum, 2) : ($orderSubtotal > 0 ? $orderSubtotal : round($orderTotal + $orderDiscount, 2));

            $totalOrders += 1;
            $grossSalesTotal = round($grossSalesTotal + $orderGross, 2);
            $discountTotal = round($discountTotal + $orderDiscount, 2);
            $netSalesTotal = round($netSalesTotal + $orderTotal, 2);

            if (!isset($dailyMap[$date])) {
                $dailyMap[$date] = [
                    'date' => $date,
                    'transactions' => 0,
                    'order_lines' => 0,
                    'gross_sales' => 0.0,
                    'discounts' => 0.0,
                    'net_sales' => 0.0,
                    'cogs_exact' => 0.0,
                    'cogs_estimated' => 0.0,
                    'covered_net_sales' => 0.0,
                    'units' => [],
                ];
            }
            $dailyMap[$date]['transactions'] += 1;
            $dailyMap[$date]['gross_sales'] = round($dailyMap[$date]['gross_sales'] + $orderGross, 2);
            $dailyMap[$date]['discounts'] = round($dailyMap[$date]['discounts'] + $orderDiscount, 2);
            $dailyMap[$date]['net_sales'] = round($dailyMap[$date]['net_sales'] + $orderTotal, 2);

            $method = (string) ($order['payment_method'] ?: 'Cash');
            if (!isset($paymentMap[$method])) {
                $paymentMap[$method] = ['method' => $method, 'transactions' => 0, 'net_sales' => 0.0];
            }
            $paymentMap[$method]['transactions'] += 1;
            $paymentMap[$method]['net_sales'] = round($paymentMap[$method]['net_sales'] + $orderTotal, 2);

            $rawType = strtolower(trim((string) ($order['order_type'] ?? 'pos')));
            $legacyType = strtolower(trim((string) ($order['legacy_order_type'] ?? '')));
            $isOnline = $rawType === 'online' || $legacyType === 'online';

            $staffCode = trim((string) ($order['staff_code'] ?? ''));
            $cashierName = trim((string) ($order['cashier'] ?? '')) ?: 'Unassigned';
            $userId = $order['user_id'] !== null ? (int) $order['user_id'] : null;
            $cashierKey = $staffCode !== '' ? strtoupper($staffCode) : ('NAME:' . strtolower($cashierName));
            if (!isset($cashierMap[$cashierKey])) {
                $cashierMap[$cashierKey] = [
                    'staff_code' => $staffCode !== '' ? $staffCode : '—',
                    'cashier_name' => $cashierName,
                    'user_id' => $userId,
                    'transactions' => 0,
                    'walkin_transactions' => 0,
                    'gross_sales' => 0.0,
                    'discounts' => 0.0,
                    'net_sales' => 0.0,
                    'cogs_total' => 0.0,
                    'covered_net_sales' => 0.0,
                ];
            }
            $cashierMap[$cashierKey]['transactions'] += 1;
            if (!$isOnline) {
                $cashierMap[$cashierKey]['walkin_transactions'] += 1;
            }
            $cashierMap[$cashierKey]['gross_sales'] = round($cashierMap[$cashierKey]['gross_sales'] + $orderGross, 2);
            $cashierMap[$cashierKey]['discounts'] = round($cashierMap[$cashierKey]['discounts'] + $orderDiscount, 2);
            $cashierMap[$cashierKey]['net_sales'] = round($cashierMap[$cashierKey]['net_sales'] + $orderTotal, 2);

            if (!isset($unitMixDailyMap[$date])) {
                $unitMixDailyMap[$date] = [
                    'date' => $date,
                    'sack_revenue' => 0.0,
                    'sack_qty' => 0.0,
                    'kg_revenue' => 0.0,
                    'kg_qty' => 0.0,
                    'other_revenue' => 0.0,
                ];
            }

            if (!$orderLines) {
                $uncoveredNetSales = round($uncoveredNetSales + $orderTotal, 2);
                continue;
            }

            // Proportional discount allocation reconciled to the exact centavo on the final line.
            $allocatedDiscount = 0.0;
            $effectiveTotalDiff = round($orderGross - $orderTotal, 2);
            $lineCount = count($orderLines);
            $orderSeenProducts = [];
            $orderSeenMix = [];

            foreach ($orderLines as $idx => $ln) {
                $totalLines += 1;
                $dailyMap[$date]['order_lines'] += 1;

                $lineGross = round((float) $ln['line_gross'], 2);
                if ($idx === $lineCount - 1) {
                    $lineDisc = round($effectiveTotalDiff - $allocatedDiscount, 2);
                } else {
                    $lineDisc = ($linesGrossSum > 0.0)
                        ? round($effectiveTotalDiff * ($lineGross / $linesGrossSum), 2)
                        : 0.0;
                    $allocatedDiscount = round($allocatedDiscount + $lineDisc, 2);
                }
                $lineNet = round($lineGross - $lineDisc, 2);

                $qty = round((float) $ln['quantity'], 3);
                $unit = trim((string) ($ln['unit'] ?: 'Units'));
                $normUnit = self::normalizeUnitDisplay($unit);
                self::addUnitCount($unitTotals, $normUnit, $qty);
                self::addUnitCount($dailyMap[$date]['units'], $normUnit, $qty);

                // Resolve cost: exact point-in-time snapshot first, otherwise verified catalog rule.
                $snapshotCost = $ln['unit_cost_at_sale'] !== null ? (float) $ln['unit_cost_at_sale'] : null;
                $snapshotBasis = strtolower(trim((string) ($ln['line_cost_basis'] ?? '')));
                $snapshotIsEstimated = in_array($snapshotBasis, ['derived_sack_weight', 'estimated'], true)
                    || str_starts_with($snapshotBasis, 'estimated_sack_weight_');
                $lineCogsExact = 0.0;
                $lineCogsEst = 0.0;
                $lineBasis = 'unavailable';

                if ($snapshotCost !== null && !$snapshotIsEstimated) {
                    $lineCogsExact = round($qty * $snapshotCost, 2);
                    $lineBasis = 'exact';
                    $cogsExact = round($cogsExact + $lineCogsExact, 2);
                    $exactNetSales = round($exactNetSales + $lineNet, 2);
                    $dailyMap[$date]['cogs_exact'] = round($dailyMap[$date]['cogs_exact'] + $lineCogsExact, 2);
                    $dailyMap[$date]['covered_net_sales'] = round($dailyMap[$date]['covered_net_sales'] + $lineNet, 2);
                    $cashierMap[$cashierKey]['cogs_total'] = round($cashierMap[$cashierKey]['cogs_total'] + $lineCogsExact, 2);
                    $cashierMap[$cashierKey]['covered_net_sales'] = round($cashierMap[$cashierKey]['covered_net_sales'] + $lineNet, 2);
                } else {
                    $estimatedUnitCost = $snapshotCost;
                    if ($estimatedUnitCost === null) {
                        $resolved = Inventory::resolveVariantUnitCost(
                            (float) $ln['catalog_cost'],
                            (float) $ln['sack_weight_kg'],
                            (string) $ln['variant_key'],
                            $unit,
                            ['A' => ['unit' => (string) $ln['primary_unit']]],
                        );
                        $estimatedUnitCost = $resolved['unit_cost'];
                    }
                    if ($estimatedUnitCost !== null) {
                        $lineCogsEst = round($qty * $estimatedUnitCost, 2);
                        $lineBasis = 'estimated';
                        $cogsEstimated = round($cogsEstimated + $lineCogsEst, 2);
                        $estimatedNetSales = round($estimatedNetSales + $lineNet, 2);
                        $dailyMap[$date]['cogs_estimated'] = round($dailyMap[$date]['cogs_estimated'] + $lineCogsEst, 2);
                        $dailyMap[$date]['covered_net_sales'] = round($dailyMap[$date]['covered_net_sales'] + $lineNet, 2);
                        $cashierMap[$cashierKey]['cogs_total'] = round($cashierMap[$cashierKey]['cogs_total'] + $lineCogsEst, 2);
                        $cashierMap[$cashierKey]['covered_net_sales'] = round($cashierMap[$cashierKey]['covered_net_sales'] + $lineNet, 2);
                    } else {
                        $uncoveredNetSales = round($uncoveredNetSales + $lineNet, 2);
                    }
                }

                // Category aggregation
                $cat = trim((string) $ln['category']) ?: 'Uncategorised';
                if (!isset($categoryMap[$cat])) {
                    $categoryMap[$cat] = [
                        'category' => $cat,
                        'order_lines' => 0,
                        'gross_sales' => 0.0,
                        'discounts' => 0.0,
                        'net_sales' => 0.0,
                        'cogs_exact' => 0.0,
                        'cogs_estimated' => 0.0,
                        'covered_net_sales' => 0.0,
                        'units' => [],
                    ];
                }
                $categoryMap[$cat]['order_lines'] += 1;
                $categoryMap[$cat]['gross_sales'] = round($categoryMap[$cat]['gross_sales'] + $lineGross, 2);
                $categoryMap[$cat]['discounts'] = round($categoryMap[$cat]['discounts'] + $lineDisc, 2);
                $categoryMap[$cat]['net_sales'] = round($categoryMap[$cat]['net_sales'] + $lineNet, 2);
                $categoryMap[$cat]['cogs_exact'] = round($categoryMap[$cat]['cogs_exact'] + $lineCogsExact, 2);
                $categoryMap[$cat]['cogs_estimated'] = round($categoryMap[$cat]['cogs_estimated'] + $lineCogsEst, 2);
                if ($lineBasis !== 'unavailable') {
                    $categoryMap[$cat]['covered_net_sales'] = round($categoryMap[$cat]['covered_net_sales'] + $lineNet, 2);
                }
                self::addUnitCount($categoryMap[$cat]['units'], $normUnit, $qty);

                // Product aggregation (deduplicated by product_id when present)
                $pid = $ln['product_id'] !== null ? (int) $ln['product_id'] : null;
                $pkey = $pid !== null ? ('ID:' . $pid) : ('NAME:' . strtolower((string) $ln['product_name']));
                if (!isset($productMap[$pkey])) {
                    $productMap[$pkey] = [
                        'product_id' => $pid,
                        'product_name' => (string) $ln['product_name'],
                        'image' => (string) $ln['product_image'],
                        'category' => $cat,
                        'order_lines' => 0,
                        'orders_count' => 0,
                        'gross_sales' => 0.0,
                        'discounts' => 0.0,
                        'net_sales' => 0.0,
                        'cogs_exact' => 0.0,
                        'cogs_estimated' => 0.0,
                        'exact_lines' => 0,
                        'estimated_lines' => 0,
                        'uncovered_lines' => 0,
                        'covered_net_sales' => 0.0,
                        'variants' => [],
                        'units' => [],
                        'last_sale_date' => $pid !== null ? ($lastSales[$pid] ?? $date) : $date,
                    ];
                }
                $productMap[$pkey]['order_lines'] += 1;
                if (!isset($orderSeenProducts[$pkey])) {
                    $orderSeenProducts[$pkey] = true;
                    $productMap[$pkey]['orders_count'] += 1;
                }
                $productMap[$pkey]['gross_sales'] = round($productMap[$pkey]['gross_sales'] + $lineGross, 2);
                $productMap[$pkey]['discounts'] = round($productMap[$pkey]['discounts'] + $lineDisc, 2);
                $productMap[$pkey]['net_sales'] = round($productMap[$pkey]['net_sales'] + $lineNet, 2);
                $productMap[$pkey]['cogs_exact'] = round($productMap[$pkey]['cogs_exact'] + $lineCogsExact, 2);
                $productMap[$pkey]['cogs_estimated'] = round($productMap[$pkey]['cogs_estimated'] + $lineCogsEst, 2);
                if ($lineBasis === 'exact') {
                    $productMap[$pkey]['exact_lines'] += 1;
                    $productMap[$pkey]['covered_net_sales'] = round($productMap[$pkey]['covered_net_sales'] + $lineNet, 2);
                } elseif ($lineBasis === 'estimated') {
                    $productMap[$pkey]['estimated_lines'] += 1;
                    $productMap[$pkey]['covered_net_sales'] = round($productMap[$pkey]['covered_net_sales'] + $lineNet, 2);
                } else {
                    $productMap[$pkey]['uncovered_lines'] += 1;
                }
                self::addUnitCount($productMap[$pkey]['units'], $normUnit, $qty);

                $vkey = strtoupper((string) ($ln['variant_key'] ?: 'A')) . ':' . strtolower($normUnit);
                if (!isset($productMap[$pkey]['variants'][$vkey])) {
                    $productMap[$pkey]['variants'][$vkey] = [
                        'variant_key' => strtoupper((string) ($ln['variant_key'] ?: 'A')),
                        'unit' => $normUnit,
                        'quantity' => 0.0,
                        'net_sales' => 0.0,
                    ];
                }
                $productMap[$pkey]['variants'][$vkey]['quantity'] = round($productMap[$pkey]['variants'][$vkey]['quantity'] + $qty, 3);
                $productMap[$pkey]['variants'][$vkey]['net_sales'] = round($productMap[$pkey]['variants'][$vkey]['net_sales'] + $lineNet, 2);

                // Whole-sack vs retail kg mix
                $mixKey = Inventory::isSackUnit($unit) ? 'sacks' : (Inventory::isKgUnit($unit) ? 'retail_kg' : 'other');
                $unitMixTotals[$mixKey]['lines'] += 1;
                $unitMixTotals[$mixKey]['net_sales'] = round($unitMixTotals[$mixKey]['net_sales'] + $lineNet, 2);
                if ($mixKey !== 'other') {
                    $unitMixTotals[$mixKey]['quantity'] = round($unitMixTotals[$mixKey]['quantity'] + $qty, 3);
                } else {
                    self::addUnitCount($unitMixTotals['other']['units'], $normUnit, $qty);
                }
                if (!isset($orderSeenMix[$mixKey])) {
                    $orderSeenMix[$mixKey] = true;
                    $unitMixTotals[$mixKey]['transactions'] += 1;
                }

                if ($mixKey === 'sacks') {
                    $unitMixDailyMap[$date]['sack_revenue'] = round($unitMixDailyMap[$date]['sack_revenue'] + $lineNet, 2);
                    $unitMixDailyMap[$date]['sack_qty'] = round($unitMixDailyMap[$date]['sack_qty'] + $qty, 3);
                } elseif ($mixKey === 'retail_kg') {
                    $unitMixDailyMap[$date]['kg_revenue'] = round($unitMixDailyMap[$date]['kg_revenue'] + $lineNet, 2);
                    $unitMixDailyMap[$date]['kg_qty'] = round($unitMixDailyMap[$date]['kg_qty'] + $qty, 3);
                } else {
                    $unitMixDailyMap[$date]['other_revenue'] = round($unitMixDailyMap[$date]['other_revenue'] + $lineNet, 2);
                }
            }
        }

        $cogsTotal = round($cogsExact + $cogsEstimated, 2);
        $coveredNet = round($exactNetSales + $estimatedNetSales, 2);
        $grossProfit = round($coveredNet - $cogsTotal, 2);
        $grossMarginPct = $coveredNet > 0.0 ? round(($grossProfit / $coveredNet) * 100, 1) : null;
        $costCoveragePct = $netSalesTotal > 0.0 ? round(($coveredNet / $netSalesTotal) * 100, 1) : 0.0;
        $profitBasis = self::classifyCostBasis($exactNetSales, $estimatedNetSales, $uncoveredNetSales);
        $calendarDays = self::calendarDays($from, $to, $dailyMap);

        $summary = [
            'gross_sales' => $grossSalesTotal,
            'total_discount' => $discountTotal,
            'net_sales' => $netSalesTotal,
            'total_sales' => $netSalesTotal,
            'calendar_days' => $calendarDays,
            'active_sale_days' => count($dailyMap),
            'daily_average' => round($netSalesTotal / max(1, $calendarDays), 2),
            'transactions' => $totalOrders,
            'order_lines' => $totalLines,
            'items_sold' => $totalLines,
            'unit_quantities' => self::formatUnitList($unitTotals),
            'items_label' => self::formatUnitLabel($unitTotals),
            'average_sale' => $totalOrders > 0 ? round($netSalesTotal / $totalOrders, 2) : 0.0,
            'cogs_exact' => $cogsExact,
            'cogs_estimated' => $cogsEstimated,
            'cogs_total' => $cogsTotal,
            'exact_cost_net_sales' => $exactNetSales,
            'estimated_cost_net_sales' => $estimatedNetSales,
            'uncovered_net_sales' => $uncoveredNetSales,
            'covered_net_sales' => $coveredNet,
            'cost_coverage_pct' => $costCoveragePct,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'profit_basis' => $profitBasis,
        ];

        $daily = [];
        foreach ($dailyMap as $row) {
            $dCogs = round($row['cogs_exact'] + $row['cogs_estimated'], 2);
            $dProfit = round($row['covered_net_sales'] - $dCogs, 2);
            $daily[] = [
                'date' => $row['date'],
                'transactions' => $row['transactions'],
                'order_lines' => $row['order_lines'],
                'items' => $row['order_lines'],
                'unit_quantities' => self::formatUnitList($row['units']),
                'items_label' => self::formatUnitLabel($row['units']),
                'gross_sales' => $row['gross_sales'],
                'discounts' => $row['discounts'],
                'net_sales' => $row['net_sales'],
                'sales' => $row['net_sales'],
                'cogs' => $dCogs,
                'gross_profit' => $dProfit,
                'covered_net_sales' => $row['covered_net_sales'],
            ];
        }

        usort($paymentMap, static fn ($a, $b) => $b['net_sales'] <=> $a['net_sales']);
        $payments = array_map(static function (array $p) use ($netSalesTotal): array {
            return [
                'method' => $p['method'],
                'transactions' => $p['transactions'],
                'net_sales' => $p['net_sales'],
                'sales' => $p['net_sales'],
                'share_pct' => $netSalesTotal > 0 ? round(($p['net_sales'] / $netSalesTotal) * 100, 1) : 0.0,
            ];
        }, array_values($paymentMap));

        usort($categoryMap, static fn ($a, $b) => $b['net_sales'] <=> $a['net_sales']);
        $categories = array_map(static function (array $c) use ($netSalesTotal): array {
            $cTotal = round($c['cogs_exact'] + $c['cogs_estimated'], 2);
            $cProfit = round($c['covered_net_sales'] - $cTotal, 2);
            return [
                'category' => $c['category'],
                'order_lines' => $c['order_lines'],
                'quantity' => $c['order_lines'],
                'unit_quantities' => self::formatUnitList($c['units']),
                'items_label' => self::formatUnitLabel($c['units']),
                'gross_sales' => $c['gross_sales'],
                'discounts' => $c['discounts'],
                'net_sales' => $c['net_sales'],
                'sales' => $c['net_sales'],
                'share_pct' => $netSalesTotal > 0 ? round(($c['net_sales'] / $netSalesTotal) * 100, 1) : 0.0,
                'cogs_exact' => $c['cogs_exact'],
                'cogs_estimated' => $c['cogs_estimated'],
                'cogs_total' => $cTotal,
                'covered_net_sales' => $c['covered_net_sales'],
                'gross_profit' => $cProfit,
                'gross_margin_pct' => $c['covered_net_sales'] > 0 ? round(($cProfit / $c['covered_net_sales']) * 100, 1) : null,
                'cost_coverage_pct' => $c['net_sales'] > 0 ? round(($c['covered_net_sales'] / $c['net_sales']) * 100, 1) : 0.0,
            ];
        }, array_values($categoryMap));

        usort($productMap, static fn ($a, $b) => $b['net_sales'] <=> $a['net_sales'] ?: $b['orders_count'] <=> $a['orders_count']);
        $rank = 0;
        $products = array_map(static function (array $p) use (&$rank): array {
            $rank += 1;
            $pCogs = round($p['cogs_exact'] + $p['cogs_estimated'], 2);
            $pProfit = round($p['covered_net_sales'] - $pCogs, 2);
            $basis = self::productBasisLabel($p['exact_lines'], $p['estimated_lines'], $p['uncovered_lines']);
            return [
                'rank' => $rank,
                'product_id' => $p['product_id'],
                'product_name' => $p['product_name'],
                'image' => $p['image'],
                'category' => $p['category'],
                'order_lines' => $p['order_lines'],
                'orders_count' => $p['orders_count'],
                'variant_breakdown' => array_values($p['variants']),
                'unit_quantities' => self::formatUnitList($p['units']),
                'unit_label' => self::formatUnitLabel($p['units']),
                'quantity' => self::formatUnitLabel($p['units']),
                'gross_sales' => $p['gross_sales'],
                'discounts' => $p['discounts'],
                'net_sales' => $p['net_sales'],
                'revenue' => $p['net_sales'],
                'cogs_exact' => $p['cogs_exact'],
                'cogs_estimated' => $p['cogs_estimated'],
                'cogs_total' => $pCogs,
                'covered_net_sales' => $p['covered_net_sales'],
                'gross_profit' => $pProfit,
                'gross_margin_pct' => $p['covered_net_sales'] > 0 ? round(($pProfit / $p['covered_net_sales']) * 100, 1) : null,
                'cost_basis' => $basis,
                'last_sale_date' => $p['last_sale_date'],
            ];
        }, array_values($productMap));

        usort($cashierMap, static fn ($a, $b) => $b['net_sales'] <=> $a['net_sales'] ?: $b['transactions'] <=> $a['transactions']);
        $cashiers = array_map(static function (array $ch) use ($netSalesTotal): array {
            $profit = round($ch['covered_net_sales'] - $ch['cogs_total'], 2);
            return [
                'staff_code' => $ch['staff_code'],
                'cashier_name' => $ch['cashier_name'],
                'user_id' => $ch['user_id'],
                'transactions' => $ch['transactions'],
                'walkin_transactions' => $ch['walkin_transactions'],
                'gross_sales' => $ch['gross_sales'],
                'discounts' => $ch['discounts'],
                'net_sales' => $ch['net_sales'],
                'average_sale' => $ch['transactions'] > 0 ? round($ch['net_sales'] / $ch['transactions'], 2) : 0.0,
                'share_pct' => $netSalesTotal > 0 ? round(($ch['net_sales'] / $netSalesTotal) * 100, 1) : 0.0,
                'covered_net_sales' => $ch['covered_net_sales'],
                'cogs_total' => $ch['cogs_total'],
                'gross_profit' => $profit,
                'gross_margin_pct' => $ch['covered_net_sales'] > 0 ? round(($profit / $ch['covered_net_sales']) * 100, 1) : null,
            ];
        }, array_values($cashierMap));

        $unitMixTotals['sacks']['share_pct'] = $netSalesTotal > 0 ? round(($unitMixTotals['sacks']['net_sales'] / $netSalesTotal) * 100, 1) : 0.0;
        $unitMixTotals['retail_kg']['share_pct'] = $netSalesTotal > 0 ? round(($unitMixTotals['retail_kg']['net_sales'] / $netSalesTotal) * 100, 1) : 0.0;
        $unitMixTotals['other']['share_pct'] = $netSalesTotal > 0 ? round(($unitMixTotals['other']['net_sales'] / $netSalesTotal) * 100, 1) : 0.0;
        $unitMixTotals['other']['unit_label'] = self::formatUnitLabel($unitMixTotals['other']['units']);
        unset($unitMixTotals['other']['units']);

        return [
            'summary' => $summary,
            'daily' => $daily,
            'payments' => $payments,
            'unit_mix' => $unitMixTotals,
            'unit_mix_daily' => array_values($unitMixDailyMap),
            'categories' => $categories,
            'products' => $products,
            'cashiers' => $cashiers,
        ];
    }

    private static function inventorySnapshot(?string $from, ?string $to, array $periodProducts): array
    {
        $periodByPid = [];
        foreach ($periodProducts as $pp) {
            if ($pp['product_id'] !== null) {
                $periodByPid[(int) $pp['product_id']] = $pp;
            }
        }

        $lastRows = Database::fetchAll(
            'SELECT i.product_id, MAX(o.order_date) AS last_sale_date
             FROM ' . Schema::t('order_items') . ' i
             JOIN ' . Schema::t('orders') . ' o ON o.id = i.order_id
             WHERE ' . self::COMPLETED . ' AND i.product_id IS NOT NULL
             GROUP BY i.product_id',
        );
        $lastSaleByPid = [];
        foreach ($lastRows as $lr) {
            $lastSaleByPid[(int) $lr['product_id']] = (string) $lr['last_sale_date'];
        }

        $productRows = Database::fetchAll(
            'SELECT id, sku, name, category, minimum, cost, sack_weight_kg, manufactured_date, expiration_date, received_date, supplier, image
             FROM ' . Schema::t('products') . '
             WHERE archived = 0
             ORDER BY category ASC, name ASC',
        );
        $variantRows = Database::fetchAll(
            'SELECT v.product_id, v.variant_key, v.label, v.unit, v.price, v.minimum, v.quantity AS stock
             FROM ' . Schema::t('product_variants') . ' v
             JOIN ' . Schema::t('products') . ' p ON p.id = v.product_id
             WHERE p.archived = 0
             ORDER BY v.product_id ASC, v.variant_key ASC',
        );

        $variantsByPid = [];
        foreach ($variantRows as $vr) {
            $variantsByPid[(int) $vr['product_id']][] = $vr;
        }

        $todayStr = date('Y-m-d');
        $todayTs = strtotime($todayStr);

        $items = [];
        $categoryMap = [];
        $restock = [];
        $totalInventoryValue = 0.0;
        $costVerifiedProducts = 0;

        foreach ($productRows as $pr) {
            $pid = (int) $pr['id'];
            $pVars = $variantsByPid[$pid] ?? [];
            if (!$pVars) {
                continue;
            }

            $vMap = [];
            foreach ($pVars as $pv) {
                $vMap[strtoupper((string) $pv['variant_key'])] = ['unit' => (string) $pv['unit']];
            }

            $productCost = (float) ($pr['cost'] ?? 0);
            $sackWeight = (float) ($pr['sack_weight_kg'] ?? 0);
            $prodMin = (float) ($pr['minimum'] ?? 0);
            $cat = trim((string) $pr['category']) ?: 'Uncategorised';

            $variantsOut = [];
            $unitTotals = [];
            $productValuation = 0.0;
            $hasVerifiedValuation = false;
            $worstRank = 2; // 0=out, 1=low, 2=ok

            foreach ($pVars as $pv) {
                $vKey = strtoupper((string) $pv['variant_key']);
                $unit = self::normalizeUnitDisplay((string) $pv['unit']);
                $stock = round((float) $pv['stock'], 3);
                $minStock = (float) $pv['minimum'] > 0 ? (float) $pv['minimum'] : $prodMin;

                $costInfo = Inventory::resolveVariantUnitCost($productCost, $sackWeight, $vKey, $unit, $vMap);
                $vCost = $costInfo['unit_cost'];
                $vVal = $vCost !== null ? round($stock * $vCost, 2) : 0.0;
                if ($vCost !== null) {
                    $hasVerifiedValuation = true;
                    $productValuation = round($productValuation + $vVal, 2);
                }

                $statusKey = 'ok';
                $statusLabel = 'In Stock';
                if ($stock <= 0) {
                    $statusKey = 'out';
                    $statusLabel = 'Out of Stock';
                    $worstRank = min($worstRank, 0);
                } elseif ($minStock > 0 && $stock <= $minStock) {
                    $statusKey = 'low';
                    $statusLabel = 'Low Stock';
                    $worstRank = min($worstRank, 1);
                }

                $variantsOut[] = [
                    'variant_key' => $vKey,
                    'label' => (string) $pv['label'],
                    'unit' => $unit,
                    'stock' => $stock,
                    'minimum' => $minStock,
                    'price' => (float) $pv['price'],
                    'unit_cost' => $vCost,
                    'valuation' => $vVal,
                    'stock_status' => $statusKey,
                    'stock_label' => $statusLabel,
                ];
                self::addUnitCount($unitTotals, $unit, $stock);

                // Actionable restock suggestions (below, at, or within 25% of configured minimum)
                if ($stock <= 0 || ($minStock > 0 && $stock <= $minStock * 1.25)) {
                    $shortfall = max(0.0, round($minStock - $stock, 3));
                    $urgency = $stock <= 0 ? 'Out of Stock' : ($stock <= $minStock ? 'Low Stock' : 'Approaching');
                    $restock[] = [
                        'product_id' => $pid,
                        'sku' => (string) $pr['sku'],
                        'name' => (string) $pr['name'],
                        'category' => $cat,
                        'variant_key' => $vKey,
                        'unit' => $unit,
                        'stock' => $stock,
                        'minimum' => $minStock,
                        'shortfall' => $shortfall,
                        'urgency' => $urgency,
                    ];
                }
            }

            if ($hasVerifiedValuation) {
                $costVerifiedProducts += 1;
            }
            $totalInventoryValue = round($totalInventoryValue + $productValuation, 2);

            $exp = $pr['expiration_date'] ?: null;
            $expKey = 'none';
            $expLabel = 'No expiry';
            $expDays = null;
            if ($exp) {
                $expTs = strtotime((string) $exp);
                if ($expTs !== false) {
                    $expDays = (int) round(($expTs - $todayTs) / 86400);
                    if ($expDays < 0) {
                        $expKey = 'expired';
                        $expLabel = 'Expired';
                    } elseif ($expDays <= 7) {
                        $expKey = 'soon';
                        $expLabel = $expDays === 0 ? 'Expires today' : ($expDays . ($expDays === 1 ? ' day left' : ' days left'));
                    } elseif ($expDays <= 30) {
                        $expKey = 'soon';
                        $expLabel = $expDays . ' days left';
                    } else {
                        $expKey = 'ok';
                        $expLabel = 'Fresh';
                    }
                }
            }

            $lastSaleDate = $lastSaleByPid[$pid] ?? null;
            $daysSinceSale = ($lastSaleDate !== null)
                ? max(0, (int) round(($todayTs - strtotime($lastSaleDate)) / 86400))
                : null;
            $periodRow = $periodByPid[$pid] ?? null;

            $worstStatus = $worstRank === 0 ? 'out' : ($worstRank === 1 ? 'low' : 'ok');
            $items[] = [
                'product_id' => $pid,
                'sku' => (string) $pr['sku'],
                'name' => (string) $pr['name'],
                'category' => $cat,
                'image' => (string) ($pr['image'] ?? ''),
                'manufactured_date' => $pr['manufactured_date'] ?: '',
                'expiration_date' => $exp ?: '',
                'expiry_key' => $expKey,
                'expiry_label' => $expLabel,
                'expiry_days' => $expDays,
                'variants' => $variantsOut,
                'on_hand_label' => self::formatUnitLabel($unitTotals),
                'valuation' => $productValuation,
                'cost_verified' => $hasVerifiedValuation,
                'worst_stock_status' => $worstStatus,
                'period_net_sales' => $periodRow ? (float) $periodRow['net_sales'] : 0.0,
                'period_qty_label' => $periodRow ? (string) $periodRow['unit_label'] : '0',
                'last_sale_date' => $lastSaleDate,
                'days_since_last_sale' => $daysSinceSale,
            ];

            if (!isset($categoryMap[$cat])) {
                $categoryMap[$cat] = [
                    'category' => $cat,
                    'product_count' => 0,
                    'valuation' => 0.0,
                    'units' => [],
                    'low_stock_count' => 0,
                    'out_of_stock_count' => 0,
                ];
            }
            $categoryMap[$cat]['product_count'] += 1;
            $categoryMap[$cat]['valuation'] = round($categoryMap[$cat]['valuation'] + $productValuation, 2);
            foreach ($unitTotals as $uName => $uQty) {
                self::addUnitCount($categoryMap[$cat]['units'], $uName, $uQty);
            }
            if ($worstRank === 0) {
                $categoryMap[$cat]['out_of_stock_count'] += 1;
            } elseif ($worstRank === 1) {
                $categoryMap[$cat]['low_stock_count'] += 1;
            }
        }

        usort($categoryMap, static fn ($a, $b) => $b['valuation'] <=> $a['valuation'] ?: $b['product_count'] <=> $a['product_count']);
        $categoryValuation = array_map(static function (array $c) use ($totalInventoryValue): array {
            return [
                'category' => $c['category'],
                'product_count' => $c['product_count'],
                'on_hand_label' => self::formatUnitLabel($c['units']),
                'valuation' => $c['valuation'],
                'share_pct' => $totalInventoryValue > 0 ? round(($c['valuation'] / $totalInventoryValue) * 100, 1) : 0.0,
                'low_stock_count' => $c['low_stock_count'],
                'out_of_stock_count' => $c['out_of_stock_count'],
            ];
        }, array_values($categoryMap));

        usort($restock, static function ($a, $b): int {
            $order = ['Out of Stock' => 0, 'Low Stock' => 1, 'Approaching' => 2];
            $cmp = ($order[$a['urgency']] ?? 9) <=> ($order[$b['urgency']] ?? 9);
            return $cmp !== 0 ? $cmp : ($b['shortfall'] <=> $a['shortfall']);
        });

        // Received lots history (note: product_batches tracks received quantity, not individual lot depletion).
        $batchRows = Database::fetchAll(
            'SELECT b.id, b.product_id, p.sku, COALESCE(p.name, "") AS product_name,
                    p.manufactured_date,
                    COALESCE(p.category, "") AS category, b.variant_key, b.batch_no,
                    b.quantity AS received_quantity, b.received_date, b.expiration_date,
                    b.supplier_name, b.reference
             FROM ' . Schema::t('product_batches') . ' b
             LEFT JOIN ' . Schema::t('products') . ' p ON p.id = b.product_id
             WHERE b.expiration_date IS NOT NULL AND COALESCE(p.archived, 0) = 0
             ORDER BY b.expiration_date ASC, b.id DESC',
        );
        $batches = array_map(static function (array $b) use ($todayTs): array {
            $exp = (string) $b['expiration_date'];
            $days = (int) round((strtotime($exp) - $todayTs) / 86400);
            $state = $days < 0 ? 'expired' : ($days <= 7 ? 'within_7d' : ($days <= 30 ? 'within_30d' : 'fresh'));
            return [
                'id' => (int) $b['id'],
                'product_id' => (int) $b['product_id'],
                'sku' => (string) ($b['sku'] ?? ''),
                'product_name' => (string) $b['product_name'],
                'category' => (string) $b['category'],
                'variant_key' => (string) $b['variant_key'],
                'manufactured_date' => $b['manufactured_date'] ?? '',
                'batch_no' => (string) $b['batch_no'],
                'received_quantity' => (float) $b['received_quantity'],
                'received_date' => $b['received_date'] ?? '',
                'expiration_date' => $exp,
                'days_left' => $days,
                'state' => $state,
                'supplier_name' => (string) $b['supplier_name'],
                'reference' => (string) $b['reference'],
            ];
        }, $batchRows);

        return [
            'active_products_count' => count($items),
            'cost_verified_products' => $costVerifiedProducts,
            'total_valuation' => $totalInventoryValue,
            'items' => $items,
            'category_valuation' => $categoryValuation,
            'restock_suggestions' => $restock,
            'batches' => $batches,
            'batch_tracking_note' => 'product_batches stores original received lot quantities; per-lot depletion is not tracked separately from current product stock.',
        ];
    }

    private static function sackOpenings(?string $from, ?string $to): array
    {
        $where = "t_out.reference LIKE 'OS-%' AND t_out.reference NOT LIKE 'OS-%-KG' AND t_out.transaction_type = 'stock_out'";
        $params = [];
        if ($from) {
            $where .= ' AND t_out.movement_date >= ?';
            $params[] = $from;
        }
        if ($to) {
            $where .= ' AND t_out.movement_date <= ?';
            $params[] = $to;
        }

        $rows = Database::fetchAll(
            'SELECT t_out.id, t_out.reference, t_out.product_id, t_out.product_name,
                    t_out.unit AS sack_unit, t_out.quantity AS sacks_opened,
                    t_out.remarks, t_out.user_label, t_out.movement_date, t_out.created_at,
                    t_in.quantity AS kg_added, COALESCE(t_in.unit, "Kg") AS kg_unit
             FROM ' . Schema::t('inventory_transactions') . ' t_out
             LEFT JOIN ' . Schema::t('inventory_transactions') . ' t_in
               ON t_in.reference = CONCAT(t_out.reference, "-KG")
              AND t_in.transaction_type = "stock_in"
             WHERE ' . $where . '
             ORDER BY t_out.movement_date DESC, t_out.id DESC',
            $params,
        );

        $totalSacks = 0.0;
        $totalKg = 0.0;
        $autoCount = 0;
        $manualCount = 0;
        $distinctPids = [];

        $events = array_map(static function (array $r) use (&$totalSacks, &$totalKg, &$autoCount, &$manualCount, &$distinctPids): array {
            $sacks = round((float) $r['sacks_opened'], 3);
            $kg = $r['kg_added'] !== null ? round((float) $r['kg_added'], 3) : null;
            $isAuto = stripos((string) $r['remarks'], 'Auto-opened') !== false;
            if ($isAuto) {
                $autoCount += 1;
            } else {
                $manualCount += 1;
            }
            $totalSacks = round($totalSacks + $sacks, 3);
            if ($kg !== null) {
                $totalKg = round($totalKg + $kg, 3);
            }
            if ($r['product_id'] !== null) {
                $distinctPids[(int) $r['product_id']] = true;
            }
            return [
                'reference' => (string) $r['reference'],
                'date' => (string) $r['movement_date'],
                'created_at' => str_replace('T', ' ', (string) $r['created_at']),
                'product_id' => $r['product_id'] !== null ? (int) $r['product_id'] : null,
                'product_name' => (string) $r['product_name'],
                'sacks_opened' => $sacks,
                'sack_unit' => (string) $r['sack_unit'],
                'kg_added' => $kg,
                'kg_unit' => (string) $r['kg_unit'],
                'mode' => $isAuto ? 'Auto-opened' : 'Manual',
                'user' => (string) ($r['user_label'] ?: 'System'),
                'remarks' => (string) $r['remarks'],
            ];
        }, $rows);

        return [
            'summary' => [
                'events_count' => count($events),
                'auto_opened_count' => $autoCount,
                'manual_opened_count' => $manualCount,
                'total_sacks_opened' => $totalSacks,
                'total_kg_added' => $totalKg,
                'distinct_products' => count($distinctPids),
            ],
            'events' => $events,
        ];
    }

    private static function movements(?string $from, ?string $to): array
    {
        $where = '1=1';
        $params = [];
        if ($from) {
            $where .= ' AND movement_date >= ?';
            $params[] = $from;
        }
        if ($to) {
            $where .= ' AND movement_date <= ?';
            $params[] = $to;
        }

        $countsRows = Database::fetchAll(
            'SELECT transaction_type, COUNT(*) AS cnt
             FROM ' . Schema::t('inventory_transactions') . '
             WHERE ' . $where . '
             GROUP BY transaction_type',
            $params,
        );
        $summary = [
            'total' => 0,
            'stock_in' => 0,
            'stock_out' => 0,
            'adjustment' => 0,
            'damaged' => 0,
            'expired' => 0,
            'sale' => 0,
        ];
        foreach ($countsRows as $cr) {
            $t = (string) $cr['transaction_type'];
            $c = (int) $cr['cnt'];
            $summary['total'] += $c;
            if (array_key_exists($t, $summary)) {
                $summary[$t] = $c;
            }
        }

        $rows = Database::fetchAll(
            'SELECT id, transaction_type, direction, reference, product_id, variant_key,
                    product_name, unit, quantity, previous_stock, new_stock,
                    supplier_name, customer, reason, remarks, user_label,
                    movement_date, created_at
             FROM ' . Schema::t('inventory_transactions') . '
             WHERE ' . $where . '
             ORDER BY movement_date DESC, id DESC
             LIMIT 1000',
            $params,
        );

        $items = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'transaction_type' => (string) $r['transaction_type'],
            'direction' => (string) $r['direction'],
            'reference' => (string) $r['reference'],
            'product_id' => $r['product_id'] !== null ? (int) $r['product_id'] : null,
            'variant_key' => (string) $r['variant_key'],
            'product_name' => (string) $r['product_name'],
            'unit' => (string) $r['unit'],
            'quantity' => (float) $r['quantity'],
            'before' => (float) $r['previous_stock'],
            'after' => (float) $r['new_stock'],
            'reason' => (string) ($r['reason'] ?: ucfirst(str_replace('_', ' ', (string) $r['transaction_type']))),
            'remarks' => (string) $r['remarks'],
            'user' => (string) ($r['user_label'] ?: 'System'),
            'date' => (string) $r['movement_date'],
            'created_at' => str_replace('T', ' ', (string) $r['created_at']),
            'is_sack_opening' => str_starts_with((string) $r['reference'], 'OS-'),
        ], $rows);

        return ['summary' => $summary, 'rows' => $items];
    }

    private static function cancelledTransactions(?string $from, ?string $to): array
    {
        $where = "LOWER(status) IN ('cancelled', 'void', 'refunded')";
        $params = [];
        if ($from) {
            $where .= ' AND order_date >= ?';
            $params[] = $from;
        }
        if ($to) {
            $where .= ' AND order_date <= ?';
            $params[] = $to;
        }

        $rows = Database::fetchAll(
            'SELECT id, order_no, order_type, legacy_order_type, status, source,
                    customer, cashier, staff_code, payment_method, total, order_date
             FROM ' . Schema::t('orders') . '
             WHERE ' . $where . '
             ORDER BY order_date DESC, id DESC',
            $params,
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'invoice' => (string) $r['order_no'],
            'date' => (string) $r['order_date'],
            'customer' => (string) $r['customer'],
            'cashier' => (string) ($r['cashier'] ?: '—'),
            'staff_code' => (string) ($r['staff_code'] ?: ''),
            'order_type' => strtolower((string) $r['order_type']) === 'online' ? 'Online' : 'Walk-in / POS',
            'status' => ucfirst(strtolower((string) $r['status'])),
            'source' => (string) $r['source'],
            'total' => round((float) $r['total'], 2),
        ], $rows);
    }

    private static function emptySummary(int $days): array
    {
        return [
            'gross_sales' => 0.0,
            'total_discount' => 0.0,
            'net_sales' => 0.0,
            'total_sales' => 0.0,
            'calendar_days' => max(1, $days),
            'active_sale_days' => 0,
            'daily_average' => 0.0,
            'transactions' => 0,
            'order_lines' => 0,
            'items_sold' => 0,
            'unit_quantities' => [],
            'items_label' => '0',
            'average_sale' => 0.0,
            'cogs_exact' => 0.0,
            'cogs_estimated' => 0.0,
            'cogs_total' => 0.0,
            'exact_cost_net_sales' => 0.0,
            'estimated_cost_net_sales' => 0.0,
            'uncovered_net_sales' => 0.0,
            'covered_net_sales' => 0.0,
            'cost_coverage_pct' => 0.0,
            'gross_profit' => 0.0,
            'gross_margin_pct' => null,
            'profit_basis' => 'unavailable',
        ];
    }

    private static function emptyUnitMix(): array
    {
        return [
            'sacks' => ['quantity' => 0.0, 'net_sales' => 0.0, 'transactions' => 0, 'lines' => 0, 'share_pct' => 0.0],
            'retail_kg' => ['quantity' => 0.0, 'net_sales' => 0.0, 'transactions' => 0, 'lines' => 0, 'share_pct' => 0.0],
            'other' => ['units' => [], 'unit_label' => '0', 'net_sales' => 0.0, 'transactions' => 0, 'lines' => 0, 'share_pct' => 0.0],
        ];
    }

    private static function normalizeUnitDisplay(string $unit): string
    {
        $clean = trim($unit);
        $low = strtolower($clean);
        $map = [
            'kg' => 'kg', 'kilo' => 'kg', 'kilos' => 'kg', 'kilogram' => 'kg', 'kilograms' => 'kg',
            'sack' => 'sacks', 'sacks' => 'sacks', 'bag' => 'sacks', 'bags' => 'sacks',
            'pack' => 'Packs', 'packs' => 'Packs',
            'bottle' => 'Bottles', 'bottles' => 'Bottles',
            'can' => 'Cans', 'cans' => 'Cans',
            'box' => 'Boxes', 'boxes' => 'Boxes',
            'tablet' => 'Tablets', 'tablets' => 'Tablets',
            'piece' => 'Pieces', 'pieces' => 'Pieces', 'pc' => 'Pieces', 'pcs' => 'Pieces',
            'tray' => 'Trays', 'trays' => 'Trays',
            'pouch' => 'Pouches', 'pouches' => 'Pouches',
            'liter' => 'Liters', 'liters' => 'Liters', 'l' => 'Liters',
            'head' => 'Heads', 'heads' => 'Heads',
            'unit' => 'Units', 'units' => 'Units',
        ];
        if (isset($map[$low])) {
            return $map[$low];
        }
        return $clean !== '' ? $clean : 'Units';
    }

    /** @param array<string,float> $map */
    private static function addUnitCount(array &$map, string $unit, float $qty): void
    {
        $map[$unit] = round(($map[$unit] ?? 0.0) + $qty, 3);
    }

    /** @param array<string,float> $map */
    private static function formatUnitList(array $map): array
    {
        arsort($map);
        $out = [];
        foreach ($map as $u => $q) {
            $out[] = ['unit' => $u, 'qty' => $q];
        }
        return $out;
    }

    /** @param array<string,float> $map */
    private static function formatUnitLabel(array $map): string
    {
        if (!$map) {
            return '0';
        }
        $parts = [];
        foreach (self::formatUnitList($map) as $entry) {
            $num = rtrim(rtrim(number_format((float) $entry['qty'], 3, '.', ''), '0'), '.');
            if ($num === '') {
                $num = '0';
            }
            $u = $entry['unit'];
            if ($u === 'sacks' && (float) $entry['qty'] === 1.0) {
                $u = 'sack';
            }
            $parts[] = $num . ' ' . $u;
        }
        return implode(' · ', $parts);
    }

    private static function classifyCostBasis(float $exactNet, float $estNet, float $uncoveredNet): string
    {
        if ($exactNet <= 0.0 && $estNet <= 0.0) {
            return 'unavailable';
        }
        if ($exactNet > 0.0 && $estNet <= 0.0 && $uncoveredNet <= 0.0) {
            return 'exact';
        }
        if ($exactNet <= 0.0 && $estNet > 0.0 && $uncoveredNet <= 0.0) {
            return 'estimated';
        }
        return 'partial';
    }

    private static function productBasisLabel(int $exact, int $estimated, int $uncovered): string
    {
        if ($exact === 0 && $estimated === 0) {
            return 'unavailable';
        }
        if ($exact > 0 && $estimated === 0 && $uncovered === 0) {
            return 'exact';
        }
        if ($exact === 0 && $estimated > 0 && $uncovered === 0) {
            return 'estimated';
        }
        return 'mixed';
    }
}
