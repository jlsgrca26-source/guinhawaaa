<?php require __DIR__ . '/../shared/guard.php'; ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#00291c">
  <meta name="description" content="Archived Guinhawa staff records &mdash; restore or permanently delete.">
  <title>Archived Staff &middot; Guinhawa Admin</title>

  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/theme-init.js?v=cleanup-20261122-2')) ?>"></script>
  <link rel="icon" type="image/png" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('assets/images/guinhawa-logo.png')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap5/css/bootstrap.min.css')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap-icons/bootstrap-icons.min.css')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/sweetalert2/sweetalert2.min.css')) ?>">
  <link rel="stylesheet" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/css/style.css?v=reports-bi-20261201-9')) ?>">
</head>
<body data-page="archived-staff">
  <a class="skip-link" href="#mainContent">Skip to content</a>

  <div id="sidebarRoot"></div>
  <div id="offcanvasRoot"></div>

  <div class="app-main">
    <div id="topbarRoot"></div>

    <main class="page-content" id="mainContent">
      <div class="page-head">
        <div>
          <div class="page-eyebrow"><i class="bi bi-archive" aria-hidden="true"></i> Administration</div>
          <h1 class="page-title">Archived Staff</h1>
          <p class="page-sub">
            Staff records kept after deletion. Sales, attendance and audit history stay linked to the
            same person. Restore a record to return it to the team directory, or permanently delete it.
          </p>
        </div>
        <div class="page-actions">
          <a class="btn btn-outline-app" href="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('admin/accounts.php')) ?>">
            <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to staff
          </a>
        </div>
      </div>

      <div class="alert-app mb-3">
        <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
        <div>
          <strong>Permanent deletion cannot be undone.</strong> The login identity and its tokens are
          removed. Historical transactions remain, but the record can no longer be restored.
        </div>
      </div>

      <section class="panel">
        <div class="panel__header">
          <div>
            <h2 class="panel__title"><i class="bi bi-archive" aria-hidden="true"></i> Archived records</h2>
            <p class="panel__sub" id="archivedSub">Loading archived staff&hellip;</p>
          </div>
          <div class="d-flex gap-2 align-items-center">
            <input class="form-control form-control-sm" type="search" id="archivedSearch" placeholder="Search archived staff" aria-label="Search archived staff" style="width:230px">
            <button class="btn btn-outline-app btn-sm" type="button" id="exportArchived">
              <i class="bi bi-download" aria-hidden="true"></i> Export CSV
            </button>
          </div>
        </div>
        <div class="panel__body panel__body--flush">
          <div class="table-responsive table-scroll">
            <table class="table table-app">
              <thead>
                <tr>
                  <th>Employee</th>
                  <th>Staff ID</th>
                  <th>Position</th>
                  <th>Date joined</th>
                  <th>Archived on</th>
                  <th>Archived by</th>
                  <th class="text-end">Actions</th>
                </tr>
              </thead>
              <tbody id="archivedBody"></tbody>
            </table>
          </div>
        </div>
      </section>
    </main>

    <div id="footerRoot"></div>
  </div>

  <div class="toast-container" id="toastContainer"></div>

  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/bootstrap5/js/bootstrap.bundle.min.js')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/sweetalert2/sweetalert2.all.min.js')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/store.js?v=reports-bi-20261201-9')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/app.js?v=audit-fixes-20261201-8')) ?>" defer></script>
  <script src="<?= \Guinhawa\Web::e(\Guinhawa\Web::url('shared/js/archived-staff.js?v=permanent-delete-button-20261203-1')) ?>" defer></script>
</body>
</html>
