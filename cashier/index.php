<?php require __DIR__ . '/../shared/guard.php'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#00291c">
  <meta name="description" content="Guinhawa Poultry Supply retail point of sale.">
  <title>Retail / POS &middot; Guinhawa Admin</title>

  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/theme-init.js?v=cleanup-20261122-2')) ?>"></script>
  <link rel="icon" type="image/png" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('assets/images/guinhawa-logo.png')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap5/css/bootstrap.min.css')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap-icons/bootstrap-icons.min.css')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/css/style.css?v=pos-customer-layout-20261202-2')) ?>">
</head>
<body data-area="cashier" data-page="cashier-dashboard">
  <a class="skip-link" href="#mainContent">Skip to content</a>

  <div id="sidebarRoot"></div>
  <div id="offcanvasRoot"></div>

  <div class="app-main">
    <div id="topbarRoot"></div>

    <main class="page-content" id="mainContent">
      <div class="page-head">
        <div>
          <div class="page-eyebrow"><i class="bi bi-cart3" aria-hidden="true"></i> Retail / POS</div>
          <h1 class="page-title">Retail / POS</h1>
          <p class="page-sub">
            Sell retail items by kilogram, peso amount (minimum &#8369;20), or per unit.
            Your cart stays saved if you switch to Sacks / Whole Bags.
          </p>
        </div>
        <div class="page-actions">
          <span class="badge-soft" id="cashierDate">&mdash;</span>
          <a class="btn btn-outline-app" href="sacks.php">
            <i class="bi bi-bag" aria-hidden="true"></i> Sell sacks
          </a>
          <a class="btn btn-outline-app" href="attendance.php">
            <i class="bi bi-calendar2-check" aria-hidden="true"></i> My attendance
          </a>
          <button class="btn btn-outline-app" type="button" id="posPendingBtn" aria-haspopup="dialog" aria-controls="posPendingModal">
            <i class="bi bi-clock-history" aria-hidden="true"></i> Pending orders
            <span class="pill-count d-none" id="posPendingCount">0</span>
          </button>
          <a class="btn btn-outline-app" href="transactions.php">
            <i class="bi bi-receipt-cutoff" aria-hidden="true"></i> All transactions
          </a>
        </div>
      </div>

      <div class="pos-layout mb-3">
        <section class="panel" aria-label="Product catalog">
          <div class="pos-toolbar">
            <div class="search-field">
              <i class="bi bi-search" aria-hidden="true"></i>
              <input class="form-control" type="search" id="posSearch" placeholder="Search products, SKU, or category" aria-label="Search products">
            </div>
            <span class="pill-count" id="posCount">0 products</span>
          </div>
          <div class="pos-categories" id="posCategories" role="group" aria-label="Product categories"></div>
          <div class="pos-grid" id="posGrid"></div>
        </section>

        <aside class="panel pos-cart" aria-label="Current sale">
          <div class="pos-cart__head">
            <h2 class="pos-cart__title"><i class="bi bi-bag-check" aria-hidden="true"></i> Current sale</h2>
            <div class="d-flex align-items-center gap-2">
              <span class="pos-cart__count" id="posCartCount">0 items</span>
              <button class="btn btn-icon" type="button" id="posClearCart" aria-label="Clear cart" title="Clear cart">
                <i class="bi bi-trash3" aria-hidden="true"></i>
              </button>
            </div>
          </div>

          <div class="pos-cart__items" id="posCartItems"></div>

          <div class="pos-summary">
            <div class="pos-summary__row">
              <span>Subtotal</span>
              <strong class="text-tabular" id="posSubtotal">&#8369;0.00</strong>
            </div>
            <div class="pos-summary__row">
              <label for="posDiscount">Discount</label>
              <span class="pos-discount-input">
                <span aria-hidden="true">&#8369;</span>
                <input class="pos-summary__discount" id="posDiscount" type="number" min="0" step="0.01" value="0" aria-label="Discount amount">
              </span>
            </div>
            <div class="pos-summary__row pos-summary__total">
              <span>Total</span>
              <strong class="text-tabular" id="posTotal">&#8369;0.00</strong>
            </div>
          </div>

          <div class="pos-customer-fields">
            <div>
              <label class="form-label" for="posCustomer">Customer name <span class="text-app-muted">(optional)</span></label>
              <input class="form-control form-control-sm" id="posCustomer" type="text" list="posCustomerOptions" maxlength="160" placeholder="Walk-in customer" autocomplete="name">
              <datalist id="posCustomerOptions"></datalist>
            </div>
            <div>
              <label class="form-label" for="posCustomerPhone">Phone number <span class="text-app-muted">(optional)</span></label>
              <input class="form-control form-control-sm" id="posCustomerPhone" type="tel" inputmode="tel" maxlength="40" pattern="[0-9+() -]{7,40}" title="Use 7 to 40 digits, spaces, dashes, parentheses or a leading plus sign" placeholder="e.g. 09xx xxx xxxx" autocomplete="tel">
            </div>
          </div>

          <div class="pos-payment">
            <div>
              <label class="form-label" for="posPaymentStatus">Payment status</label>
              <select class="form-select form-select-sm" id="posPaymentStatus">
                <option value="Completed">Paid</option>
                <option value="Pending">Pending</option>
              </select>
              <div class="form-text" id="posPaymentStatusHelp">Choose Pending only if payment has not been received.</div>
            </div>
            <div>
              <label class="form-label d-flex align-items-center justify-content-between">
                <span>Payment method</span>
                <span class="pos-payment__hint">Cash or GCash only</span>
              </label>
              <div class="pay-methods" id="posPaymentGroup" role="radiogroup" aria-label="Payment method">
                <button class="pay-method is-active" type="button" role="radio" aria-checked="true" data-value="Cash">
                  <span class="pay-method__icon"><i class="bi bi-cash-stack" aria-hidden="true"></i></span>
                  <span class="pay-method__body">
                    <span class="pay-method__name">Cash</span>
                    <span class="pay-method__meta">Counter payment</span>
                  </span>
                  <i class="bi bi-check-circle-fill pay-method__check" aria-hidden="true"></i>
                </button>
                <button class="pay-method" type="button" role="radio" aria-checked="false" data-value="GCash">
                  <span class="pay-method__icon"><i class="bi bi-phone" aria-hidden="true"></i></span>
                  <span class="pay-method__body">
                    <span class="pay-method__name">GCash</span>
                    <span class="pay-method__meta">Send via app</span>
                  </span>
                  <i class="bi bi-check-circle-fill pay-method__check" aria-hidden="true"></i>
                </button>
              </div>
              <input id="posPayment" type="hidden" value="Cash">
            </div>

            <div class="pos-cash-panel" id="posCashRow">
              <div class="pos-cash-panel__field">
                <label class="form-label" for="posCash">Cash received</label>
                <div class="pos-money-input">
                  <span aria-hidden="true">&#8369;</span>
                  <input class="form-control form-control-sm" id="posCash" type="number" min="0" step="0.01" placeholder="0.00">
                </div>
              </div>
              <div class="pos-change" id="posChange">
                <span>Change</span>
                <strong class="text-tabular" id="posChangeValue">&#8369;0.00</strong>
              </div>
            </div>

            <div class="pos-gcash-note d-none" id="posGcashNote">
              <i class="bi bi-shield-check" aria-hidden="true"></i>
              <span>Verify the full amount in your GCash account before marking the sale as paid.</span>
            </div>

            <div class="pos-gcash-qr d-none" id="posGcashQrPanel" aria-live="polite">
              <strong class="pos-gcash-qr__title"><i class="bi bi-qr-code" aria-hidden="true"></i> GCash QR ready</strong>
              <span class="pos-gcash-qr__instructions d-none" id="posGcashQrInstructions">Verify the full amount in GCash before marking the sale as paid.</span>
              <button class="btn btn-brand btn-sm pos-gcash-qr__show d-none" id="posGcashQrShow" type="button" aria-haspopup="dialog" aria-controls="posGcashQrModal">
                <i class="bi bi-arrows-angle-expand" aria-hidden="true"></i> Show GCash QR
              </button>
              <div class="pos-gcash-qr__empty d-none" id="posGcashQrEmpty">No GCash QR is configured. Ask an Admin to add one in Settings.</div>
            </div>

            <button class="btn btn-brand pos-checkout" type="button" id="posCheckout">
              <span id="posCheckoutLabel"><i class="bi bi-check2-circle" aria-hidden="true"></i> Complete sale</span>
              <span class="pos-checkout__total text-tabular" id="posCheckoutTotal">&#8369;0.00</span>
            </button>
          </div>
        </aside>
      </div>

      <div class="pos-mobile-bar" id="posMobileBar">
        <button class="pos-mobile-bar__jump" type="button" id="posMobileJump" aria-label="Review the current sale">
          <span class="pos-mobile-bar__icon">
            <i class="bi bi-bag-check" aria-hidden="true"></i>
            <span class="pos-mobile-bar__badge" id="posMobileCount">0</span>
          </span>
          <span class="pos-mobile-bar__body">
            <span class="pos-mobile-bar__label" id="posMobileLabel">Cart is empty</span>
            <span class="pos-mobile-bar__total text-tabular" id="posMobileTotal">&#8369;0.00</span>
          </span>
          <span class="pos-mobile-bar__cta">Review sale <i class="bi bi-arrow-right" aria-hidden="true"></i></span>
        </button>
      </div>

      <section class="panel mb-3">
        <div class="panel__header">
          <div>
            <h2 class="panel__title"><i class="bi bi-graph-up" aria-hidden="true"></i> Sales analytics</h2>
            <p class="panel__sub" id="posAnalyticsSub">Completed POS transactions only</p>
          </div>
          <div class="d-flex flex-wrap gap-2 align-items-center">
            <input class="form-control form-control-sm" type="date" id="posAnalyticsFrom" aria-label=" Analytics from date" style="width:150px">
            <input class="form-control form-control-sm" type="date" id="posAnalyticsTo" aria-label="Analytics to date" style="width:150px">
            <button class="btn btn-outline-app btn-sm" type="button" id="posAnalyticsApply"><i class="bi bi-funnel" aria-hidden="true"></i> Apply</button>
          </div>
        </div>
        <div class="panel__body">
          <div class="row g-2 mb-3" id="posAnalyticsStats"></div>
          <div id="posAnalyticsChart"></div>
          <div class="mt-3" id="posAnalyticsTop"></div>
        </div>
      </section>

    </main>

    <div id="footerRoot"></div>
  </div>

  <!-- Weight selection modal (feeds) -->
  <div class="modal fade" id="weightModal" tabindex="-1" aria-labelledby="weightModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <div class="d-flex align-items-center gap-3">
            <div class="modal-icon"><i class="bi bi-basket" aria-hidden="true"></i></div>
            <div>
              <h2 class="modal-title" id="weightModalTitle">Sell by kg or amount</h2>
              <div class="text-app-muted" style="font-size:.8rem">Kilograms or pesos &middot; minimum &#8369;20 per sale</div>
            </div>
          </div>
          <button type="button" class="btn-close btn-close-app" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <div class="alert-row mb-3" id="weightProduct">
            <img class="product-thumb" src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('assets/images/guinhawa-logo.png')) ?>" alt="" width="46" height="46">
            <div class="alert-row__body">
              <span class="alert-row__name" id="weightName">&mdash;</span>
              <span class="alert-row__meta" id="weightMeta">&mdash;</span>
            </div>
            <button type="button" class="btn btn-outline-app btn-sm d-none" id="weightOpenSackBtn">
              <i class="bi bi-box-seam" aria-hidden="true"></i> Open sack
            </button>
          </div>

          <div class="segmented segmented--order mb-3" id="weightModeGroup" role="radiogroup" aria-label="Amount mode">
            <button class="segmented__btn is-active" type="button" role="radio" aria-checked="true" data-value="kg">
              <i class="bi bi-basket" aria-hidden="true"></i> Kilograms
            </button>
            <button class="segmented__btn" type="button" role="radio" aria-checked="false" data-value="peso">
              <i class="bi bi-cash-coin" aria-hidden="true"></i> Peso amount
            </button>
          </div>
          <input id="weightMode" type="hidden" value="kg">

          <div class="form-section-title">Quick picks</div>
          <div class="weight-presets" id="weightPresets"></div>

          <label class="form-label" for="weightInput" id="weightInputLabel">Weight (kg)</label>
          <input class="form-control" id="weightInput" type="number" min="0.01" step="0.001" value="1.5" inputmode="decimal">
          <div class="form-text" id="weightHint">Enter the exact number of kilograms to add.</div>
          <div class="invalid-feedback" id="weightError">Enter a weight greater than zero and within available stock.</div>

          <div class="weight-summary mt-3">
            <span id="weightRate">&mdash; per kg</span>
            <strong class="text-tabular" id="weightTotal">&#8369;0.00</strong>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-app" data-bs-dismiss="modal">Cancel</button>
          <button type="button" class="btn btn-brand" id="weightAdd">
            <i class="bi bi-plus-lg" aria-hidden="true"></i> Add to cart
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- Open sack modal -->
  <div class="modal fade" id="openSackModal" tabindex="-1" aria-labelledby="openSackModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <div class="d-flex align-items-center gap-3">
            <div class="modal-icon"><i class="bi bi-box-seam" aria-hidden="true"></i></div>
            <div>
              <h2 class="modal-title" id="openSackModalTitle">Open sack for retail</h2>
              <div class="text-app-muted" style="font-size:.8rem">Deducts from Sacks / Whole Bags and adds kg to Retail / POS</div>
            </div>
          </div>
          <button type="button" class="btn-close btn-close-app" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <div class="alert-row mb-3" id="openSackProduct">
            <img class="product-thumb" src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('assets/images/guinhawa-logo.png')) ?>" alt="" width="46" height="46">
            <div class="alert-row__body">
              <span class="alert-row__name" id="openSackName">&mdash;</span>
              <span class="alert-row__meta" id="openSackMeta">&mdash;</span>
            </div>
          </div>

          <div class="row g-3 mb-2">
            <div class="col-6">
              <label class="form-label" for="openSackCount">Sacks to open</label>
              <input class="form-control" id="openSackCount" type="number" min="1" step="1" value="1" inputmode="numeric">
            </div>
            <div class="col-6">
              <label class="form-label" for="openSackKg">Kg per sack</label>
              <input class="form-control" id="openSackKg" type="number" min="0.1" max="1000" step="0.001" placeholder="e.g. 25 or 50" inputmode="decimal">
            </div>
          </div>

          <div class="form-section-title mt-2">Common sack weights</div>
          <div class="weight-presets mb-2" id="openSackKgPresets">
            <button class="weight-preset" type="button" data-sack-kg="10">10 kg</button>
            <button class="weight-preset" type="button" data-sack-kg="20">20 kg</button>
            <button class="weight-preset" type="button" data-sack-kg="25">25 kg</button>
            <button class="weight-preset" type="button" data-sack-kg="30">30 kg</button>
            <button class="weight-preset" type="button" data-sack-kg="40">40 kg</button>
            <button class="weight-preset" type="button" data-sack-kg="50">50 kg</button>
          </div>
          <div class="form-text" id="openSackHint">Saves the kg per sack so future 0 kg stock can auto-open automatically.</div>
          <div class="invalid-feedback" id="openSackError">Enter valid sack count and kg per sack.</div>

          <div class="weight-summary mt-3">
            <span id="openSackPreviewLabel">&mdash;</span>
            <strong class="text-tabular" id="openSackPreviewKg">+0 kg</strong>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-app" data-bs-dismiss="modal">Cancel</button>
          <button type="button" class="btn btn-brand" id="openSackConfirm">
            <i class="bi bi-box-seam" aria-hidden="true"></i> Open sack
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- GCash QR modal -->
  <div class="modal fade" id="posGcashQrModal" tabindex="-1" aria-labelledby="posGcashQrModalTitle" aria-describedby="posGcashQrModalHelp" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content pos-gcash-modal">
        <div class="modal-header">
          <div>
            <h2 class="modal-title" id="posGcashQrModalTitle">Scan to pay with GCash</h2>
            <p class="text-app-muted mb-0" id="posGcashQrModalHelp">Verify the full amount before marking Paid. Void the pending sale if payment is short or declined.</p>
          </div>
          <button type="button" class="btn-close btn-close-app" data-bs-dismiss="modal" aria-label="Close GCash QR"></button>
        </div>
        <div class="modal-body pos-gcash-modal__body">
          <img class="pos-gcash-modal__image" id="posGcashQrModalImage" alt="Store GCash payment QR code">
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-app" data-bs-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>

  <!-- Pending orders modal -->
  <div class="modal fade" id="posPendingModal" tabindex="-1" aria-labelledby="posPendingModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <div class="d-flex align-items-center gap-3">
            <div class="modal-icon"><i class="bi bi-clock-history" aria-hidden="true"></i></div>
            <div>
              <h2 class="modal-title" id="posPendingModalTitle">Pending orders</h2>
              <div class="text-app-muted" style="font-size:.8rem">Mark advance/pending orders as paid or cancel them to restore stock</div>
            </div>
          </div>
          <button type="button" class="btn-close btn-close-app" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body" id="posPendingList"></div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-app" data-bs-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>

  <!-- Receipt modal -->
  <div class="modal fade" id="posReceiptModal" tabindex="-1" aria-labelledby="posReceiptTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <div class="d-flex align-items-center gap-3">
            <div class="modal-icon"><i class="bi bi-receipt" aria-hidden="true"></i></div>
            <div>
              <h2 class="modal-title" id="posReceiptTitle">Sale receipt</h2>
              <div class="text-app-muted" style="font-size:.8rem" id="posReceiptSub">&mdash;</div>
            </div>
          </div>
          <button type="button" class="btn-close btn-close-app" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body" id="posReceiptBody"></div>
        <div class="modal-footer justify-content-between">
          <div class="d-flex gap-2">
            <button type="button" class="btn btn-outline-app" data-bs-dismiss="modal">New sale</button>
            <button type="button" class="btn btn-danger-soft d-none" id="posCancelPendingReceipt">
              <i class="bi bi-x-circle" aria-hidden="true"></i> Cancel order
            </button>
          </div>
          <button type="button" class="btn btn-brand" id="posPrintReceipt">
            <i class="bi bi-printer" aria-hidden="true"></i> Print receipt
          </button>
        </div>
      </div>
    </div>
  </div>

  <div class="toast-container" id="toastContainer"></div>

  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap5/js/bootstrap.bundle.min.js')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/store.js?v=20261216-1')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/charts.js?v=reports-bi-20261201-9')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/app.js?v=audit-fixes-20261201-8')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/pos-cart.js?v=20261216-3')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/cashier.js?v=20261216-2')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/pos-analytics.js?v=20261216-1')) ?>" defer></script>
</body>
</html>
