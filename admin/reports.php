<?php require __DIR__ . '/../shared/guard.php'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#00291c">
  <meta name="description" content="Guinhawa Poultry Supply financial, product, inventory, and operational business intelligence.">
  <title>Reports / Analytics &middot; Guinhawa Admin</title>

  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/theme-init.js?v=cleanup-20261122-2')) ?>"></script>
  <link rel="icon" type="image/png" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('assets/images/guinhawa-logo.png')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap5/css/bootstrap.min.css')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap-icons/bootstrap-icons.min.css')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/css/style.css?v=seasonal-month-picker-20261202-1')) ?>">
</head>
<body data-page="reports">
  <a class="skip-link" href="#mainContent">Skip to content</a>

  <div id="sidebarRoot"></div>
  <div id="offcanvasRoot"></div>

  <div class="app-main">
    <div id="topbarRoot"></div>

    <main class="page-content" id="mainContent">
      <div class="report-print-header d-none d-print-block" id="reportPrintHeader">
        <h2>Guinhawa Poultry Supply &mdash; Reports &amp; Business Intelligence</h2>
        <p id="reportPrintMeta">Reporting period: &mdash;</p>
      </div>

      <div class="page-head">
        <div>
          <div class="page-eyebrow"><i class="bi bi-bar-chart-line" aria-hidden="true"></i> Overview</div>
          <h1 class="page-title">Reports / Analytics</h1>
          <p class="page-sub">
            Financial performance, profitability, inventory valuation, and operational analytics from live MySQL records.
            Cancelled, voided, refunded, and held orders are excluded from sales figures.
          </p>
        </div>
        <div class="page-actions">
          <button class="btn btn-outline-app" type="button" id="reportPrint">
            <i class="bi bi-printer" aria-hidden="true"></i> Print
          </button>
          <button class="btn btn-brand" type="button" id="reportExportAll">
            <i class="bi bi-file-earmark-zip" aria-hidden="true"></i> Export Full Report (.zip)
          </button>
        </div>
      </div>

      <!-- Global Reporting Date Filter -->
      <section class="panel mb-3 report-filter-panel">
        <div class="panel__body panel__body--filters">
          <div class="filter-bar">
            <div class="report-range" role="group" aria-label="Quick date range">
              <button class="btn" type="button" data-days="1">Today</button>
              <button class="btn" type="button" data-days="7">7 days</button>
              <button class="btn active" type="button" data-days="30">30 days</button>
              <button class="btn" type="button" data-days="90">90 days</button>
              <button class="btn" type="button" data-days="365">12 months</button>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
              <input class="form-control form-control-sm" type="date" id="reportStart" aria-label="Report start date" style="width:146px">
              <span class="text-app-muted" style="font-size:.8rem">to</span>
              <input class="form-control form-control-sm" type="date" id="reportEnd" aria-label="Report end date" style="width:146px">
              <button class="btn btn-outline-app btn-sm" type="button" id="reportApply">Apply</button>
            </div>
            <div class="ms-auto d-flex align-items-center gap-2">
              <span class="report-loading d-none" id="reportLoading" role="status" aria-live="polite">
                <span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Updating&hellip;
              </span>
              <span class="pill-count" id="reportRangeLabel">&mdash;</span>
            </div>
          </div>
        </div>
      </section>

      <div class="alert-app alert-app--danger mb-3 d-none" id="reportError" role="alert">
        <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
        <div id="reportErrorText">Unable to load analytics data.</div>
      </div>

      <!-- BI Navigation -->
      <div class="reports-tabs" role="tablist" aria-label="Reports and analytics sections">
        <button class="reports-tab is-active" type="button" role="tab" aria-selected="true" data-report-tab="overview">
          <i class="bi bi-speedometer2" aria-hidden="true"></i> Overview
        </button>
        <button class="reports-tab" type="button" role="tab" aria-selected="false" data-report-tab="sales">
          <i class="bi bi-cash-stack" aria-hidden="true"></i> Sales Performance
        </button>
        <button class="reports-tab" type="button" role="tab" aria-selected="false" data-report-tab="products">
          <i class="bi bi-box-seam" aria-hidden="true"></i> Product Performance
        </button>
        <button class="reports-tab" type="button" role="tab" aria-selected="false" data-report-tab="inventory">
          <i class="bi bi-archive" aria-hidden="true"></i> Inventory &amp; Expiry
        </button>
        <button class="reports-tab" type="button" role="tab" aria-selected="false" data-report-tab="staff">
          <i class="bi bi-people" aria-hidden="true"></i> Staff &amp; Sack Mix
        </button>
        <button class="reports-tab" type="button" role="tab" aria-selected="false" data-report-tab="movements">
          <i class="bi bi-arrow-left-right" aria-hidden="true"></i> Stock Movements
        </button>
      </div>

      <!-- ============================ 1. OVERVIEW ============================ -->
      <div class="reports-pane" id="paneOverview" role="tabpanel">
        <div class="row g-2 g-xl-3 mb-3" id="overviewTiles"></div>

        <div class="alert-app mb-3" id="overviewCoverageNote">
          <i class="bi bi-shield-check" aria-hidden="true"></i>
          <div id="overviewCoverageText">Calculating profitability and cost snapshot coverage&hellip;</div>
        </div>

        <div class="row g-3 mb-3">
          <div class="col-12 col-xl-8">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i> Net Sales Trend</h2>
                  <p class="panel__sub" id="overviewTrendSub">Daily net sales vs preceding comparison period</p>
                </div>
                <span class="badge-soft" id="overviewGrowthBadge">&mdash;</span>
              </div>
              <div class="panel__body">
                <div class="chart-wrap" id="overviewTrendChart"></div>
                <div class="chart-insights" id="overviewTrendInsight" aria-live="polite"></div>
              </div>
            </section>
          </div>
          <div class="col-12 col-xl-4">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-pie-chart" aria-hidden="true"></i> Profitability Breakdown</h2>
                  <p class="panel__sub" id="overviewProfitSub">COGS vs Gross Profit on cost-verified sales</p>
                </div>
              </div>
              <div class="panel__body">
                <div class="chart-wrap" id="overviewProfitChart"></div>
                <div class="chart-legend mt-2" id="overviewProfitLegend"></div>
                <div class="chart-segment-detail mt-2" id="overviewProfitDetail" role="status" aria-live="polite">
                  Select a legend item to see its share of net sales.
                </div>
              </div>
            </section>
          </div>
        </div>

        <section class="panel">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-lightbulb" aria-hidden="true"></i> Actionable Business Intelligence</h2>
              <p class="panel__sub">Key findings across financials, inventory risk, and sales channels</p>
            </div>
          </div>
          <div class="panel__body" id="overviewInsights"></div>
        </section>
      </div>

      <!-- ======================== 2. SALES PERFORMANCE ======================= -->
      <div class="reports-pane d-none" id="paneSales" role="tabpanel">
        <div class="row g-3 mb-3">
          <div class="col-12">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-cash-coin" aria-hidden="true"></i> Payment Method Breakdown</h2>
                  <p class="panel__sub">Collected net revenue by tender type</p>
                </div>
                <button class="btn btn-outline-app btn-sm" type="button" data-export="payments">
                  <i class="bi bi-download" aria-hidden="true"></i> CSV
                </button>
              </div>
              <div class="panel__body">
                <div class="chart-wrap" id="salesPaymentChart"></div>
                <div class="chart-legend mt-2" id="salesPaymentLegend"></div>
              </div>
            </section>
          </div>
        </div>

        <section class="panel mb-3">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-calendar3" aria-hidden="true"></i> Daily Sales Ledger</h2>
              <p class="panel__sub">Gross sales, discounts, net revenue, unit-separated quantities, and profit per day</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
              <span class="badge-soft" id="dailyMatchCount">0 days</span>
              <button class="btn btn-outline-app btn-sm" type="button" data-export="daily">
                <i class="bi bi-download" aria-hidden="true"></i> CSV
              </button>
            </div>
          </div>
          <div class="panel__body panel__body--filters">
            <div class="filter-bar">
              <div class="search-field">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control form-control-sm" type="search" id="dailySearch" placeholder="Filter by date or sold unit..." aria-label="Filter daily sales">
              </div>
              <select class="form-select form-select-sm" id="dailySort" aria-label="Sort daily sales" style="width:auto">
                <option value="date_desc">Newest date first</option>
                <option value="date_asc">Oldest date first</option>
                <option value="net_desc">Highest net sales</option>
                <option value="tx_desc">Most transactions</option>
              </select>
            </div>
          </div>
          <div class="panel__body panel__body--flush">
            <div class="table-responsive table-scroll">
              <table class="table table-app">
                <thead>
                  <tr>
                    <th>Date</th>
                    <th class="text-end">Transactions</th>
                    <th class="text-end">Order lines</th>
                    <th>Units sold (by unit)</th>
                    <th class="text-end">Gross</th>
                    <th class="text-end">Discounts</th>
                    <th class="text-end">Net sales</th>
                  </tr>
                </thead>
                <tbody id="dailyTableBody"></tbody>
              </table>
            </div>
            <div class="report-pagination" id="dailyPagination"></div>
          </div>
        </section>

        <section class="panel">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-x-circle" aria-hidden="true"></i> Cancelled, Voided &amp; Refunded Transactions</h2>
              <p class="panel__sub">Excluded from all revenue and profitability calculations</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
              <span class="badge-soft" id="cancelledMatchCount">0 records</span>
              <button class="btn btn-outline-app btn-sm" type="button" data-export="cancelled">
                <i class="bi bi-download" aria-hidden="true"></i> CSV
              </button>
            </div>
          </div>
          <div class="panel__body panel__body--filters">
            <div class="filter-bar">
              <div class="search-field">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control form-control-sm" type="search" id="cancelledSearch" placeholder="Search invoice, customer, cashier..." aria-label="Search cancelled transactions">
              </div>
              <select class="form-select form-select-sm" id="cancelledStatusFilter" aria-label="Filter status" style="width:auto">
                <option value="">All statuses</option>
                <option value="Cancelled">Cancelled</option>
                <option value="Void">Void</option>
                <option value="Refunded">Refunded</option>
              </select>
              <select class="form-select form-select-sm" id="cancelledTypeFilter" aria-label="Filter order type" style="width:auto">
                <option value="">All channels</option>
                <option value="Walk-in / POS">Walk-in / POS</option>
                <option value="Online">Online</option>
              </select>
              <button class="btn btn-outline-app btn-sm" type="button" id="cancelledClear">Clear</button>
            </div>
          </div>
          <div class="panel__body panel__body--flush">
            <div class="table-responsive table-scroll">
              <table class="table table-app">
                <thead>
                  <tr>
                    <th>Order #</th><th>Date</th><th>Customer</th><th>Cashier</th><th>Channel</th><th>Status</th><th class="text-end">Total</th>
                  </tr>
                </thead>
                <tbody id="cancelledTableBody"></tbody>
              </table>
            </div>
            <div class="report-pagination" id="cancelledPagination"></div>
          </div>
        </section>
      </div>

      <!-- ======================= 3. PRODUCT PERFORMANCE ====================== -->
      <div class="reports-pane d-none" id="paneProducts" role="tabpanel">
        <div class="row g-3 mb-3">
          <div class="col-12 col-xl-5">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-diagram-3" aria-hidden="true"></i> Net Sales by Category</h2>
                  <p class="panel__sub">Category share with reconciled discount allocation</p>
                </div>
                <button class="btn btn-outline-app btn-sm" type="button" data-export="categories">
                  <i class="bi bi-download" aria-hidden="true"></i> CSV
                </button>
              </div>
              <div class="panel__body">
                <div class="chart-wrap" id="productCategoryChart"></div>
                <div class="chart-legend mt-2" id="productCategoryLegend"></div>
              </div>
            </section>
          </div>
          <div class="col-12 col-xl-7">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-trophy" aria-hidden="true"></i> Top Revenue Products</h2>
                  <p class="panel__sub">Ranked by net revenue so mixed units are never combined improperly</p>
                </div>
              </div>
              <div class="panel__body">
                <div class="chart-wrap" id="productTopChart"></div>
                <div class="chart-insights" id="productTopInsight" aria-live="polite"></div>
              </div>
            </section>
          </div>
        </div>

        <section class="panel mb-3">
          <div class="panel__header seasonal-product-header">
            <div>
              <h2 class="panel__title"><i class="bi bi-calendar2-week" aria-hidden="true"></i> Seasonal Product Recommendations</h2>
              <p class="panel__sub" id="seasonalProductMeta">Estimating this month's product demand from completed sales history&hellip;</p>
            </div>
            <div class="seasonal-product-month">
              <label class="form-label" for="seasonalProductMonth">Forecast month</label>
              <select class="form-select form-select-sm" id="seasonalProductMonth">
                <option value="1">January</option>
                <option value="2">February</option>
                <option value="3">March</option>
                <option value="4">April</option>
                <option value="5">May</option>
                <option value="6">June</option>
                <option value="7">July</option>
                <option value="8">August</option>
                <option value="9">September</option>
                <option value="10">October</option>
                <option value="11">November</option>
                <option value="12">December</option>
              </select>
            </div>
          </div>
          <div class="panel__body">
            <p class="seasonal-product-note" id="seasonalProductNote" role="status" aria-live="polite"></p>
            <div class="seasonal-product-list" id="seasonalProductList"></div>
          </div>
        </section>

        <section class="panel mb-3">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-table" aria-hidden="true"></i> Category Profitability</h2>
              <p class="panel__sub">Gross revenue, proportional discounts, net sales, COGS, gross profit, and cost coverage per category</p>
            </div>
          </div>
          <div class="panel__body panel__body--flush">
            <div class="table-responsive table-scroll">
              <table class="table table-app">
                <thead>
                  <tr>
                    <th>Category</th>
                    <th>Units sold</th>
                    <th class="text-end">Gross</th>
                    <th class="text-end">Discounts</th>
                    <th class="text-end">Net sales</th>
                    <th class="text-end">COGS</th>
                    <th class="text-end">Gross profit</th>
                    <th class="text-end">Margin</th>
                    <th class="text-end">Cost coverage</th>
                  </tr>
                </thead>
                <tbody id="categoryProfitBody"></tbody>
              </table>
            </div>
          </div>
        </section>

        <section class="panel mb-3">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-bar-chart-steps" aria-hidden="true"></i> Product Performance &amp; Profitability</h2>
              <p class="panel__sub">Deduplicated by catalog product with separate variant selling units</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
              <span class="badge-soft" id="productMatchCount">0 products</span>
              <button class="btn btn-outline-app btn-sm" type="button" data-export="products">
                <i class="bi bi-download" aria-hidden="true"></i> CSV
              </button>
            </div>
          </div>
          <div class="panel__body panel__body--filters">
            <div class="filter-bar">
              <div class="search-field">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control form-control-sm" type="search" id="productPerfSearch" placeholder="Search product name or category..." aria-label="Search product performance">
              </div>
              <select class="form-select form-select-sm" id="productPerfCategory" aria-label="Filter category" style="width:auto">
                <option value="">All categories</option>
              </select>
              <select class="form-select form-select-sm" id="productPerfSort" aria-label="Sort products" style="width:auto">
                <option value="net_desc">Highest net sales</option>
                <option value="profit_desc">Highest gross profit</option>
                <option value="margin_asc">Lowest margin %</option>
                <option value="orders_desc">Most transactions</option>
                <option value="net_asc">Lowest net sales</option>
              </select>
              <button class="btn btn-outline-app btn-sm" type="button" id="productPerfClear">Clear</button>
            </div>
          </div>
          <div class="panel__body panel__body--flush">
            <div class="table-responsive table-scroll">
              <table class="table table-app">
                <thead>
                  <tr>
                    <th>Rank</th><th>Product</th><th>Category</th><th>Units sold (by variant)</th>
                    <th class="text-end">Txns</th><th class="text-end">Net sales</th>
                    <th class="text-end">COGS</th><th class="text-end">Gross profit</th>
                    <th class="text-end">Margin</th><th>Cost basis</th>
                  </tr>
                </thead>
                <tbody id="productPerfBody"></tbody>
              </table>
            </div>
            <div class="report-pagination" id="productPerfPagination"></div>
          </div>
        </section>

        <section class="panel">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-hourglass-split" aria-hidden="true"></i> Slow-Moving Products (Lowest Performers)</h2>
              <p class="panel__sub">Active catalog products ranked by lowest sales revenue in the selected range (table &amp; CSV synchronized)</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
              <select class="form-select form-select-sm" id="slowLimitSelect" aria-label="Slow moving limit" style="width:auto">
                <option value="10" selected>Bottom 10</option>
                <option value="25">Bottom 25</option>
                <option value="50">Bottom 50</option>
              </select>
              <button class="btn btn-outline-app btn-sm" type="button" data-export="slow">
                <i class="bi bi-download" aria-hidden="true"></i> CSV
              </button>
            </div>
          </div>
          <div class="panel__body panel__body--flush">
            <div class="table-responsive table-scroll">
              <table class="table table-app">
                <thead>
                  <tr>
                    <th>Product</th><th>Category</th><th>Sold in range</th><th class="text-end">Net sales</th>
                    <th>On hand</th><th>Stock status</th><th>Last sold</th>
                  </tr>
                </thead>
                <tbody id="slowMovingBody"></tbody>
              </table>
            </div>
          </div>
        </section>
      </div>

      <!-- ======================== 4. INVENTORY & EXPIRY ====================== -->
      <div class="reports-pane d-none" id="paneInventory" role="tabpanel">
        <div class="alert-app mb-3">
          <i class="bi bi-clock-history" aria-hidden="true"></i>
          <div>
            <strong>Current Live Stock Snapshot:</strong> Inventory valuation, on-hand counts, restock suggestions, and expiry dates reflect
            live current stock as of right now (independent of the historical sales date filter).
          </div>
        </div>

        <div class="row g-3 mb-3">
          <div class="col-12 col-xl-5">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-pie-chart-fill" aria-hidden="true"></i> Valuation by Category</h2>
                  <p class="panel__sub">Current at-cost value across active categories</p>
                </div>
                <button class="btn btn-outline-app btn-sm" type="button" data-export="cat_valuation">
                  <i class="bi bi-download" aria-hidden="true"></i> CSV
                </button>
              </div>
              <div class="panel__body">
                <div class="chart-wrap" id="invCatValChart"></div>
                <div class="chart-legend mt-2" id="invCatValLegend"></div>
                <div class="chart-segment-detail mt-2" id="invCatValDetail" role="status" aria-live="polite">
                  Select a category to filter the inventory below.
                </div>
              </div>
            </section>
          </div>
          <div class="col-12 col-xl-7">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-layers" aria-hidden="true"></i> Category Inventory Summary</h2>
                  <p class="panel__sub">Product count, unit-separated stock, and stock risk per category</p>
                </div>
              </div>
              <div class="panel__body panel__body--flush">
                <div class="table-responsive table-scroll">
                  <table class="table table-app">
                    <thead>
                      <tr>
                        <th>Category</th><th class="text-end">Products</th><th>On hand</th>
                        <th class="text-end">Value (at cost)</th><th class="text-end">Share</th><th class="text-end">Low / Out</th>
                      </tr>
                    </thead>
                    <tbody id="catValuationBody"></tbody>
                  </table>
                </div>
              </div>
            </section>
          </div>
        </div>

        <section class="panel mb-3">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-boxes" aria-hidden="true"></i> Current Inventory &amp; Valuation</h2>
              <p class="panel__sub">One row per active product with variant stock, expiry date, and cost-verified valuation</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
              <span class="badge-soft" id="invMatchCount">0 products</span>
              <button class="btn btn-outline-app btn-sm" type="button" data-export="inventory">
                <i class="bi bi-download" aria-hidden="true"></i> CSV
              </button>
            </div>
          </div>
          <div class="panel__body panel__body--filters">
            <div class="filter-bar">
              <div class="search-field">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control form-control-sm" type="search" id="invSearch" placeholder="Search product name or SKU..." aria-label="Search inventory">
              </div>
              <select class="form-select form-select-sm" id="invCategoryFilter" aria-label="Filter inventory category" style="width:auto">
                <option value="">All categories</option>
              </select>
              <select class="form-select form-select-sm" id="invStockFilter" aria-label="Filter stock status" style="width:auto">
                <option value="">All stock levels</option>
                <option value="out">Out of Stock</option>
                <option value="low">Low Stock</option>
                <option value="ok">In Stock</option>
              </select>
              <select class="form-select form-select-sm" id="invExpiryFilter" aria-label="Filter expiry status" style="width:auto">
                <option value="">All expiry states</option>
                <option value="expired">Expired</option>
                <option value="soon">Expiring (&le; 30d)</option>
                <option value="ok">Fresh (&gt; 30d)</option>
                <option value="none">No expiry date</option>
              </select>
              <select class="form-select form-select-sm" id="invSort" aria-label="Sort inventory" style="width:auto">
                <option value="name_asc">Name A &ndash; Z</option>
                <option value="val_desc">Highest valuation</option>
                <option value="exp_asc">Earliest expiry</option>
              </select>
              <button class="btn btn-outline-app btn-sm" type="button" id="invClear">Clear</button>
            </div>
          </div>
          <div class="panel__body panel__body--flush">
            <div class="table-responsive table-scroll">
              <table class="table table-app">
                <thead>
                  <tr>
                    <th>Product</th><th>Category</th><th>On hand (by variant)</th>
                    <th>Status</th><th>Expiry</th><th class="text-end">At cost</th>
                  </tr>
                </thead>
                <tbody id="invReportBody"></tbody>
              </table>
            </div>
            <div class="report-pagination" id="invPagination"></div>
          </div>
        </section>

        <div class="row g-3 mb-3">
          <div class="col-12 col-xl-6">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-cart-plus" aria-hidden="true"></i> Restock Suggestions</h2>
                  <p class="panel__sub">Variants below, at, or approaching configured minimum stock (shortfall = max(0, min &minus; current))</p>
                </div>
                <button class="btn btn-outline-app btn-sm" type="button" data-export="restock">
                  <i class="bi bi-download" aria-hidden="true"></i> CSV
                </button>
              </div>
              <div class="panel__body panel__body--flush">
                <div class="table-responsive table-scroll">
                  <table class="table table-app">
                    <thead>
                      <tr>
                        <th>Product</th><th>Unit</th><th class="text-end">Current</th>
                        <th class="text-end">Minimum</th><th class="text-end">Shortfall</th><th>Status</th>
                      </tr>
                    </thead>
                    <tbody id="restockBody"></tbody>
                  </table>
                </div>
              </div>
            </section>
          </div>
          <div class="col-12 col-xl-6">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-pause-circle" aria-hidden="true"></i> Dead-Stock Intelligence</h2>
                  <p class="panel__sub">Positive-stock items with zero completed sales in this period, sorted by tied-up inventory value</p>
                </div>
                <button class="btn btn-outline-app btn-sm" type="button" data-export="deadstock">
                  <i class="bi bi-download" aria-hidden="true"></i> CSV
                </button>
              </div>
              <div class="panel__body panel__body--flush">
                <div class="table-responsive table-scroll">
                  <table class="table table-app">
                    <thead>
                      <tr>
                        <th>Product</th><th>On hand</th><th class="text-end">Value tied up</th>
                        <th>Last sold</th><th class="text-end">Days silent</th>
                      </tr>
                    </thead>
                    <tbody id="deadStockBody"></tbody>
                  </table>
                </div>
              </div>
            </section>
          </div>
        </div>

        <section class="panel">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-calendar2-week" aria-hidden="true"></i> Expiry Watch &amp; Received Batches</h2>
              <p class="panel__sub" id="expiryWatchSummary">Catalog expiry buckets and received batch history</p>
            </div>
            <button class="btn btn-outline-app btn-sm" type="button" data-export="expiry">
              <i class="bi bi-download" aria-hidden="true"></i> CSV
            </button>
          </div>
          <div class="panel__body">
            <div class="row g-2 mb-3" id="expiryBucketsGrid"></div>
            <div class="alert-app mb-3" id="batchNoteAlert">
              <i class="bi bi-info-circle" aria-hidden="true"></i>
              <div>
                <strong>Batch Tracking Note:</strong> <code>product_batches</code> records original received lot quantities and supplier expiries.
                Individual lot depletion is not tracked separately from total product stock, so batch quantities reflect received quantities rather than remaining lot balances.
              </div>
            </div>
            <div class="table-responsive table-scroll">
              <table class="table table-app">
                <thead>
                  <tr>
                    <th>Product</th><th>Manufactured</th><th>Expiry date</th><th>Status</th><th>Lot / Reference</th>
                    <th>Received</th><th class="text-end">Lot qty received</th><th>Supplier</th>
                  </tr>
                </thead>
                <tbody id="expiryBatchBody"></tbody>
              </table>
            </div>
          </div>
        </section>
      </div>

      <!-- ===================== 5. STAFF & SACK ANALYSIS ==================== -->
      <div class="reports-pane d-none" id="paneStaff" role="tabpanel">
        <section class="panel mb-3">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-person-badge" aria-hidden="true"></i> Cashier Performance</h2>
              <p class="panel__sub">Totals retain historical records; Walk-in shows POS transactions</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
              <span class="badge-soft" id="cashierMatchCount">0 cashiers</span>
              <button class="btn btn-outline-app btn-sm" type="button" data-export="cashiers">
                <i class="bi bi-download" aria-hidden="true"></i> CSV
              </button>
            </div>
          </div>
          <div class="panel__body panel__body--filters">
            <div class="filter-bar">
              <div class="search-field">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control form-control-sm" type="search" id="cashierSearch" placeholder="Search cashier name or staff code..." aria-label="Search cashiers">
              </div>
              <select class="form-select form-select-sm" id="cashierSort" aria-label="Sort cashiers" style="width:auto">
                <option value="net_desc">Highest net sales</option>
                <option value="tx_desc">Most transactions</option>
                <option value="avg_desc">Highest avg sale</option>
              </select>
            </div>
          </div>
          <div class="panel__body panel__body--flush">
            <div class="table-responsive table-scroll">
              <table class="table table-app">
                <thead>
                  <tr>
                    <th>Rank</th><th>Cashier</th><th>Staff code</th><th class="text-end">Txns</th>
                    <th class="text-end">Walk-in</th><th class="text-end">Net sales</th>
                    <th class="text-end">Avg sale</th><th class="text-end">Share</th>
                    <th class="text-end">Covered profit</th>
                  </tr>
                </thead>
                <tbody id="cashierBody"></tbody>
              </table>
            </div>
            <div class="report-pagination" id="cashierPagination"></div>
          </div>
        </section>

        <div class="row g-3 mb-3">
          <div class="col-12 col-xl-5">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-bag" aria-hidden="true"></i> Whole-Sack vs Retail Kg Mix</h2>
                  <p class="panel__sub">Revenue &amp; transaction contribution across selling modes</p>
                </div>
                <button class="btn btn-outline-app btn-sm" type="button" data-export="unit_mix">
                  <i class="bi bi-download" aria-hidden="true"></i> CSV
                </button>
              </div>
              <div class="panel__body">
                <div class="chart-wrap mb-2" id="unitMixDonut"></div>
                <div class="chart-legend mb-3" id="unitMixLegend"></div>
                <div id="unitMixCards"></div>
              </div>
            </section>
          </div>
          <div class="col-12 col-xl-7">
            <section class="panel h-100">
              <div class="panel__header">
                <div>
                  <h2 class="panel__title"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Whole-Sack Opening Events (<code>OS-</code> Ledger)</h2>
                  <p class="panel__sub" id="sackOpenSub">Verified sealed-sack to retail-kg conversions in the selected period</p>
                </div>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                  <select class="form-select form-select-sm" id="sackOpenModeFilter" aria-label="Filter sack open mode" style="width:auto">
                    <option value="">All modes</option>
                    <option value="Auto-opened">Auto-opened</option>
                    <option value="Manual">Manual</option>
                  </select>
                  <button class="btn btn-outline-app btn-sm" type="button" data-export="sack_openings">
                    <i class="bi bi-download" aria-hidden="true"></i> CSV
                  </button>
                </div>
              </div>
              <div class="panel__body panel__body--flush">
                <div class="table-responsive table-scroll">
                  <table class="table table-app">
                    <thead>
                      <tr>
                        <th>Date &amp; time</th><th>Ref</th><th>Product</th>
                        <th class="text-end">Opened</th><th class="text-end">Added retail</th>
                        <th>Mode</th><th>By</th>
                      </tr>
                    </thead>
                    <tbody id="sackOpenBody"></tbody>
                  </table>
                </div>
              </div>
            </section>
          </div>
        </div>
      </div>

      <!-- ========================= 6. STOCK MOVEMENTS ======================== -->
      <div class="reports-pane d-none" id="paneMovements" role="tabpanel">
        <div class="row g-2 g-xl-3 mb-3" id="movementSummaryTiles"></div>

        <section class="panel">
          <div class="panel__header">
            <div>
              <h2 class="panel__title"><i class="bi bi-journal-text" aria-hidden="true"></i> Inventory Movement Ledger</h2>
              <p class="panel__sub">Inbound receipts, stock-outs, adjustments, damaged/expired write-offs, sales, and sack openings</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
              <span class="badge-soft" id="movementMatchCount">0 movements</span>
              <button class="btn btn-outline-app btn-sm" type="button" data-export="movements">
                <i class="bi bi-download" aria-hidden="true"></i> CSV
              </button>
            </div>
          </div>
          <div class="panel__body panel__body--filters">
            <div class="filter-bar">
              <div class="search-field">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control form-control-sm" type="search" id="movementSearch" placeholder="Search product, reference, user..." aria-label="Search stock movements">
              </div>
              <select class="form-select form-select-sm" id="movementTypeFilter" aria-label="Filter movement type" style="width:auto">
                <option value="">All movement types</option>
                <option value="stock_in">Stock In</option>
                <option value="stock_out">Stock Out</option>
                <option value="sale">Sale</option>
                <option value="adjustment">Adjustment</option>
                <option value="damaged">Damaged</option>
                <option value="expired">Expired</option>
                <option value="sack_opening">Sack Opening (OS-)</option>
              </select>
              <button class="btn btn-outline-app btn-sm" type="button" id="movementClear">Clear</button>
            </div>
          </div>
          <div class="panel__body panel__body--flush">
            <div class="table-responsive table-scroll">
              <table class="table table-app">
                <thead>
                  <tr>
                    <th>Date</th><th>Product</th><th>Type</th>
                    <th class="text-end">Quantity</th><th class="text-end">Before</th>
                    <th class="text-end">After</th><th>Reference</th><th>User</th>
                  </tr>
                </thead>
                <tbody id="movementTableBody"></tbody>
              </table>
            </div>
            <div class="report-pagination" id="movementPagination"></div>
          </div>
        </section>
      </div>
    </main>

    <div id="footerRoot"></div>
  </div>

  <div class="toast-container" id="toastContainer"></div>

  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap5/js/bootstrap.bundle.min.js')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/store.js?v=seasonal-month-picker-20261202-1')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/charts.js?v=reports-bi-20261201-9')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/app.js?v=audit-fixes-20261201-8')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/reports.js?v=seasonal-cost-estimate-20261202-1')) ?>" defer></script>
</body>
</html>
