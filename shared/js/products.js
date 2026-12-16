/* ==========================================================================
   GUINHAWA — Products catalog
   ========================================================================== */

(function (window, document) {
  "use strict";

  var Store = window.GuinhawaStore;
  var UI = window.GuinhawaUI;
  if (!Store || !UI) return;

  var $ = function (id) {
    return document.getElementById(id);
  };

  var IMAGES = [
    { file: "feed-sack.svg", label: "Feed sack" },
    { file: "egg-tray.svg", label: "Egg tray" },
    { file: "chick.svg", label: "Chick" },
    { file: "hen.svg", label: "Hen" },
    { file: "vitamins.svg", label: "Vitamins" },
    { file: "drinker.svg", label: "Drinker" },
    { file: "feeder.svg", label: "Feeder" },
    { file: "rice-hull.svg", label: "Rice hull" },
    { file: "generic.svg", label: "Generic" },
  ];

  var CATEGORY_IMAGE = {
    Accessories: "drinker.svg",
    "Cat Food": "feed-sack.svg",
    "Dog Food": "feed-sack.svg",
    Feeds: "feed-sack.svg",
    Medicine: "vitamins.svg",
  };

  var state = {
    search: UI.param("q"),
    category: "",
    stock: "",
    status: "",
  };

  var editingId = null;
  var modalSession = 0;
  var imageTouched = false;
  var uploadedImagePath = "";
  var uploadedImageFile = null;
  var previewObjectUrl = "";
  var managedCategories = [];
  var session = Store.getSession();
  var canManage = !session || session.role !== "Cashier";

  /* ------------------------------- Rendering ------------------------------ */

  function allProducts() {
    return (Store.data.products || []).concat(Store.data.archivedProducts || []);
  }

  /** Categories are managed in MySQL; the catalog is only a fallback. */
  function categoryOptions() {
    var set = {};
    (managedCategories || []).forEach(function (category) {
      if (category.name && category.active !== false) set[category.name] = true;
    });
    allProducts().forEach(function (product) {
      if (product.category) set[product.category] = true;
    });
    return Object.keys(set).sort(function (a, b) {
      return a.localeCompare(b);
    });
  }

  function supplierName(product) {
    var supplier = Store.findSupplier(product.supplierId);
    return supplier ? supplier.name : "Not linked";
  }

  function imageViewerUrl(source, name) {
    return Store.url(
      "admin/product-image.php?src=" +
        encodeURIComponent(source) +
        "&name=" +
        encodeURIComponent(name || "Product image")
    );
  }

  function filteredProducts() {
    var q = state.search.trim().toLowerCase();
    return Store.data.products.filter(function (product) {
      if (state.category && product.category !== state.category) return false;
      if (state.status && product.status !== state.status) return false;
      if (state.stock && Store.stockState(product).key !== state.stock) return false;
      if (!q) return true;
      var haystack = [
        product.name,
        product.sku,
        product.category,
        product.description,
        supplierName(product),
      ]
        .join(" ")
        .toLowerCase();
      return haystack.indexOf(q) > -1;
    });
  }

  function renderStats() {
    var products = Store.data.products;
    var categories = {};
    products.forEach(function (p) {
      categories[p.category] = true;
    });
    $("statProductCount").textContent = Store.number(products.length);
    $("statCategoryCount").textContent = Store.number(Object.keys(categories).length);
    $("statRetailValue").textContent = Store.money(Store.retailValue());
    $("statNeedsReorder").textContent = Store.number(Store.lowStockCount());
  }

  function renderChips() {
    var host = $("categoryChips");
    if (!host) return;

    var counts = {};
    Store.data.products.forEach(function (product) {
      counts[product.category] = (counts[product.category] || 0) + 1;
    });

    var categories = categoryOptions();
    if (state.category && categories.indexOf(state.category) === -1) {
      state.category = "";
    }

    var chips = [
      '<button class="category-chip' + (state.category ? "" : " is-active") + '" type="button" data-category="" aria-pressed="' + (state.category ? "false" : "true") + '">' +
        '<i class="bi bi-grid-fill" aria-hidden="true"></i> All products' +
        '<span class="category-chip__count">' + Store.number(Store.data.products.length) + "</span>" +
        "</button>",
    ];

    categories.forEach(function (category) {
      var active = state.category === category;
      chips.push(
        '<button class="category-chip' + (active ? " is-active" : "") + '" type="button" data-category="' + UI.escape(category) + '" aria-pressed="' + (active ? "true" : "false") + '">' +
          UI.escape(category) +
          '<span class="category-chip__count">' + Store.number(counts[category] || 0) + "</span>" +
          "</button>"
      );
    });

    host.innerHTML = chips.join("");
  }

  function renderTable() {
    var tbody = $("productsBody");
    var rows = filteredProducts();

    if (!rows.length) {
      tbody.innerHTML = UI.emptyRow(
        9,
        "bi-box-seam",
        "No products match",
        "Adjust the search or filters, or add a new product to the catalog."
      );
    } else {
      tbody.innerHTML = rows
        .map(function (product) {
          var stock = Store.stockState(product);
          var statusVariant = product.status === "Active" ? "success" : "neutral";
          var productImage = Store.productImage(product);
          var imageChangeControl = canManage
            ? '<label class="product-thumb-change" title="Change ' + UI.escape(product.name) + ' image">' +
              '<input class="product-thumb-change__input" type="file" data-product-image-id="' + UI.escape(product.id) + '" accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp" aria-label="Change image for ' + UI.escape(product.name) + '">' +
              '<i class="bi bi-camera-fill" aria-hidden="true"></i>' +
              "</label>"
            : "";
          return (
            '<tr data-id="' + UI.escape(product.id) + '">' +
            "<td>" +
            '<div class="product-cell">' +
            '<div class="product-thumb-wrap">' +
            '<a class="product-thumb-button" href="' + UI.escape(imageViewerUrl(productImage, product.name)) + '" target="_blank" rel="noopener" aria-label="Open ' + UI.escape(product.name) + ' image preview">' +
            '<img class="product-thumb" src="' + UI.escape(productImage) + '" alt="" width="42" height="42">' +
            "</a>" + imageChangeControl +
            "</div>" +
            "<div>" +
            '<span class="cell-strong">' + UI.escape(product.name) + "</span>" +
            '<span class="cell-sub">' + UI.escape(product.sku) + " &middot; " + UI.escape(product.unit) + "</span>" +
            "</div></div></td>" +
            "<td>" + UI.escape(product.category) + "</td>" +
            "<td><span class=\"cell-sub\">" +
            (product.receivedDate ? UI.escape(Store.formatDate(product.receivedDate)) : "&mdash;") +
            "</span></td>" +
            '<td class="text-end text-tabular">' + Store.money(product.price) + "</td>" +
            '<td class="text-end text-tabular text-app-muted">' + Store.money(product.cost) + "</td>" +
            '<td data-sort-value="' + Number(product.qty) + '">' +
            '<span class="qty ' + (stock.key === "ok" ? "" : "qty--" + stock.key) + '">' +
            Store.number(product.qty) + " " + UI.escape(Store.unitLabel(product.unit, product.qty)) + "</span>" +
            '<div class="mt-1">' + UI.statusBadge(stock.label, stock.badge) + "</div>" +
            '<span class="cell-sub mt-1">' +
            (product.manufacturedDate ? "Manufactured " + UI.escape(Store.formatDate(product.manufacturedDate)) + " · " : "") +
            (product.expiry ? "Expires " + UI.escape(Store.formatDate(product.expiry)) : "No expiry") +
            "</span>" +
            "</td>" +
            '<td class="text-truncate" style="max-width:170px">' + UI.escape(supplierName(product)) + "</td>" +
            "<td>" + UI.statusBadge(product.status, statusVariant) + "</td>" +
            '<td class="text-end text-nowrap">' +
            (canManage
              ? '<button class="btn btn-icon" type="button" data-edit="' + UI.escape(product.id) + '" title="Edit ' + UI.escape(product.name) + '" aria-label="Edit product"><i class="bi bi-pencil"></i></button> ' +
                '<a class="btn btn-icon btn-icon--success" href="' + UI.areaHref("inventory.php?panel=in&product=" + encodeURIComponent(product.id)) + '" title="Stock in" aria-label="Stock in"><i class="bi bi-box-arrow-in-down"></i></a> ' +
                '<button class="btn btn-icon btn-icon--danger" type="button" data-delete="' + UI.escape(product.id) + '" title="Delete product" aria-label="Delete product"><i class="bi bi-trash3"></i></button>'
              : '<span class="cell-sub">View only</span>') +
            "</td></tr>"
          );
        })
        .join("");
    }

    $("productResultCount").textContent =
      Store.number(rows.length) + (rows.length === 1 ? " product" : " products");
    $("productsFoot").textContent =
      "Showing " + Store.number(rows.length) + " of " + Store.number(Store.data.products.length) + " products";
  }

  function renderAll() {
    renderStats();
    renderChips();
    renderTable();
  }

  /* --------------------------------- Modal -------------------------------- */

  function buildImagePicker() {
    var host = $("imagePicker");
    host.innerHTML = IMAGES.map(function (image, index) {
      return (
        '<label class="image-choice">' +
        '<input type="radio" name="productImage" value="' + image.file + '"' + (index === IMAGES.length - 1 ? " checked" : "") + ">" +
        '<span class="image-choice__box">' +
        '<img src="' + Store.url("shared/assets/products/" + image.file) + '" alt="">' +
        "<span>" + UI.escape(image.label) + "</span>" +
        "</span></label>"
      );
    }).join("");
  }

  function fillSelect(select, values, selected) {
    select.innerHTML = values
      .map(function (value) {
        return '<option value="' + UI.escape(value) + '"' + (value === selected ? " selected" : "") + ">" + UI.escape(value) + "</option>";
      })
      .join("");
  }

  function selectImage(file) {
    var inputs = document.querySelectorAll('#imagePicker input[name="productImage"]');
    for (var i = 0; i < inputs.length; i += 1) {
      if (inputs[i].value === String(file)) {
        inputs[i].checked = true;
        return;
      }
    }
  }

  function updateImagePreview(source) {
    if (previewObjectUrl) {
      URL.revokeObjectURL(previewObjectUrl);
      previewObjectUrl = "";
    }
    renderImagePreview(source);
  }

  function renderImagePreview(source) {
    var host = $("imagePreview");
    if (!host) return;
    if (source) {
      host.href = imageViewerUrl(source, "Product image");
      host.target = "_blank";
      host.rel = "noopener";
    } else {
      host.removeAttribute("href");
    }
    host.innerHTML = source
      ? '<img src="' + UI.escape(source) + '" alt="Product image preview">'
      : '<i class="bi bi-image" aria-hidden="true"></i>';
  }

  function previewImageFile(file) {
    if (previewObjectUrl) URL.revokeObjectURL(previewObjectUrl);
    previewObjectUrl = URL.createObjectURL(file);
    renderImagePreview(previewObjectUrl);
  }

  function validImageFile(file) {
    if (file.size > 2 * 1024 * 1024) {
      UI.toast("Images must be 2 MB or smaller.", { type: "warning", title: "Image too large" });
      return false;
    }
    var supportedMime = /^image\/(png|jpeg|webp)$/i.test(file.type || "");
    var supportedExtension = /\.(png|jpe?g|webp)$/i.test(file.name || "");
    if (!supportedMime && !supportedExtension) {
      UI.toast("Only PNG, JPG and WebP images are allowed.", { type: "warning", title: "Invalid format" });
      return false;
    }
    return true;
  }

  function uploadSelectedImage() {
    var input = $("productImageFile");
    if (!input || !input.files || !input.files.length) {
      UI.toast("Choose a PNG, JPG or WebP image first.", { type: "warning", title: "No image selected" });
      return;
    }
    var file = input.files[0];
    if (!validImageFile(file)) return;
    previewImageFile(file);
    var button = $("uploadImageBtn");
    var activeSession = modalSession;
    UI.busy(button, true, "Uploading…");
    Store.uploadImage(file).then(function (result) {
      UI.busy(button, false);
      if (activeSession !== modalSession) return;
      if (!result.ok) {
        UI.toast(result.message, { type: "danger", title: "Upload failed" });
        return;
      }
      uploadedImagePath = result.path;
      uploadedImageFile = file;
      selectImage(result.path);
      updateImagePreview(result.path);
      imageTouched = true;
      UI.toast("Image uploaded. Save the product to apply it.", { title: "Upload complete" });
    });
  }

  function changeCatalogImage(input) {
    var file = input.files && input.files[0];
    if (!file) return;
    input.value = "";
    if (!validImageFile(file)) return;

    var product = Store.findProduct(input.getAttribute("data-product-image-id"));
    var wrapper = input.closest(".product-thumb-wrap");
    var image = wrapper ? wrapper.querySelector(".product-thumb") : null;
    var imageLink = wrapper ? wrapper.querySelector(".product-thumb-button") : null;
    var control = input.closest(".product-thumb-change");
    if (!product || !image || !imageLink || !control) {
      UI.toast("Could not find this product image.", { type: "danger", title: "Image not changed" });
      return;
    }

    var previousSource = image.src;
    var previousLink = imageLink.href;
    var previewSource = URL.createObjectURL(file);
    image.src = previewSource;
    imageLink.href = imageViewerUrl(previewSource, product.name);
    input.disabled = true;
    control.classList.add("is-uploading");
    control.setAttribute("aria-busy", "true");

    Store.uploadImage(file).then(function (upload) {
      if (!upload.ok) {
        image.src = previousSource;
        imageLink.href = previousLink;
        UI.toast(upload.message, { type: "danger", title: "Upload failed" });
        return;
      }

      var saved = Store.updateProductImage(product.productId, upload.path);
      if (!saved.ok) {
        image.src = previousSource;
        imageLink.href = previousLink;
        UI.toast(saved.message, { type: "danger", title: "Image not changed" });
        return;
      }

      renderAll();
      UI.refreshBadges();
      UI.toast(product.name + " image was updated.", { title: "Image saved" });
    }).then(function () {
      URL.revokeObjectURL(previewSource);
      input.disabled = false;
      control.classList.remove("is-uploading");
      control.removeAttribute("aria-busy");
    });
  }

  function applyCategories(saved, selected) {
    managedCategories = saved.categories || [];
    if ($("productCategory")) {
      fillSelect($("productCategory"), categoryOptions(), selected || $("productCategory").value);
    }
    renderChips();
    renderCategoryList();
  }

  function addNewCategory() {
    var name = window.prompt("New category name:", "");
    if (name === null) return;
    saveNewCategory(name);
  }

  function saveNewCategory(name) {
    name = String(name || "").trim();
    if (!name) {
      UI.toast("Enter a category name.", { type: "warning", title: "No name" });
      return;
    }
    var saved = Store.saveCategory({ name: name });
    if (!saved.ok) {
      UI.toast(saved.message, { type: "danger", title: "Category not saved" });
      return;
    }
    applyCategories(saved, name);
    if ($("categoryName")) $("categoryName").value = "";
    UI.toast("Category added.", { title: "Saved" });
  }

  function renderCategoryList() {
    var host = $("categoryList");
    if (!host) return;
    if (!managedCategories.length) {
      host.innerHTML = '<div class="alert-app mb-0"><i class="bi bi-info-circle" aria-hidden="true"></i><div>No categories yet.</div></div>';
      return;
    }
    host.innerHTML = managedCategories.map(function (category) {
      var inUse = allProducts().some(function (product) {
        return product.category === category.name;
      });
      return (
        '<div class="list-group-item d-flex align-items-center gap-2">' +
        '<span class="cell-strong flex-grow-1">' + UI.escape(category.name) + "</span>" +
        (inUse ? '<span class="cell-sub">In use</span>' : "") +
        '<button class="btn btn-icon" type="button" data-category-edit="' + Number(category.id) + '" title="Rename"><i class="bi bi-pencil"></i></button>' +
        '<button class="btn btn-icon btn-icon--danger" type="button" data-category-delete="' + Number(category.id) + '" title="Delete"><i class="bi bi-trash3"></i></button>' +
        "</div>"
      );
    }).join("");
  }

  function editCategory(id) {
    var category = managedCategories.find(function (item) { return Number(item.id) === Number(id); });
    if (!category) return;
    var name = window.prompt("Rename category:", category.name);
    if (name === null || name.trim() === category.name) return;
    var saved = Store.saveCategory({ name: name.trim(), active: category.active }, id);
    if (!saved.ok) {
      UI.toast(saved.message, { type: "danger", title: "Category not saved" });
      return;
    }
    applyCategories(saved, name.trim());
    UI.toast("Category renamed.", { title: "Saved" });
  }

  function deleteCategory(id) {
    var category = managedCategories.find(function (item) { return Number(item.id) === Number(id); });
    if (!category) return;
    UI.confirm({
      title: "Delete category?",
      message: "Remove " + category.name + " from the category list? Products using it must be moved first.",
      confirmLabel: "Delete",
      variant: "danger",
      icon: "bi-trash3",
    }).then(function (confirmed) {
      if (!confirmed) return;
      var saved = Store.deleteCategory(id);
      if (!saved.ok) {
        UI.toast(saved.message, { type: "danger", title: "Category not deleted" });
        return;
      }
      applyCategories(saved);
      UI.toast("Category deleted.", { title: "Deleted" });
    });
  }

  function isSackUnit(unit) {
    return /^(sack|bag)$/i.test(String(unit || ""));
  }

  function syncDualUnitUI(keepSecondUnit) {
    var box = $("dualUnitBox");
    var toggle = $("productHasDualUnit");
    var fields = $("dualUnitFields");
    var unitEl = $("productUnit");
    var secondUnitEl = $("productSecondUnit");
    var secondQtyEl = $("productSecondQty");
    if (!box || !toggle || !fields || !unitEl) return;

    var primary = unitEl.value;
    var eligible = primary === "kg" || isSackUnit(primary);
    box.classList.toggle("d-none", !eligible);
    if (!eligible) {
      toggle.checked = false;
      fields.classList.add("d-none");
      return;
    }

    if (!keepSecondUnit && secondUnitEl) {
      secondUnitEl.value = primary === "kg" ? "sack" : "kg";
    }
    fields.classList.toggle("d-none", !toggle.checked);
    if (secondQtyEl && secondUnitEl) {
      secondQtyEl.step = secondUnitEl.value === "kg" ? "0.001" : "1";
    }
  }

  function syncUnitSteps(keepSecondUnit) {
    var isKg = $("productUnit").value === "kg";
    ["productQty", "productMinStock"].forEach(function (id) {
      var field = $(id);
      if (!field) return;
      field.step = isKg ? "0.001" : "1";
    });
    if ($("qtyHelp")) {
      $("qtyHelp").textContent = editingId
        ? "Stock is adjusted from Inventory so every movement is logged."
        : isKg
          ? "Opening stock in kilograms. Decimals are allowed."
          : "Opening stock for this new product.";
    }
    syncDualUnitUI(!!keepSecondUnit);
  }

  function openModal(productId) {
    modalSession += 1;
    editingId = productId || null;
    imageTouched = false;
    uploadedImagePath = "";
    uploadedImageFile = null;
    if ($("productImageFile")) $("productImageFile").value = "";
    var form = $("productForm");
    form.reset();
    form.classList.remove("was-validated");
    $("productQty").disabled = false;
    if ($("productSecondQty")) $("productSecondQty").disabled = false;
    if ($("productHasDualUnit")) $("productHasDualUnit").checked = false;
    if ($("productSackWeight")) $("productSackWeight").value = "";
    if ($("productSecondPrice")) $("productSecondPrice").value = "";
    if ($("productSecondQty")) $("productSecondQty").value = "0";

    fillSelect($("productCategory"), categoryOptions(), "Feeds");
    // Supplier select needs supplier ids as option values.
    $("productSupplier").innerHTML =
      '<option value="">No supplier linked</option>' +
      Store.data.suppliers
        .map(function (supplier) {
          return '<option value="' + UI.escape(supplier.id) + '">' + UI.escape(supplier.name) + "</option>";
        })
        .join("");

    if (productId) {
      var product = Store.findProduct(productId);
      if (!product) return;
      $("productModalTitle").textContent = "Edit product";
      $("productName").value = product.baseName || product.name;
      $("productSku").value = product.sku;
      fillSelect($("productCategory"), categoryOptions(), product.category);
      $("productUnit").value = product.unit;
      $("productCost").value = product.cost;
      $("productPrice").value = product.price;
      $("productMinStock").value = product.minStock;
      $("productQty").value = product.qty;
      $("productQty").disabled = true;
      $("qtyHelp").textContent = "Stock is adjusted from Inventory so every movement is logged.";
      $("productSupplier").value = product.supplierId || "";
      $("productStatus").value = product.status || "Active";
      if ($("productManufactured")) $("productManufactured").value = product.manufacturedDate || "";
      $("productExpiry").value = product.expiry || "";
      $("productReceived").value = product.receivedDate || "";
      $("productDescription").value = product.description || "";
      uploadedImagePath = product.image && /^(?:https?:\/\/|\/|data:image\/(?:png|jpeg|jpg|webp);base64,)/i.test(product.image) ? product.image : "";
      selectImage(uploadedImagePath || product.image || "generic.svg");
      updateImagePreview(uploadedImagePath || Store.productImage(product));
      imageTouched = true;

      var sibling = (Store.data.products || []).find(function (candidate) {
        return candidate.productId === product.productId && candidate.variant !== product.variant;
      });
      if ($("productSackWeight")) {
        $("productSackWeight").value = product.sackWeightKg > 0 ? String(product.sackWeightKg) : "";
      }
      if (sibling && $("productHasDualUnit")) {
        $("productHasDualUnit").checked = true;
        if ($("productSecondUnit")) $("productSecondUnit").value = sibling.unit;
        if ($("productSecondPrice")) $("productSecondPrice").value = sibling.price;
        if ($("productSecondQty")) {
          $("productSecondQty").value = sibling.qty;
          $("productSecondQty").disabled = true;
        }
      }
      syncUnitSteps(!!sibling);
      syncDualUnitUI(true);
    } else {
      $("productModalTitle").textContent = "Add product";
      $("productQty").value = 0;
      $("qtyHelp").textContent = "Opening stock for this new product.";
      $("productStatus").value = "Active";
      if ($("productManufactured")) $("productManufactured").value = "";
      $("productReceived").value = "";
      selectImage("generic.svg");
      updateImagePreview(Store.url("shared/assets/products/generic.svg"));
      syncUnitSteps(false);
    }

    bootstrap.Modal.getOrCreateInstance($("productModal")).show();
  }

  function validateForm() {
    var form = $("productForm");
    var valid = form.checkValidity();

    var name = $("productName").value.trim();
    var sku = $("productSku").value.trim();
    var editingProduct = editingId ? Store.findProduct(editingId) : null;
    var skuTaken = Store.data.products.some(function (product) {
      if (product.id === editingId) return false;
      if (editingProduct && product.productId === editingProduct.productId) return false;
      return product.sku.toLowerCase() === sku.toLowerCase();
    });

    if (!name) valid = false;
    if (!sku || skuTaken) valid = false;
    if (Number($("productCost").value) < 0) valid = false;
    if (Number($("productPrice").value) < 0) valid = false;
    if (Number($("productMinStock").value) < 0) valid = false;
    if (Number($("productQty").value) < 0) valid = false;

    var hasDual = $("productHasDualUnit") && $("productHasDualUnit").checked;
    if (hasDual) {
      var primaryUnit = $("productUnit").value;
      var secondUnit = $("productSecondUnit") ? $("productSecondUnit").value : "";
      var sackWeight = Number($("productSackWeight") ? $("productSackWeight").value : 0);
      var secondPrice = Number($("productSecondPrice") ? $("productSecondPrice").value : 0);
      if (!secondUnit || secondUnit === primaryUnit) {
        valid = false;
        UI.toast("Companion unit must be different from the primary selling unit.", {
          type: "warning",
          title: "Invalid companion unit",
        });
      } else if (!(sackWeight > 0) || sackWeight > 1000) {
        valid = false;
        UI.toast("Enter the number of kilograms per sack (0.1 to 1000, e.g. 50) so sacks can open into retail kg.", {
          type: "warning",
          title: "Invalid kg per sack",
        });
      } else if (!(secondPrice >= 0)) {
        valid = false;
      }
    }

    var mfgDate = $("productManufactured") ? $("productManufactured").value : "";
    var recvDate = $("productReceived") ? $("productReceived").value : "";
    var expDate = $("productExpiry") ? $("productExpiry").value : "";
    var today = Store.todayISO();
    if (mfgDate && mfgDate > today) {
      valid = false;
      UI.toast("Manufacture date cannot be in the future.", { type: "warning", title: "Invalid date" });
    } else if (mfgDate && recvDate && recvDate < mfgDate) {
      valid = false;
      UI.toast("Date item received cannot be earlier than the manufacture date.", { type: "warning", title: "Invalid date" });
    } else if (mfgDate && expDate && expDate < mfgDate) {
      valid = false;
      UI.toast("Expiration date cannot be earlier than the manufacture date.", { type: "warning", title: "Invalid date" });
    } else if (recvDate && expDate && expDate < recvDate) {
      valid = false;
      UI.toast("Expiration date cannot be earlier than the date received.", { type: "warning", title: "Invalid date" });
    }

    form.classList.add("was-validated");

    if (skuTaken) {
      $("productSku").setCustomValidity("This SKU is already used.");
      $("productSku").classList.add("is-invalid");
      UI.toast("That SKU is already assigned to another product.", {
        type: "warning",
        title: "Duplicate SKU",
      });
    } else {
      $("productSku").setCustomValidity("");
      $("productSku").classList.remove("is-invalid");
    }

    return valid;
  }

  function collectForm() {
    var chosen = document.querySelector('#imagePicker input[name="productImage"]:checked');
    var isKg = $("productUnit").value === "kg";
    var whole = function (value) {
      var number = Math.max(0, Number(value) || 0);
      return isKg ? Store.roundQty(number) : Math.floor(number);
    };
    var hasDual = !!($("productHasDualUnit") && $("productHasDualUnit").checked);
    var secondUnit = hasDual && $("productSecondUnit") ? $("productSecondUnit").value : "";
    var secondIsKg = secondUnit === "kg";
    var secondQtyRaw = hasDual && $("productSecondQty") ? Math.max(0, Number($("productSecondQty").value) || 0) : 0;
    return {
      name: $("productName").value.trim(),
      sku: $("productSku").value.trim().toUpperCase(),
      category: $("productCategory").value,
      unit: $("productUnit").value,
      cost: Number($("productCost").value) || 0,
      price: Number($("productPrice").value) || 0,
      minStock: whole($("productMinStock").value),
      qty: whole($("productQty").value),
      hasSecondVariant: hasDual,
      secondUnit: secondUnit,
      secondPrice: hasDual && $("productSecondPrice") ? Number($("productSecondPrice").value) || 0 : 0,
      secondQty: secondIsKg ? Store.roundQty(secondQtyRaw) : Math.floor(secondQtyRaw),
      sackWeightKg: hasDual && $("productSackWeight") ? Math.max(0, Number($("productSackWeight").value) || 0) : undefined,
      supplierId: $("productSupplier").value,
      status: $("productStatus").value,
      manufacturedDate: $("productManufactured") ? $("productManufactured").value || "" : "",
      expiry: $("productExpiry").value || "",
      receivedDate: $("productReceived").value || "",
      sellByWeight: isKg,
      description: $("productDescription").value.trim(),
      image: uploadedImagePath || (chosen ? chosen.value : "generic.svg"),
    };
  }

  function saveProduct(event) {
    event.preventDefault();
    if (!validateForm()) return;

    var values = collectForm();
    var button = $("saveProductBtn");
    var fileInput = $("productImageFile");
    var file = fileInput && fileInput.files && fileInput.files[0];
    var targetEditingId = editingId;
    var activeSession = modalSession;

    if (file && uploadedImageFile !== file) {
      if (!validImageFile(file)) return;
      UI.busy(button, true, "Uploading image…");
      Store.uploadImage(file).then(function (upload) {
        if (activeSession !== modalSession) {
          UI.busy(button, false);
          return;
        }
        if (!upload.ok) {
          UI.busy(button, false);
          UI.toast(upload.message, { type: "danger", title: "Upload failed" });
          return;
        }
        uploadedImagePath = upload.path;
        uploadedImageFile = file;
        values.image = upload.path;
        saveProductValues(values, button, targetEditingId);
      });
      return;
    }

    saveProductValues(values, button, targetEditingId);
  }

  function saveProductValues(values, button, targetEditingId) {
    UI.busy(button, true, "Saving product…");
    var result = Store.saveProduct(values, targetEditingId);
    UI.busy(button, false);

    if (!result.ok) {
      UI.toast(result.message, { type: "danger", title: "Product not saved" });
      return;
    }

    if (targetEditingId) {
      UI.toast(values.name + " was updated.", { title: "Product saved" });
    } else {
      UI.toast(values.name + " was added to the catalog.", { title: "Product created" });
    }

    bootstrap.Modal.getOrCreateInstance($("productModal")).hide();
    renderAll();
    UI.refreshBadges();
  }

  function deleteProduct(id) {
    var product = Store.findProduct(id);
    if (!product) return;
    var linkedSales = Store.data.transactions.filter(function (txn) {
      return txn.items.some(function (item) {
        return item.productId === id;
      });
    }).length;

    UI.confirm({
      title: "Archive product?",
      message:
        "Remove " + product.name + " from the catalog? " +
        (linkedSales
          ? linkedSales + " past sale(s) keep their recorded name and price."
          : "This cannot be undone from this page."),
      confirmLabel: "Archive product",
      icon: "bi-trash3",
    }).then(function (confirmed) {
      if (!confirmed) return;
      var result = Store.archiveProduct(id);
      if (!result.ok) {
        UI.toast(result.message, { type: "danger", title: "Product not archived" });
        return;
      }
      renderAll();
      UI.refreshBadges();
      UI.toast(product.name + " was archived.", {
        type: "warning",
        title: "Product archived",
      });
    });
  }

  /* --------------------------------- Export ------------------------------- */

  function exportProducts() {
    var rows = filteredProducts().map(function (product) {
      return [
        product.name,
        product.sku,
        product.category,
        product.unit,
        product.cost.toFixed(2),
        product.price.toFixed(2),
        product.qty,
        product.minStock,
        Store.stockState(product).label,
        product.status,
        supplierName(product),
      ];
    });

    UI.exportCSV(
      "guinhawa-products-" + Store.todayISO() + ".csv",
      ["Product", "SKU", "Category", "Unit", "Cost", "Selling price", "Stock", "Minimum stock", "Stock status", "Catalog status", "Supplier"],
      rows
    );
    UI.toast("Product CSV exported.", { type: "info", title: "Export ready" });
  }

  /* --------------------------------- Events ------------------------------- */

  function bindEvents() {
    var debouncedRender = UI.debounce(function () {
      renderTable();
    }, 160);

    $("productSearch").addEventListener("input", function (event) {
      state.search = event.target.value;
      debouncedRender();
    });

    if ($("categoryChips")) {
      $("categoryChips").addEventListener("click", function (event) {
        var chip = event.target.closest("[data-category]");
        if (!chip) return;
        state.category = chip.getAttribute("data-category") || "";
        renderChips();
        renderTable();
      });
    }

    $("stockFilter").addEventListener("change", function (event) {
      state.stock = event.target.value;
      renderTable();
    });

    $("statusFilter").addEventListener("change", function (event) {
      state.status = event.target.value;
      renderTable();
    });

    $("clearFilters").addEventListener("click", function () {
      state = { search: "", category: "", stock: "", status: "" };
      $("productSearch").value = "";
      $("stockFilter").value = "";
      $("statusFilter").value = "";
      renderChips();
      renderTable();
    });

    $("addProductBtn").addEventListener("click", function () {
      openModal(null);
    });

    $("exportProducts").addEventListener("click", exportProducts);

    $("productForm").addEventListener("submit", saveProduct);

    $("productCategory").addEventListener("change", function (event) {
      if (editingId || imageTouched) return;
      selectImage(CATEGORY_IMAGE[event.target.value] || "generic.svg");
    });

    $("productUnit").addEventListener("change", syncUnitSteps);
    if ($("productHasDualUnit")) {
      $("productHasDualUnit").addEventListener("change", function () {
        syncDualUnitUI(true);
      });
    }
    if ($("productSecondUnit")) {
      $("productSecondUnit").addEventListener("change", function () {
        syncDualUnitUI(true);
      });
    }

    $("imagePicker").addEventListener("change", function () {
      imageTouched = true;
      var chosen = document.querySelector('#imagePicker input[name="productImage"]:checked');
      if (chosen) {
        uploadedImagePath = "";
        uploadedImageFile = null;
        if ($("productImageFile")) $("productImageFile").value = "";
        updateImagePreview(Store.productImage({ image: chosen.value }));
      }
    });

    if ($("uploadImageBtn")) $("uploadImageBtn").addEventListener("click", uploadSelectedImage);
    if ($("addCategoryBtn")) $("addCategoryBtn").addEventListener("click", addNewCategory);

    if ($("categoryForm")) {
      $("categoryForm").addEventListener("submit", function (event) {
        event.preventDefault();
        saveNewCategory($("categoryName").value);
      });
    }
    if ($("categoryList")) {
      $("categoryList").addEventListener("click", function (event) {
        var edit = event.target.closest("[data-category-edit]");
        if (edit) return editCategory(edit.getAttribute("data-category-edit"));
        var del = event.target.closest("[data-category-delete]");
        if (del) deleteCategory(del.getAttribute("data-category-delete"));
      });
    }
    if ($("productImageFile")) {
      $("productImageFile").addEventListener("change", function (event) {
        var file = event.target.files && event.target.files[0];
        if (!file) return;
        if (!validImageFile(file)) {
          event.target.value = "";
          return;
        }
        uploadedImagePath = "";
        uploadedImageFile = null;
        imageTouched = true;
        previewImageFile(file);
      });
    }

    $("productsBody").addEventListener("click", function (event) {
      var editButton = event.target.closest("[data-edit]");
      if (editButton) {
        openModal(editButton.getAttribute("data-edit"));
        return;
      }
      var deleteButton = event.target.closest("[data-delete]");
      if (deleteButton) {
        deleteProduct(deleteButton.getAttribute("data-delete"));
      }
    });
    $("productsBody").addEventListener("change", function (event) {
      var input = event.target.closest("[data-product-image-id]");
      if (input) changeCatalogImage(input);
    });

    $("productModal").addEventListener("hidden.bs.modal", function () {
      modalSession += 1;
      editingId = null;
      $("productForm").classList.remove("was-validated");
      if ($("productSku")) {
        $("productSku").setCustomValidity("");
        $("productSku").classList.remove("is-invalid");
      }
      if (previewObjectUrl) {
        URL.revokeObjectURL(previewObjectUrl);
        previewObjectUrl = "";
      }
    });
  }

  /* ---------------------------------- Init -------------------------------- */

  function init() {
    managedCategories = Store.productCategories() || [];
    buildImagePicker();
    renderAll();
    renderCategoryList();
    bindEvents();

    if (!canManage) {
      var addButton = $("addProductBtn");
      if (addButton) addButton.classList.add("d-none");
    }

    $("productSearch").value = state.search;

    if (canManage && UI.param("new") === "1") {
      window.setTimeout(function () {
        openModal(null);
      }, 200);
    }

    if (state.search) {
      // Re-apply so the initial query is highlighted in the count.
      renderTable();
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})(window, document);
