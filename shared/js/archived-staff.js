/* ==========================================================================
   GUINHAWA — Archived staff (restore / permanent delete)
   ========================================================================== */

(function (window, document) {
  "use strict";

  var Store = window.GuinhawaStore;
  var UI = window.GuinhawaUI;
  if (!Store || !UI) return;

  var $ = function (id) { return document.getElementById(id); };
  var rows = [];
  var search = "";

  function dateLabel(value) {
    if (!value) return "\u2014";
    var parsed = new Date(String(value).replace(" ", "T"));
    if (isNaN(parsed.getTime())) return String(value);
    return parsed.toLocaleDateString("en-PH", { year: "numeric", month: "short", day: "numeric" });
  }

  function visibleRows() {
    var term = search.trim().toLowerCase();
    if (!term) return rows;
    return rows.filter(function (row) {
      return [row.name, row.employeeId, row.staffId, row.roleLabel, row.deletedBy]
        .join(" ")
        .toLowerCase()
        .indexOf(term) !== -1;
    });
  }

  function render() {
    var tbody = $("archivedBody");
    var list = visibleRows();
    $("archivedSub").textContent =
      list.length + (list.length === 1 ? " archived record" : " archived records");

    if (!list.length) {
      tbody.innerHTML = UI.emptyRow(
        7,
        "bi-archive",
        rows.length ? "No matching records" : "No archived staff",
        rows.length
          ? "Try a different search term."
          : "Deleted staff records appear here and can be restored or permanently deleted."
      );
      return;
    }

    tbody.innerHTML = list.map(function (row) {
      return (
        '<tr data-id="' + UI.escape(row.id) + '">' +
        "<td><div class=\"product-cell\">" +
        '<span class="avatar avatar--sm">' + UI.escape(Store.initials ? Store.initials(row.name) : (row.name || "?").charAt(0)) + "</span>" +
        "<div><span class=\"cell-strong\">" + UI.escape(row.name) + "</span>" +
        '<span class="cell-sub">' + UI.escape(row.email || row.username || "") + "</span></div></div></td>" +
        "<td>" + UI.escape(row.staffId || row.employeeId || "\u2014") + "</td>" +
        "<td>" + UI.escape(row.roleLabel || row.role || "\u2014") + "</td>" +
        "<td><span class=\"cell-sub\">" + dateLabel(row.dateJoined) + "</span></td>" +
        "<td>" + dateLabel(row.deletedAt) + "</td>" +
        "<td>" + UI.escape(row.deletedBy || "\u2014") + "</td>" +
        '<td class="text-end text-nowrap">' +
        '<button class="btn btn-icon" type="button" data-view="' + UI.escape(row.id) + '" title="View record"><i class="bi bi-eye"></i></button> ' +
        '<button class="btn btn-icon btn-icon--success" type="button" data-restore="' + UI.escape(row.id) + '" title="Restore staff"><i class="bi bi-arrow-counterclockwise"></i></button> ' +
        '<button class="btn btn-danger-soft btn-sm" type="button" data-delete="' + UI.escape(row.id) + '" aria-label="Permanently delete ' + UI.escape(row.name) + '">' +
        '<i class="bi bi-trash3" aria-hidden="true"></i> Permanently delete</button>' +
        "</td></tr>"
      );
    }).join("");
  }

  function find(id) {
    return rows.find(function (row) { return String(row.id) === String(id); });
  }

  function viewRecord(id) {
    var row = find(id);
    if (!row) return;
    Swal.fire({
      title: "Saved staff record",
      html:
        "<div style='text-align:left;line-height:1.9'>" +
        "<strong>Name:</strong> " + UI.escape(row.name) + "<br>" +
        "<strong>Staff ID:</strong> " + UI.escape(row.staffId || row.employeeId || "\u2014") + "<br>" +
        "<strong>Position:</strong> " + UI.escape(row.roleLabel || row.role || "\u2014") + "<br>" +
        "<strong>Email:</strong> " + UI.escape(row.email || "\u2014") + "<br>" +
        "<strong>Schedule:</strong> 8:00 AM \u2013 5:00 PM<br>" +
        "<strong>Date joined:</strong> " + dateLabel(row.dateJoined) + "<br>" +
        "<strong>Archived on:</strong> " + dateLabel(row.deletedAt) + "<br>" +
        "<strong>Archived by:</strong> " + UI.escape(row.deletedBy || "\u2014") +
        "</div>",
      icon: "info",
      confirmButtonText: "Close",
    });
  }

  function restore(id) {
    var row = find(id);
    if (!row) return;
    UI.confirm({
      title: "Restore staff record?",
      message: row.name + " will return as Inactive. Activate the account before they can sign in.",
      confirmLabel: "Restore",
      variant: "brand",
      icon: "bi-arrow-counterclockwise",
    }).then(function (confirmed) {
      if (!confirmed) return;
      var result = Store.restoreAccount(row.id);
      if (!result.ok) {
        UI.toast(result.message, { type: "danger", title: "Restore failed" });
        return;
      }
      load();
      UI.toast(row.name + " was restored as Inactive.", { title: "Restored" });
    });
  }

  function permanentlyDelete(id) {
    var row = find(id);
    if (!row) return;
    UI.confirm({
      title: "Permanently delete staff?",
      message:
        "This irreversibly removes the login identity for " + row.name +
        ". Historical sales and attendance remain, but the record cannot be restored.",
      confirmLabel: "Permanently delete",
      variant: "danger",
      icon: "bi-exclamation-triangle",
    }).then(function (confirmed) {
      if (!confirmed) return;
      var result = Store.permanentlyDeleteAccount(row.id);
      if (!result.ok) {
        UI.toast(result.message, { type: "danger", title: "Deletion failed" });
        return;
      }
      load();
      UI.toast(row.name + " was permanently deleted.", { title: "Deleted" });
    });
  }

  function exportCSV() {
    UI.exportCSV(
      "guinhawa-archived-staff-" + Store.todayISO() + ".csv",
      ["Name", "Staff ID", "Position", "Date joined", "Archived on", "Archived by"],
      visibleRows().map(function (row) {
        return [
          row.name,
          row.staffId || row.employeeId || "",
          row.roleLabel || row.role || "",
          dateLabel(row.dateJoined),
          dateLabel(row.deletedAt),
          row.deletedBy || "",
        ];
      })
    );
  }

  function load() {
    var result = Store.archivedStaff();
    if (!result.ok) {
      UI.toast(result.message, { type: "danger", title: "Could not load archive" });
      rows = [];
    } else {
      rows = result.archived || [];
    }
    render();
  }

  function bindEvents() {
    $("archivedSearch").addEventListener("input", function (event) {
      search = event.target.value;
      render();
    });
    $("exportArchived").addEventListener("click", exportCSV);
    $("archivedBody").addEventListener("click", function (event) {
      var view = event.target.closest("[data-view]");
      if (view) return viewRecord(view.getAttribute("data-view"));
      var restoreButton = event.target.closest("[data-restore]");
      if (restoreButton) return restore(restoreButton.getAttribute("data-restore"));
      var del = event.target.closest("[data-delete]");
      if (del) permanentlyDelete(del.getAttribute("data-delete"));
    });
  }

  function init() {
    bindEvents();
    load();
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})(window, document);
