/* ==========================================================================
   GUINHAWA — Cashier / whole-sack sales (shares persistent POS cart)
   ========================================================================== */

(function (window, document) {
  "use strict";

  var Store = window.GuinhawaStore;
  var UI = window.GuinhawaUI;
  var Cart = window.GuinhawaPosCart;
  if (!Store || !UI || !Cart) return;

  var $ = function (id) {
    return document.getElementById(id);
  };

  var state = {
    search: "",
    category: "",
  };

  var cart = Cart.createController({
    searchId: "sackSearch",
    cartItemsId: "sackCartItems",
    cartCountId: "sackCartCount",
    customerId: "sackCustomer",
    customerPhoneId: "sackCustomerPhone",
    customerListId: "sackCustomerOptions",
    subtotalId: "sackSubtotal",
    discountId: "sackDiscount",
    totalId: "sackTotal",
    paymentGroupId: "sackPaymentGroup",
    paymentId: "sackPayment",
    statusId: "sackPaymentStatus",
    statusHelpId: "sackPaymentStatusHelp",
    checkoutLabelId: "sackCheckoutLabel",
    cashRowId: "sackCashRow",
    changeId: "sackChange",
    changeValueId: "sackChangeValue",
    gcashNoteId: "sackGcashNote",
    gcashQrPanelId: "sackGcashQrPanel",
    gcashQrShowId: "sackGcashQrShow",
    gcashQrInstructionsId: "sackGcashQrInstructions",
    gcashQrEmptyId: "sackGcashQrEmpty",
    gcashQrModalId: "sackGcashQrModal",
    gcashQrModalImageId: "sackGcashQrModalImage",
    cashId: "sackCash",
    checkoutId: "sackCheckout",
    checkoutTotalId: "sackCheckoutTotal",
    clearId: "sackClearCart",
    mobileBarId: "sackMobileBar",
    mobileJumpId: "sackMobileJump",
    mobileCountId: "sackMobileCount",
    mobileLabelId: "sackMobileLabel",
    mobileTotalId: "sackMobileTotal",
    receiptModalId: "sackReceiptModal",
    receiptTitleId: "sackReceiptTitle",
    receiptSubId: "sackReceiptSub",
    receiptBodyId: "sackReceiptBody",
    printReceiptId: "sackPrintReceipt",
    emptyIcon: "bi bi-bag",
    emptyText: "Tap a whole sack from the catalog to start a sale.",
    onCartChange: function () {
      renderProducts();
    },
    onAfterCheckout: function () {
      renderProducts();
      renderRecentSales();
      cart.fillCustomers();
    },
  });

  var openSackModal = Cart.createOpenSackModal({
    cart: cart,
    onAfterOpen: function () {
      renderProducts();
      cart.renderCart();
    },
  });

  /* ------------------------------- Catalog -------------------------------- */

  function sackProducts() {
    return Store.data.products.filter(function (product) {
      if (product.status && product.status !== "Active") return false;
      return Cart.isSackUnit(product.unit);
    });
  }

  function categories() {
    var seen = {};
    sackProducts().forEach(function (product) {
      seen[product.category] = true;
    });
    return Object.keys(seen).sort();
  }

  function renderCategories() {
    var host = $("sackCategories");
    if (!host) return;

    var html =
      '<button class="pos-cat' +
      (state.category === "" ? " active" : "") +
      '" type="button" data-category="">All sacks</button>';

    html += categories()
      .map(function (category) {
        return (
          '<button class="pos-cat' +
          (state.category === category ? " active" : "") +
          '" type="button" data-category="' +
          UI.escape(category) +
          '">' +
          UI.escape(category) +
          "</button>"
        );
      })
      .join("");

    host.innerHTML = html;
  }

  function filteredProducts() {
    var query = state.search.trim().toLowerCase();
    return sackProducts().filter(function (product) {
      if (state.category && product.category !== state.category) return false;
      if (!query) return true;
      return (
        (product.name + " " + product.sku + " " + product.category)
          .toLowerCase()
          .indexOf(query) > -1
      );
    });
  }

  function renderProducts() {
    var host = $("sackGrid");
    if (!host) return;

    var products = filteredProducts();

    if ($("sackCount")) {
      $("sackCount").textContent =
        products.length + (products.length === 1 ? " product" : " products");
    }

    if (!products.length) {
      host.innerHTML =
        '<div class="empty-state" style="grid-column:1/-1"><div class="empty-state__icon"><i class="bi bi-bag"></i></div><h6>No whole sacks found</h6><p>Add a Sacks or Bags variant to a product to sell it here.</p></div>';
      return;
    }

    host.innerHTML = products
      .map(function (product) {
        var available = cart.availableForCart(product).max;
        var out = available <= 0;
        var linkedKg = Store.findLinkedKg ? Store.findLinkedKg(product) : null;
        var openBtn =
          linkedKg && !out
            ? '<button type="button" class="pos-product__open" data-open-sack="' +
              UI.escape(product.id) +
              '"><i class="bi bi-box-seam" aria-hidden="true"></i> Open for retail (' +
              Store.number(linkedKg.qty) +
              " kg)</button>"
            : "";
        return (
          '<div class="pos-product' +
          (out ? " is-disabled" : "") +
          '" role="button" tabindex="' +
          (out ? "-1" : "0") +
          '" data-product-id="' +
          UI.escape(product.id) +
          '" aria-disabled="' +
          (out ? "true" : "false") +
          '">' +
          '<span class="pos-product__add"><i class="bi bi-plus-lg" aria-hidden="true"></i></span>' +
          '<span class="pos-product__img"><img src="' +
          Store.productImage(product) +
          '" alt="" width="62" height="62"></span>' +
          '<span class="pos-product__body">' +
          '<span class="pos-product__cat">' +
          UI.escape(product.category + " \u00B7 " + Cart.unitLabel(product, 2)) +
          "</span>" +
          '<span class="pos-product__name">' +
          UI.escape(product.name) +
          "</span>" +
          '<span class="pos-product__price">' +
          Store.money(product.price) +
          ' <small>/ ' +
          UI.escape(Cart.unitLabel(product, 1)) +
          "</small>" +
          "</span>" +
          '<span class="pos-product__stock">' +
          Store.number(available) +
          " " +
          UI.escape(Cart.unitLabel(product, available)) +
          " available" +
          "</span>" +
          openBtn +
          "</span>" +
          "</div>"
        );
      })
      .join("");
  }

  /* ----------------------------- Recent sales ----------------------------- */

  function isSackTransaction(txn) {
    return (txn.items || []).some(function (item) {
      return Cart.isSackUnit(item.unit);
    });
  }

  function renderRecentSales() {
    var tbody = $("sackSalesBody");
    if (!tbody) return;

    var rows = Store.data.transactions.filter(isSackTransaction).slice(0, 8);

    if (!rows.length) {
      tbody.innerHTML = UI.emptyRow(
        7,
        "bi-bag",
        "No sack sales recorded",
        "Complete a whole-sack sale to see it in this list."
      );
      return;
    }

    tbody.innerHTML = rows
      .map(function (txn) {
        return (
          "<tr>" +
          '<td class="text-nowrap"><span class="cell-strong">' +
          UI.escape(txn.invoice) +
          "</span></td>" +
          '<td class="text-nowrap">' +
          Store.formatDateTime(txn.date) +
          "</td>" +
          '<td class="text-truncate" style="max-width:170px">' +
          UI.escape(txn.customer) +
          "</td>" +
          "<td>" +
          UI.escape(txn.cashier) +
          "</td>" +
          '<td class="text-nowrap">' +
          UI.escape(txn.payment) +
          "</td>" +
          '<td class="text-end fw-650 text-tabular text-nowrap">' +
          Store.money(txn.total) +
          "</td>" +
          '<td class="text-end"><button class="btn btn-icon" type="button" data-receipt="' +
          UI.escape(txn.id) +
          '" title="View receipt" aria-label="View receipt for ' +
          UI.escape(txn.invoice) +
          '"><i class="bi bi-receipt"></i></button></td>' +
          "</tr>"
        );
      })
      .join("");
  }

  /* -------------------------------- Events -------------------------------- */

  function bindEvents() {
    if ($("sackSearch")) {
      $("sackSearch").addEventListener("input", function () {
        state.search = this.value;
        renderProducts();
      });
    }

    if ($("sackCategories")) {
      $("sackCategories").addEventListener("click", function (event) {
        var button = event.target.closest("[data-category]");
        if (!button) return;
        state.category = button.getAttribute("data-category") || "";
        renderCategories();
        renderProducts();
      });
    }

    if ($("sackGrid")) {
      $("sackGrid").addEventListener("click", function (event) {
        var openBtn = event.target.closest("[data-open-sack]");
        if (openBtn) {
          event.stopPropagation();
          var target = Store.findProduct(openBtn.getAttribute("data-open-sack"));
          if (target) openSackModal.open(target);
          return;
        }
        var card = event.target.closest("[data-product-id]");
        if (!card || card.getAttribute("aria-disabled") === "true") return;
        var product = Store.findProduct(card.getAttribute("data-product-id"));
        if (!product) return;
        if (cart.availableForCart(product).max <= 0) {
          UI.toast(product.name + " is out of stock.", { type: "warning" });
          return;
        }
        cart.addToCart(product.id, 1);
      });

      $("sackGrid").addEventListener("keydown", function (event) {
        if (event.key !== "Enter" && event.key !== " ") return;
        if (event.target.closest("[data-open-sack]")) return;
        var card = event.target.closest("[data-product-id]");
        if (!card) return;
        event.preventDefault();
        card.click();
      });
    }

    if ($("sackSalesBody")) {
      $("sackSalesBody").addEventListener("click", function (event) {
        var button = event.target.closest("[data-receipt]");
        if (!button) return;
        var txn = Store.data.transactions.find(function (item) {
          return item.id === button.getAttribute("data-receipt");
        });
        if (txn) cart.showReceipt(txn, null, null);
      });
    }
  }

  /* --------------------------------- Init --------------------------------- */

  function init() {
    if ($("sackDate")) {
      $("sackDate").textContent = new Date().toLocaleDateString("en-PH", {
        weekday: "short",
        month: "short",
        day: "numeric",
        year: "numeric",
      });
    }

    cart.init();
    renderCategories();
    renderProducts();
    renderRecentSales();
    bindEvents();

    if ($("sackSearch")) {
      window.setTimeout(function () {
        $("sackSearch").focus();
      }, 400);
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})(window, document);
