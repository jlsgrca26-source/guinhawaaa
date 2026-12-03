/* ==========================================================================
   GUINHAWA — Reports & Business Intelligence (Phase 1-6 Overhaul)
   Backed asynchronously by /api/analytics?compare=1&full=1
   ========================================================================== */

(function (window, document) {
  "use strict";

  var Store = window.GuinhawaStore;
  var Charts = window.GuinhawaCharts;
  var UI = window.GuinhawaUI;
  if (!Store || !Charts || !UI) return;

  var $ = function (id) { return document.getElementById(id); };
  var PAGE_SIZE = 25;

  var state = {
    start: Store.addDaysISO(-29),
    end: Store.todayISO(),
    seasonalMonth: ((Number(Store.todayISO().slice(5, 7)) || 12) % 12) + 1,
    tab: "overview",
    requestSeq: 0,
    abortController: null,
    daily: { search: "", sort: "date_desc", page: 1 },
    cancelled: { search: "", status: "", type: "", page: 1 },
    products: { search: "", category: "", sort: "net_desc", page: 1 },
    slowLimit: 10,
    inventory: { search: "", category: "", stock: "", expiry: "", sort: "name_asc", page: 1 },
    cashiers: { search: "", sort: "net_desc", page: 1 },
    sackOpenMode: "",
    movements: { search: "", type: "", page: 1 },
  };

  var cache = {
    analytics: null,
    comparison: null,
  };

  /* ------------------------------- Formatting ----------------------------- */

  function money(value) { return Store.money(Number(value) || 0); }
  function num(value) { return Store.number(Number(value) || 0); }
  function fixed(value) { return (Number(value) || 0).toFixed(2); }

  function qtyStr(value) {
    var n = Number(value) || 0;
    return n.toFixed(3).replace(/\.?0+$/, "");
  }

  function marginText(val) {
    return val === null || val === undefined ? "\u2014" : Number(val).toFixed(1) + "%";
  }

  function exactPresetDays() {
    var today = Store.todayISO();
    if (state.end !== today) return 0;
    var candidates = [1, 7, 30, 90, 365];
    for (var i = 0; i < candidates.length; i++) {
      if (state.start === Store.addDaysISO(-(candidates[i] - 1))) return candidates[i];
    }
    return 0;
  }

  function rangeLabel() {
    var preset = exactPresetDays();
    if (preset === 1) return "Today";
    if (preset === 7) return "Last 7 days";
    if (preset === 30) return "Last 30 days";
    if (preset === 90) return "Last 90 days";
    if (preset === 365) return "Last 12 months";
    return Store.formatDateRange(state.start, state.end);
  }

  function growthInfo(currentVal, prevVal) {
    var cur = Number(currentVal) || 0;
    var prev = Number(prevVal) || 0;
    if (prev <= 0 && cur > 0) {
      return { text: "New sales", sub: "No sales in previous period", positive: true };
    }
    if (prev <= 0 && cur <= 0) {
      return { text: "No sales", sub: "No sales in either period", positive: true };
    }
    var pct = ((cur - prev) / prev) * 100;
    return {
      text: (pct >= 0 ? "+" : "") + pct.toFixed(1) + "%",
      sub: "vs " + money(prev) + " prior period",
      positive: pct >= 0,
    };
  }

  function tileHTML(label, value, sub, accent) {
    return (
      '<div class="col-6 col-md-4 col-xl-2"><div class="report-tile">' +
      '<div class="report-tile__label">' + UI.escape(label) + "</div>" +
      '<div class="report-tile__value' + (accent ? " text-app-brand" : "") + '">' + value + "</div>" +
      '<div class="report-tile__meta">' + sub + "</div></div></div>"
    );
  }

  function paginate(rows, page, hostId, onChange) {
    var total = rows.length;
    var totalPages = Math.max(1, Math.ceil(total / PAGE_SIZE));
    var safePage = Math.max(1, Math.min(totalPages, page || 1));
    var slice = rows.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE);
    var host = $(hostId);

    if (host) {
      if (total <= PAGE_SIZE) {
        host.replaceChildren();
      } else {
        var startIdx = (safePage - 1) * PAGE_SIZE + 1;
        var endIdx = Math.min(total, safePage * PAGE_SIZE);
        host.innerHTML =
          '<span class="report-pagination__info">Showing ' + startIdx + "&ndash;" + endIdx + " of " + num(total) + "</span>" +
          '<div class="btn-group btn-group-sm" role="group" aria-label="Pagination">' +
          '<button class="btn btn-outline-app" type="button" data-page-dir="-1"' + (safePage <= 1 ? " disabled" : "") + '><i class="bi bi-chevron-left"></i> Prev</button>' +
          '<span class="btn btn-outline-app disabled">' + safePage + " / " + totalPages + "</span>" +
          '<button class="btn btn-outline-app" type="button" data-page-dir="1"' + (safePage >= totalPages ? " disabled" : "") + '>Next <i class="bi bi-chevron-right"></i></button>' +
          "</div>";
        Array.prototype.forEach.call(host.querySelectorAll("[data-page-dir]"), function (btn) {
          btn.addEventListener("click", function () {
            var dir = Number(btn.getAttribute("data-page-dir"));
            onChange(safePage + dir);
          });
        });
      }
    }
    return { rows: slice, page: safePage };
  }

  function basisBadge(basis) {
    if (basis === "exact") return UI.statusBadge("Exact", "success");
    if (basis === "estimated") return UI.statusBadge("Estimated", "warning");
    if (basis === "mixed") return UI.statusBadge("Mixed", "info");
    return UI.statusBadge("Unavailable", "neutral");
  }

  function csvCell(value) {
    var text = String(value == null ? "" : value);
    if (/^[=+\-@\t\r]/.test(text)) text = "'" + text;
    if (/[",\r\n]/.test(text)) return '"' + text.replace(/"/g, '""') + '"';
    return text;
  }

  function toCsvString(headers, rows) {
    var lines = [headers.map(csvCell).join(",")];
    (rows || []).forEach(function (row) {
      lines.push(row.map(csvCell).join(","));
    });
    return "\uFEFF" + lines.join("\r\n");
  }

  function downloadCsv(filename, headers, rows) {
    var blob = new Blob([toCsvString(headers, rows)], { type: "text/csv;charset=utf-8;" });
    triggerDownload(filename, blob);
    UI.toast(filename + " exported.", { title: "Export ready" });
  }

  function triggerDownload(filename, blob) {
    var url = URL.createObjectURL(blob);
    var a = document.createElement("a");
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
  }

  /* ---------------------- Zero-dependency ZIP (STORE) --------------------- */

  var CRC_TABLE = (function () {
    var table = new Uint32Array(256);
    for (var n = 0; n < 256; n++) {
      var c = n;
      for (var k = 0; k < 8; k++) c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
      table[n] = c >>> 0;
    }
    return table;
  })();

  function crc32(bytes) {
    var crc = 0xffffffff;
    for (var i = 0; i < bytes.length; i++) {
      crc = CRC_TABLE[(crc ^ bytes[i]) & 0xff] ^ (crc >>> 8);
    }
    return (crc ^ 0xffffffff) >>> 0;
  }

  function buildZipBlob(files) {
    var encoder = new TextEncoder();
    var localParts = [];
    var centralParts = [];
    var offset = 0;

    files.forEach(function (file) {
      var nameBytes = encoder.encode(file.name);
      var dataBytes = encoder.encode(file.content);
      var crc = crc32(dataBytes);

      var lfh = new Uint8Array(30 + nameBytes.length);
      var dv = new DataView(lfh.buffer);
      dv.setUint32(0, 0x04034b50, true);
      dv.setUint16(4, 20, true);
      dv.setUint16(6, 0x0800, true); // UTF-8 filename flag
      dv.setUint16(8, 0, true); // STORE
      dv.setUint16(10, 0, true);
      dv.setUint16(12, 0, true);
      dv.setUint32(14, crc, true);
      dv.setUint32(18, dataBytes.length, true);
      dv.setUint32(22, dataBytes.length, true);
      dv.setUint16(26, nameBytes.length, true);
      dv.setUint16(28, 0, true);
      lfh.set(nameBytes, 30);

      var cdh = new Uint8Array(46 + nameBytes.length);
      var cv = new DataView(cdh.buffer);
      cv.setUint32(0, 0x02014b50, true);
      cv.setUint16(4, 20, true);
      cv.setUint16(6, 20, true);
      cv.setUint16(8, 0x0800, true);
      cv.setUint16(10, 0, true);
      cv.setUint16(12, 0, true);
      cv.setUint16(14, 0, true);
      cv.setUint32(16, crc, true);
      cv.setUint32(20, dataBytes.length, true);
      cv.setUint32(24, dataBytes.length, true);
      cv.setUint16(28, nameBytes.length, true);
      cv.setUint16(30, 0, true);
      cv.setUint16(32, 0, true);
      cv.setUint16(34, 0, true);
      cv.setUint16(36, 0, true);
      cv.setUint32(38, 0, true);
      cv.setUint32(42, offset, true);
      cdh.set(nameBytes, 46);

      localParts.push(lfh, dataBytes);
      centralParts.push(cdh);
      offset += lfh.length + dataBytes.length;
    });

    var centralSize = centralParts.reduce(function (s, p) { return s + p.length; }, 0);
    var eocd = new Uint8Array(22);
    var ev = new DataView(eocd.buffer);
    ev.setUint32(0, 0x06054b50, true);
    ev.setUint16(4, 0, true);
    ev.setUint16(6, 0, true);
    ev.setUint16(8, files.length, true);
    ev.setUint16(10, files.length, true);
    ev.setUint32(12, centralSize, true);
    ev.setUint32(16, offset, true);
    ev.setUint16(20, 0, true);

    return new Blob(localParts.concat(centralParts, [eocd]), { type: "application/zip" });
  }

  /* --------------------------- Shared Datasets ---------------------------- */

  function slowMovingDataset(applyLimit) {
    var a = cache.analytics || {};
    var inv = a.inventory_snapshot || {};
    var items = (inv.items || []).slice();
    var ranked = items.map(function (it) {
      return {
        product_id: it.product_id,
        sku: it.sku,
        name: it.name,
        category: it.category,
        image: it.image,
        period_qty_label: it.period_qty_label || "0",
        period_net_sales: Number(it.period_net_sales) || 0,
        on_hand_label: it.on_hand_label || "0",
        worst_stock_status: it.worst_stock_status || "ok",
        valuation: Number(it.valuation) || 0,
        last_sale_date: it.last_sale_date || null,
      };
    }).sort(function (x, y) {
      return x.period_net_sales - y.period_net_sales || y.valuation - x.valuation || x.name.localeCompare(y.name);
    });
    if (applyLimit) {
      return ranked.slice(0, Number(state.slowLimit) || 10);
    }
    return ranked;
  }

  function deadStockDataset() {
    var a = cache.analytics || {};
    var inv = a.inventory_snapshot || {};
    return (inv.items || [])
      .filter(function (it) {
        var hasPositiveStock = (it.variants || []).some(function (v) { return Number(v.stock) > 0; });
        return hasPositiveStock && (Number(it.period_net_sales) || 0) <= 0;
      })
      .sort(function (a, b) {
        return (Number(b.valuation) || 0) - (Number(a.valuation) || 0) || a.name.localeCompare(b.name);
      });
  }

  function filteredDailyRows() {
    var a = cache.analytics || {};
    var q = state.daily.search.trim().toLowerCase();
    var rows = (a.daily || []).filter(function (row) {
      if (!q) return true;
      var hay = (row.date + " " + Store.formatDate(row.date) + " " + (row.items_label || "")).toLowerCase();
      return hay.indexOf(q) !== -1;
    });
    var sort = state.daily.sort;
    return rows.slice().sort(function (x, y) {
      if (sort === "date_asc") return x.date.localeCompare(y.date);
      if (sort === "net_desc") return y.net_sales - x.net_sales;
      if (sort === "tx_desc") return y.transactions - x.transactions;
      return y.date.localeCompare(x.date);
    });
  }

  function filteredCancelledRows() {
    var a = cache.analytics || {};
    var q = state.cancelled.search.trim().toLowerCase();
    return (a.cancelled_transactions || []).filter(function (row) {
      if (state.cancelled.status && row.status !== state.cancelled.status) return false;
      if (state.cancelled.type && row.order_type !== state.cancelled.type) return false;
      if (!q) return true;
      return (row.invoice + " " + row.customer + " " + row.cashier + " " + row.date).toLowerCase().indexOf(q) !== -1;
    });
  }

  function filteredProductRows() {
    var a = cache.analytics || {};
    var q = state.products.search.trim().toLowerCase();
    var rows = (a.products || []).filter(function (row) {
      if (state.products.category && row.category !== state.products.category) return false;
      if (!q) return true;
      return (row.product_name + " " + row.category + " " + (row.unit_label || "")).toLowerCase().indexOf(q) !== -1;
    });
    var sort = state.products.sort;
    return rows.slice().sort(function (x, y) {
      if (sort === "profit_desc") return y.gross_profit - x.gross_profit;
      if (sort === "margin_asc") {
        var mx = x.gross_margin_pct === null ? 9999 : x.gross_margin_pct;
        var my = y.gross_margin_pct === null ? 9999 : y.gross_margin_pct;
        return mx - my;
      }
      if (sort === "orders_desc") return y.orders_count - x.orders_count;
      if (sort === "net_asc") return x.net_sales - y.net_sales;
      return y.net_sales - x.net_sales;
    });
  }

  function filteredInventoryRows() {
    var a = cache.analytics || {};
    var inv = a.inventory_snapshot || {};
    var q = state.inventory.search.trim().toLowerCase();
    var rows = (inv.items || []).filter(function (row) {
      if (state.inventory.category && row.category !== state.inventory.category) return false;
      if (state.inventory.stock && row.worst_stock_status !== state.inventory.stock) return false;
      if (state.inventory.expiry && row.expiry_key !== state.inventory.expiry) return false;
      if (!q) return true;
      return (row.name + " " + row.sku + " " + row.category).toLowerCase().indexOf(q) !== -1;
    });
    var sort = state.inventory.sort;
    return rows.slice().sort(function (x, y) {
      if (sort === "val_desc") return (Number(y.valuation) || 0) - (Number(x.valuation) || 0);
      if (sort === "exp_asc") {
        var dx = x.expiration_date ? x.expiration_date : "9999-12-31";
        var dy = y.expiration_date ? y.expiration_date : "9999-12-31";
        return dx.localeCompare(dy) || x.name.localeCompare(y.name);
      }
      return x.name.localeCompare(y.name);
    });
  }

  function filteredCashierRows() {
    var a = cache.analytics || {};
    var q = state.cashiers.search.trim().toLowerCase();
    var rows = (a.cashiers || []).filter(function (row) {
      if (!q) return true;
      return (row.cashier_name + " " + row.staff_code).toLowerCase().indexOf(q) !== -1;
    });
    var sort = state.cashiers.sort;
    return rows.slice().sort(function (x, y) {
      if (sort === "tx_desc") return y.transactions - x.transactions;
      if (sort === "avg_desc") return y.average_sale - x.average_sale;
      return y.net_sales - x.net_sales;
    });
  }

  function filteredSackOpenEvents() {
    var a = cache.analytics || {};
    var so = a.sack_openings || {};
    return (so.events || []).filter(function (ev) {
      return !state.sackOpenMode || ev.mode === state.sackOpenMode;
    });
  }

  function filteredMovementRows() {
    var a = cache.analytics || {};
    var mv = a.movements || {};
    var q = state.movements.search.trim().toLowerCase();
    return (mv.rows || []).filter(function (row) {
      if (state.movements.type) {
        if (state.movements.type === "sack_opening") {
          if (!row.is_sack_opening) return false;
        } else if (row.transaction_type !== state.movements.type) {
          return false;
        }
      }
      if (!q) return true;
      return (row.product_name + " " + row.reference + " " + row.user + " " + row.remarks).toLowerCase().indexOf(q) !== -1;
    });
  }

  /* ---------------------------- Async Loading ----------------------------- */

  function loadData() {
    if (state.abortController) {
      state.abortController.abort();
    }
    var controller = typeof AbortController !== "undefined" ? new AbortController() : null;
    state.abortController = controller;
    var seq = ++state.requestSeq;

    if ($("reportLoading")) $("reportLoading").classList.remove("d-none");
    if ($("reportError")) $("reportError").classList.add("d-none");

    Store.getAnalyticsAsync(state.start, state.end, {
      compare: true,
      full: true,
      seasonalMonth: state.seasonalMonth,
      signal: controller ? controller.signal : undefined,
    }).then(function (res) {
      if (seq !== state.requestSeq || res.aborted) return;
      if ($("reportLoading")) $("reportLoading").classList.add("d-none");

      if (!res.ok || !res.analytics) {
        if ($("reportError") && $("reportErrorText")) {
          $("reportErrorText").textContent = res.message || "Could not load reporting data.";
          $("reportError").classList.remove("d-none");
        }
        return;
      }

      cache.analytics = res.analytics;
      cache.comparison = res.analytics.comparison || null;
      populateCategoryFilters();
      renderAll();
    });
  }

  function populateCategoryFilters() {
    var inv = (cache.analytics && cache.analytics.inventory_snapshot) || {};
    var catsMap = {};
    (inv.items || []).forEach(function (it) { if (it.category) catsMap[it.category] = true; });
    ((cache.analytics && cache.analytics.categories) || []).forEach(function (c) { if (c.category) catsMap[c.category] = true; });
    var cats = Object.keys(catsMap).sort();

    ["productPerfCategory", "invCategoryFilter"].forEach(function (id) {
      var sel = $(id);
      if (!sel) return;
      var current = sel.value;
      sel.innerHTML = '<option value="">All categories</option>' + cats.map(function (c) {
        return '<option value="' + UI.escape(c) + '">' + UI.escape(c) + "</option>";
      }).join("");
      if (current && catsMap[current]) sel.value = current;
    });
  }

  /* --------------------------- Render Functions --------------------------- */

  function renderSeasonalInsights(data) {
    var list = $("seasonalProductList");
    if (!list) return;

    var meta = $("seasonalProductMeta");
    var note = $("seasonalProductNote");
    var targetMonth = data && data.target_month ? data.target_month : "this month";
    var targetPeriod = targetMonth + (data && data.target_year ? " " + data.target_year : "");
    if (meta) {
      meta.textContent = data && data.data_through
        ? "Recommended for " + targetPeriod + " · completed sales through " + Store.formatDate(data.data_through)
        : "Seasonal product recommendations for " + targetPeriod;
    }
    if (note) {
      note.textContent =
        "Products are ranked within each unit by their average completed sales in this month across prior years. " +
        "Only products with at least two matching seasons are shown, so one-off sales do not drive recommendations. " +
        "Units stay separate; estimates are for planning only.";
    }

    var items = data && Array.isArray(data.items) ? data.items : [];
    if (!items.length) {
      list.innerHTML =
        '<div class="seasonal-product-empty">There is not enough repeat sales history for this month yet. ' +
        "Recommendations appear after a product has sales in at least two matching seasons.</div>";
      return;
    }

    var groups = {};
    var groupOrder = [];
    items.forEach(function (item) {
      var unit = String(item.unit || "Units");
      var key = unit.toLowerCase();
      if (!groups[key]) {
        groups[key] = { unit: unit, items: [] };
        groupOrder.push(key);
      }
      groups[key].items.push(item);
    });

    list.innerHTML = groupOrder.map(function (key) {
      var group = groups[key];
      var rows = group.items.map(function (item) {
        var confidence = String(item.confidence || "low").toLowerCase();
        var confidenceLabel = confidence.charAt(0).toUpperCase() + confidence.slice(1) + " confidence";
        var confidenceVariant = confidence === "high" ? "success" : confidence === "medium" ? "info" : "warning";
        var unit = String(item.unit || "Units");
        var forecast = Number(item.forecast_quantity) || 0;
        if (unit === "sacks" && forecast === 1) unit = "sack";

        var seasonalPeriods = Number(item.seasonal_periods) || 0;
        var salesPeriods = Number(item.seasonal_sales_periods) || 0;
        var history =
          "Sold in " + num(salesPeriods) + " of " + num(seasonalPeriods) + " prior " + targetMonth +
          (seasonalPeriods === 1 ? "" : "s");

        return (
          '<article class="seasonal-product-row">' +
          '<div class="seasonal-product-details">' +
          '<div class="seasonal-product-name">' + UI.escape(item.product_name || "Unnamed product") + "</div>" +
          '<div class="seasonal-product-meta">' + UI.escape(item.category || "Uncategorised") + "</div>" +
          '<div class="seasonal-product-meta">' + UI.escape(history) + "</div>" +
          "</div>" +
          '<div class="seasonal-product-forecast">' +
          '<div class="seasonal-product-quantity">~' + UI.escape(qtyStr(forecast)) + " " + UI.escape(unit) + "</div>" +
          '<div class="seasonal-product-badges">' +
          UI.statusBadge(confidenceLabel, confidenceVariant) +
          "</div>" +
          '<div class="seasonal-product-comparison">Seasonal sales average</div>' +
          "</div>" +
          "</article>"
        );
      }).join("");

      return (
        '<section class="seasonal-product-unit-group">' +
        '<h3 class="seasonal-product-unit-title">Top ' + UI.escape(group.unit) + ' sellers</h3>' +
        '<div class="seasonal-product-list">' + rows + "</div>" +
        "</section>"
      );
    }).join("");
  }

  function renderOverview() {
    var a = cache.analytics || {};
    var s = a.summary || {};
    var prev = (cache.comparison && cache.comparison.summary) || {};
    var inv = a.inventory_snapshot || {};
    var g = growthInfo(s.net_sales, prev.net_sales);

    var expiryWatch = (inv.items || []).filter(function (it) {
      return it.expiry_key === "expired" || it.expiry_key === "soon";
    }).length;
    var restockCount = (inv.restock_suggestions || []).length;

    var profitSub = s.cost_coverage_pct > 0
      ? "Margin " + marginText(s.gross_margin_pct) + " on " + s.cost_coverage_pct.toFixed(1) + "% covered"
      : "No product cost data recorded";

    $("overviewTiles").innerHTML =
      tileHTML("Gross sales", money(s.gross_sales), "Before discounts", false) +
      tileHTML("Discounts", money(s.total_discount), num(s.transactions) + " transactions", false) +
      tileHTML("Net sales", money(s.net_sales), g.text + " &middot; " + g.sub, true) +
      tileHTML("COGS (" + (s.profit_basis || "none") + ")", money(s.cogs_total), s.cost_coverage_pct.toFixed(1) + "% sales cost-covered", false) +
      tileHTML("Gross profit", s.cost_coverage_pct > 0 ? money(s.gross_profit) : "\u2014", profitSub, s.cost_coverage_pct > 0) +
      tileHTML("Daily average", money(s.daily_average), num(s.calendar_days) + " calendar days", false) +
      tileHTML("Avg transaction", money(s.average_sale), num(s.order_lines) + " order lines", false) +
      tileHTML("Active products", num(inv.active_products_count || 0), "Unique catalog items", false) +
      tileHTML("Inventory value", money(inv.total_valuation || 0), num(inv.cost_verified_products || 0) + " cost-verified", false) +
      tileHTML("Restock needed", num(restockCount), "Variants near/below min", false) +
      tileHTML("Expiry watch", num(expiryWatch), "Expired or &le; 30 days", false) +
      tileHTML("Cancelled / void", num((a.cancelled_transactions || []).length), "Excluded from revenue", false);

    // Honest cost coverage disclosure
    var covEl = $("overviewCoverageText");
    if (covEl) {
      if (s.net_sales <= 0) {
        covEl.textContent = "No completed sales in the selected period to compute profitability coverage.";
      } else if (s.cost_coverage_pct >= 99.9 && s.exact_cost_net_sales >= s.net_sales - 0.05) {
        covEl.innerHTML = "<strong>Exact Cost Coverage (100%):</strong> All sold items carry captured point-in-time cost snapshots (COGS " + money(s.cogs_exact) + ").";
      } else {
        covEl.innerHTML =
          "<strong>Cost Coverage Disclosure (" + s.cost_coverage_pct.toFixed(1) + "% of Net Sales):</strong> " +
          "Verified point-in-time cost snapshots cover <strong>" + money(s.exact_cost_net_sales) + "</strong>; " +
          "estimated cost coverage is <strong>" + money(s.estimated_cost_net_sales) + "</strong>; " +
          "<strong>" + money(s.uncovered_net_sales) + "</strong> has no verified unit cost configured yet and is excluded from Gross Profit &amp; Margin to prevent false 100% margin inflation.";
      }
    }

    $("overviewGrowthBadge").textContent = g.text + " (" + g.sub + ")";
    $("overviewTrendSub").textContent = "Daily completed net sales \u00B7 " + rangeLabel();
    Charts.lineChart(
      $("overviewTrendChart"),
      (a.daily || []).map(function (r) {
        return { label: String(r.date).slice(5), fullLabel: Store.formatDate(r.date), value: r.net_sales };
      }),
      { currency: true, height: 245, emptyText: "No completed sales in this period" }
    );
    var trendRows = (a.daily || []).filter(function (row) {
      return row && row.date && isFinite(Number(row.net_sales));
    });
    var peakDay = null;
    trendRows.forEach(function (row) {
      if (!peakDay || Number(row.net_sales) > Number(peakDay.net_sales)) peakDay = row;
    });
    var trendInsight = $("overviewTrendInsight");
    if (trendInsight) {
      if (peakDay && Number(peakDay.net_sales) > 0) {
        var peakSales = Number(peakDay.net_sales);
        var averageDailySales = Number(s.daily_average) || 0;
        var averageComparison = averageDailySales > 0
          ? " That is " + (peakSales / averageDailySales).toFixed(1) + "x the selected-period daily average of " + money(averageDailySales) + "."
          : "";
        trendInsight.innerHTML =
          '<div class="insight-item"><i class="bi bi-lightbulb" aria-hidden="true"></i><span><strong>Trend insight:</strong> Sales peaked on ' +
          UI.escape(Store.formatDate(peakDay.date)) +
          " at <strong>" +
          money(peakSales) +
          "</strong>." +
          averageComparison +
          " Review that day's orders to see which products drove the peak.</span></div>";
      } else {
        trendInsight.innerHTML =
          '<div class="insight-item"><i class="bi bi-lightbulb" aria-hidden="true"></i><span>No completed sales in this period, so there is no daily peak to highlight.</span></div>';
      }
    }

    // Profitability split chart (Covered Cost + Gross Profit + Uncovered)
    var profitSegs = [];
    if (s.cogs_exact > 0) {
      profitSegs.push({ label: "COGS (Exact snapshot)", value: s.cogs_exact, color: Charts.palette[3], display: money(s.cogs_exact) });
    }
    if (s.cogs_estimated > 0) {
      profitSegs.push({ label: "COGS (Estimated)", value: s.cogs_estimated, color: Charts.palette[4], display: money(s.cogs_estimated) });
    }
    if (s.gross_profit > 0) {
      profitSegs.push({ label: "Gross Profit (Covered)", value: s.gross_profit, color: Charts.palette[0], display: money(s.gross_profit) });
    }
    if (s.uncovered_net_sales > 0) {
      profitSegs.push({ label: "Uncovered Net Sales", value: s.uncovered_net_sales, color: "#8c9a92", display: money(s.uncovered_net_sales) });
    }
    Charts.donutChart($("overviewProfitChart"), profitSegs, {
      centerLabel: "Net Sales",
      centerValue: money(s.net_sales),
    });
    var profitLegend = $("overviewProfitLegend");
    var profitDetail = $("overviewProfitDetail");
    profitLegend.innerHTML = profitSegs.map(function (seg, index) {
      var pct = s.net_sales > 0 ? ((seg.value / s.net_sales) * 100).toFixed(1) + "%" : "0%";
      return (
        '<button type="button" class="chart-legend-row chart-legend-row--interactive" data-profit-segment="' +
        index +
        '" aria-pressed="false" aria-controls="overviewProfitDetail" aria-label="Show details for ' +
        UI.escape(seg.label) +
        '">' +
        '<span class="swatch" style="background:' +
        seg.color +
        '" aria-hidden="true"></span>' +
        '<span class="name">' +
        UI.escape(seg.label) +
        "</span>" +
        '<span class="value">' +
        UI.escape(seg.display + " (" + pct + ")") +
        "</span></button>"
      );
    }).join("");

    if (profitDetail) {
      profitDetail.textContent = profitSegs.length
        ? "Select a legend item to see its share of net sales."
        : "No profitability data is available for this period.";
    }

    Array.prototype.forEach.call(
      profitLegend.querySelectorAll("[data-profit-segment]"),
      function (button) {
        button.addEventListener("click", function () {
          var index = Number(button.getAttribute("data-profit-segment"));
          if (index < 0 || index >= profitSegs.length) return;

          var wasSelected = button.getAttribute("aria-pressed") === "true";
          var selectedIndex = wasSelected ? -1 : index;
          Array.prototype.forEach.call(
            profitLegend.querySelectorAll("[data-profit-segment]"),
            function (item, itemIndex) {
              var selected = itemIndex === selectedIndex;
              item.setAttribute("aria-pressed", String(selected));
            }
          );
          Array.prototype.forEach.call(
            $("overviewProfitChart").querySelectorAll(".donut-seg"),
            function (segment, segmentIndex) {
              segment.classList.toggle("is-selected", segmentIndex === selectedIndex);
              segment.classList.toggle("is-dimmed", selectedIndex >= 0 && segmentIndex !== selectedIndex);
            }
          );

          var centerLabel = $("overviewProfitChart").querySelector(".donut-center__label");
          var centerValue = $("overviewProfitChart").querySelector(".donut-center__value");
          if (selectedIndex < 0) {
            centerLabel.textContent = "Net Sales";
            centerValue.textContent = money(s.net_sales);
            if (profitDetail) profitDetail.textContent = "Select a legend item to see its share of net sales.";
            return;
          }

          var selectedSegment = profitSegs[selectedIndex];
          var share = s.net_sales > 0 ? ((selectedSegment.value / s.net_sales) * 100).toFixed(1) : "0.0";
          centerLabel.textContent = selectedSegment.label;
          centerValue.textContent = money(selectedSegment.value);
          if (profitDetail) {
            profitDetail.textContent =
              selectedSegment.label +
              ": " +
              money(selectedSegment.value) +
              " (" +
              share +
              "% of net sales).";
          }
        });
      }
    );

    // Concise dynamic insights
    var topProd = (a.products || [])[0] || null;
    var topCat = (a.categories || [])[0] || null;
    var topPay = (a.payments || [])[0] || null;
    var topCashier = (a.cashiers || [])[0] || null;
    var mix = a.unit_mix || {};
    var insights = [
      topProd
        ? "Top revenue product: <strong>" + UI.escape(topProd.product_name) + "</strong> generated <strong>" + money(topProd.net_sales) + "</strong> across " + UI.escape(topProd.unit_label) + "."
        : "No completed product sales in this period.",
      topCat
        ? "Leading category: <strong>" + UI.escape(topCat.category) + "</strong> contributed <strong>" + topCat.share_pct.toFixed(1) + "%</strong> (" + money(topCat.net_sales) + ")."
        : "No category sales in this period.",
      topPay
        ? "Primary payment method: <strong>" + UI.escape(topPay.method) + "</strong> (" + topPay.share_pct.toFixed(1) + "% of net revenue, " + num(topPay.transactions) + " transactions)."
        : "No payment transactions in this period.",
      mix.sacks && mix.retail_kg
        ? "Selling mix: Whole sacks contributed <strong>" + money(mix.sacks.net_sales) + "</strong> (" + qtyStr(mix.sacks.quantity) + " sacks, " + mix.sacks.share_pct.toFixed(1) + "%), while retail kg generated <strong>" + money(mix.retail_kg.net_sales) + "</strong> (" + qtyStr(mix.retail_kg.quantity) + " kg, " + mix.retail_kg.share_pct.toFixed(1) + "%)."
        : "Unit mix will populate once sack and retail kg sales are recorded.",
      topCashier
        ? "Top cashier by revenue: <strong>" + UI.escape(topCashier.cashier_name) + "</strong> (" + money(topCashier.net_sales) + " across " + num(topCashier.transactions) + " sales)."
        : "No cashier activity in this period.",
      expiryWatch || restockCount
        ? "Inventory action required: <strong>" + num(restockCount) + " variant(s)</strong> need replenishment and <strong>" + num(expiryWatch) + " product(s)</strong> are expired or expire within 30 days."
        : "All active products are healthy on stock and expiry.",
    ];
    $("overviewInsights").innerHTML = insights.map(function (t) {
      return '<div class="insight-item"><i class="bi bi-lightbulb" aria-hidden="true"></i><span>' + t + "</span></div>";
    }).join("");
  }

  function renderSalesTab() {
    var a = cache.analytics || {};
    var paySegs = (a.payments || []).map(function (p, i) {
      return {
        label: p.method,
        value: p.net_sales,
        color: Charts.palette[i % Charts.palette.length],
        display: money(p.net_sales) + " (" + p.share_pct.toFixed(1) + "% · " + num(p.transactions) + " txns)",
      };
    });
    var payTotal = paySegs.reduce(function (sum, row) { return sum + row.value; }, 0);
    Charts.donutChart($("salesPaymentChart"), paySegs, { centerLabel: "Collected", centerValue: money(payTotal) });
    $("salesPaymentLegend").innerHTML = paySegs.length ? Charts.legendHTML(paySegs) : '<div class="cell-sub">No payments in this period.</div>';

    // Daily sales ledger
    var dRows = filteredDailyRows();
    $("dailyMatchCount").textContent = num(dRows.length) + (dRows.length === 1 ? " day" : " days");
    var dPage = paginate(dRows, state.daily.page, "dailyPagination", function (p) {
      state.daily.page = p;
      renderSalesTab();
    });
    state.daily.page = dPage.page;
    $("dailyTableBody").innerHTML = dPage.rows.length
      ? dPage.rows.map(function (r) {
          return (
            "<tr><td class=\"text-nowrap\">" + UI.escape(Store.formatDate(r.date)) + "</td>" +
            '<td class="text-end text-tabular">' + num(r.transactions) + "</td>" +
            '<td class="text-end text-tabular">' + num(r.order_lines) + "</td>" +
            '<td><span class="cell-sub">' + UI.escape(r.items_label || "0") + "</span></td>" +
            '<td class="text-end text-tabular">' + money(r.gross_sales) + "</td>" +
            '<td class="text-end text-tabular">' + money(r.discounts) + "</td>" +
            '<td class="text-end text-tabular"><strong>' + money(r.net_sales) + "</strong></td></tr>"
          );
        }).join("")
      : UI.emptyRow(7, "bi-calendar3", "No sales days found", "Try widening the date range or clearing filters.");

    // Cancelled / void / refunded
    var cRows = filteredCancelledRows();
    $("cancelledMatchCount").textContent = num(cRows.length) + (cRows.length === 1 ? " record" : " records");
    var cPage = paginate(cRows, state.cancelled.page, "cancelledPagination", function (p) {
      state.cancelled.page = p;
      renderSalesTab();
    });
    state.cancelled.page = cPage.page;
    $("cancelledTableBody").innerHTML = cPage.rows.length
      ? cPage.rows.map(function (t) {
          return (
            "<tr><td><code>" + UI.escape(t.invoice) + "</code></td>" +
            '<td class="text-nowrap">' + UI.escape(Store.formatDate(t.date)) + "</td>" +
            "<td>" + UI.escape(t.customer) + "</td>" +
            "<td>" + UI.escape(t.cashier) + "</td>" +
            "<td>" + UI.escape(t.order_type) + "</td>" +
            "<td>" + UI.statusBadge(t.status, t.status === "Refunded" ? "warning" : "danger") + "</td>" +
            '<td class="text-end text-tabular">' + money(t.total) + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(7, "bi-check-circle", "No cancelled, voided, or refunded orders", "No excluded orders match the current filters.");
  }

  function renderProductsTab() {
    var a = cache.analytics || {};
    renderSeasonalInsights(a.seasonal_insights);
    var cats = a.categories || [];
    var catSegs = cats.map(function (c, i) {
      return {
        label: c.category,
        value: c.net_sales,
        color: Charts.palette[i % Charts.palette.length],
        display: money(c.net_sales) + " (" + c.share_pct.toFixed(1) + "%)",
      };
    });
    Charts.barChart(
      $("productCategoryChart"),
      catSegs.map(function (s) { return { label: s.label.slice(0, 12), value: s.value, color: s.color, title: s.label + ": " + s.display }; }),
      { currency: true, height: 230, emptyText: "No category sales in this period" }
    );
    $("productCategoryLegend").innerHTML = catSegs.length ? Charts.legendHTML(catSegs) : '<div class="cell-sub">No category sales recorded.</div>';

    var productRows = a.products || [];
    var topTen = productRows.slice(0, 8);
    Charts.barChart(
      $("productTopChart"),
      topTen.map(function (p, i) {
        return {
          label: p.product_name.slice(0, 14),
          value: p.net_sales,
          color: Charts.palette[i % Charts.palette.length],
          title: p.product_name + ": " + money(p.net_sales) + " (" + p.unit_label + ")",
        };
      }),
      { currency: true, height: 260, emptyText: "No completed product sales in this period" }
    );
    var productTopInsight = $("productTopInsight");
    if (productTopInsight) {
      var leader = productRows[0];
      var leaderSales = leader ? Number(leader.net_sales) || 0 : 0;
      var runnerUp = productRows[1];
      var runnerSales = runnerUp ? Number(runnerUp.net_sales) || 0 : 0;
      if (leader && leaderSales > 0) {
        var leadComparison = runnerSales > 0
          ? " It led " +
            UI.escape(runnerUp.product_name) +
            " by " +
            money(leaderSales - runnerSales) +
            " (" +
            (((leaderSales - runnerSales) / runnerSales) * 100).toFixed(1) +
            "%)."
          : "";
        productTopInsight.innerHTML =
          '<div class="insight-item"><i class="bi bi-lightbulb" aria-hidden="true"></i><span><strong>Product insight:</strong> ' +
          UI.escape(leader.product_name) +
          " led with <strong>" +
          money(leaderSales) +
          "</strong> in net sales." +
          leadComparison +
          " Use this ranking to guide merchandising and restock planning.</span></div>";
      } else {
        productTopInsight.innerHTML =
          '<div class="insight-item"><i class="bi bi-lightbulb" aria-hidden="true"></i><span>No completed product sales in this period, so there is no top product to highlight.</span></div>';
      }
    }

    $("categoryProfitBody").innerHTML = cats.length
      ? cats.map(function (c) {
          return (
            "<tr><td><strong>" + UI.escape(c.category) + "</strong></td>" +
            '<td><span class="cell-sub">' + UI.escape(c.items_label) + "</span></td>" +
            '<td class="text-end text-tabular">' + money(c.gross_sales) + "</td>" +
            '<td class="text-end text-tabular">' + money(c.discounts) + "</td>" +
            '<td class="text-end text-tabular"><strong>' + money(c.net_sales) + "</strong></td>" +
            '<td class="text-end text-tabular">' + (c.cost_coverage_pct > 0 ? money(c.cogs_total) : "\u2014") + "</td>" +
            '<td class="text-end text-tabular">' + (c.cost_coverage_pct > 0 ? money(c.gross_profit) : "\u2014") + "</td>" +
            '<td class="text-end text-tabular">' + marginText(c.gross_margin_pct) + "</td>" +
            '<td class="text-end text-tabular">' + c.cost_coverage_pct.toFixed(1) + "%</td></tr>"
          );
        }).join("")
      : UI.emptyRow(9, "bi-diagram-3", "No category sales", "Try widening the date range.");

    var pRows = filteredProductRows();
    $("productMatchCount").textContent = num(pRows.length) + (pRows.length === 1 ? " product" : " products");
    var pPage = paginate(pRows, state.products.page, "productPerfPagination", function (pg) {
      state.products.page = pg;
      renderProductsTab();
    });
    state.products.page = pPage.page;

    $("productPerfBody").innerHTML = pPage.rows.length
      ? pPage.rows.map(function (p) {
          var img = Store.productImage({ image: p.image });
          var hasCost = p.cost_basis !== "unavailable";
          return (
            '<tr><td><span class="badge-soft">#' + p.rank + "</span></td>" +
            '<td><div class="product-cell"><img class="product-thumb" src="' + UI.escape(img) + '" alt="" width="34" height="34"><div><span class="cell-strong">' + UI.escape(p.product_name) + "</span></div></div></td>" +
            "<td>" + UI.escape(p.category) + "</td>" +
            '<td><span class="cell-sub">' + UI.escape(p.unit_label) + "</span></td>" +
            '<td class="text-end text-tabular">' + num(p.orders_count) + "</td>" +
            '<td class="text-end text-tabular"><strong>' + money(p.net_sales) + "</strong></td>" +
            '<td class="text-end text-tabular">' + (hasCost ? money(p.cogs_total) : "\u2014") + "</td>" +
            '<td class="text-end text-tabular">' + (hasCost ? money(p.gross_profit) : "\u2014") + "</td>" +
            '<td class="text-end text-tabular">' + marginText(p.gross_margin_pct) + "</td>" +
            "<td>" + basisBadge(p.cost_basis) + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(10, "bi-trophy", "No matching products", "Adjust search or category filter.");

    var slowRows = slowMovingDataset(true);
    $("slowMovingBody").innerHTML = slowRows.length
      ? slowRows.map(function (r) {
          var statusMap = { out: ["Out of Stock", "danger"], low: ["Low Stock", "warning"], ok: ["In Stock", "success"] };
          var st = statusMap[r.worst_stock_status] || statusMap.ok;
          var img = Store.productImage({ image: r.image });
          return (
            '<tr><td><div class="product-cell"><img class="product-thumb" src="' + UI.escape(img) + '" alt="" width="34" height="34"><div><span class="cell-strong">' + UI.escape(r.name) + '</span><span class="cell-sub">' + UI.escape(r.sku) + "</span></div></div></td>" +
            "<td>" + UI.escape(r.category) + "</td>" +
            '<td><span class="cell-sub">' + UI.escape(r.period_qty_label) + "</span></td>" +
            '<td class="text-end text-tabular">' + money(r.period_net_sales) + "</td>" +
            '<td><span class="cell-sub">' + UI.escape(r.on_hand_label) + "</span></td>" +
            "<td>" + UI.statusBadge(st[0], st[1]) + "</td>" +
            '<td class="text-nowrap">' + (r.last_sale_date ? UI.escape(Store.formatDate(r.last_sale_date)) : '<span class="cell-sub">Never</span>') + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(7, "bi-hourglass-split", "No active products", "Active catalog items appear here.");
  }

  function renderInventoryTab() {
    var a = cache.analytics || {};
    var inv = a.inventory_snapshot || {};
    var catVals = inv.category_valuation || [];

    var valSegs = catVals.map(function (c, i) {
      return {
        label: c.category,
        value: c.valuation,
        color: Charts.palette[i % Charts.palette.length],
        display: money(c.valuation) + " (" + c.share_pct.toFixed(1) + "%)",
      };
    });
    var categoryFilter = $("invCategoryFilter");
    var selectCategory = function (category) {
      var nextCategory = state.inventory.category === category ? "" : category;
      state.inventory.category = nextCategory;
      state.inventory.page = 1;
      if (categoryFilter) categoryFilter.value = nextCategory;
      renderInventoryTab();
    };

    Charts.donutChart($("invCatValChart"), valSegs, {
      centerLabel: "Total Value",
      centerValue: money(inv.total_valuation || 0),
      ariaLabel: "Inventory valuation by category",
      onSegmentClick: function (segment) {
        selectCategory(segment.label);
      },
    });

    var legend = $("invCatValLegend");
    var detail = $("invCatValDetail");
    legend.innerHTML = valSegs.length
      ? valSegs.map(function (seg, index) {
          var selected = state.inventory.category === seg.label;
          return (
            '<button type="button" class="chart-legend-row chart-legend-row--interactive" data-inventory-category="' +
            index +
            '" aria-pressed="' + String(selected) + '" aria-controls="invReportBody" aria-label="Filter inventory by ' +
            UI.escape(seg.label) +
            '">' +
            '<span class="swatch" style="background:' + seg.color + '" aria-hidden="true"></span>' +
            '<span class="name">' + UI.escape(seg.label) + "</span>" +
            '<span class="value">' + UI.escape(seg.display) + "</span></button>"
          );
        }).join("")
      : '<div class="cell-sub">No verified valuation yet.</div>';

    Array.prototype.forEach.call(
      legend.querySelectorAll("[data-inventory-category]"),
      function (button) {
        button.addEventListener("click", function () {
          var index = Number(button.getAttribute("data-inventory-category"));
          if (index >= 0 && valSegs[index]) selectCategory(valSegs[index].label);
        });
      }
    );

    var chart = $("invCatValChart");
    var selectedCategory = catVals.find(function (c) {
      return c.category === state.inventory.category;
    });
    Array.prototype.forEach.call(
      chart.querySelectorAll(".donut-seg"),
      function (segment, segmentIndex) {
        var selected = !!selectedCategory && valSegs[segmentIndex] && valSegs[segmentIndex].label === selectedCategory.category;
        segment.classList.toggle("is-selected", selected);
        segment.classList.toggle("is-dimmed", !!selectedCategory && !selected);
      }
    );

    var centerLabel = chart.querySelector(".donut-center__label");
    var centerValue = chart.querySelector(".donut-center__value");
    if (selectedCategory) {
      centerLabel.textContent = selectedCategory.category;
      centerValue.textContent = money(selectedCategory.valuation);
      if (detail) {
        detail.textContent =
          selectedCategory.category +
          ": " +
          money(selectedCategory.valuation) +
          " (" +
          selectedCategory.share_pct.toFixed(1) +
          "% of inventory value). Showing " +
          num(selectedCategory.product_count) +
          " products.";
      }
    } else {
      centerLabel.textContent = "Total Value";
      centerValue.textContent = money(inv.total_valuation || 0);
      if (detail) detail.textContent = "Select a category to filter the inventory below.";
    }

    $("catValuationBody").innerHTML = catVals.length
      ? catVals.map(function (c) {
          return (
            "<tr><td><strong>" + UI.escape(c.category) + "</strong></td>" +
            '<td class="text-end text-tabular">' + num(c.product_count) + "</td>" +
            '<td><span class="cell-sub">' + UI.escape(c.on_hand_label) + "</span></td>" +
            '<td class="text-end text-tabular"><strong>' + money(c.valuation) + "</strong></td>" +
            '<td class="text-end text-tabular">' + c.share_pct.toFixed(1) + "%</td>" +
            '<td class="text-end text-tabular">' + num(c.low_stock_count) + " low / " + num(c.out_of_stock_count) + " out</td></tr>"
          );
        }).join("")
      : UI.emptyRow(6, "bi-layers", "No categories", "Active inventory categories appear here.");

    var invRows = filteredInventoryRows();
    $("invMatchCount").textContent = num(invRows.length) + (invRows.length === 1 ? " product" : " products");
    var iPage = paginate(invRows, state.inventory.page, "invPagination", function (pg) {
      state.inventory.page = pg;
      renderInventoryTab();
    });
    state.inventory.page = iPage.page;

    var statusBadges = { out: ["Out of Stock", "danger"], low: ["Low Stock", "warning"], ok: ["In Stock", "success"] };
    var expBadges = { expired: "danger", soon: "warning", ok: "success", none: "neutral" };

    $("invReportBody").innerHTML = iPage.rows.length
      ? iPage.rows.map(function (p) {
          var st = statusBadges[p.worst_stock_status] || statusBadges.ok;
          var variantChips = (p.variants || []).map(function (v) {
            return qtyStr(v.stock) + " " + v.unit;
          }).join(" \u00B7 ");
          var mfgHtml = p.manufactured_date
            ? '<span class="cell-sub d-block">Manufactured ' + UI.escape(Store.formatDate(p.manufactured_date)) + "</span>"
            : '<span class="cell-sub d-block">No manufacture date</span>';
          var expHtml = p.expiration_date
            ? UI.statusBadge(p.expiry_label, expBadges[p.expiry_key] || "neutral") +
              '<span class="cell-sub mt-1 d-block">' + UI.escape(Store.formatDate(p.expiration_date)) + "</span>"
            : '<span class="cell-sub">No expiry</span>';
          var valHtml = p.cost_verified
            ? "<strong>" + money(p.valuation) + "</strong>"
            : '<span class="cell-sub">No cost set</span>';
          return (
            '<tr><td><div class="product-cell"><img class="product-thumb" src="' + UI.escape(Store.productImage({ image: p.image })) + '" alt="" width="34" height="34"><div><span class="cell-strong">' + UI.escape(p.name) + '</span><span class="cell-sub">' + UI.escape(p.sku) + "</span></div></div></td>" +
            "<td>" + UI.escape(p.category) + "</td>" +
            "<td>" + UI.escape(variantChips) + "</td>" +
            "<td>" + UI.statusBadge(st[0], st[1]) + "</td>" +
            "<td>" + mfgHtml + expHtml + "</td>" +
            '<td class="text-end text-tabular">' + valHtml + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(6, "bi-boxes", "No matching products", "Try clearing the inventory filters.");

    var restockRows = (inv.restock_suggestions || []).slice(0, 50);
    $("restockBody").innerHTML = restockRows.length
      ? restockRows.map(function (r) {
          var badge = r.urgency === "Out of Stock" ? "danger" : (r.urgency === "Low Stock" ? "warning" : "info");
          return (
            '<tr><td><span class="cell-strong">' + UI.escape(r.name) + '</span><span class="cell-sub">' + UI.escape(r.sku) + "</span></td>" +
            "<td>" + UI.escape(r.unit) + "</td>" +
            '<td class="text-end text-tabular">' + qtyStr(r.stock) + "</td>" +
            '<td class="text-end text-tabular">' + qtyStr(r.minimum) + "</td>" +
            '<td class="text-end text-tabular"><strong>' + qtyStr(r.shortfall) + "</strong></td>" +
            "<td>" + UI.statusBadge(r.urgency, badge) + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(6, "bi-check-circle", "No replenishment alerts", "All variants are comfortably above minimum stock.");

    var deadRows = deadStockDataset().slice(0, 50);
    $("deadStockBody").innerHTML = deadRows.length
      ? deadRows.map(function (d) {
          return (
            '<tr><td><span class="cell-strong">' + UI.escape(d.name) + '</span><span class="cell-sub">' + UI.escape(d.sku + " · " + d.category) + "</span></td>" +
            '<td><span class="cell-sub">' + UI.escape(d.on_hand_label) + "</span></td>" +
            '<td class="text-end text-tabular">' + (d.cost_verified ? "<strong>" + money(d.valuation) + "</strong>" : '<span class="cell-sub">No cost</span>') + "</td>" +
            '<td class="text-nowrap">' + (d.last_sale_date ? UI.escape(Store.formatDate(d.last_sale_date)) : '<span class="cell-sub">Never sold</span>') + "</td>" +
            '<td class="text-end text-tabular">' + (d.days_since_last_sale !== null ? num(d.days_since_last_sale) + " d" : "\u2014") + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(5, "bi-check-circle", "No dead stock detected", "All stocked products had sales in this period.");

    // Expiry buckets (using product-level inventory_snapshot items)
    var items = inv.items || [];
    var expiredCount = items.filter(function (i) { return i.expiry_key === "expired"; }).length;
    var within7Count = items.filter(function (i) { return i.expiry_days !== null && i.expiry_days >= 0 && i.expiry_days <= 7; }).length;
    var within30Count = items.filter(function (i) { return i.expiry_days !== null && i.expiry_days >= 0 && i.expiry_days <= 30; }).length;
    var noExpCount = items.filter(function (i) { return i.expiry_key === "none"; }).length;
    $("expiryWatchSummary").textContent = num(expiredCount) + " expired · " + num(within30Count) + " expiring within 30 days";
    $("expiryBucketsGrid").innerHTML =
      tileHTML("Expired products", num(expiredCount), "Immediate pull required", false) +
      tileHTML("Expiring \u2264 7 days", num(within7Count), "Urgent markdown / priority", false) +
      tileHTML("Expiring \u2264 30 days", num(within30Count), "Total near-expiry watch", false) +
      tileHTML("No expiry date", num(noExpCount), "Non-dated / not set", false);

    var batches = inv.batches || [];
    $("expiryBatchBody").innerHTML = batches.length
      ? batches.slice(0, 50).map(function (b) {
          var badgeMap = { expired: ["Expired", "danger"], within_7d: [b.days_left + "d left", "danger"], within_30d: [b.days_left + "d left", "warning"], fresh: ["Fresh", "success"] };
          var st = badgeMap[b.state] || ["Dated", "neutral"];
          return (
            '<tr><td><span class="cell-strong">' + UI.escape(b.product_name) + '</span><span class="cell-sub">' + UI.escape(b.sku) + "</span></td>" +
            '<td class="text-nowrap">' + (b.manufactured_date ? UI.escape(Store.formatDate(b.manufactured_date)) : "\u2014") + "</td>" +
            '<td class="text-nowrap">' + UI.escape(Store.formatDate(b.expiration_date)) + "</td>" +
            "<td>" + UI.statusBadge(st[0], st[1]) + "</td>" +
            "<td><code>" + UI.escape(b.batch_no || b.reference || "\u2014") + "</code></td>" +
            '<td class="text-nowrap">' + (b.received_date ? UI.escape(Store.formatDate(b.received_date)) : "\u2014") + "</td>" +
            '<td class="text-end text-tabular">' + qtyStr(b.received_quantity) + "</td>" +
            "<td>" + UI.escape(b.supplier_name || "\u2014") + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(8, "bi-calendar2-week", "No dated batches", "Dated batch receipts appear here when delivered.");
  }

  function renderStaffTab() {
    var a = cache.analytics || {};
    var cRows = filteredCashierRows();
    $("cashierMatchCount").textContent = num(cRows.length) + (cRows.length === 1 ? " cashier" : " cashiers");
    var cPage = paginate(cRows, state.cashiers.page, "cashierPagination", function (pg) {
      state.cashiers.page = pg;
      renderStaffTab();
    });
    state.cashiers.page = cPage.page;

    $("cashierBody").innerHTML = cPage.rows.length
      ? cPage.rows.map(function (ch, idx) {
          var rank = (cPage.page - 1) * PAGE_SIZE + idx + 1;
          return (
            '<tr><td><span class="badge-soft">#' + rank + "</span></td>" +
            "<td><strong>" + UI.escape(ch.cashier_name) + "</strong></td>" +
            "<td><code>" + UI.escape(ch.staff_code) + "</code></td>" +
            '<td class="text-end text-tabular">' + num(ch.transactions) + "</td>" +
            '<td class="text-end text-tabular">' + num(ch.walkin_transactions) + "</td>" +
            '<td class="text-end text-tabular"><strong>' + money(ch.net_sales) + "</strong></td>" +
            '<td class="text-end text-tabular">' + money(ch.average_sale) + "</td>" +
            '<td class="text-end text-tabular">' + ch.share_pct.toFixed(1) + "%</td>" +
            '<td class="text-end text-tabular">' + (ch.covered_net_sales > 0 ? money(ch.gross_profit) + " (" + marginText(ch.gross_margin_pct) + ")" : "\u2014") + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(9, "bi-person-badge", "No cashier transactions", "Completed POS sales appear here.");

    // Whole-sack vs retail kg mix
    var mix = a.unit_mix || {};
    var mixSegs = [
      { label: "Whole Sacks", value: (mix.sacks && mix.sacks.net_sales) || 0, color: Charts.palette[0], display: money((mix.sacks && mix.sacks.net_sales) || 0) + " (" + qtyStr((mix.sacks && mix.sacks.quantity) || 0) + " sacks)" },
      { label: "Retail Kg", value: (mix.retail_kg && mix.retail_kg.net_sales) || 0, color: Charts.palette[1], display: money((mix.retail_kg && mix.retail_kg.net_sales) || 0) + " (" + qtyStr((mix.retail_kg && mix.retail_kg.quantity) || 0) + " kg)" },
      { label: "Other Units", value: (mix.other && mix.other.net_sales) || 0, color: Charts.palette[3], display: money((mix.other && mix.other.net_sales) || 0) },
    ].filter(function (seg) { return seg.value > 0; });
    var mixTotal = mixSegs.reduce(function (sum, seg) { return sum + seg.value; }, 0);
    Charts.donutChart($("unitMixDonut"), mixSegs, { centerLabel: "Net Revenue", centerValue: money(mixTotal) });
    $("unitMixLegend").innerHTML = mixSegs.length ? Charts.legendHTML(mixSegs) : '<div class="cell-sub">No unit mix sales recorded.</div>';

    $("unitMixCards").innerHTML =
      '<div class="detail-grid">' +
      '<div class="detail-item"><span class="detail-item__label">Whole Sacks Sold</span><span class="detail-item__value">' + qtyStr((mix.sacks && mix.sacks.quantity) || 0) + ' sacks &middot; ' + num((mix.sacks && mix.sacks.transactions) || 0) + ' txns</span></div>' +
      '<div class="detail-item"><span class="detail-item__label">Retail Kg Sold</span><span class="detail-item__value">' + qtyStr((mix.retail_kg && mix.retail_kg.quantity) || 0) + ' kg &middot; ' + num((mix.retail_kg && mix.retail_kg.transactions) || 0) + ' txns</span></div>' +
      "</div>";

    // Sack openings
    var so = a.sack_openings || {};
    var soSum = so.summary || {};
    $("sackOpenSub").textContent =
      num(soSum.events_count || 0) + " opening events (" + num(soSum.auto_opened_count || 0) + " auto, " +
      num(soSum.manual_opened_count || 0) + " manual) · " + qtyStr(soSum.total_sacks_opened || 0) +
      " sacks -> +" + qtyStr(soSum.total_kg_added || 0) + " kg retail";

    var evRows = filteredSackOpenEvents();
    $("sackOpenBody").innerHTML = evRows.length
      ? evRows.slice(0, 50).map(function (ev) {
          return (
            '<tr><td class="text-nowrap">' + UI.escape(Store.formatDateTime(ev.created_at || ev.date)) + "</td>" +
            "<td><code>" + UI.escape(ev.reference) + "</code></td>" +
            "<td><strong>" + UI.escape(ev.product_name) + "</strong></td>" +
            '<td class="text-end text-tabular">' + qtyStr(ev.sacks_opened) + " " + UI.escape(ev.sack_unit) + "</td>" +
            '<td class="text-end text-tabular">' + (ev.kg_added !== null ? "+" + qtyStr(ev.kg_added) + " " + UI.escape(ev.kg_unit) : "\u2014") + "</td>" +
            "<td>" + UI.statusBadge(ev.mode, ev.mode === "Auto-opened" ? "info" : "neutral") + "</td>" +
            "<td>" + UI.escape(ev.user) + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(7, "bi-box-arrow-in-down", "No sack-opening events", "Verified OS- sack conversions in this period appear here.");
  }

  function renderMovementsTab() {
    var a = cache.analytics || {};
    var mv = a.movements || {};
    var ms = mv.summary || {};
    var soSum = (a.sack_openings && a.sack_openings.summary) || {};

    $("movementSummaryTiles").innerHTML =
      tileHTML("Total movements", num(ms.total || 0), "In selected range", true) +
      tileHTML("Stock In", num(ms.stock_in || 0), "Deliveries & receipts", false) +
      tileHTML("Sales out", num(ms.sale || 0), "Completed checkouts", false) +
      tileHTML("Stock Out / Usage", num(ms.stock_out || 0), num(soSum.events_count || 0) + " OS- sack openings", false) +
      tileHTML("Adjustments", num(ms.adjustment || 0), "Restocks & corrections", false) +
      tileHTML("Damaged / Expired", num((ms.damaged || 0) + (ms.expired || 0)), num(ms.damaged || 0) + " dmg / " + num(ms.expired || 0) + " exp", false);

    var mRows = filteredMovementRows();
    $("movementMatchCount").textContent = num(mRows.length) + (mRows.length === 1 ? " movement" : " movements");
    var mPage = paginate(mRows, state.movements.page, "movementPagination", function (pg) {
      state.movements.page = pg;
      renderMovementsTab();
    });
    state.movements.page = mPage.page;

    $("movementTableBody").innerHTML = mPage.rows.length
      ? mPage.rows.map(function (r) {
          var badgeTone = r.direction === "in" ? "success" : (r.transaction_type === "damaged" || r.transaction_type === "expired" ? "danger" : "neutral");
          return (
            '<tr><td class="text-nowrap">' + UI.escape(Store.formatDate(r.date)) + "</td>" +
            "<td><strong>" + UI.escape(r.product_name) + "</strong></td>" +
            "<td>" + UI.statusBadge(r.reason, badgeTone) + "</td>" +
            '<td class="text-end text-tabular">' + (r.direction === "in" ? "+" : "\u2212") + qtyStr(r.quantity) + " " + UI.escape(r.unit) + "</td>" +
            '<td class="text-end text-tabular">' + qtyStr(r.before) + "</td>" +
            '<td class="text-end text-tabular">' + qtyStr(r.after) + "</td>" +
            "<td><code>" + UI.escape(r.reference || "\u2014") + "</code></td>" +
            "<td>" + UI.escape(r.user) + "</td></tr>"
          );
        }).join("")
      : UI.emptyRow(8, "bi-journal-text", "No movements match filters", "Adjust search or movement type filter.");
  }

  function renderAll() {
    if (!cache.analytics) return;
    $("reportRangeLabel").textContent = rangeLabel();
    if ($("reportPrintMeta")) {
      $("reportPrintMeta").textContent = "Reporting period: " + Store.formatDateRange(state.start, state.end);
    }

    var preset = exactPresetDays();
    Array.prototype.forEach.call(document.querySelectorAll(".report-range [data-days]"), function (button) {
      button.classList.toggle("active", preset > 0 && Number(button.getAttribute("data-days")) === preset);
    });

    renderOverview();
    renderSalesTab();
    renderProductsTab();
    renderInventoryTab();
    renderStaffTab();
    renderMovementsTab();
  }

  /* ------------------------------ Exports --------------------------------- */

  function buildExportDatasets() {
    var a = cache.analytics || {};
    var s = a.summary || {};
    var inv = a.inventory_snapshot || {};
    var mix = a.unit_mix || {};
    var suffix = state.start + "-to-" + state.end;

    return {
      summary: {
        name: "01-financial-summary-" + suffix + ".csv",
        headers: ["Metric", "Value", "Notes"],
        rows: [
          ["Reporting Period", Store.formatDateRange(state.start, state.end), s.calendar_days + " calendar days"],
          ["Gross Sales", fixed(s.gross_sales), "Before discounts"],
          ["Total Discounts", fixed(s.total_discount), s.transactions + " completed transactions"],
          ["Net Sales", fixed(s.net_sales), "Reconciled completed revenue"],
          ["Daily Average", fixed(s.daily_average), "Net sales / total calendar days"],
          ["Average Transaction", fixed(s.average_sale), s.order_lines + " order lines"],
          ["COGS (Exact Snapshots)", fixed(s.cogs_exact), "Covered revenue: " + fixed(s.exact_cost_net_sales)],
          ["COGS (Estimated)", fixed(s.cogs_estimated), "Covered revenue: " + fixed(s.estimated_cost_net_sales)],
          ["COGS (Total Known)", fixed(s.cogs_total), "Uncovered sales: " + fixed(s.uncovered_net_sales)],
          ["Cost Coverage %", (s.cost_coverage_pct || 0).toFixed(1) + "%", "Basis: " + (s.profit_basis || "unavailable")],
          ["Gross Profit (Covered)", fixed(s.gross_profit), "Computed only on covered net sales"],
          ["Gross Margin % (Covered)", marginText(s.gross_margin_pct), "Gross profit / covered net sales"],
        ],
      },
      daily: {
        name: "02-daily-sales-" + suffix + ".csv",
        headers: ["Date", "Transactions", "Order Lines", "Sold Quantities (by Unit)", "Gross Sales", "Discounts", "Net Sales", "COGS", "Gross Profit"],
        rows: filteredDailyRows().map(function (r) {
          return [r.date, r.transactions, r.order_lines, r.items_label || "0", fixed(r.gross_sales), fixed(r.discounts), fixed(r.net_sales), fixed(r.cogs), fixed(r.gross_profit)];
        }),
      },
      profitability: {
        name: "03-profitability-by-category-" + suffix + ".csv",
        headers: ["Category", "Order Lines", "Sold Units", "Gross Sales", "Discounts", "Net Sales", "COGS Exact", "COGS Estimated", "COGS Total", "Gross Profit", "Margin %", "Cost Coverage %"],
        rows: (a.categories || []).map(function (c) {
          return [c.category, c.order_lines, c.items_label, fixed(c.gross_sales), fixed(c.discounts), fixed(c.net_sales), fixed(c.cogs_exact), fixed(c.cogs_estimated), fixed(c.cogs_total), fixed(c.gross_profit), marginText(c.gross_margin_pct), c.cost_coverage_pct.toFixed(1) + "%"];
        }),
      },
      categories: {
        name: "04-category-sales-" + suffix + ".csv",
        headers: ["Category", "Net Sales", "Share %", "Units Sold"],
        rows: (a.categories || []).map(function (c) { return [c.category, fixed(c.net_sales), c.share_pct.toFixed(1) + "%", c.items_label]; }),
      },
      payments: {
        name: "05-payment-breakdown-" + suffix + ".csv",
        headers: ["Payment Method", "Transactions", "Net Sales", "Share %"],
        rows: (a.payments || []).map(function (p) { return [p.method, p.transactions, fixed(p.net_sales), p.share_pct.toFixed(1) + "%"]; }),
      },
      products: {
        name: "06-product-performance-" + suffix + ".csv",
        headers: ["Rank", "Product", "Category", "Sold Quantities", "Transactions", "Gross Sales", "Discounts", "Net Sales", "COGS", "Gross Profit", "Margin %", "Cost Basis"],
        rows: filteredProductRows().map(function (p) {
          return [p.rank, p.product_name, p.category, p.unit_label, p.orders_count, fixed(p.gross_sales), fixed(p.discounts), fixed(p.net_sales), fixed(p.cogs_total), fixed(p.gross_profit), marginText(p.gross_margin_pct), p.cost_basis];
        }),
      },
      slow: {
        name: "07-slow-moving-products-" + suffix + ".csv",
        headers: ["Product", "SKU", "Category", "Sold in Range", "Net Sales", "On Hand", "Stock Status", "Last Sold"],
        rows: slowMovingDataset(true).map(function (r) {
          return [r.name, r.sku, r.category, r.period_qty_label, fixed(r.period_net_sales), r.on_hand_label, r.worst_stock_status, r.last_sale_date || "Never"];
        }),
      },
      inventory: {
        name: "08-inventory-valuation-" + Store.todayISO() + ".csv",
        headers: ["Product", "SKU", "Category", "On Hand (by Variant)", "Stock Status", "Manufacture Date", "Expiry Date", "Expiry Status", "Valuation (At Cost)", "Cost Verified"],
        rows: filteredInventoryRows().map(function (it) {
          return [it.name, it.sku, it.category, it.on_hand_label, it.worst_stock_status, it.manufactured_date || "", it.expiration_date || "None", it.expiry_label, fixed(it.valuation), it.cost_verified ? "Yes" : "No"];
        }),
      },
      expiry: {
        name: "09-expiry-and-batches-" + Store.todayISO() + ".csv",
        headers: ["Product", "SKU", "Category", "Manufacture Date", "Expiry Date", "Status", "Days Left", "Lot / Reference", "Received Date", "Lot Qty Received", "Supplier"],
        rows: (inv.batches || []).map(function (b) {
          return [b.product_name, b.sku, b.category, b.manufactured_date || "", b.expiration_date, b.state, b.days_left, b.batch_no || b.reference, b.received_date || "", b.received_quantity, b.supplier_name];
        }),
      },
      movements: {
        name: "10-stock-movements-" + suffix + ".csv",
        headers: ["Date", "Product", "Type", "Direction", "Quantity", "Unit", "Before", "After", "Reference", "User", "Remarks"],
        rows: filteredMovementRows().map(function (m) {
          return [m.date, m.product_name, m.reason, m.direction, m.quantity, m.unit, m.before, m.after, m.reference, m.user, m.remarks];
        }),
      },
      cancelled: {
        name: "11-cancelled-void-refunded-" + suffix + ".csv",
        headers: ["Order #", "Date", "Customer", "Cashier", "Channel", "Status", "Total"],
        rows: filteredCancelledRows().map(function (t) {
          return [t.invoice, t.date, t.customer, t.cashier, t.order_type, t.status, fixed(t.total)];
        }),
      },
      cashiers: {
        name: "12-cashier-performance-" + suffix + ".csv",
        headers: ["Cashier", "Staff Code", "Transactions", "Walk-in transactions", "Gross Sales", "Discounts", "Net Sales", "Avg Sale", "Share %", "Covered Gross Profit", "Covered Margin %"],
        rows: filteredCashierRows().map(function (ch) {
          return [ch.cashier_name, ch.staff_code, ch.transactions, ch.walkin_transactions, fixed(ch.gross_sales), fixed(ch.discounts), fixed(ch.net_sales), fixed(ch.average_sale), ch.share_pct.toFixed(1) + "%", fixed(ch.gross_profit), marginText(ch.gross_margin_pct)];
        }),
      },
      unit_mix: {
        name: "14-sack-vs-retail-kg-" + suffix + ".csv",
        headers: ["Selling Mode", "Quantity", "Transactions", "Order Lines", "Net Sales", "Share %"],
        rows: [
          ["Whole Sacks", qtyStr((mix.sacks && mix.sacks.quantity) || 0) + " sacks", (mix.sacks && mix.sacks.transactions) || 0, (mix.sacks && mix.sacks.lines) || 0, fixed((mix.sacks && mix.sacks.net_sales) || 0), ((mix.sacks && mix.sacks.share_pct) || 0).toFixed(1) + "%"],
          ["Retail Kilograms", qtyStr((mix.retail_kg && mix.retail_kg.quantity) || 0) + " kg", (mix.retail_kg && mix.retail_kg.transactions) || 0, (mix.retail_kg && mix.retail_kg.lines) || 0, fixed((mix.retail_kg && mix.retail_kg.net_sales) || 0), ((mix.retail_kg && mix.retail_kg.share_pct) || 0).toFixed(1) + "%"],
          ["Other Units", (mix.other && mix.other.unit_label) || "0", (mix.other && mix.other.transactions) || 0, (mix.other && mix.other.lines) || 0, fixed((mix.other && mix.other.net_sales) || 0), ((mix.other && mix.other.share_pct) || 0).toFixed(1) + "%"],
        ],
      },
      sack_openings: {
        name: "14b-sack-opening-events-" + suffix + ".csv",
        headers: ["Timestamp", "Reference", "Product", "Sacks Opened", "Sack Unit", "Kg Added", "Kg Unit", "Mode", "Recorded By", "Remarks"],
        rows: filteredSackOpenEvents().map(function (ev) {
          return [ev.created_at || ev.date, ev.reference, ev.product_name, ev.sacks_opened, ev.sack_unit, ev.kg_added !== null ? ev.kg_added : "", ev.kg_unit, ev.mode, ev.user, ev.remarks];
        }),
      },
      restock: {
        name: "15-restock-suggestions-" + Store.todayISO() + ".csv",
        headers: ["Product", "SKU", "Category", "Unit", "Current Stock", "Minimum Stock", "Shortfall", "Status"],
        rows: (inv.restock_suggestions || []).map(function (r) {
          return [r.name, r.sku, r.category, r.unit, r.stock, r.minimum, r.shortfall, r.urgency];
        }),
      },
      deadstock: {
        name: "16-dead-stock-" + suffix + ".csv",
        headers: ["Product", "SKU", "Category", "On Hand", "Tied-up Value", "Last Sold Date", "Days Without Sales"],
        rows: deadStockDataset().map(function (d) {
          return [d.name, d.sku, d.category, d.on_hand_label, fixed(d.valuation), d.last_sale_date || "Never", d.days_since_last_sale !== null ? d.days_since_last_sale : ""];
        }),
      },
      cat_valuation: {
        name: "17-category-inventory-valuation-" + Store.todayISO() + ".csv",
        headers: ["Category", "Products", "On Hand", "Total Valuation", "Share %", "Low Stock", "Out of Stock"],
        rows: (inv.category_valuation || []).map(function (c) {
          return [c.category, c.product_count, c.on_hand_label, fixed(c.valuation), c.share_pct.toFixed(1) + "%", c.low_stock_count, c.out_of_stock_count];
        }),
      },
    };
  }

  function exportSingle(kind) {
    if (!cache.analytics) return;
    var sets = buildExportDatasets();
    var target = sets[kind];
    if (!target) return;
    downloadCsv(target.name, target.headers, target.rows);
  }

  function exportFullBundle() {
    if (!cache.analytics) return;
    var sets = buildExportDatasets();
    var zipFiles = Object.keys(sets).map(function (k) {
      return {
        name: sets[k].name,
        content: toCsvString(sets[k].headers, sets[k].rows),
      };
    });
    var zipName = "guinhawa-full-report-" + state.start + "-to-" + state.end + ".zip";
    triggerDownload(zipName, buildZipBlob(zipFiles));
    UI.toast(zipFiles.length + " CSV reports bundled into " + zipName, { title: "Full export ready" });
  }

  /* ------------------------------ Navigation ------------------------------ */

  function setRange(start, end) {
    if (start > end) { var tmp = start; start = end; end = tmp; }
    state.start = start;
    state.end = end;
    state.daily.page = 1;
    state.cancelled.page = 1;
    state.products.page = 1;
    state.cashiers.page = 1;
    state.movements.page = 1;
    $("reportStart").value = start;
    $("reportEnd").value = end;
    loadData();
  }

  function showTab(name) {
    state.tab = name;
    var map = {
      overview: "paneOverview",
      sales: "paneSales",
      products: "paneProducts",
      inventory: "paneInventory",
      staff: "paneStaff",
      movements: "paneMovements",
    };
    Object.keys(map).forEach(function (k) {
      var el = $(map[k]);
      if (el) el.classList.toggle("d-none", k !== name);
    });
    Array.prototype.forEach.call(document.querySelectorAll("[data-report-tab]"), function (button) {
      var active = button.getAttribute("data-report-tab") === name;
      button.classList.toggle("is-active", active);
      button.setAttribute("aria-selected", String(active));
    });
  }

  function bindEvents() {
    Array.prototype.forEach.call(document.querySelectorAll(".report-range [data-days]"), function (button) {
      button.addEventListener("click", function () {
        var days = Number(button.getAttribute("data-days"));
        setRange(Store.addDaysISO(-(days - 1)), Store.todayISO());
      });
    });

    $("reportApply").addEventListener("click", function () {
      setRange($("reportStart").value || state.start, $("reportEnd").value || state.end);
    });

    $("reportStart").value = state.start;
    $("reportEnd").value = state.end;

    var seasonalMonth = $("seasonalProductMonth");
    if (seasonalMonth) {
      seasonalMonth.value = String(state.seasonalMonth);
      seasonalMonth.addEventListener("change", function () {
        state.seasonalMonth = Number(this.value);
        loadData();
      });
    }

    $("reportPrint").addEventListener("click", function () { window.print(); });
    $("reportExportAll").addEventListener("click", exportFullBundle);

    Array.prototype.forEach.call(document.querySelectorAll("[data-export]"), function (button) {
      button.addEventListener("click", function () {
        exportSingle(button.getAttribute("data-export"));
      });
    });

    Array.prototype.forEach.call(document.querySelectorAll("[data-report-tab]"), function (button) {
      button.addEventListener("click", function () {
        showTab(button.getAttribute("data-report-tab"));
      });
    });

    // Sales tab filters
    if ($("dailySearch")) $("dailySearch").addEventListener("input", UI.debounce(function () { state.daily.search = this.value; state.daily.page = 1; renderSalesTab(); }, 150));
    if ($("dailySort")) $("dailySort").addEventListener("change", function () { state.daily.sort = this.value; state.daily.page = 1; renderSalesTab(); });
    if ($("cancelledSearch")) $("cancelledSearch").addEventListener("input", UI.debounce(function () { state.cancelled.search = this.value; state.cancelled.page = 1; renderSalesTab(); }, 150));
    if ($("cancelledStatusFilter")) $("cancelledStatusFilter").addEventListener("change", function () { state.cancelled.status = this.value; state.cancelled.page = 1; renderSalesTab(); });
    if ($("cancelledTypeFilter")) $("cancelledTypeFilter").addEventListener("change", function () { state.cancelled.type = this.value; state.cancelled.page = 1; renderSalesTab(); });
    if ($("cancelledClear")) $("cancelledClear").addEventListener("click", function () {
      state.cancelled = { search: "", status: "", type: "", page: 1 };
      if ($("cancelledSearch")) $("cancelledSearch").value = "";
      if ($("cancelledStatusFilter")) $("cancelledStatusFilter").value = "";
      if ($("cancelledTypeFilter")) $("cancelledTypeFilter").value = "";
      renderSalesTab();
    });

    // Product tab filters
    if ($("productPerfSearch")) $("productPerfSearch").addEventListener("input", UI.debounce(function () { state.products.search = this.value; state.products.page = 1; renderProductsTab(); }, 150));
    if ($("productPerfCategory")) $("productPerfCategory").addEventListener("change", function () { state.products.category = this.value; state.products.page = 1; renderProductsTab(); });
    if ($("productPerfSort")) $("productPerfSort").addEventListener("change", function () { state.products.sort = this.value; state.products.page = 1; renderProductsTab(); });
    if ($("productPerfClear")) $("productPerfClear").addEventListener("click", function () {
      state.products = { search: "", category: "", sort: "net_desc", page: 1 };
      if ($("productPerfSearch")) $("productPerfSearch").value = "";
      if ($("productPerfCategory")) $("productPerfCategory").value = "";
      if ($("productPerfSort")) $("productPerfSort").value = "net_desc";
      renderProductsTab();
    });
    if ($("slowLimitSelect")) $("slowLimitSelect").addEventListener("change", function () {
      state.slowLimit = Number(this.value) || 10;
      renderProductsTab();
    });

    // Inventory tab filters
    if ($("invSearch")) $("invSearch").addEventListener("input", UI.debounce(function () { state.inventory.search = this.value; state.inventory.page = 1; renderInventoryTab(); }, 150));
    if ($("invCategoryFilter")) $("invCategoryFilter").addEventListener("change", function () { state.inventory.category = this.value; state.inventory.page = 1; renderInventoryTab(); });
    if ($("invStockFilter")) $("invStockFilter").addEventListener("change", function () { state.inventory.stock = this.value; state.inventory.page = 1; renderInventoryTab(); });
    if ($("invExpiryFilter")) $("invExpiryFilter").addEventListener("change", function () { state.inventory.expiry = this.value; state.inventory.page = 1; renderInventoryTab(); });
    if ($("invSort")) $("invSort").addEventListener("change", function () { state.inventory.sort = this.value; state.inventory.page = 1; renderInventoryTab(); });
    if ($("invClear")) $("invClear").addEventListener("click", function () {
      state.inventory = { search: "", category: "", stock: "", expiry: "", sort: "name_asc", page: 1 };
      if ($("invSearch")) $("invSearch").value = "";
      if ($("invCategoryFilter")) $("invCategoryFilter").value = "";
      if ($("invStockFilter")) $("invStockFilter").value = "";
      if ($("invExpiryFilter")) $("invExpiryFilter").value = "";
      if ($("invSort")) $("invSort").value = "name_asc";
      renderInventoryTab();
    });

    // Staff & sack filters
    if ($("cashierSearch")) $("cashierSearch").addEventListener("input", UI.debounce(function () { state.cashiers.search = this.value; state.cashiers.page = 1; renderStaffTab(); }, 150));
    if ($("cashierSort")) $("cashierSort").addEventListener("change", function () { state.cashiers.sort = this.value; state.cashiers.page = 1; renderStaffTab(); });
    if ($("sackOpenModeFilter")) $("sackOpenModeFilter").addEventListener("change", function () { state.sackOpenMode = this.value; renderStaffTab(); });

    // Movements tab filters
    if ($("movementSearch")) $("movementSearch").addEventListener("input", UI.debounce(function () { state.movements.search = this.value; state.movements.page = 1; renderMovementsTab(); }, 150));
    if ($("movementTypeFilter")) $("movementTypeFilter").addEventListener("change", function () { state.movements.type = this.value; state.movements.page = 1; renderMovementsTab(); });
    if ($("movementClear")) $("movementClear").addEventListener("click", function () {
      state.movements = { search: "", type: "", page: 1 };
      if ($("movementSearch")) $("movementSearch").value = "";
      if ($("movementTypeFilter")) $("movementTypeFilter").value = "";
      renderMovementsTab();
    });

    // Re-render cached charts/tables on theme change WITHOUT re-fetching API data
    document.addEventListener("guinhawa:themechange", renderAll);
  }

  function init() {
    if (!$("overviewTiles")) return;
    bindEvents();
    loadData();
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})(window, document);
