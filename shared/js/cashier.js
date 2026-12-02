/* ==========================================================================
   GUINHAWA — Retail / POS (kg, peso amount, and retail piece items)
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

  var MIN_PESO_SALE = 20;
  var state = {
    search: "",
    category: "",
  };
  var weightProductId = null;

  var cart = Cart.createController({
    searchId: "posSearch",
    cartItemsId: "posCartItems",
    cartCountId: "posCartCount",
    customerId: "posCustomer",
    customerPhoneId: "posCustomerPhone",
    customerListId: "posCustomerOptions",
    subtotalId: "posSubtotal",
    discountId: "posDiscount",
    totalId: "posTotal",
    paymentGroupId: "posPaymentGroup",
    paymentId: "posPayment",
    statusId: "posPaymentStatus",
    statusHelpId: "posPaymentStatusHelp",
    checkoutLabelId: "posCheckoutLabel",
    cashRowId: "posCashRow",
    changeId: "posChange",
    changeValueId: "posChangeValue",
    gcashNoteId: "posGcashNote",
    gcashQrPanelId: "posGcashQrPanel",
    gcashQrShowId: "posGcashQrShow",
    gcashQrInstructionsId: "posGcashQrInstructions",
    gcashQrEmptyId: "posGcashQrEmpty",
    gcashQrModalId: "posGcashQrModal",
    gcashQrModalImageId: "posGcashQrModalImage",
    cashId: "posCash",
    checkoutId: "posCheckout",
    checkoutTotalId: "posCheckoutTotal",
    clearId: "posClearCart",
    mobileBarId: "posMobileBar",
    mobileJumpId: "posMobileJump",
    mobileCountId: "posMobileCount",
    mobileLabelId: "posMobileLabel",
    mobileTotalId: "posMobileTotal",
    receiptModalId: "posReceiptModal",
    receiptTitleId: "posReceiptTitle",
    receiptSubId: "posReceiptSub",
    receiptBodyId: "posReceiptBody",
    printReceiptId: "posPrintReceipt",
    emptyIcon: "bi bi-basket2",
    emptyText: "Tap a retail product from the catalog to start a sale.",
    onCartChange: function () {
      renderProducts();
    },
    onAfterCheckout: function () {
      renderProducts();
      renderRecentSales();
      cart.fillCustomers();
      document.dispatchEvent(new CustomEvent("guinhawa:salerecorded"));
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

  function retailProducts() {
    return Store.data.products.filter(function (product) {
      if (product.status && product.status !== "Active") return false;
      return !Cart.isSackUnit(product.unit);
    });
  }

  function categories() {
    var seen = {};
    retailProducts().forEach(function (product) {
      seen[product.category] = true;
    });
    return Object.keys(seen).sort();
  }

  function renderCategories() {
    var host = $("posCategories");
    if (!host) return;

    var html =
      '<button class="pos-cat' +
      (state.category === "" ? " active" : "") +
      '" type="button" data-category="">All products</button>';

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
    return retailProducts().filter(function (product) {
      if (state.category && product.category !== state.category) return false;
      if (!query) return true;
      return (
        (product.name + " " + product.sku + " " + product.category)
          .toLowerCase()
          .indexOf(query) > -1
      );
    });
  }

  function linkedSackInfo(product) {
    if (!product || !product.sellByWeight) return null;
    var linkedSack = Store.findLinkedSack(product);
    if (!linkedSack) return null;
    var sackInCart = Math.floor(cart.cartQty(linkedSack.id));
    var sealedSacks = Math.max(0, Math.floor(Number(linkedSack.qty) || 0) - sackInCart);
    if (sealedSacks < 1) return null;
    return {
      linkedSack: linkedSack,
      sealedSacks: sealedSacks,
      sackWeight: Number(product.sackWeightKg) || 0,
    };
  }

  function stockLine(product) {
    var open = Number(product.qty) || 0;
    var sackInfo = linkedSackInfo(product);
    if (open <= 0 && sackInfo) {
      return (
        "0 " +
        Cart.unitLabel(product, 0) +
        " \u00B7 " +
        Store.number(sackInfo.sealedSacks) +
        " " +
        Store.unitLabel(sackInfo.linkedSack.unit, sackInfo.sealedSacks) +
        " sealed"
      );
    }
    if (sackInfo) {
      return (
        Store.number(open) +
        " " +
        Cart.unitLabel(product, open) +
        " open \u00B7 " +
        Store.number(sackInfo.sealedSacks) +
        " " +
        Store.unitLabel(sackInfo.linkedSack.unit, sackInfo.sealedSacks) +
        " sealed"
      );
    }
    return Store.number(open) + " " + Cart.unitLabel(product, open) + " available";
  }

  function renderProducts() {
    var host = $("posGrid");
    if (!host) return;

    var products = filteredProducts();

    if ($("posCount")) {
      $("posCount").textContent =
        products.length + (products.length === 1 ? " product" : " products");
    }

    if (!products.length) {
      host.innerHTML =
        '<div class="empty-state" style="grid-column:1/-1"><div class="empty-state__icon"><i class="bi bi-search"></i></div><h6>No products found</h6><p>Try a different search term or category.</p></div>';
      return;
    }

    host.innerHTML = products
      .map(function (product) {
        var open = Number(product.qty) || 0;
        var sackInfo = linkedSackInfo(product);
        var needsOpen = open <= 0 && !!sackInfo;
        var out = open <= 0 && !sackInfo;
        var priceLabel =
          Store.money(product.price) +
          ' <small>/ ' +
          UI.escape(Cart.unitLabel(product, 1)) +
          "</small>";
        var addIcon = needsOpen
          ? "bi-box-seam"
          : product.sellByWeight
            ? "bi-basket"
            : "bi-plus-lg";
        var openBtn = sackInfo
          ? '<button type="button" class="pos-product__open" data-open-sack="' +
            UI.escape(product.id) +
            '"><i class="bi bi-box-seam" aria-hidden="true"></i> ' +
            (needsOpen ? "Open sack" : "Open another sack") +
            "</button>"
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
          '<span class="pos-product__add"' +
          (needsOpen ? ' title="Open a sack into retail kg"' : "") +
          '><i class="bi ' +
          addIcon +
          '" aria-hidden="true"></i></span>' +
          '<span class="pos-product__img"><img src="' +
          Store.productImage(product) +
          '" alt="" width="62" height="62"></span>' +
          '<span class="pos-product__body">' +
          '<span class="pos-product__cat">' +
          UI.escape(product.category) +
          "</span>" +
          '<span class="pos-product__name">' +
          UI.escape(product.name) +
          "</span>" +
          '<span class="pos-product__price">' +
          priceLabel +
          "</span>" +
          '<span class="pos-product__stock">' +
          UI.escape(stockLine(product)) +
          "</span>" +
          openBtn +
          "</span>" +
          "</div>"
        );
      })
      .join("");
  }

  /* ---------------------------- Weight selection -------------------------- */

  function weightMode() {
    var hidden = $("weightMode");
    return hidden && hidden.value === "peso" ? "peso" : "kg";
  }

  function enteredAmount() {
    var input = $("weightInput");
    var value = input ? Number(input.value) : 0;
    return isFinite(value) ? Math.max(0, value) : 0;
  }

  function selectedWeight() {
    var amount = enteredAmount();
    if (weightMode() !== "peso") return amount;
    var product = weightProductId ? Store.findProduct(weightProductId) : null;
    var price = product ? Number(product.price) : 0;
    return price > 0 ? Cart.roundWeight(amount / price) : 0;
  }

  function renderWeightPresets() {
    var host = $("weightPresets");
    if (!host) return;
    var isPeso = weightMode() === "peso";
    var values = isPeso ? [20, 50, 100, 200] : [0.5, 1, 1.5, 2.5];
    host.innerHTML = values
      .map(function (value) {
        return (
          '<button class="weight-preset" type="button" data-weight="' +
          value +
          '">' +
          (isPeso ? "&#8369;" + value : value + " kg") +
          "</button>"
        );
      })
      .join("");
  }

  function syncWeightModeUI() {
    var isPeso = weightMode() === "peso";
    var input = $("weightInput");
    if (input) {
      input.min = isPeso ? String(MIN_PESO_SALE) : "0.1";
      input.step = isPeso ? "0.01" : "0.1";
      input.value = isPeso ? "100" : "1.5";
    }
    if ($("weightInputLabel")) {
      $("weightInputLabel").textContent = isPeso ? "Amount (₱)" : "Weight (kg)";
    }
    if ($("weightHint")) {
      $("weightHint").textContent = isPeso
        ? "Minimum ₱20. Converted to kilograms at this product's per-kg price."
        : "Enter the exact number of kilograms to add.";
    }
    renderWeightPresets();
  }

  function renderWeightPreview() {
    var product = weightProductId ? Store.findProduct(weightProductId) : null;
    if (!product) return;

    var isPeso = weightMode() === "peso";
    var amount = enteredAmount();
    var weight = selectedWeight();
    var existing = cart.cartQty(product.id);
    var stockInfo = cart.availableForCart(product);
    var available = stockInfo.max;
    var input = $("weightInput");
    var addButton = $("weightAdd");
    var error = $("weightError");

    if ($("weightRate")) {
      var rateText =
        Store.money(product.price) +
        " per " +
        Cart.unitLabel(product, 1) +
        (isPeso && weight > 0
          ? " \u2248 " + Store.number(Cart.roundWeight(weight)) + " kg"
          : "");
      if (
        stockInfo.sealedSacks > 0 &&
        stockInfo.sackWeight > 0 &&
        weight + existing > stockInfo.open + 0.000001 &&
        weight + existing <= available + 0.000001
      ) {
        var neededSacks = Math.ceil(
          (weight + existing - stockInfo.open - 0.000001) / stockInfo.sackWeight
        );
        rateText += " \u00B7 auto-opens " + neededSacks + " sack(s)";
      }
      $("weightRate").textContent = rateText;
    }
    if ($("weightTotal")) {
      $("weightTotal").textContent = Store.money(
        Math.max(0, isPeso ? amount : weight * product.price)
      );
    }

    var valid =
      weight > 0 &&
      (!isPeso || amount >= MIN_PESO_SALE) &&
      weight + existing <= available + 0.000001;

    if (input) {
      input.classList.toggle("is-invalid", !valid);
      input.setAttribute("aria-invalid", valid ? "false" : "true");
    }
    if (error) {
      error.textContent =
        isPeso && amount < MIN_PESO_SALE
          ? "Minimum sale amount is ₱" + MIN_PESO_SALE + "."
          : weight + existing > available
            ? "Only " +
              Store.number(Math.max(0, Cart.roundWeight(available - existing))) +
              " " +
              Cart.unitLabel(product, available - existing) +
              " can be added to this cart."
            : isPeso
              ? "Enter a peso amount greater than zero."
              : "Enter a weight greater than zero.";
      error.style.display = valid ? "none" : "block";
    }
    if (addButton) addButton.disabled = !valid;

    document.querySelectorAll("#weightPresets .weight-preset").forEach(function (button) {
      var preset = Number(button.getAttribute("data-weight"));
      button.classList.toggle("active", preset === (isPeso ? amount : weight));
    });
  }

  function openWeight(productId) {
    var product = Store.findProduct(productId);
    if (!product) return;
    weightProductId = productId;

    var stockInfo = cart.availableForCart(product);
    if ($("weightName")) $("weightName").textContent = product.name;
    if ($("weightMeta")) {
      var meta =
        Store.money(product.price) +
        " per " +
        Cart.unitLabel(product, 1) +
        " \u00B7 " +
        Store.number(stockInfo.open) +
        " " +
        Cart.unitLabel(product, stockInfo.open) +
        " open";
      if (stockInfo.sealedSacks > 0 && stockInfo.sackWeight > 0) {
        meta +=
          " + " +
          Store.number(stockInfo.sealedSacks) +
          " sack(s) (" +
          Store.number(stockInfo.sackWeight) +
          " kg/sack)";
      }
      $("weightMeta").textContent = meta;
    }
    var image = $("weightProduct") ? $("weightProduct").querySelector("img") : null;
    if (image) image.src = Store.productImage(product);

    var sackBtn = $("weightOpenSackBtn");
    if (sackBtn) {
      sackBtn.classList.toggle("d-none", !linkedSackInfo(product));
    }

    Cart.syncChoiceGroup("weightModeGroup", weightMode());
    syncWeightModeUI();
    renderWeightPreview();
    bootstrap.Modal.getOrCreateInstance($("weightModal")).show();
  }

  function confirmWeight() {
    var product = weightProductId ? Store.findProduct(weightProductId) : null;
    if (!product) return;

    var amount = enteredAmount();
    var weight = selectedWeight();
    var existing = cart.cartQty(product.id);
    var available = cart.availableForCart(product).max;

    if (
      weight <= 0 ||
      (weightMode() === "peso" && amount < MIN_PESO_SALE) ||
      weight + existing > available + 0.000001
    ) {
      renderWeightPreview();
      return;
    }

    if (cart.addToCart(product.id, weight)) {
      bootstrap.Modal.getOrCreateInstance($("weightModal")).hide();
      weightProductId = null;
    }
  }

  function promptAndOpenSack(product, openWeightAfter) {
    openSackModal.open(product, function (freshKg) {
      if (openWeightAfter && freshKg && Number(freshKg.qty) > 0) {
        openWeight(freshKg.id);
      }
    });
  }

  /* ----------------------------- Recent sales ----------------------------- */

  function renderRecentSales() {
    var tbody = $("cashierSalesBody");
    if (!tbody) return;

    var rows = Store.data.transactions.slice(0, 8);

    if (!rows.length) {
      tbody.innerHTML = UI.emptyRow(
        8,
        "bi-receipt",
        "No sales recorded",
        "Complete a sale to see it in this list."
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
          '<td><span class="badge-soft">' +
          UI.escape(txn.orderType || "Walk-in") +
          "</span></td>" +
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
    if ($("posSearch")) {
      $("posSearch").addEventListener("input", function () {
        state.search = this.value;
        renderProducts();
      });
    }

    if ($("posCategories")) {
      $("posCategories").addEventListener("click", function (event) {
        var button = event.target.closest("[data-category]");
        if (!button) return;
        state.category = button.getAttribute("data-category") || "";
        renderCategories();
        renderProducts();
      });
    }

    if ($("posGrid")) {
      $("posGrid").addEventListener("click", function (event) {
        var openBtn = event.target.closest("[data-open-sack]");
        if (openBtn) {
          event.stopPropagation();
          var targetProduct = Store.findProduct(openBtn.getAttribute("data-open-sack"));
          if (targetProduct) {
            promptAndOpenSack(targetProduct, Number(targetProduct.qty) <= 0);
          }
          return;
        }
        var card = event.target.closest("[data-product-id]");
        if (!card || card.getAttribute("aria-disabled") === "true") return;
        var product = Store.findProduct(card.getAttribute("data-product-id"));
        if (!product) return;
        if (Number(product.qty) <= 0) {
          if (linkedSackInfo(product)) {
            promptAndOpenSack(product, true);
          } else {
            UI.toast(product.name + " is out of stock.", { type: "warning" });
          }
          return;
        }
        if (product.sellByWeight) {
          openWeight(product.id);
        } else {
          cart.addToCart(product.id, 1);
        }
      });

      $("posGrid").addEventListener("keydown", function (event) {
        if (event.key !== "Enter" && event.key !== " ") return;
        if (event.target.closest("[data-open-sack]")) return;
        var card = event.target.closest("[data-product-id]");
        if (!card) return;
        event.preventDefault();
        card.click();
      });
    }

    if ($("weightOpenSackBtn")) {
      $("weightOpenSackBtn").addEventListener("click", function () {
        var product = weightProductId ? Store.findProduct(weightProductId) : null;
        if (!product) return;
        var reopenId = product.id;
        bootstrap.Modal.getOrCreateInstance($("weightModal")).hide();
        openSackModal.open(product, function () {
          openWeight(reopenId);
        });
      });
    }

    Cart.bindChoiceGroup("weightModeGroup", "weightMode", function () {
      syncWeightModeUI();
      renderWeightPreview();
    });

    if ($("weightPresets")) {
      $("weightPresets").addEventListener("click", function (event) {
        var button = event.target.closest("[data-weight]");
        if (!button) return;
        if ($("weightInput")) $("weightInput").value = button.getAttribute("data-weight");
        renderWeightPreview();
      });
    }
    if ($("weightInput")) {
      $("weightInput").addEventListener("input", renderWeightPreview);
    }
    if ($("weightAdd")) {
      $("weightAdd").addEventListener("click", confirmWeight);
    }
    if ($("weightModal")) {
      $("weightModal").addEventListener("hidden.bs.modal", function () {
        weightProductId = null;
      });
    }

    if ($("cashierSalesBody")) {
      $("cashierSalesBody").addEventListener("click", function (event) {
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
    if ($("cashierDate")) {
      $("cashierDate").textContent = new Date().toLocaleDateString("en-PH", {
        weekday: "short",
        month: "short",
        day: "numeric",
        year: "numeric",
      });
    }

    cart.init();
    Cart.syncChoiceGroup("weightModeGroup", weightMode());
    syncWeightModeUI();
    renderCategories();
    renderProducts();
    renderRecentSales();
    bindEvents();

    if ($("posSearch")) {
      window.setTimeout(function () {
        $("posSearch").focus();
      }, 400);
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})(window, document);
