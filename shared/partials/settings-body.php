<?php
/**
 * Shared settings body.
 *
 * Included by admin/settings.php, inventory/settings.php and
 * cashier/settings.php so every role sees the same sections, the same
 * navigation and the same wording. Admin-only sections are hidden by
 * shared/js/settings.js after the signed-in account is known.
 */

declare(strict_types=1);
?>
      <div class="page-head">
        <div>
          <div class="page-eyebrow"><i class="bi bi-sliders2" aria-hidden="true"></i> Workspace</div>
          <h1 class="page-title">Settings</h1>
          <p class="page-sub">
            Browse settings by category or search for any option across your account, workspace appearance,
            store configuration, and system details.
          </p>
        </div>
        <div class="page-actions">
          <button class="btn btn-outline-app btn-sm" type="button" id="settingsShowAllBtn" aria-pressed="false">
            <i class="bi bi-layout-text-window-reverse" aria-hidden="true"></i> <span>Show all</span>
          </button>
          <span class="badge-soft"><i class="bi bi-database" aria-hidden="true"></i> MySQL connected</span>
        </div>
      </div>

      <div class="settings-shell" id="settingsShell">
        <aside class="settings-sidebar" aria-label="Settings navigation">
          <div class="settings-search">
            <label class="visually-hidden" for="settingsSearchInput">Find a setting</label>
            <i class="bi bi-search settings-search__icon" aria-hidden="true"></i>
            <input
              class="form-control form-control-sm"
              id="settingsSearchInput"
              type="search"
              placeholder="Find a setting..."
              autocomplete="off"
              aria-describedby="settingsSearchMeta"
            >
            <button class="settings-search__clear d-none" id="settingsSearchClear" type="button" aria-label="Clear settings search">
              <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
          </div>
          <div class="settings-search__meta d-none" id="settingsSearchMeta" aria-live="polite"></div>

          <nav class="settings-nav" id="settingsCategoryNav" role="tablist" aria-label="Settings categories">
            <button class="settings-nav__item is-active" type="button" role="tab" aria-selected="true" data-category="account">
              <span class="settings-nav__icon" aria-hidden="true"><i class="bi bi-person-circle"></i></span>
              <span class="settings-nav__text">
                <span class="settings-nav__title">Account &amp; Profile</span>
                <span class="settings-nav__sub">Avatar, name &amp; email</span>
              </span>
              <span class="settings-nav__count" data-count-for="account">2</span>
            </button>

            <button class="settings-nav__item" type="button" role="tab" aria-selected="false" data-category="appearance">
              <span class="settings-nav__icon" aria-hidden="true"><i class="bi bi-palette2"></i></span>
              <span class="settings-nav__text">
                <span class="settings-nav__title">Appearance &amp; Alerts</span>
                <span class="settings-nav__sub">Theme, layout &amp; alerts</span>
              </span>
              <span class="settings-nav__count" data-count-for="appearance">2</span>
            </button>

            <button class="settings-nav__item d-none" type="button" role="tab" aria-selected="false" data-category="store" data-admin-only="true">
              <span class="settings-nav__icon" aria-hidden="true"><i class="bi bi-shop"></i></span>
              <span class="settings-nav__text">
                <span class="settings-nav__title">Store &amp; Email Setup</span>
                <span class="settings-nav__sub"><?= !empty($showGcashQrSettings) ? 'Business profile, GCash &amp; Gmail' : 'Business profile &amp; Gmail' ?></span>
              </span>
              <span class="settings-nav__count" data-count-for="store"><?= !empty($showGcashQrSettings) ? '3' : '2' ?></span>
            </button>

            <button class="settings-nav__item d-none" type="button" role="tab" aria-selected="false" data-category="security" data-admin-only="true">
              <span class="settings-nav__icon" aria-hidden="true"><i class="bi bi-shield-check"></i></span>
              <span class="settings-nav__text">
                <span class="settings-nav__title">Security &amp; Audit Logs</span>
                <span class="settings-nav__sub">Activity history</span>
              </span>
              <span class="settings-nav__count" data-count-for="security">1</span>
            </button>

            <button class="settings-nav__item" type="button" role="tab" aria-selected="false" data-category="system">
              <span class="settings-nav__icon" aria-hidden="true"><i class="bi bi-hdd-stack"></i></span>
              <span class="settings-nav__text">
                <span class="settings-nav__title">Data &amp; System</span>
                <span class="settings-nav__sub" id="settingsSystemNavSub">Snapshots &amp; build info</span>
              </span>
              <span class="settings-nav__count" data-count-for="system">2</span>
            </button>
          </nav>
        </aside>

        <div class="settings-content">
          <div class="settings-category-banner" id="settingsCategoryBanner">
            <div class="settings-category-banner__info">
              <h2 class="settings-category-banner__title" id="settingsCategoryTitle">Account &amp; Profile</h2>
              <p class="settings-category-banner__sub" id="settingsCategorySub">Manage your signed-in details, profile photo, and recovery email.</p>
            </div>
            <div class="settings-category-jumps" id="settingsCategoryJumps" aria-label="Sections in this category"></div>
          </div>

          <div class="settings-empty-search d-none" id="settingsSearchEmpty">
            <i class="bi bi-search" aria-hidden="true"></i>
            <div>
              <strong>No matching settings found</strong>
              <p>Try searching for profile, email, theme, notifications, business, audit, backup, or system.</p>
            </div>
            <button class="btn btn-outline-app btn-sm" type="button" id="settingsEmptyClear">Reset search</button>
          </div>

          <div class="settings-sections" id="settingsSections">
        <!-- Signed-in profile -->
          <section class="settings-card mb-4" id="profile">
            <header class="settings-card__head">
              <button class="profile-avatar-button" id="profileAvatarPreview" type="button" aria-label="Change profile avatar" title="Change profile avatar" style="display:grid;place-items:center;width:48px;height:48px;min-width:48px;max-width:48px;flex:0 0 48px;overflow:hidden;padding:0;border-radius:50%"></button>
              <div class="settings-card__headtext">
                <h2 class="settings-card__title">My profile</h2>
                <p class="settings-card__sub">Details for the account signed in to this browser session.</p>
              </div>
              <span class="settings-card__badge" id="profileHeadRole">&mdash;</span>
            </header>

            <div class="detail-grid mb-3">
              <div class="detail-item"><span class="detail-item__label">Username</span><span class="detail-item__value" id="profileUsername" style="font-family:Consolas,monospace">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Personal email</span><span class="detail-item__value" id="profileEmailDisplay">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Employee ID</span><span class="detail-item__value" id="profileEmployeeId">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Role</span><span class="detail-item__value" id="profileRole">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Account status</span><span class="detail-item__value" id="profileStatus">&mdash;</span></div>
            </div>

            <form id="profileForm" novalidate>
              <input class="d-none" id="profilePhotoInput" type="file" accept="image/png,image/jpeg,image/webp">
              <div class="avatar-crop-modal" id="avatarCropModal" role="dialog" aria-modal="true" aria-labelledby="avatarCropTitle" hidden>
                <div class="avatar-crop-dialog">
                  <h2 id="avatarCropTitle">Crop Your Image</h2>
                  <div class="avatar-crop-content">
                    <div>
                      <div class="avatar-crop-stage" id="avatarCropStage">
                        <img id="avatarCropImage" alt="Image crop workspace" draggable="false">
                        <div class="avatar-crop-frame" id="avatarCropFrame">
                          <button class="avatar-crop-handle" type="button" data-handle="nw" aria-label="Resize crop from top left"></button>
                          <button class="avatar-crop-handle" type="button" data-handle="ne" aria-label="Resize crop from top right"></button>
                          <button class="avatar-crop-handle" type="button" data-handle="sw" aria-label="Resize crop from bottom left"></button>
                          <button class="avatar-crop-handle" type="button" data-handle="se" aria-label="Resize crop from bottom right"></button>
                        </div>
                      </div>
                      <div class="avatar-crop-zoom">
                        <label for="avatarCropZoom">Zoom</label>
                        <input id="avatarCropZoom" type="range" min="1" max="4" step="0.01" value="1">
                      </div>
                      <p class="avatar-crop-hint">Drag the image to position it. Drag a corner to resize the square crop.</p>
                    </div>
                    <aside class="avatar-crop-preview-wrap">
                      <span>Preview</span>
                      <canvas id="avatarCropPreview" width="96" height="96" aria-label="Live cropped profile picture preview"></canvas>
                    </aside>
                  </div>
                  <div class="avatar-crop-actions">
                    <button class="avatar-crop-reset" id="resetAvatarCrop" type="button">Reset</button>
                    <div>
                      <button class="avatar-crop-cancel" id="cancelAvatarCrop" type="button">Cancel</button>
                      <button class="avatar-crop-save" id="saveAvatarCrop" type="button">Save Changes</button>
                    </div>
                  </div>
                </div>
              </div>
              <div class="row g-3">
                <div class="col-md-6">
                  <label class="form-label" for="profileName">Full name</label>
                  <input class="form-control" id="profileName" type="text" required>
                  <div class="invalid-feedback">Enter your full name.</div>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="profilePhone">Phone</label>
                  <input class="form-control" id="profilePhone" type="tel" placeholder="0917 000 0000">
                </div>
              </div>
              <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
                <span class="text-app-muted" style="font-size:.8rem">
                  Username, employee ID, and role are managed from User Management.
                </span>
                <button class="btn btn-brand" type="submit" id="saveProfileBtn">
                  <i class="bi bi-check2" aria-hidden="true"></i> Save profile
                </button>
              </div>
            </form>
          </section>

          <section class="settings-card mb-4 d-none" id="accountEmailSection">
            <header class="settings-card__head">
              <span class="settings-card__icon" aria-hidden="true"><i class="bi bi-envelope-check"></i></span>
              <div class="settings-card__headtext">
                <h2 class="settings-card__title">Personal email</h2>
                <p class="settings-card__sub">Your personal email is used to sign in and recover your password. To change it, enter a new address and confirm it with a code.</p>
              </div>
              <span class="settings-card__badge" id="accountEmailBadge">Not verified</span>
            </header>

            <div class="detail-item mb-3">
              <span class="detail-item__label">Current email status</span>
              <span class="detail-item__value" id="accountEmailCurrent">No email added</span>
            </div>
            <div class="row g-3 align-items-end">
              <div class="col-md-7">
                <label class="form-label" for="accountEmailAddress">Personal email address</label>
                <input class="form-control" id="accountEmailAddress" type="email" placeholder="name@example.com" autocomplete="email" required>
                <div class="invalid-feedback">Enter a valid email address.</div>
              </div>
              <div class="col-md-5">
                <button class="btn btn-outline-app" type="button" id="requestAccountEmailCode">
                  <i class="bi bi-send" aria-hidden="true"></i> Send verification code
                </button>
              </div>
              <div class="col-md-7" id="accountEmailCodePanel">
                <label class="form-label" for="accountEmailCode">6-digit verification code</label>
                <input class="form-control" id="accountEmailCode" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="000000" required>
                <div class="form-text" id="accountEmailCodeHelp">Enter your email above and send a code, then type the 6-digit code here.</div>
                <div class="invalid-feedback">Enter the 6-digit code sent to your email.</div>
              </div>
              <div class="col-md-5" id="accountEmailVerifyPanel">
                <button class="btn btn-brand" type="button" id="verifyAccountEmailCode">
                  <i class="bi bi-shield-check" aria-hidden="true"></i> Verify code
                </button>
              </div>
            </div>
            <div class="alert-app mt-3" role="status" aria-live="polite" id="accountEmailStatus">
              <i class="bi bi-info-circle" aria-hidden="true"></i>
              <div>You can sign in without verifying your email. Verify it to use email password recovery.</div>
            </div>
          </section>

          <!-- Business profile -->
          <section class="settings-card mb-4" id="business">
            <header class="settings-card__head">
              <span class="settings-card__icon" aria-hidden="true"><i class="bi bi-shop"></i></span>
              <div class="settings-card__headtext">
                <h2 class="settings-card__title">Business profile</h2>
                <p class="settings-card__sub">Shown on receipts and used across the console.</p>
              </div>
              <span class="settings-card__badge">Store-wide</span>
            </header>

            <form id="businessForm" novalidate>
              <div class="row g-3">
                <div class="col-md-7">
                  <label class="form-label" for="settingsBusinessName">Business name <span class="req">*</span></label>
                  <input class="form-control" id="settingsBusinessName" type="text" required>
                  <div class="invalid-feedback">Enter the business name.</div>
                </div>
                <div class="col-md-5">
                  <label class="form-label" for="settingsOwner">Owner / manager</label>
                  <input class="form-control" id="settingsOwner" type="text">
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="settingsEmail">Email <span class="req">*</span></label>
                  <input class="form-control" id="settingsEmail" type="email" required>
                  <div class="invalid-feedback">Enter a valid email address.</div>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="settingsPhone">Phone <span class="req">*</span></label>
                  <input class="form-control" id="settingsPhone" type="tel" required>
                  <div class="invalid-feedback">Enter a contact number.</div>
                </div>
                <div class="col-12">
                  <label class="form-label" for="settingsAddress">Address <span class="req">*</span></label>
                  <input class="form-control" id="settingsAddress" type="text" required>
                  <div class="invalid-feedback">Enter the business address.</div>
                </div>
                <div class="col-md-5">
                  <label class="form-label" for="settingsCurrency">Currency</label>
                  <input class="form-control" id="settingsCurrency" type="text" value="Philippine peso (&#8369;)" disabled>
                  <div class="form-text">Fixed to the Philippine peso (PHP) for this store.</div>
                </div>
                <div class="col-md-7">
                  <label class="form-label" for="settingsReceiptFooter">Receipt footer</label>
                  <input class="form-control" id="settingsReceiptFooter" type="text" placeholder="Thank you message">
                </div>
              </div>
              <div class="d-flex justify-content-end mt-3">
                <button class="btn btn-brand" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Save profile</button>
              </div>
            </form>

          </section>

          <?php if (!empty($showGcashQrSettings)): ?>
          <section class="settings-card mb-4" id="gcashQrSettings">
            <header class="settings-card__head">
              <span class="settings-card__icon" aria-hidden="true"><i class="bi bi-qr-code"></i></span>
              <div class="settings-card__headtext">
                <h2 class="settings-card__title">GCash QR for checkout</h2>
                <p class="settings-card__sub">Counter Staff will see this QR when GCash is selected. Verify the full amount manually before marking a sale paid.</p>
              </div>
              <span class="settings-card__badge">Store-wide</span>
            </header>

            <div class="settings-gcash-qr">
              <div class="settings-gcash-qr__preview mb-3">
                <img class="settings-gcash-qr__image d-none" id="settingsGcashQrPreview" alt="Configured GCash payment QR code">
                <div class="settings-gcash-qr__empty" id="settingsGcashQrEmpty" role="status">No GCash QR uploaded yet.</div>
              </div>
              <div class="row g-2 align-items-end">
                <div class="col-md-8">
                  <label class="form-label" for="settingsGcashQrFile">Upload QR image</label>
                  <input class="form-control" id="settingsGcashQrFile" type="file" accept="image/png,image/jpeg,image/webp">
                  <div class="form-text" id="settingsGcashQrStatus" role="status">PNG, JPG, or WebP. Maximum file size: 1.4 MB.</div>
                </div>
                <div class="col-md-4 d-flex gap-2">
                  <button class="btn btn-brand flex-grow-1" type="button" id="saveGcashQr" disabled>
                    <i class="bi bi-check2" aria-hidden="true"></i> Save QR
                  </button>
                  <button class="btn btn-outline-app" type="button" id="clearGcashQr" disabled>Clear</button>
                </div>
              </div>
            </div>
          </section>
          <?php endif; ?>

          <!-- Appearance -->
          <?php require __DIR__ . '/appearance-settings.php'; ?>

          <!-- Email delivery -->
          <section class="settings-card mb-4 d-none" id="mailDelivery">
            <header class="settings-card__head">
              <span class="settings-card__icon" aria-hidden="true"><i class="bi bi-envelope-check"></i></span>
              <div class="settings-card__headtext">
                <h2 class="settings-card__title">Email &amp; Password Reset (SMTP)</h2>
                <p class="settings-card__sub">Supports Gmail, Brevo, Mailtrap, Resend, or custom SMTP for recovery codes and email verification.</p>
              </div>
              <span class="settings-card__badge" id="mailDeliveryBadge">Admin only</span>
            </header>

            <form id="mailSettingsForm" novalidate>
              <div class="row g-3">
                <div class="col-md-3">
                  <label class="form-label" for="mailProviderPreset">SMTP provider</label>
                  <select class="form-select" id="mailProviderPreset">
                    <option value="gmail">Gmail SMTP</option>
                    <option value="brevo">Brevo SMTP</option>
                    <option value="mailtrap">Mailtrap SMTP</option>
                    <option value="resend">Resend SMTP</option>
                    <option value="custom">Custom SMTP</option>
                  </select>
                </div>
                <div class="col-md-4">
                  <label class="form-label" for="mailSmtpHost">SMTP host <span class="req">*</span></label>
                  <input class="form-control" id="mailSmtpHost" type="text" placeholder="smtp.gmail.com" maxlength="255" required>
                  <div class="invalid-feedback">Enter a valid public SMTP hostname.</div>
                </div>
                <div class="col-md-2">
                  <label class="form-label" for="mailSmtpPort">Port <span class="req">*</span></label>
                  <input class="form-control" id="mailSmtpPort" type="number" min="1" max="65535" value="587" required>
                  <div class="invalid-feedback">Port 1&ndash;65535.</div>
                </div>
                <div class="col-md-3">
                  <label class="form-label" for="mailSmtpEncryption">Security</label>
                  <select class="form-select" id="mailSmtpEncryption">
                    <option value="tls">STARTTLS (587)</option>
                    <option value="ssl">Implicit TLS (465)</option>
                  </select>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="mailSenderEmail">Sender / SMTP email <span class="req">*</span></label>
                  <input class="form-control" id="mailSenderEmail" type="text" autocomplete="email" placeholder="name@gmail.com" required>
                  <div class="invalid-feedback">Enter the SMTP username or sender email address.</div>
                </div>
                <div class="col-md-6">
                  <label class="form-label" for="mailAppPassword">SMTP / App Password</label>
                  <input class="form-control" id="mailAppPassword" type="password" autocomplete="new-password" placeholder="Enter to set or replace the password">
                  <div class="form-text" id="mailPasswordHelp">For Gmail, use a Google App Password rather than your account password. Saved credentials are never shown again.</div>
                </div>
              </div>
              <div class="alert-app mt-3" role="status" aria-live="polite" id="mailSettingsStatus">
                <i class="bi bi-info-circle" aria-hidden="true"></i>
                <div>Loading email delivery status&hellip;</div>
              </div>
              <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
                <span class="text-app-muted" style="font-size:.8rem">Settings are verified with SMTP before saving. Leave password blank to retain the saved password.</span>
                <div class="d-flex flex-wrap gap-2">
                  <button class="btn btn-brand" type="submit" id="saveMailSettingsButton">
                    <i class="bi bi-check2" aria-hidden="true"></i> Verify &amp; save
                  </button>
                  <button class="btn btn-outline-app" type="button" id="testMailButton">
                    <i class="bi bi-send" aria-hidden="true"></i> Send test email
                  </button>
                </div>
              </div>
            </form>
          </section>

          <!-- Notifications -->
          <section class="settings-card mb-4" id="notifications">
            <header class="settings-card__head">
              <span class="settings-card__icon" aria-hidden="true"><i class="bi bi-bell"></i></span>
              <div class="settings-card__headtext">
                <h2 class="settings-card__title">Notifications</h2>
                <p class="settings-card__sub">Choose which alerts appear inside the console. No email or SMS is sent yet.</p>
              </div>
              <span class="settings-card__badge">Admin only</span>
            </header>

            <form id="notificationsForm">
              <div class="setting-row">
                <div>
                  <div class="setting-row__title">Low stock alerts</div>
                  <p class="setting-row__text">Warn when a product reaches its minimum stock level.</p>
                </div>
                <div class="form-check form-switch">
                  <input class="form-check-input" type="checkbox" role="switch" id="notifyLowStock">
                </div>
              </div>
              <div class="setting-row">
                <div>
                  <div class="setting-row__title">Daily sales summary</div>
                  <p class="setting-row__text">Show a morning summary of yesterday&rsquo;s sales performance.</p>
                </div>
                <div class="form-check form-switch">
                  <input class="form-check-input" type="checkbox" role="switch" id="notifyDailySales">
                </div>
              </div>
              <div class="setting-row">
                <div>
                  <div class="setting-row__title">New order notifications</div>
                  <p class="setting-row__text">Flag new pending sales that need settlement.</p>
                </div>
                <div class="form-check form-switch">
                  <input class="form-check-input" type="checkbox" role="switch" id="notifyNewOrders">
                </div>
              </div>
              <div class="d-flex justify-content-end mt-3">
                <button class="btn btn-brand" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Save notifications</button>
              </div>
            </form>
          </section>

          <!-- Audit Logs (Admin only) -->
          <section class="settings-card mb-4 d-none" id="auditLogs">
            <header class="settings-card__head">
              <span class="settings-card__icon" aria-hidden="true"><i class="bi bi-shield-check"></i></span>
              <div class="settings-card__headtext">
                <h2 class="settings-card__title">Audit logs</h2>
                <p class="settings-card__sub">Read-only history of business operations, account changes, and security events.</p>
              </div>
              <span class="settings-card__badge">Admin only</span>
            </header>

            <div class="filter-bar mb-3">
              <div class="search-field">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control" type="search" id="auditLogSearch" placeholder="Search user, action, or details" aria-label="Search audit logs">
              </div>
              <select class="form-select" id="auditLogCategory" aria-label="Filter by audit category" style="max-width:190px">
                <option value="">All activities</option>
                <option value="business">Business</option>
                <option value="account">Account &amp; Security</option>
              </select>
              <button class="btn btn-outline-app" type="button" id="auditLogRefresh">
                <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Refresh
              </button>
              <span class="pill-count ms-auto" id="auditLogCount">0 records</span>
            </div>

            <div class="table-responsive table-scroll">
              <table class="table table-app" id="auditLogsTable">
                <thead>
                  <tr>
                    <th>Date &amp; time</th>
                    <th>Category</th>
                    <th>User</th>
                    <th>Action</th>
                    <th>Details</th>
                  </tr>
                </thead>
                <tbody id="auditLogsBody"></tbody>
              </table>
            </div>
          </section>

          <!-- Data -->
          <section class="settings-card mb-4" id="data">
            <header class="settings-card__head">
              <span class="settings-card__icon" aria-hidden="true"><i class="bi bi-database"></i></span>
              <div class="settings-card__headtext">
                <h2 class="settings-card__title">Data management</h2>
                <p class="settings-card__sub">Review record counts, export a snapshot, or work with SQL backups.</p>
              </div>
              <span class="settings-card__badge">Read-only</span>
            </header>

            <div class="detail-grid mb-3">
              <div class="detail-item"><span class="detail-item__label">Products</span><span class="detail-item__value" id="dataProducts">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Suppliers</span><span class="detail-item__value" id="dataSuppliers">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Accounts</span><span class="detail-item__value" id="dataAccounts">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Transactions</span><span class="detail-item__value" id="dataTransactions">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Stock movements</span><span class="detail-item__value" id="dataHistory">&mdash;</span></div>
            </div>

            <div class="detail-item mb-3">
              <span class="detail-item__label">Database</span>
              <span class="detail-item__value" style="font-family:Consolas,monospace;font-size:.82rem">guinhawa_db (MySQL)</span>
            </div>
            <div class="detail-item mb-3">
              <span class="detail-item__label">Last updated</span>
              <span class="detail-item__value" id="dataUpdated">&mdash;</span>
            </div>

            <div class="alert-app mb-3">
              <i class="bi bi-info-circle" aria-hidden="true"></i>
              <div>
                This page reads live records through the authenticated PHP API. The JSON snapshot is
                read-only; for a full backup use a MySQL dump from phpMyAdmin.
              </div>
            </div>

            <div class="d-flex flex-wrap gap-2">
              <button class="btn btn-soft" type="button" id="exportBackup">
                <i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i> Export JSON snapshot
              </button>
            </div>

            <hr class="divider my-4">

            <div class="alert-app">
              <i class="bi bi-shield-lock" aria-hidden="true"></i>
              <div>
                <strong>Backups are managed outside the browser.</strong> The catalog, staff, sales,
                and stock ledger live in the <code>guinhawa_db</code> MySQL database.
                Export a SQL dump from phpMyAdmin to back up or restore data.
              </div>
            </div>
          </section>

          <!-- System information -->
          <section class="settings-card" id="system">
            <header class="settings-card__head">
              <span class="settings-card__icon" aria-hidden="true"><i class="bi bi-info-circle"></i></span>
              <div class="settings-card__headtext">
                <h2 class="settings-card__title">System information</h2>
                <p class="settings-card__sub">Server build, database, and connection details.</p>
              </div>
            </header>

            <div class="detail-grid">
              <div class="detail-item"><span class="detail-item__label">Application</span><span class="detail-item__value">Guinhawa Poultry Supply Admin</span></div>
              <div class="detail-item"><span class="detail-item__label">Version</span><span class="detail-item__value" id="systemVersion">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Database</span><span class="detail-item__value" id="systemStorage" style="font-family:Consolas,monospace;font-size:.82rem">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Browser</span><span class="detail-item__value" id="systemBrowser">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Session</span><span class="detail-item__value" id="systemSession">&mdash;</span></div>
              <div class="detail-item"><span class="detail-item__label">Data updated</span><span class="detail-item__value" id="systemUpdated">&mdash;</span></div>
            </div>
            <div class="alert-app mt-3">
              <i class="bi bi-info-circle" aria-hidden="true"></i>
              <div>
                PHP 8 and MySQL backend with HTML5, CSS3, vanilla JavaScript, Bootstrap 5, and
                Bootstrap Icons. Every record is read from and written to the
                <code>guinhawa_db</code> database through the authenticated API.
              </div>
            </div>
          </section>
          </div>
        </div>
      </div>
