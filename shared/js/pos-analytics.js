/* ==========================================================================
   GUINHAWA — POS sales analytics (server aggregated, completed sales only)
   ========================================================================== */

(function (window, document) {
  "use strict";

  var Store = window.GuinhawaStore;
  var Charts = window.GuinhawaCharts;
  var UI = window.GuinhawaUI;
  if (!Store || !Charts || !UI) return;

  var $ = function (id) { return document.getElementById(id); };

  function tile(label, value, sub, icon) {
    return (
      '<div class="col-6 col-lg-3"><div class="inventory-stat">' +
      '<div class="inventory-stat__icon"><i class="bi ' + icon + '" aria-hidden="true"></i></div>' +
      "<div><span class=\"inventory-stat__label\">" + label + "</span>" +
      '<span class="inventory-stat__value">' + value + "</span>" +
      '<span class="cell-sub">' + sub + "</span></div></div></div>"
    );
  }

  function render(analytics) {
    if (!analytics) {
      $("posAnalyticsStats").innerHTML =
        '<div class="col-12"><div class="alert-app alert-app--danger">' +
        '<i class="bi bi-exclamation-triangle" aria-hidden="true"></i>' +
        "<div>Could not load analytics right now. Please try again.</div></div></div>";
      if ($("posAnalyticsChart")) $("posAnalyticsChart").innerHTML = "";
      if ($("posAnalyticsTop")) $("posAnalyticsTop").innerHTML = "";
      return;
    }
    var s = analytics.summary;
    $("posAnalyticsStats").innerHTML =
      tile("Total sales", Store.money(s.total_sales), "All completed sales", "bi-cash-stack") +
      tile("Today", Store.money(s.today_sales), Store.number(s.today_transactions) + " transactions", "bi-sun") +
      tile("This week", Store.money(s.week_sales), "Last 7 days", "bi-calendar-week") +
      tile("This month", Store.money(s.month_sales), "Calendar month", "bi-calendar") +
      tile("This year", Store.money(s.year_sales), "Calendar year", "bi-calendar-range") +
      tile("Transactions", Store.number(s.transactions), Store.number(s.items_sold) + " items sold", "bi-receipt");

    $("posAnalyticsSub").textContent =
      "Completed POS transactions only" +
      (analytics.range.from ? " \u00B7 " + analytics.range.from + " to " + (analytics.range.to || "today") : "");

    Charts.lineChart(
      $("posAnalyticsChart"),
      (analytics.daily || []).map(function (row) {
        return { label: String(row.date).slice(5), fullLabel: row.date, value: row.sales };
      }),
      { currency: true, height: 220 }
    );

    var top = (analytics.best_sellers || []).slice(0, 5);
    $("posAnalyticsTop").innerHTML =
      '<div class="d-flex justify-content-between align-items-center mb-2">' +
      '<strong style="font-size:.82rem">Best-selling products</strong>' +
      '<span class="cell-sub">Ranked by quantity sold</span></div>' +
      (top.length
        ? '<div class="row g-2">' + top.map(function (row) {
            return (
              '<div class="col-12 col-md-6"><div class="d-flex align-items-center gap-2">' +
              '<span class="badge-soft">#' + row.rank + "</span>" +
              "<span class=\"cell-strong flex-grow-1\">" + UI.escape(row.product_name) + "</span>" +
              '<span class="cell-sub">' +
              UI.escape(row.unit_label || (row.quantity + " sold")) +
              "</span>" +
              "<strong>" + Store.money(row.revenue) + "</strong></div></div>"
            );
          }).join("") + "</div>"
        : '<div class="alert-app"><i class="bi bi-info-circle" aria-hidden="true"></i><div>No completed sales in this range yet.</div></div>');
  }

  function load() {
    var from = $("posAnalyticsFrom") ? $("posAnalyticsFrom").value : "";
    var to = $("posAnalyticsTo") ? $("posAnalyticsTo").value : "";
    // Match the reports default so the tiles and charts describe the same period.
    if (!from) from = Store.addDaysISO(-29);
    if (!to) to = Store.todayISO();
    render(Store.getAnalytics(from, to));
  }

  function init() {
    if (!$("posAnalyticsStats")) return;
    load();
    if ($("posAnalyticsApply")) $("posAnalyticsApply").addEventListener("click", load);
    document.addEventListener("guinhawa:themechange", load);
    document.addEventListener("guinhawa:salerecorded", load);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})(window, document);
