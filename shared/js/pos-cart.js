/* ==========================================================================
   GUINHAWA — Shared persistent POS cart & receipt module
   Shared by Retail / POS (cashier/index.php) and Sacks / Whole Bags (cashier/sacks.php)
   so switching pages never loses cart items, customer, discount, or payment state.
   ========================================================================== */

(function (window, document) {
  "use strict";

  var Store = window.GuinhawaStore;
  var UI = window.GuinhawaUI;
  if (!Store || !UI) return;

  var STORAGE_PREFIX = "guinhawa_pos_cart:";
  var syncChannel =
    typeof window.BroadcastChannel === "function"
      ? new window.BroadcastChannel("guinhawa_pos_sync")
      : null;

  function broadcastStockChange(reason) {
    if (!syncChannel) return;
    try {
      syncChannel.postMessage({ type: reason || "stock-change", ts: Date.now() });
    } catch (error) {
      /* ignore channel errors */
    }
  }

  function storageKey() {
    var user = Store.getSession() || Store.getCurrentUser();
    var userPart = user ? String(user.dbId || user.id || user.username || "guest") : "guest";
    return STORAGE_PREFIX + userPart;
  }

  function isSackUnit(unit) {
    return /^(sack|sacks|bag|bags)$/i.test(String(unit || "").trim());
  }

  function round(value) {
    return Math.round((Number(value) || 0) * 100) / 100;
  }

  function roundWeight(value) {
    return Math.round((Number(value) || 0) * 1000) / 1000;
  }

  function unitLabel(product, qty) {
    return Store.unitLabel(product.unit, qty == null ? product.qty : qty);
  }

  function stepFor(product) {
    return product && product.sellByWeight ? 0.5 : 1;
  }

  function defaultState() {
    return {
      items: [],
      customer: "",
      customerPhone: "",
      discount: 0,
      payment: "Cash",
      paymentStatus: "Completed",
      cashReceived: "",
    };
  }

  function loadState() {
    var base = defaultState();
    try {
      var raw = window.sessionStorage.getItem(storageKey());
      if (!raw) return base;
      var parsed = JSON.parse(raw);
      if (!parsed || typeof parsed !== "object") return base;
      if (Array.isArray(parsed.items)) {
        base.items = parsed.items
          .filter(function (line) {
            return line && typeof line.productId === "string" && Number(line.qty) > 0;
          })
          .map(function (line) {
            return { productId: line.productId, qty: Number(line.qty) };
          });
      }
      if (
        typeof parsed.customer === "string" &&
        parsed.customer.trim() !== "" &&
        parsed.customer.trim().toLowerCase() !== "walk-in customer"
      ) {
        base.customer = parsed.customer;
      }
      if (typeof parsed.customerPhone === "string") {
        base.customerPhone = parsed.customerPhone;
      }
      if (isFinite(Number(parsed.discount)) && Number(parsed.discount) >= 0) {
        base.discount = round(parsed.discount);
      }
      if (parsed.payment === "GCash" || parsed.payment === "Cash") {
        base.payment = parsed.payment;
      }
      if (parsed.paymentStatus === "Pending" || parsed.paymentStatus === "Completed") {
        base.paymentStatus = parsed.paymentStatus;
      }
      if (parsed.cashReceived !== undefined && parsed.cashReceived !== null) {
        base.cashReceived = String(parsed.cashReceived);
      }
      if (base.payment === "GCash") {
        base.paymentStatus = "Pending";
      }
    } catch (error) {
      return defaultState();
    }
    return base;
  }

  function saveState(state) {
    try {
      window.sessionStorage.setItem(storageKey(), JSON.stringify(state));
    } catch (error) {
      /* ignore storage quota errors */
    }
  }

  function syncChoiceGroup(groupId, value) {
    var group = document.getElementById(groupId);
    if (!group) return;
    var buttons = group.querySelectorAll("[data-value]");
    Array.prototype.forEach.call(buttons, function (button) {
      var active = button.getAttribute("data-value") === value;
      button.classList.toggle("is-active", active);
      button.setAttribute("aria-checked", active ? "true" : "false");
    });
  }

  function bindChoiceGroup(groupId, hiddenId, onChange) {
    var group = document.getElementById(groupId);
    var hidden = document.getElementById(hiddenId);
    if (!group || !hidden) return;
    var buttons = group.querySelectorAll("[data-value]");

    function choose(value) {
      hidden.value = value;
      syncChoiceGroup(groupId, value);
      if (onChange) onChange(value);
    }

    group.addEventListener("click", function (event) {
      var button = event.target.closest("[data-value]");
      if (!button) return;
      choose(button.getAttribute("data-value"));
    });

    group.addEventListener("keydown", function (event) {
      var keys = ["ArrowLeft", "ArrowRight", "ArrowUp", "ArrowDown"];
      if (keys.indexOf(event.key) === -1) return;
      event.preventDefault();
      var current = hidden.value;
      var index = 0;
      for (var i = 0; i < buttons.length; i++) {
        if (buttons[i].getAttribute("data-value") === current) {
          index = i;
          break;
        }
      }
      var direction = event.key === "ArrowLeft" || event.key === "ArrowUp" ? -1 : 1;
      var next = buttons[(index + direction + buttons.length) % buttons.length];
      choose(next.getAttribute("data-value"));
      next.focus();
    });
  }

  function createController(cfg) {
    var $ = function (id) {
      return id ? document.getElementById(id) : null;
    };

    var state = loadState();
    var lastSale = null;
    var lastCartCount = 0;

    function cartLine(productId) {
      for (var i = 0; i < state.items.length; i++) {
        if (state.items[i].productId === productId) return state.items[i];
      }
      return null;
    }

    function cartQty(productId) {
      var line = cartLine(productId);
      return line ? Number(line.qty) || 0 : 0;
    }

    function persist() {
      saveState(state);
    }

    function pruneStaleItems(notify) {
      var before = state.items.length;
      state.items = state.items.filter(function (line) {
        var product = Store.findProduct(line.productId);
        return product && (!product.status || product.status === "Active");
      });
      if (state.items.length !== before) {
        persist();
        if (notify) {
          UI.toast("Unavailable items were removed from your saved cart.", {
            type: "warning",
            title: "Cart updated",
          });
        }
      }
    }

    function findSiblingKgProduct(sackProduct) {
      if (!sackProduct) return null;
      return Store.data.products.find(function (candidate) {
        return (
          candidate.productId === sackProduct.productId &&
          candidate.variant !== sackProduct.variant &&
          candidate.sellByWeight &&
          (!candidate.status || candidate.status === "Active")
        );
      }) || null;
    }

    function availableForCart(product) {
      if (!product) {
        return { open: 0, sealedSacks: 0, sackWeight: 0, max: 0, linkedSack: null };
      }

      if (product.sellByWeight) {
        var openKg = Math.max(0, Number(product.qty) || 0);
        var linkedSack = Store.findLinkedSack ? Store.findLinkedSack(product) : null;
        var sackWeight = Number(product.sackWeightKg) || 0;
        var sealedSacks = 0;
        if (linkedSack && sackWeight > 0) {
          var sackInCart = Math.floor(cartQty(linkedSack.id));
          sealedSacks = Math.max(0, Math.floor(Number(linkedSack.qty) || 0) - sackInCart);
        }
        return {
          open: openKg,
          sealedSacks: sealedSacks,
          sackWeight: sackWeight,
          max: roundWeight(openKg + sealedSacks * sackWeight),
          linkedSack: linkedSack,
        };
      }

      if (isSackUnit(product.unit)) {
        var sealed = Math.max(0, Math.floor(Number(product.qty) || 0));
        var sackWeightKg = Number(product.sackWeightKg) || 0;
        var siblingKg = findSiblingKgProduct(product);
        var reservedForKg = 0;
        if (siblingKg && sackWeightKg > 0) {
          var kgInCart = cartQty(siblingKg.id);
          var kgOpen = Math.max(0, Number(siblingKg.qty) || 0);
          if (kgInCart > kgOpen + 0.000001) {
            reservedForKg = Math.ceil((kgInCart - kgOpen - 0.000001) / sackWeightKg);
          }
        }
        var maxSacks = Math.max(0, sealed - reservedForKg);
        return { open: sealed, sealedSacks: maxSacks, sackWeight: sackWeightKg, max: maxSacks, linkedSack: null };
      }

      var units = Math.max(0, Math.floor(Number(product.qty) || 0));
      return { open: units, sealedSacks: 0, sackWeight: 0, max: units, linkedSack: null };
    }

    function subtotal() {
      return round(state.items.reduce(function (sum, line) {
        var product = Store.findProduct(line.productId);
        return sum + (product ? round(line.qty * Number(product.price)) : 0);
      }, 0));
    }

    function discountValue() {
      var input = $(cfg.discountId);
      var value = input ? Number(input.value) : Number(state.discount);
      if (!isFinite(value) || value < 0) value = 0;
      return Math.min(round(value), subtotal());
    }

    function total() {
      return Math.max(0, round(subtotal() - discountValue()));
    }

    function paymentMethod() {
      var hidden = $(cfg.paymentId);
      return hidden ? hidden.value : state.payment || "Cash";
    }

    function paymentStatus() {
      var select = $(cfg.statusId);
      return select && select.value === "Pending" ? "Pending" : "Completed";
    }

    function cashReceived() {
      var input = $(cfg.cashId);
      return input ? Number(input.value) || 0 : Number(state.cashReceived) || 0;
    }

    function renderChange() {
      var cashRow = $(cfg.cashRowId);
      var changeBox = $(cfg.changeId);
      var changeValue = $(cfg.changeValueId);
      var gcashNote = $(cfg.gcashNoteId);
      var gcashQrPanel = $(cfg.gcashQrPanelId);
      var gcashQrShow = $(cfg.gcashQrShowId);
      var gcashQrInstructions = $(cfg.gcashQrInstructionsId);
      var gcashQrEmpty = $(cfg.gcashQrEmptyId);
      if (!changeBox || !changeValue) return;

      var isCash = paymentMethod() === "Cash";
      var statusSelect = $(cfg.statusId);
      if (!isCash && state.paymentStatus !== "Pending") {
        state.paymentStatus = "Pending";
        persist();
      }
      if (statusSelect) {
        statusSelect.disabled = !isCash;
        if (!isCash) statusSelect.value = "Pending";
      }
      var pending = paymentStatus() === "Pending";
      var gcashQr = (Store.data.settings && Store.data.settings.gcashQr) || "";
      if (cashRow) cashRow.classList.toggle("d-none", !isCash || pending);
      if (gcashNote) gcashNote.classList.toggle("d-none", isCash || Boolean(gcashQr));
      if (gcashQrPanel) gcashQrPanel.classList.toggle("d-none", isCash);
      if (gcashQrShow) gcashQrShow.classList.toggle("d-none", isCash || !gcashQr);
      if (gcashQrInstructions) gcashQrInstructions.classList.toggle("d-none", isCash || !gcashQr);
      if (gcashQrEmpty) gcashQrEmpty.classList.toggle("d-none", isCash || Boolean(gcashQr));
      if ($(cfg.statusHelpId)) {
        $(cfg.statusHelpId).textContent = pending
          ? isCash
            ? "Stock is deducted now. Mark paid after collecting cash, or cancel the order if the customer withdraws."
            : "Stock is deducted now. Verify the full amount before marking Paid, or cancel the order if short or declined."
          : isCash
            ? "Choose Pending only if payment has not been received."
            : "Mark Paid only after confirming the payment arrived in your GCash account.";
      }
      if ($(cfg.checkoutLabelId)) {
        $(cfg.checkoutLabelId).innerHTML = pending
          ? '<i class="bi bi-clock-history" aria-hidden="true"></i> Record pending sale'
          : '<i class="bi bi-check2-circle" aria-hidden="true"></i> Complete sale';
      }

      if (pending || !isCash) {
        changeBox.classList.remove("is-short");
        changeValue.textContent = pending ? "Pending" : "\u2014";
        return;
      }

      var change = round(cashReceived() - total());
      changeBox.classList.toggle("is-short", change < 0);
      changeValue.textContent = Store.money(Math.max(0, change));
    }

    function renderSummary() {
      var subtotalValue = subtotal();
      var totalValue = total();

      if ($(cfg.subtotalId)) $(cfg.subtotalId).textContent = Store.money(subtotalValue);
      if ($(cfg.totalId)) $(cfg.totalId).textContent = Store.money(totalValue);
      if ($(cfg.checkoutTotalId)) $(cfg.checkoutTotalId).textContent = Store.money(totalValue);

      renderChange();

      if ($(cfg.checkoutId)) {
        $(cfg.checkoutId).disabled = state.items.length === 0;
      }
      if ($(cfg.clearId)) {
        $(cfg.clearId).disabled = state.items.length === 0;
      }

      var itemCount = state.items.length;
      if ($(cfg.mobileCountId)) $(cfg.mobileCountId).textContent = String(itemCount);
      if ($(cfg.mobileTotalId)) $(cfg.mobileTotalId).textContent = Store.money(totalValue);
      if ($(cfg.mobileLabelId)) {
        $(cfg.mobileLabelId).textContent = itemCount
          ? itemCount + (itemCount === 1 ? " item in cart" : " items in cart")
          : "Cart is empty";
      }
      if ($(cfg.mobileJumpId)) {
        $(cfg.mobileJumpId).disabled = itemCount === 0;
      }
      if ($(cfg.mobileBarId)) {
        var bar = $(cfg.mobileBarId);
        bar.classList.toggle("is-visible", itemCount > 0);
        document.body.classList.toggle("pos-has-mobile-cart", itemCount > 0);
        if (itemCount > lastCartCount) {
          bar.classList.remove("is-bump");
          void bar.offsetWidth;
          bar.classList.add("is-bump");
        }
      }
      lastCartCount = itemCount;
    }

    function renderCart() {
      pruneStaleItems(false);
      var host = $(cfg.cartItemsId);
      if (!host) return;

      if (!state.items.length) {
        host.innerHTML =
          '<div class="pos-cart__empty">' +
          '<span class="pos-cart__empty-icon"><i class="' +
          UI.escape(cfg.emptyIcon || "bi bi-basket2") +
          '" aria-hidden="true"></i></span>' +
          "<strong>Your cart is empty</strong>" +
          "<span>" +
          UI.escape(cfg.emptyText || "Tap a product from the catalog to start a sale.") +
          "</span>" +
          "</div>";
      } else {
        host.innerHTML = state.items
          .map(function (line) {
            var product = Store.findProduct(line.productId);
            if (!product) return "";
            var step = stepFor(product);
            var inputStep = product.sellByWeight ? "0.001" : "1";
            var minAttr = product.sellByWeight ? "0.01" : "1";
            return (
              '<div class="cart-line" data-line="' +
              UI.escape(product.id) +
              '">' +
              '<img src="' +
              Store.productImage(product) +
              '" alt="" width="38" height="38">' +
              '<span class="min-w-0">' +
              '<span class="cart-line__name">' +
              UI.escape(product.name) +
              "</span>" +
              '<span class="cart-line__meta">' +
              Store.money(product.price) +
              " / " +
              UI.escape(unitLabel(product, 1)) +
              "</span>" +
              "</span>" +
              '<span class="cart-line__qty">' +
              '<button type="button" data-cart="dec" data-step="' +
              step +
              '" aria-label="Decrease quantity">&minus;</button>' +
              '<input type="number" min="' +
              minAttr +
              '" step="' +
              inputStep +
              '" value="' +
              line.qty +
              '" data-cart="input" aria-label="Quantity for ' +
              UI.escape(product.name) +
              '">' +
              '<button type="button" data-cart="inc" data-step="' +
              step +
              '" aria-label="Increase quantity">+</button>' +
              "</span>" +
              '<span class="cart-line__total text-tabular">' +
              Store.money(line.qty * Number(product.price)) +
              "</span>" +
              '<button class="cart-line__remove" type="button" data-cart="remove" aria-label="Remove ' +
              UI.escape(product.name) +
              '" title="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>' +
              "</div>"
            );
          })
          .join("");
      }

      if ($(cfg.cartCountId)) {
        var count = state.items.length;
        $(cfg.cartCountId).textContent = count + (count === 1 ? " item" : " items");
      }

      renderSummary();
    }

    function syncInputsFromState() {
      if ($(cfg.customerId)) $(cfg.customerId).value = state.customer || "";
      if ($(cfg.customerPhoneId)) $(cfg.customerPhoneId).value = state.customerPhone || "";
      if ($(cfg.discountId)) $(cfg.discountId).value = String(state.discount || 0);
      if ($(cfg.paymentId)) $(cfg.paymentId).value = state.payment || "Cash";
      if ($(cfg.statusId)) $(cfg.statusId).value = state.paymentStatus || "Completed";
      syncChoiceGroup(cfg.paymentGroupId, state.payment || "Cash");
      if ($(cfg.cashId)) $(cfg.cashId).value = state.cashReceived || "";
    }

    function notifyChange() {
      if (typeof cfg.onCartChange === "function") {
        cfg.onCartChange();
      }
    }

    function removeLine(productId) {
      state.items = state.items.filter(function (line) {
        return line.productId !== productId;
      });
      persist();
      renderCart();
      notifyChange();
    }

    function setCartQty(productId, qty, options) {
      var product = Store.findProduct(productId);
      var line = cartLine(productId);
      if (!product || !line) return;

      var opts = options || {};
      var numeric = Number(qty);

      if (opts.liveTyping) {
        if (qty === "" || !isFinite(numeric) || numeric <= 0) {
          return;
        }
      }

      var stockInfo = availableForCart(product);
      var max = stockInfo.max;
      var minimum = product.sellByWeight ? 0.01 : 1;
      var next = product.sellByWeight ? roundWeight(numeric) : Math.floor(numeric);

      if (!isFinite(next) || next <= 0) {
        if (opts.liveTyping) return;
        removeLine(productId);
        return;
      }

      if (next > max) {
        next = max;
        UI.toast(
          "Only " +
            Store.number(max) +
            " " +
            unitLabel(product, max) +
            " of " +
            product.name +
            " is available.",
          { type: "warning", title: "Not enough stock" }
        );
      }

      if (next <= 0) {
        removeLine(productId);
        return;
      }

      if (next < minimum) next = Math.min(minimum, max);
      if (!product.sellByWeight) next = Math.round(next);

      line.qty = next;
      persist();

      if (opts.liveTyping) {
        var lineEl = document.querySelector('.cart-line[data-line="' + CSS.escape(productId) + '"]');
        if (lineEl) {
          var totalEl = lineEl.querySelector(".cart-line__total");
          if (totalEl) totalEl.textContent = Store.money(line.qty * Number(product.price));
        }
        renderSummary();
        notifyChange();
        return;
      }

      renderCart();
      notifyChange();
    }

    function addToCart(productId, qty) {
      var product = Store.findProduct(productId);
      if (!product) return false;
      if (Store.expiryState(product).key === "expired") {
        UI.toast(product.name + " has expired and cannot be sold.", {
          type: "danger",
          title: "Expired product",
        });
        return false;
      }

      var amount = product.sellByWeight
        ? roundWeight(qty)
        : Math.max(1, Math.floor(Number(qty) || 0));
      if (!amount || amount <= 0) return false;

      var existing = cartLine(productId);
      var next = (existing ? existing.qty : 0) + amount;
      var available = availableForCart(product).max;

      if (next > available + 0.000001) {
        UI.toast(
          "Only " +
            Store.number(available) +
            " " +
            unitLabel(product, available) +
            " of " +
            product.name +
            " is available.",
          { type: "warning", title: "Not enough stock" }
        );
        return false;
      }

      if (existing) {
        existing.qty = product.sellByWeight ? roundWeight(next) : next;
      } else {
        state.items.push({ productId: productId, qty: amount });
      }

      persist();
      renderCart();
      notifyChange();
      UI.toast(
        product.name +
          " added (" +
          Store.number(amount) +
          " " +
          unitLabel(product, amount) +
          ").",
        { type: "success", title: "Added to cart", delay: 2200 }
      );
      return true;
    }

    function clearCart(silent) {
      state = defaultState();
      persist();
      syncInputsFromState();
      renderCart();
      notifyChange();
      if (!silent) {
        UI.toast("The current sale was cleared.", { type: "info", delay: 2000 });
      }
    }

    /* ----------------------------- Receipts ----------------------------- */

    function receiptRow(label, value, className) {
      return (
        '<div class="receipt__row' +
        (className ? " " + className : "") +
        '"><span>' +
        label +
        "</span><span>" +
        value +
        "</span></div>"
      );
    }

    function receiptValues(txn, tendered, change) {
      if (txn.payment !== "Cash") return { paid: null, change: null };
      var paid = tendered != null ? tendered : Number(txn.amountTendered) || 0;
      if (paid <= 0) return { paid: null, change: null };
      var due = change != null ? change : Number(txn.changeDue);
      if (!isFinite(due)) due = paid - Number(txn.total || 0);
      return { paid: paid, change: Math.max(0, due) };
    }

    function receiptBody(txn, tendered, change) {
      var settings = Store.data.settings;
      var cash = receiptValues(txn, tendered, change);
      var items = (txn.items || [])
        .map(function (item) {
          return (
            '<div class="receipt__item">' +
            '<div class="receipt__item-name">' +
            UI.escape(item.name) +
            "</div>" +
            receiptRow(
              Store.number(item.qty) +
                " " +
                UI.escape(Store.unitLabel(item.unit || "", item.qty)) +
                " &times; " +
                Store.money(item.price),
              Store.money(item.qty * item.price)
            ) +
            "</div>"
          );
        })
        .join("");

      return (
        '<div class="receipt">' +
        '<div class="receipt__brand">' +
        '<img src="' +
        UI.escape(Store.url("assets/images/guinhawa-logo.png")) +
        '" alt="" width="52" height="52">' +
        "<div><strong>" +
        UI.escape(settings.businessName || "Guinhawa Poultry Supply") +
        "</strong>" +
        "<span>" +
        UI.escape(settings.address || "") +
        "</span><span>" +
        UI.escape(settings.phone || "") +
        "</span></div>" +
        "</div>" +
        '<div class="receipt__title">SALES RECEIPT</div>' +
        '<div class="receipt__divider"></div>' +
        receiptRow("Transaction no.", UI.escape(txn.invoice)) +
        receiptRow("Date &amp; time", UI.escape(Store.formatDateTime(txn.date))) +
        receiptRow("Cashier", UI.escape(txn.cashier || "-")) +
        receiptRow("Customer name", UI.escape(txn.customer || "Walk-in Customer")) +
        (txn.customerPhone
          ? receiptRow("Phone", UI.escape(txn.customerPhone))
          : "") +
        receiptRow("Order type", UI.escape(txn.orderType || "Walk-in")) +
        '<div class="receipt__divider"></div>' +
        '<div class="receipt__head"><span>ITEM / QTY &times; PRICE</span><span>AMOUNT</span></div>' +
        items +
        '<div class="receipt__divider"></div>' +
        receiptRow("Subtotal", Store.money(txn.subtotal)) +
        (Number(txn.discount) > 0
          ? receiptRow("Discount", "&minus;" + Store.money(txn.discount))
          : "") +
        receiptRow("Payment method", UI.escape(txn.payment || "Cash")) +
        receiptRow(
          "Payment status",
          txn.status === "Pending"
            ? "PENDING"
            : txn.status === "Cancelled"
              ? "CANCELLED"
              : txn.status === "Void"
                ? "VOID"
                : txn.status === "Refunded"
                  ? "REFUNDED"
                  : "PAID"
        ) +
        receiptRow("TOTAL AMOUNT", Store.money(txn.total), "receipt__row--total") +
        (cash.paid != null
          ? '<div class="receipt__divider"></div>' +
            receiptRow("Amount received", Store.money(cash.paid)) +
            receiptRow("Change", Store.money(cash.change))
          : "") +
        '<div class="receipt__divider"></div>' +
        '<div class="receipt__foot">' +
        UI.escape(settings.receiptFooter || "Thank you for your business!") +
        "<br>Sales receipt &middot; no tax computation" +
        "</div>" +
        "</div>"
      );
    }

    function canManageSale(txn) {
      var user = Store.getSession() || Store.getCurrentUser();
      if (!user || !txn) return false;
      if (user.role === "Admin") return true;
      return !txn.staffId || String(txn.staffId) === String(user.employeeId || "");
    }

    function pendingSales() {
      return (Store.data.transactions || []).filter(function (txn) {
        return txn.status === "Pending";
      });
    }

    function receiptStatusBadge(status) {
      if (status === "Completed") return "success";
      if (status === "Cancelled" || status === "Void") return "danger";
      return "warning";
    }

    function renderPendingBadge() {
      var countEl = $(cfg.pendingCountId);
      if (!countEl) return;
      var count = pendingSales().length;
      countEl.textContent = String(count);
      countEl.classList.toggle("d-none", count === 0);
    }

    function renderPendingList() {
      var host = $(cfg.pendingListId);
      if (!host) return;
      var rows = pendingSales();
      if (!rows.length) {
        host.innerHTML =
          '<div class="empty-state py-4">' +
          '<div class="empty-state__icon"><i class="bi bi-check2-circle" aria-hidden="true"></i></div>' +
          "<h6>No pending orders</h6>" +
          "<p>All advance and pending orders have been settled or cancelled.</p>" +
          "</div>";
        return;
      }

      host.innerHTML = rows
        .map(function (txn) {
          var itemSummary = (txn.items || [])
            .map(function (item) {
              return (
                Store.number(item.qty) +
                " " +
                Store.unitLabel(item.unit || "", item.qty) +
                " " +
                item.name
              );
            })
            .join(", ");
          var allowed = canManageSale(txn);
          var actions = allowed
            ? '<div class="d-flex flex-wrap gap-2 mt-2">' +
              '<button type="button" class="btn btn-brand btn-sm" data-pending-action="Completed" data-pending-id="' +
              UI.escape(txn.id) +
              '"><i class="bi bi-check2-circle" aria-hidden="true"></i> Mark paid</button>' +
              '<button type="button" class="btn btn-danger-soft btn-sm" data-pending-action="Cancelled" data-pending-id="' +
              UI.escape(txn.id) +
              '"><i class="bi bi-x-circle" aria-hidden="true"></i> Cancel order</button>' +
              "</div>"
            : '<div class="text-app-muted mt-2" style="font-size:.78rem">Recorded by ' +
              UI.escape(txn.cashier || "another cashier") +
              "</div>";

          return (
            '<div class="border rounded-3 p-3 mb-2">' +
            '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2">' +
            '<div>' +
            '<div class="fw-semibold">' +
            UI.escape(txn.invoice) +
            " &middot; " +
            UI.escape(txn.customer || "Walk-in Customer") +
            "</div>" +
            '<div class="text-app-muted" style="font-size:.8rem">' +
            UI.escape(Store.formatDateTime(txn.date)) +
            " &middot; " +
            UI.escape(txn.payment || "Cash") +
            (txn.customerPhone ? " &middot; " + UI.escape(txn.customerPhone) : "") +
            "</div>" +
            "</div>" +
            '<div class="text-end">' +
            '<div class="fw-semibold text-tabular">' +
            Store.money(txn.total) +
            "</div>" +
            UI.statusBadge("Pending", "warning") +
            "</div>" +
            "</div>" +
            (itemSummary
              ? '<div class="text-app-muted mt-2" style="font-size:.82rem">' +
                UI.escape(itemSummary) +
                "</div>"
              : "") +
            actions +
            "</div>"
          );
        })
        .join("");
    }

    function updatePendingSaleStatus(txnId, nextStatus, opts) {
      var txn = (Store.data.transactions || []).find(function (item) {
        return item.id === txnId;
      });
      if (!txn) {
        UI.toast("That order could not be found. Refreshing list.", { type: "warning" });
        if (Store.reload && Store.reload()) {
          renderPendingBadge();
          renderPendingList();
        }
        return;
      }

      var isCancel = nextStatus === "Cancelled";
      UI.confirm({
        title: isCancel ? "Cancel this pending order?" : "Mark as paid?",
        message: isCancel
          ? "Cancel pending order " +
            txn.invoice +
            " for " +
            (txn.customer || "Walk-in Customer") +
            "? Deducted stock will be restored automatically and logged as a return adjustment."
          : "Confirm payment was received for " +
            txn.invoice +
            "? Stock was already deducted when the sale was recorded.",
        confirmLabel: isCancel ? "Cancel order" : "Mark paid",
        variant: isCancel ? "danger" : "brand",
        icon: isCancel ? "bi-x-circle" : "bi-check2-circle",
      }).then(function (confirmed) {
        if (!confirmed) return;
        var result = Store.setTransactionStatus(txn.id, nextStatus);
        if (!result.ok) {
          UI.toast(result.message, { type: "danger", title: "Status not updated" });
          return;
        }
        broadcastStockChange(isCancel ? "sale-cancelled" : "sale-completed");
        fillCustomers();
        renderPendingBadge();
        renderPendingList();
        renderCart();
        notifyChange();
        if (UI.refreshBadges) UI.refreshBadges();

        var fresh = (Store.data.transactions || []).find(function (item) {
          return item.id === txn.id;
        });
        if (opts && opts.refreshReceipt && fresh) {
          showReceipt(fresh, null, null);
        }

        UI.toast(
          txn.invoice +
            (isCancel ? " was cancelled and stock was restored." : " is now paid."),
          {
            type: isCancel ? "warning" : "success",
            title: isCancel ? "Order cancelled" : "Status updated",
            delay: 4200,
          }
        );
      });
    }

    function openPendingModal() {
      var modalEl = $(cfg.pendingModalId);
      if (!modalEl) return;
      if (Store.reload) Store.reload();
      fillCustomers();
      renderPendingBadge();
      renderPendingList();
      renderCart();
      notifyChange();
      bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    function showReceipt(txn, tendered, change) {
      if (!txn) return;
      lastSale = { transaction: txn, tendered: tendered, change: change };

      if ($(cfg.receiptTitleId)) $(cfg.receiptTitleId).textContent = txn.invoice;
      if ($(cfg.receiptSubId)) {
        $(cfg.receiptSubId).innerHTML =
          Store.formatDateTime(txn.date) +
          " &middot; " +
          UI.statusBadge(txn.status, receiptStatusBadge(txn.status));
      }
      if ($(cfg.receiptBodyId)) {
        $(cfg.receiptBodyId).innerHTML = receiptBody(txn, tendered, change);
      }
      if ($(cfg.receiptCancelId)) {
        var showCancel = txn.status === "Pending" && canManageSale(txn);
        $(cfg.receiptCancelId).classList.toggle("d-none", !showCancel);
      }

      bootstrap.Modal.getOrCreateInstance($(cfg.receiptModalId)).show();
    }

    function printReceipt() {
      if (!lastSale || !lastSale.transaction) return;
      var txn = lastSale.transaction;
      var win = window.open("", "_blank", "width=420,height=720");
      if (!win) {
        UI.toast("Allow pop-ups to print the receipt.", { type: "warning" });
        return;
      }
      var style =
        "@page{size:80mm auto;margin:0}" +
        "*{box-sizing:border-box}" +
        "body{font-family:'Courier New',Consolas,monospace;font-size:12px;line-height:1.4;color:#111;margin:0 auto;padding:6mm;width:80mm;background:#fff}" +
        ".receipt{width:100%}" +
        ".receipt__brand{display:flex;align-items:center;gap:8px;text-align:left}" +
        ".receipt__brand img{width:44px;height:44px;object-fit:contain}" +
        ".receipt__brand strong{display:block;font-size:13px;letter-spacing:.4px}" +
        ".receipt__brand span{display:block;font-size:9px;color:#444}" +
        ".receipt__title{text-align:center;font-weight:700;letter-spacing:1px;margin:6px 0}" +
        ".receipt__divider{border-top:1px dashed #555;margin:6px 0}" +
        ".receipt__row{display:flex;justify-content:space-between;gap:8px;font-size:11px;margin:2px 0}" +
        ".receipt__row span:last-child{text-align:right;white-space:nowrap}" +
        ".receipt__head{display:flex;justify-content:space-between;font-size:9px;font-weight:700;border-bottom:1px solid #999;padding-bottom:3px}" +
        ".receipt__item{margin:4px 0}" +
        ".receipt__item-name{font-size:11px;font-weight:600}" +
        ".receipt__foot{text-align:center;font-size:10px;margin-top:8px}" +
        "@media print{body{padding:4mm}.no-print{display:none}}";
      win.document.write(
        "<!DOCTYPE html><html><head><meta charset='utf-8'><title>" +
          UI.escape(txn.invoice) +
          "</title><style>" +
          style +
          "</style></head><body>" +
          receiptBody(txn, lastSale.tendered, lastSale.change) +
          "</body></html>"
      );
      win.document.close();
      win.focus();
      var triggerPrint = function () {
        try {
          win.focus();
          win.print();
        } catch (error) {
          /* user can print manually from the preview window */
        }
      };
      if (win.document.readyState === "complete") {
        window.setTimeout(triggerPrint, 80);
      } else {
        win.addEventListener("load", triggerPrint, { once: true });
      }
    }

    /* ----------------------------- Checkout ----------------------------- */

    function completeSale() {
      pruneStaleItems(true);
      if (!state.items.length) {
        UI.toast("Add at least one product before completing the sale.", {
          type: "warning",
          title: "Cart is empty",
        });
        if ($(cfg.searchId)) $(cfg.searchId).focus();
        return;
      }

      for (var i = 0; i < state.items.length; i++) {
        var cartItem = state.items[i];
        var cartProduct = Store.findProduct(cartItem.productId);
        if (!cartProduct) {
          UI.toast("A product in this cart is no longer available.", {
            type: "danger",
            title: "Catalog changed",
          });
          renderCart();
          notifyChange();
          return;
        }
        if (Store.expiryState(cartProduct).key === "expired") {
          UI.toast(cartProduct.name + " has expired and cannot be sold. Remove it from the cart.", {
            type: "danger",
            title: "Expired product",
          });
          renderCart();
          notifyChange();
          return;
        }
        var available = availableForCart(cartProduct).max;
        if (cartItem.qty > available + 0.000001) {
          UI.toast(
            "Only " +
              Store.number(available) +
              " " +
              unitLabel(cartProduct, available) +
              " of " +
              cartProduct.name +
              " is available.",
            { type: "danger", title: "Not enough stock" }
          );
          notifyChange();
          return;
        }
      }

      var method = paymentMethod();
      var status = paymentStatus();
      var amountDue = total();
      var tendered = status === "Pending" ? 0 : method === "Cash" ? cashReceived() : amountDue;

      if (amountDue <= 0) {
        UI.toast("The sale total must be greater than zero.", {
          type: "warning",
          title: "Invalid total",
        });
        return;
      }

      if (status !== "Pending" && method === "Cash" && tendered < amountDue) {
        if ($(cfg.changeId)) $(cfg.changeId).classList.add("is-short");
        UI.toast(
          "Cash received (" +
            Store.money(tendered) +
            ") is less than the total (" +
            Store.money(amountDue) +
            ").",
          { type: "danger", title: "Insufficient cash" }
        );
        if ($(cfg.cashId)) $(cfg.cashId).focus();
        return;
      }

      var phoneInput = $(cfg.customerPhoneId);
      var phoneValue = phoneInput ? phoneInput.value.trim() : "";
      if (phoneValue && (!/^[0-9+()\s-]{7,40}$/.test(phoneValue) || (phoneValue.match(/\d/g) || []).length < 7)) {
        if (phoneInput) {
          phoneInput.classList.add("is-invalid");
          phoneInput.focus();
        }
        UI.toast("Enter a valid phone number with at least 7 digits.", {
          type: "warning",
          title: "Invalid phone number",
        });
        return;
      }
      if (phoneInput) phoneInput.classList.remove("is-invalid");

      var button = $(cfg.checkoutId);
      var currentUser = Store.getCurrentUser();
      var snapshot = {
        customer:
          ($(cfg.customerId) ? $(cfg.customerId).value.trim() : "") ||
          "Walk-in Customer",
        customerPhone: $(cfg.customerPhoneId)
          ? $(cfg.customerPhoneId).value.trim()
          : "",
        cashierId: currentUser ? currentUser.id : "",
        payment: method,
        status: status,
        discount: discountValue(),
        amountTendered: tendered,
        items: state.items.map(function (line) {
          return { productId: line.productId, qty: line.qty };
        }),
      };
      var cartSig = JSON.stringify({
        items: snapshot.items,
        discount: snapshot.discount,
        payment: snapshot.payment,
        customer: snapshot.customer,
        customerPhone: snapshot.customerPhone,
      });
      if (!state.pendingTxnId || state.pendingTxnSig !== cartSig) {
        state.pendingTxnId = "WEB-" + Store.uid("txn").toUpperCase();
        state.pendingTxnSig = cartSig;
      }
      snapshot.transactionId = state.pendingTxnId;
      UI.busy(button, true, status === "Pending" ? "Recording pending sale\u2026" : "Completing sale\u2026");

      var result = Store.addTransaction(snapshot);
      UI.busy(button, false);

      if (!result.ok) {
        UI.toast(result.message, { type: "danger", title: "Sale not recorded" });
        return;
      }

      state.pendingTxnId = "";
      state.pendingTxnSig = "";
      var change = status === "Pending" || method !== "Cash" ? null : round(tendered - amountDue);
      clearCart(true);
      broadcastStockChange("sale-completed");
      renderPendingBadge();
      if (UI.refreshBadges) UI.refreshBadges();
      if (typeof cfg.onAfterCheckout === "function") {
        cfg.onAfterCheckout(result);
      }

      UI.toast(
        result.transaction.invoice +
          (status === "Pending" ? " recorded with payment pending for " : " completed for ") +
          Store.money(result.transaction.total) +
          ".",
          { type: status === "Pending" ? "warning" : "success", title: status === "Pending" ? "Pending sale recorded" : "Sale recorded", delay: 4000 }
        );

        if (result.openedSacks && result.openedSacks.length) {
          var summary = result.openedSacks
            .map(function (entry) {
              return (
                entry.product_name +
                " (" +
                entry.sacks_opened +
                " " +
                entry.sack_unit +
                " \u2192 +" +
                Store.number(entry.kg_added) +
                " " +
                entry.kg_unit +
                ")"
              );
            })
            .join(", ");
          UI.toast("Opened sack for depleted retail stock: " + summary + ".", {
            type: "info",
            title: "Sack opened",
            delay: 5200,
          });
        }

        window.setTimeout(function () {
          showReceipt(result.transaction, tendered, change);
        }, 320);
    }

    function fillCustomers() {
      var list = $(cfg.customerListId);
      if (!list) return;
      var seen = {};
      var names = [];
      Store.data.transactions.forEach(function (txn) {
        var name = String(txn.customer || "").trim();
        if (!name || seen[name.toLowerCase()]) return;
        seen[name.toLowerCase()] = true;
        names.push(name);
      });
      list.innerHTML = names
        .slice(0, 12)
        .map(function (name) {
          return '<option value="' + UI.escape(name) + '"></option>';
        })
        .join("");
    }

    function bindEvents() {
      if ($(cfg.cartItemsId)) {
        $(cfg.cartItemsId).addEventListener("click", function (event) {
          var button = event.target.closest("[data-cart]");
          if (!button) return;
          var lineEl = button.closest("[data-line]");
          if (!lineEl) return;
          var productId = lineEl.getAttribute("data-line");
          var line = cartLine(productId);
          if (!line) return;
          var action = button.getAttribute("data-cart");

          if (action === "remove") {
            removeLine(productId);
          } else if (action === "inc") {
            setCartQty(productId, line.qty + Number(button.getAttribute("data-step") || 1));
          } else if (action === "dec") {
            setCartQty(productId, line.qty - Number(button.getAttribute("data-step") || 1));
          }
        });

        $(cfg.cartItemsId).addEventListener("input", function (event) {
          var input = event.target.closest('[data-cart="input"]');
          if (!input) return;
          var lineEl = input.closest("[data-line]");
          if (!lineEl) return;
          setCartQty(lineEl.getAttribute("data-line"), input.value, { liveTyping: true });
        });

        $(cfg.cartItemsId).addEventListener("change", function (event) {
          var input = event.target.closest('[data-cart="input"]');
          if (!input) return;
          var lineEl = input.closest("[data-line]");
          if (!lineEl) return;
          setCartQty(lineEl.getAttribute("data-line"), input.value);
        });
      }

      if ($(cfg.customerId)) {
        $(cfg.customerId).addEventListener("input", function () {
          state.customer = this.value;
          persist();
        });
      }

      if ($(cfg.customerPhoneId)) {
        $(cfg.customerPhoneId).addEventListener("input", function () {
          state.customerPhone = this.value;
          persist();
        });
      }

      if ($(cfg.discountId)) {
        $(cfg.discountId).addEventListener("input", function () {
          state.discount = Math.max(0, Number(this.value) || 0);
          persist();
          renderSummary();
        });
        $(cfg.discountId).addEventListener("blur", function () {
          var value = Number(this.value);
          var cap = subtotal();
          if (!isFinite(value) || value < 0) value = 0;
          var clamped = Math.min(round(value), cap);
          this.value = String(clamped);
          state.discount = clamped;
          persist();
          renderSummary();
        });
      }

      if ($(cfg.cashId)) {
        $(cfg.cashId).addEventListener("input", function () {
          state.cashReceived = this.value;
          persist();
          renderChange();
        });
      }

      bindChoiceGroup(cfg.paymentGroupId, cfg.paymentId, function (value) {
        var paymentChanged = state.payment !== value;
        state.payment = value;
        if (paymentChanged) {
          state.paymentStatus = value === "GCash" ? "Pending" : "Completed";
          if ($(cfg.statusId)) $(cfg.statusId).value = state.paymentStatus;
        }
        persist();
        renderChange();
      });

      if ($(cfg.gcashQrShowId)) {
        $(cfg.gcashQrShowId).addEventListener("click", function () {
          var qr = (Store.data.settings && Store.data.settings.gcashQr) || "";
          var modalElement = $(cfg.gcashQrModalId);
          var modalImage = $(cfg.gcashQrModalImageId);
          if (!qr) {
            UI.toast("Ask an Admin to upload a GCash QR in Settings.", {
              type: "warning",
              title: "GCash QR not configured",
            });
            return;
          }
          if (!modalElement || !modalImage || !window.bootstrap || !window.bootstrap.Modal) {
            UI.toast("The GCash QR viewer could not be opened. Please reload the page.", {
              type: "danger",
              title: "QR viewer unavailable",
            });
            return;
          }
          modalImage.src = qr;
          window.bootstrap.Modal.getOrCreateInstance(modalElement).show();
        });
      }

      if ($(cfg.statusId)) {
        $(cfg.statusId).addEventListener("change", function () {
          if (paymentMethod() === "GCash") {
            this.value = "Pending";
            state.paymentStatus = "Pending";
            persist();
            renderSummary();
            return;
          }
          state.paymentStatus = this.value === "Pending" ? "Pending" : "Completed";
          persist();
          renderSummary();
        });
      }

      if ($(cfg.clearId)) {
        $(cfg.clearId).addEventListener("click", function () {
          if (!state.items.length) {
            UI.toast("The cart is already empty.", { type: "info", delay: 1800 });
            return;
          }
          UI.confirm({
            title: "Clear the current sale?",
            message: "All items, the discount, and any cash entered will be removed from this cart.",
            confirmLabel: "Clear cart",
            variant: "danger",
            icon: "bi-trash3",
          }).then(function (confirmed) {
            if (confirmed) clearCart();
          });
        });
      }

      if ($(cfg.mobileJumpId)) {
        $(cfg.mobileJumpId).addEventListener("click", function () {
          var cart = document.querySelector(".pos-cart");
          if (!cart) return;
          cart.scrollIntoView({ behavior: "smooth", block: "start" });
          cart.classList.add("is-flash");
          window.setTimeout(function () {
            cart.classList.remove("is-flash");
          }, 1200);
        });
      }

      if ($(cfg.checkoutId)) {
        $(cfg.checkoutId).addEventListener("click", completeSale);
      }

      if ($(cfg.printReceiptId)) {
        $(cfg.printReceiptId).addEventListener("click", printReceipt);
      }

      if ($(cfg.receiptCancelId)) {
        $(cfg.receiptCancelId).addEventListener("click", function () {
          if (!lastSale || !lastSale.transaction) return;
          updatePendingSaleStatus(lastSale.transaction.id, "Cancelled", { refreshReceipt: true });
        });
      }

      if ($(cfg.pendingBtnId)) {
        $(cfg.pendingBtnId).addEventListener("click", openPendingModal);
      }

      if ($(cfg.pendingListId)) {
        $(cfg.pendingListId).addEventListener("click", function (event) {
          var btn = event.target.closest("[data-pending-action]");
          if (!btn) return;
          updatePendingSaleStatus(
            btn.getAttribute("data-pending-id"),
            btn.getAttribute("data-pending-action")
          );
        });
      }
    }

    function bindRemoteSync() {
      if (!syncChannel) return;
      var pendingSync = false;
      function applyRemoteSync() {
        pendingSync = false;
        if (!Store.reload || !Store.reload()) return;
        fillCustomers();
        renderPendingBadge();
        var pendingModal = $(cfg.pendingModalId);
        if (pendingModal && pendingModal.classList.contains("show")) {
          renderPendingList();
        }
        renderCart();
        notifyChange();
        if (UI.refreshBadges) UI.refreshBadges();
      }
      syncChannel.addEventListener("message", function () {
        if (document.hidden) {
          pendingSync = true;
          return;
        }
        applyRemoteSync();
      });
      document.addEventListener("visibilitychange", function () {
        if (!document.hidden && pendingSync) {
          applyRemoteSync();
        }
      });
    }

    function init() {
      pruneStaleItems(true);
      fillCustomers();
      renderPendingBadge();
      syncInputsFromState();
      renderCart();
      bindEvents();
      bindRemoteSync();
    }

    return {
      init: init,
      addToCart: addToCart,
      cartQty: cartQty,
      availableForCart: availableForCart,
      renderCart: renderCart,
      showReceipt: showReceipt,
      fillCustomers: fillCustomers,
    };
  }

  function createOpenSackModal(opts) {
    var options = opts || {};
    var $ = function (id) {
      return document.getElementById(id);
    };
    var modalEl = $("openSackModal");
    if (!modalEl) {
      return { open: function () {} };
    }

    var activeKgProductId = null;
    var activeSackProductId = null;
    var activeCallback = null;

    function resolvePair(productOrId) {
      var product = typeof productOrId === "string" ? Store.findProduct(productOrId) : productOrId;
      if (!product) return null;
      var kgProduct = product.sellByWeight ? product : Store.findLinkedKg(product);
      var sackProduct = isSackUnit(product.unit) ? product : Store.findLinkedSack(product);
      if (!kgProduct || !sackProduct) return null;
      return { kg: kgProduct, sack: sackProduct };
    }

    function maxSacksAvailable(sackProduct) {
      if (!sackProduct) return 0;
      if (options.cart && typeof options.cart.availableForCart === "function") {
        return options.cart.availableForCart(sackProduct).max;
      }
      return Math.max(0, Math.floor(Number(sackProduct.qty) || 0));
    }

    function renderPreview() {
      var kgProduct = activeKgProductId ? Store.findProduct(activeKgProductId) : null;
      var sackProduct = activeSackProductId ? Store.findProduct(activeSackProductId) : null;
      if (!kgProduct || !sackProduct) return;

      var countEl = $("openSackCount");
      var kgEl = $("openSackKg");
      var confirmEl = $("openSackConfirm");
      var errEl = $("openSackError");
      var maxSacks = maxSacksAvailable(sackProduct);

      var count = countEl ? Math.floor(Number(countEl.value) || 0) : 0;
      var perSack = kgEl ? roundWeight(Number(kgEl.value) || 0) : 0;
      var totalAdded = count > 0 && perSack > 0 ? roundWeight(count * perSack) : 0;

      var openKg = Number(kgProduct.qty) || 0;
      var curSacks = Math.floor(Number(sackProduct.qty) || 0);
      var valid = count >= 1 && count <= maxSacks && perSack >= 0.1 && perSack <= 1000;

      if ($("openSackPreviewLabel")) {
        $("openSackPreviewLabel").textContent =
          Store.number(curSacks) +
          " \u2192 " +
          Store.number(Math.max(0, curSacks - Math.max(0, count))) +
          " " +
          Store.unitLabel(sackProduct.unit, curSacks) +
          " \u00B7 " +
          Store.number(openKg) +
          " \u2192 " +
          Store.number(roundWeight(openKg + totalAdded)) +
          " " +
          Store.unitLabel(kgProduct.unit, 2);
      }
      if ($("openSackPreviewKg")) {
        $("openSackPreviewKg").textContent = "+" + Store.number(totalAdded) + " kg";
      }

      if (countEl) countEl.classList.toggle("is-invalid", count < 1 || count > maxSacks);
      if (kgEl) kgEl.classList.toggle("is-invalid", perSack < 0.1 || perSack > 1000);
      if (errEl) {
        if (count < 1 || count > maxSacks) {
          errEl.textContent =
            maxSacks < 1
              ? "No sealed sacks are available to open."
              : "Enter between 1 and " + Store.number(maxSacks) + " sacks.";
          errEl.style.display = "block";
        } else if (perSack < 0.1 || perSack > 1000) {
          errEl.textContent = "Enter how many kg are in 1 sack (between 0.1 and 1000, e.g. 25 or 50).";
          errEl.style.display = "block";
        } else {
          errEl.style.display = "none";
        }
      }
      if (confirmEl) confirmEl.disabled = !valid;

      document.querySelectorAll("#openSackKgPresets .weight-preset").forEach(function (btn) {
        btn.classList.toggle("active", Number(btn.getAttribute("data-sack-kg")) === perSack);
      });
    }

    function open(productOrId, afterOpenCallback) {
      var pair = resolvePair(productOrId);
      if (!pair) {
        UI.toast("Link a companion Sack/Bag and Kilogram unit on this product first.", {
          type: "warning",
          title: "Cannot open sack",
        });
        return;
      }

      var maxSacks = maxSacksAvailable(pair.sack);
      if (maxSacks < 1) {
        UI.toast("No sealed sacks of " + pair.sack.baseName + " are left to open.", {
          type: "warning",
          title: "Out of sacks",
        });
        return;
      }

      activeKgProductId = pair.kg.id;
      activeSackProductId = pair.sack.id;
      activeCallback = typeof afterOpenCallback === "function" ? afterOpenCallback : null;

      if ($("openSackName")) $("openSackName").textContent = pair.kg.baseName || pair.kg.name;
      if ($("openSackMeta")) {
        $("openSackMeta").textContent =
          Store.number(pair.kg.qty) +
          " " +
          unitLabel(pair.kg) +
          " open \u00B7 " +
          Store.number(maxSacks) +
          " " +
          unitLabel(pair.sack, maxSacks) +
          " sealed";
      }
      var img = $("openSackProduct") ? $("openSackProduct").querySelector("img") : null;
      if (img) img.src = Store.productImage(pair.kg);

      if ($("openSackCount")) {
        $("openSackCount").value = "1";
        $("openSackCount").max = String(maxSacks);
      }
      if ($("openSackKg")) {
        var known = Number(pair.kg.sackWeightKg) || Number(pair.sack.sackWeightKg) || 0;
        $("openSackKg").value = known > 0 ? String(known) : "";
      }

      renderPreview();
      bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    function submit() {
      var kgProduct = activeKgProductId ? Store.findProduct(activeKgProductId) : null;
      var sackProduct = activeSackProductId ? Store.findProduct(activeSackProductId) : null;
      if (!kgProduct || !sackProduct) return;

      var count = $("openSackCount") ? Math.floor(Number($("openSackCount").value) || 0) : 0;
      var perSack = $("openSackKg") ? roundWeight(Number($("openSackKg").value) || 0) : 0;
      var maxSacks = maxSacksAvailable(sackProduct);
      if (count < 1 || count > maxSacks || perSack <= 0) {
        renderPreview();
        return;
      }

      var btn = $("openSackConfirm");
      UI.busy(btn, true, "Opening\u2026");
      var result = Store.openSack(sackProduct.productId, count, perSack);
      UI.busy(btn, false);

      if (!result.ok) {
        UI.toast(result.message, { type: "danger", title: "Could not open sack" });
        return;
      }

      var opened = result.opened;
      broadcastStockChange("sack-opened");
      bootstrap.Modal.getOrCreateInstance(modalEl).hide();
      UI.toast(
        "Opened " +
          Store.number(opened ? opened.sacks_opened : count) +
          " " +
          (opened ? opened.sack_unit : "sack") +
          " of " +
          (kgProduct.baseName || kgProduct.name) +
          " (+" +
          Store.number(opened ? opened.kg_added : roundWeight(count * perSack)) +
          " kg added to Retail / POS).",
        { type: "success", title: "Sack opened", delay: 3800 }
      );

      var freshKg = Store.findProduct(activeKgProductId);
      var freshSack = Store.findProduct(activeSackProductId);
      if (typeof options.onAfterOpen === "function") {
        options.onAfterOpen(freshKg, freshSack, opened);
      }
      if (activeCallback) {
        activeCallback(freshKg, freshSack, opened);
      }
    }

    if ($("openSackCount")) $("openSackCount").addEventListener("input", renderPreview);
    if ($("openSackKg")) $("openSackKg").addEventListener("input", renderPreview);
    if ($("openSackKgPresets")) {
      $("openSackKgPresets").addEventListener("click", function (event) {
        var btn = event.target.closest("[data-sack-kg]");
        if (!btn) return;
        if ($("openSackKg")) $("openSackKg").value = btn.getAttribute("data-sack-kg");
        renderPreview();
      });
    }
    if ($("openSackConfirm")) $("openSackConfirm").addEventListener("click", submit);
    modalEl.addEventListener("hidden.bs.modal", function () {
      activeKgProductId = null;
      activeSackProductId = null;
      activeCallback = null;
    });

    return { open: open };
  }

  window.GuinhawaPosCart = {
    isSackUnit: isSackUnit,
    round: round,
    roundWeight: roundWeight,
    unitLabel: unitLabel,
    syncChoiceGroup: syncChoiceGroup,
    bindChoiceGroup: bindChoiceGroup,
    createController: createController,
    createOpenSackModal: createOpenSackModal,
  };
})(window, document);
