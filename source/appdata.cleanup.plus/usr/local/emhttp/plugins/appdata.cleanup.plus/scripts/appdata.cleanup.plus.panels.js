(function(window, document, $) {
  "use strict";

  var ACP = window.AppdataCleanupPlus = window.AppdataCleanupPlus || {};

  ACP.formatOperationResultStatus = function(strings, status, operation) {
    if (operation === "template_archive" && status === "quarantined") {
      return { label: ACP.tr("Template archive"), tone: "is-safe" };
    }
    switch (status) {
      case "imported":
        return { label: ACP.tr("Imported backups"), tone: "is-safe" };
      case "removed":
        return { label: ACP.tr("Removed backups"), tone: "is-review" };
      case "ready":
        return { label: ACP.t(strings, "previewReadyLabel", "Ready"), tone: "is-selected" };
      case "quarantined":
        return { label: ACP.t(strings, "resultQuarantinedLabel", "Quarantined"), tone: "is-safe" };
      case "deleted":
        return { label: ACP.t(strings, "resultDeletedLabel", "Deleted"), tone: "is-selected" };
      case "restored":
        return { label: ACP.t(strings, "resultRestoredLabel", "Restored"), tone: "is-safe" };
      case "purged":
        return { label: ACP.t(strings, "resultPurgedLabel", "Purged"), tone: "is-review" };
      case "skipped":
        return { label: ACP.t(strings, "resultSkippedLabel", "Skipped"), tone: "is-blocked" };
      case "conflict":
        return { label: ACP.t(strings, "resultConflictLabel", "Conflict"), tone: "is-review" };
      case "missing":
        return { label: ACP.t(strings, "resultMissingLabel", "Missing"), tone: "is-blocked" };
      case "blocked":
        return { label: ACP.t(strings, "resultBlockedLabel", "Blocked"), tone: "is-review" };
      default:
        return { label: ACP.t(strings, "resultErrorLabel", "Error"), tone: "is-review" };
    }
  };

  ACP.renderModeStrip = function(context) {
    var state = context.state || {};
    var els = context.els || {};
    var strings = context.strings || {};
    var isDeleteMode = !!(state.settings && state.settings.enablePermanentDelete);
    if (state.settingsLoaded === false) {
      els.$modeStrip.html('<article class="acp-mode-card"><div class="acp-mode-card-copy"><div class="acp-mode-card-title">' + ACP.escapeHtml(ACP.tr("Mode unavailable")) + '</div><div class="acp-mode-card-message">' + ACP.escapeHtml(ACP.tr("Run a successful scan to confirm the current cleanup mode.")) + '</div></div></article>');
      return;
    }
    var leftMessage = isDeleteMode
      ? ACP.t(strings, "noticeDeleteModeMessage", "Selected folders will be permanently removed after confirmation. Use this mode carefully.")
      : ACP.t(strings, "noticeSafeModeMessage", "The primary action moves selected folders into quarantine instead of permanently deleting them.");
    var safeModeLabel = isDeleteMode ? ACP.t(strings, "offLabel", "OFF") : ACP.t(strings, "onLabel", "ON");
    var safeModeActionLabel = isDeleteMode
      ? ACP.t(strings, "enableSafeModeLabel", "Enable Safe Mode")
      : ACP.t(strings, "disableSafeModeLabel", "Disable Safe Mode");
    var safeModeTitle = isDeleteMode
      ? ACP.escapeHtml(ACP.t(strings, "safeModeCardTitle", "Safe Mode")) + ' <span class="acp-mode-card-state is-disabled">' + ACP.escapeHtml(ACP.t(strings, "disabledLabel", "Disabled")) + "</span>"
      : ACP.escapeHtml(ACP.t(strings, "safeModeCardTitle", "Safe Mode"));
    var html = [
      '<article class="acp-mode-card ' + (isDeleteMode ? "is-delete-mode" : "is-safe-mode") + '">',
      '<div class="acp-mode-icon" aria-hidden="true">' + (isDeleteMode ? "!" : '<svg class="acp-mode-shield-icon" viewBox="0 0 24 24" focusable="false"><path class="acp-mode-shield-shape" d="M12 2.4 20 5.6v6.1c0 5-3.3 8.7-8 10-4.7-1.3-8-5-8-10V5.6L12 2.4Z"></path><path class="acp-mode-shield-check" d="m8 12 2.5 2.5L16.5 8.8"></path></svg>') + "</div>",
      '<div class="acp-mode-card-copy">',
      '<div class="acp-mode-card-title"><span>' + safeModeTitle + '</span><strong>' + ACP.escapeHtml(safeModeLabel) + "</strong></div>",
      '<div class="acp-mode-card-message">' + ACP.escapeHtml(leftMessage) + "</div>",
      '<div class="acp-mode-card-message">' + ACP.escapeHtml(ACP.tr("Safe Mode changes the cleanup action. It does not bypass safety protection or incomplete ownership checks.")) + "</div>",
      '<button type="button" class="acp-mode-link" data-action="toggle-safe-mode">' + ACP.escapeHtml(safeModeActionLabel) + "</button>",
      "</div>",
      "</article>"
    ];

    els.$modeStrip.html(html.join(""));
  };

  function buildSimpleModalIntro(icon, title, message, metaHtml) {
    return (
      '<div class="acp-simple-modal-intro">' +
        '<div class="acp-simple-modal-icon" aria-hidden="true">' + ACP.escapeHtml(icon || "") + "</div>" +
        '<div class="acp-simple-modal-intro-copy">' +
          '<div class="acp-simple-modal-title">' + ACP.escapeHtml(title || "") + "</div>" +
          '<div class="acp-simple-modal-message">' + ACP.escapeHtml(message || "") + "</div>" +
        "</div>" +
        (metaHtml ? ('<div class="acp-simple-modal-meta">' + metaHtml + "</div>") : "") +
      "</div>"
    );
  }

  function buildSimpleModalCard(title, bodyHtml, actionsHtml, className) {
    return (
      '<section class="acp-simple-modal-card' + (className ? " " + ACP.escapeHtml(className) : "") + '">' +
        '<div class="acp-simple-modal-card-head">' +
          '<div class="acp-simple-modal-card-title">' + ACP.escapeHtml(title || "") + "</div>" +
          (actionsHtml ? ('<div class="acp-simple-modal-card-actions">' + actionsHtml + "</div>") : "") +
        "</div>" +
        '<div class="acp-simple-modal-card-body">' + (bodyHtml || "") + "</div>" +
      "</section>"
    );
  }

  ACP.filterAuditHistoryEntries = function(auditHistory, query) {
    var normalizedQuery = $.trim(String(query || "")).toLowerCase();

    if (!normalizedQuery) {
      return $.isArray(auditHistory) ? auditHistory : [];
    }

    return $.grep($.isArray(auditHistory) ? auditHistory : [], function(entry) {
      var haystack = [
        entry.operationLabel,
        entry.timestampLabel,
        entry.relativeLabel,
        entry.message
      ];

      $.each($.isArray(entry.pathsPreview) ? entry.pathsPreview : [], function(_, preview) {
        haystack.push(preview.path);
        haystack.push(preview.status);
      });

      $.each($.isArray(entry.results) ? entry.results : [], function(_, result) {
        haystack.push(result.status);
        haystack.push(result.displayPath);
        haystack.push(result.sourcePath);
        haystack.push(result.path);
        haystack.push(result.destination);
        haystack.push(result.message);
      });

      return haystack.join(" ").toLowerCase().indexOf(normalizedQuery) !== -1;
    });
  };

  ACP.buildQuarantineManagerModalHtml = function(context) {
    var state = context.state || {};
    var strings = context.strings || {};
    var quarantine = state.quarantine || {};
    var entries = $.isArray(quarantine.entries) ? quarantine.entries : [];
    var settings = state.settings || {};
    var settingsKnown = state.settingsLoaded !== false;
    var defaultPurgeDays = Number(settings.defaultQuarantinePurgeDays || 0);
    var purgeAtInput = String(quarantine.purgeAtInput || "");
    var selected = quarantine.selected || {};
    var allSelected = false;
    var selectedCount = 0;
    var selectionDisabled = false;
    var summary = quarantine.summary || { count: 0, sizeLabel: "0 B" };
    var subtitle = quarantine.summaryError || (summary.count
      ? (ACP.plural("{count} quarantined folders tracked", summary.count) + (summary.sizeLabel ? " | " + summary.sizeLabel : ""))
      : ACP.t(strings, "quarantineSummaryEmpty", "No quarantined folders are tracked right now."));
    $.each(entries, function(_, entry) {
      if (selected[String(entry.id || "")]) {
        selectedCount += 1;
      }
    });
    allSelected = entries.length > 0 && selectedCount >= entries.length;
    selectionDisabled = !!quarantine.loading || selectedCount === 0;
    var selectedSummary = ACP.plural("{count} folders selected", selectedCount);
    var bulkActions = [
      '<button type="button" class="acp-button acp-button-secondary" data-action="refresh-quarantine"' + (quarantine.loading ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "quarantineRefreshLabel", "Refresh")) + "</button>",
      '<button type="button" class="acp-button acp-button-secondary" data-action="select-all-quarantine"' + (quarantine.loading || !entries.length || allSelected ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "selectAllLabel", "Select all")) + "</button>",
      '<button type="button" class="acp-button acp-button-secondary" data-action="clear-quarantine-selection"' + (selectionDisabled ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "clearLabel", "Clear")) + "</button>",
      '<button type="button" class="acp-button acp-button-secondary" data-action="restore-selected-quarantine"' + (selectionDisabled ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "restoreSelectedLabel", "Restore selected folders")) + "</button>",
      '<button type="button" class="acp-button acp-button-secondary" data-action="purge-selected-quarantine"' + (selectionDisabled ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "purgeSelectedLabel", "Delete permanently")) + "</button>"
    ].join("");
    var scheduleHtml = [
      '<label class="acp-quarantine-schedule-field">',
      '<span class="acp-modal-result-label">' + ACP.escapeHtml(ACP.t(strings, "quarantinePurgeScheduleDaysLabel", "Purge in days")) + "</span>",
      '<input type="number" min="0" max="3650" step="1" class="acp-input acp-quarantine-default-purge-input" value="' + ACP.escapeHtml(settingsKnown ? String(defaultPurgeDays >= 0 ? defaultPurgeDays : 0) : "") + '"' + (!settingsKnown ? ' placeholder="' + ACP.escapeHtml(ACP.tr("Unavailable")) + '"' : "") + (quarantine.loading || !settingsKnown ? ' disabled="disabled"' : "") + '>',
      "</label>",
      '<label class="acp-quarantine-schedule-field acp-quarantine-schedule-at-field">',
      '<span class="acp-modal-result-label">' + ACP.escapeHtml(ACP.t(strings, "quarantinePurgeScheduleAtLabel", "Set purge at")) + "</span>",
      '<input type="datetime-local" class="acp-input acp-quarantine-schedule-at-input" value="' + ACP.escapeHtml(purgeAtInput) + '"' + (quarantine.loading ? ' disabled="disabled"' : "") + '>',
      '<span class="acp-modal-hint">' + ACP.escapeHtml(ACP.tr("Uses your browser's local time.") + " " + ACP.tr("The daily job checks folders for permanent deletion after their timers expire.")) + '</span>',
      "</label>",
      '<button type="button" class="acp-button acp-button-secondary" data-action="set-quarantine-purge-schedule"' + (selectionDisabled ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "quarantinePurgeScheduleSetLabel", "Set purge")) + "</button>",
      '<button type="button" class="acp-button acp-button-secondary" data-action="clear-quarantine-purge-schedule"' + (selectionDisabled ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "quarantinePurgeScheduleClearLabel", "Clear purge timer")) + "</button>"
    ].join("");
    var html = [
      '<div class="acp-simple-modal-shell acp-simple-modal-quarantine">',
      buildSimpleModalIntro(
        "Q",
        ACP.t(strings, "quarantineManagerTitle", "Quarantine"),
        subtitle,
        '<span class="acp-simple-pill acp-quarantine-selected-summary">' + ACP.escapeHtml(selectedSummary) + "</span>"
      ),
      '<p class="acp-simple-modal-copyline">' + ACP.escapeHtml(ACP.tr("Restore moves folders back. Purge permanently deletes them. Quarantine normally does not free space.")) + "</p>",
      summary.recoveryPending ? '<p class="acp-simple-modal-copyline" role="status">' + ACP.escapeHtml(ACP.tr("Quarantine recovery is incomplete. Refresh to continue scanning.")) + "</p>" : "",
      buildSimpleModalCard(
        ACP.t(strings, "quarantineActionsTitle", "Actions"),
        '<div class="acp-simple-modal-actions">' + bulkActions + "</div>" +
        '<details class="acp-simple-disclosure"><summary>' + ACP.escapeHtml(ACP.t(strings, "quarantinePurgeTimerTitle", "Purge timer")) + '</summary><p>' + ACP.escapeHtml(ACP.tr("The default applies to new folders and existing folders that follow the default, measured from when each folder entered quarantine. Older folders may already be due for permanent deletion. Zero disables default timers; manually set timers remain unchanged.")) + '</p><div class="acp-simple-modal-form-row">' + scheduleHtml + '</div><p>' + ACP.escapeHtml(ACP.tr("Set purge schedules permanent deletion for the selected folders. Clear purge timer removes their schedules.")) + "</p></details>",
        "",
        "acp-simple-modal-card-compact"
      ),
      '<section class="acp-simple-modal-card acp-simple-modal-list-card">',
      '<div class="acp-simple-modal-card-head"><div class="acp-simple-modal-card-title">' + ACP.escapeHtml(ACP.t(strings, "quarantineTrackedTitle", "Tracked folders")) + "</div></div>",
      '<div class="acp-simple-modal-card-body">'
    ];

    if (quarantine.loading) {
      html.push('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "quarantineLoadingMessage", "Reviewing tracked quarantined folders.")) + "</div>");
    } else if (!entries.length) {
      html.push('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "quarantineEmptyMessage", "Tracked quarantine entries will appear here once folders are moved into quarantine.")) + "</div>");
    } else {
      html.push('<ul class="acp-modal-list acp-modal-result-list">');
      $.each(entries, function(_, entry) {
        var entryId = String(entry.id || "");
        var isSelected = !!selected[entryId];
        var missing = entry.restoreStatus === "missing";
        var restoreBlocked = missing || entry.restoreStatus === "blocked";
        var restoreLabel = missing ? ACP.tr("Missing from storage") : (entry.restoreStatus === "conflict" ? ACP.tr("Restore destination conflict") : (restoreBlocked ? ACP.tr("Restore blocked") : ACP.tr("Ready to restore")));
        var restoreHelp = missing ? ACP.tr("Check that quarantine storage is mounted and available, then refresh. The tracking record is retained.") : (entry.restoreStatus === "conflict" ? ACP.tr("The original location exists. Restore lets you skip it or choose another name without overwriting it.") : (restoreBlocked ? (entry.restoreLockReason || ACP.tr("The restore path is protected. Review the original location before restoring.")) : ACP.tr("The original location is available. Safety checks run again when you restore.")));
        html.push('<li class="acp-simple-list-item acp-quarantine-entry' + (isSelected ? ' is-selected' : "") + '" data-entry-id="' + ACP.escapeHtml(entryId) + '">');
        html.push('<div class="acp-simple-list-main">');
        html.push('<label class="acp-quarantine-entry-check acp-simple-list-check">');
        html.push('<input type="checkbox" class="acp-quarantine-checkbox" data-entry-id="' + ACP.escapeHtml(entryId) + '"' + (isSelected ? ' checked="checked"' : "") + (missing ? ' disabled="disabled"' : '') + ">");
        html.push("</label>");
        html.push('<div class="acp-simple-list-copy">');
        html.push('<div class="acp-simple-list-title">' + ACP.escapeHtml(entry.name || entry.sourcePath || "") + "</div>");
        html.push('<div class="acp-simple-badge-row"><span class="acp-modal-stat ' + (entry.restoreStatus === "ready" ? 'is-safe' : 'is-review') + '">' + ACP.escapeHtml(restoreLabel) + '</span></div>');
        html.push('<div class="acp-simple-list-subtitle">' + ACP.escapeHtml(restoreHelp) + '</div>');
        if (entry.recoveryOrigin === "marker" || entry.recoveryOrigin === "layout") html.push('<div class="acp-simple-list-subtitle">' + ACP.escapeHtml(entry.recoveryOrigin === "marker" ? ACP.tr("Recovered from an on-disk quarantine marker.") : ACP.tr("Recovered from the quarantine folder layout.")) + '</div>');
        html.push('<div class="acp-simple-list-subtitle">' + ACP.escapeHtml((entry.quarantinedAtLabel || "") + (entry.quarantinedAgeLabel ? " | " + entry.quarantinedAgeLabel : "") + (entry.sizeLabel ? " | " + entry.sizeLabel : "")) + "</div>");
        if (entry.purgeScheduled && entry.purgeBadgeLabel) {
          html.push('<div class="acp-simple-badge-row">');
          html.push('<span class="acp-modal-stat ' + ACP.escapeHtml(entry.purgeBadgeTone || "is-selected") + '" title="' + ACP.escapeHtml(ACP.t(strings, "quarantinePurgeScheduledLabel", "Scheduled purge") + (entry.purgeAtLabel ? ": " + entry.purgeAtLabel : "")) + '">' + ACP.escapeHtml(entry.purgeBadgeLabel) + "</span>");
          if (entry.purgeAtLabel) {
            html.push('<span class="acp-modal-stat is-scheduled" title="' + ACP.escapeHtml(ACP.t(strings, "quarantinePurgeScheduledLabel", "Scheduled purge")) + '">' + ACP.escapeHtml(entry.purgeAtLabel) + "</span>");
          }
          html.push("</div>");
        }
        html.push("</div>");
        html.push("</div>");
        html.push('<div class="acp-simple-list-actions">');
        html.push('<button type="button" class="acp-button acp-button-secondary" data-entry-action="restore" data-entry-id="' + ACP.escapeHtml(entryId) + '"' + (restoreBlocked ? ' disabled="disabled"' : '') + '>' + ACP.escapeHtml(ACP.t(strings, "quarantineRestoreActionLabel", "Restore")) + "</button>");
        html.push('<button type="button" class="acp-button acp-button-secondary" data-entry-action="purge" data-entry-id="' + ACP.escapeHtml(entryId) + '"' + (missing ? ' disabled="disabled"' : '') + '>' + ACP.escapeHtml(ACP.t(strings, "quarantinePurgeActionLabel", "Purge")) + "</button>");
        html.push("</div>");
        html.push('<details class="acp-simple-disclosure acp-simple-list-details"><summary>' + ACP.escapeHtml(ACP.t(strings, "rowDetailsTechnicalTitle", "Technical details")) + "</summary>");
        html.push('<div class="acp-modal-result-destination"><span class="acp-modal-result-label">' + ACP.escapeHtml(ACP.t(strings, "quarantineSourceLabel", "Original")) + '</span><code class="acp-modal-path">' + ACP.escapeHtml(entry.sourcePath || "") + "</code></div>");
        html.push('<div class="acp-modal-result-destination"><span class="acp-modal-result-label">' + ACP.escapeHtml(ACP.t(strings, "quarantineLocationLabel", "Quarantine path")) + '</span><code class="acp-modal-path acp-modal-path-secondary">' + ACP.escapeHtml(entry.destination || "") + "</code></div>");
        html.push("</details>");
        html.push("</li>");
      });
      html.push("</ul>");
    }

    html.push("</div></section></div>");
    return html.join("");
  };

  function formatAuditResultStatus(strings, status, operation) {
    var meta = ACP.formatOperationResultStatus(strings, status, operation);
    if (status === "deleted") meta.tone = "is-deleted";
    if (status === "purged") meta.tone = "is-purged";
    return meta;
  }

  ACP.buildAuditHistoryModalHtml = function(context) {
    var state = context.state || {};
    var strings = context.strings || {};
    var allAuditHistory = $.isArray(state.auditHistory) ? state.auditHistory : [];
    var auditQuery = String(state.auditQuery || "");
    var auditHistory = ACP.filterAuditHistoryEntries(allAuditHistory, auditQuery);
    var subtitle = state.auditHistoryLoading
      ? ACP.t(strings, "auditHistoryLoadingMessage", "Loading cleanup history.")
      : (allAuditHistory.length
      ? ACP.plural("Showing {shown} of {count} history entries.", allAuditHistory.length, {shown: ACP.formatCount(auditHistory.length)})
      : ACP.t(strings, "auditHistoryEmptySummary", "No cleanup history has been recorded yet."));
    var html = [
      '<div class="acp-simple-modal-shell acp-simple-modal-history">',
      buildSimpleModalIntro(
        "H",
        ACP.t(strings, "auditHistoryTitle", "History"),
        subtitle,
        allAuditHistory.length ? ('<span class="acp-simple-pill">' + ACP.escapeHtml(ACP.formatCount(allAuditHistory.length)) + "</span>") : ""
      ),
      '<section class="acp-simple-modal-card acp-simple-modal-list-card acp-modal-panel-scroll">',
      '<div class="acp-simple-modal-card-head"><div class="acp-simple-modal-card-title">' + ACP.escapeHtml(ACP.t(strings, "auditHistoryTitle", "Audit history")) + '</div><div class="acp-simple-modal-card-actions"><button type="button" class="acp-button acp-button-secondary" data-action="copy-audit-summary">' + ACP.escapeHtml(ACP.t(strings, "auditHistoryCopySummaryLabel", "Copy summary")) + "</button></div></div>",
      '<div class="acp-simple-modal-card-body">'
    ];

    if (allAuditHistory.length) {
      html.push(
        '<div class="acp-audit-toolbar">' +
          '<label class="acp-modal-label" for="acp-audit-search">' + ACP.escapeHtml(ACP.t(strings, "auditHistorySearchLabel", "Search history")) + "</label>" +
          '<input id="acp-audit-search" class="acp-audit-search" type="text" value="' + ACP.escapeHtml(auditQuery) + '" placeholder="' + ACP.escapeHtml(ACP.t(strings, "auditHistorySearchPlaceholder", "Filter by path, action, or result...")) + '">' +
        "</div>"
      );
    }

    if (state.auditHistoryLoading && !auditHistory.length) {
      html.push('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "auditHistoryLoadingMessage", "Loading cleanup history.")) + "</div>");
    } else if (!allAuditHistory.length) {
      html.push('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "auditHistoryEmptyMessage", "No cleanup, restore, or purge actions have been recorded yet.")) + "</div>");
    } else if (!auditHistory.length) {
      html.push('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "auditHistoryNoMatchesMessage", "No history entries match that filter.")) + "</div>");
    } else {
      html.push('<div class="acp-audit-list acp-simple-history-list">');
      $.each(auditHistory, function(_, entry) {
        var operation = String(entry.operation || "cleanup").toLowerCase();
        var operationStatus = {quarantine: "quarantined", restore: "restored", purge: "purged", "scheduled-purge": "purged", delete: "deleted", template_archive: "quarantined", template_restore: "restored", template_import: "imported", template_remove_backups: "removed"}[operation] || "";
        // Older cleanup records use a generic action name; their stored counts
        // still identify the action without relying on translated labels.
        if (operation === "cleanup") {
          $.each(["deleted", "purged", "quarantined", "restored"], function(_, status) {
            if (Number((entry.summary || {})[status]) > 0) { operationStatus = status; return false; }
          });
        }
        var operationTone = operationStatus ? formatAuditResultStatus(strings, operationStatus, operation).tone : "is-selected";
        html.push('<article class="acp-audit-entry acp-simple-list-item">');
        html.push('<div class="acp-simple-list-main">');
        html.push('<div class="acp-simple-list-copy">');
        html.push('<div class="acp-simple-list-title">' + ACP.escapeHtml(entry.operationLabel || ACP.t(strings, "auditHistoryEntryLabel", "Cleanup action")) + "</div>");
        html.push('<div class="acp-simple-list-subtitle">' + ACP.escapeHtml((entry.timestampLabel || entry.timestamp || "") + (entry.relativeLabel ? " | " + entry.relativeLabel : "")) + "</div>");
        html.push("</div>");
        html.push('<div class="acp-simple-badge-row">');
        html.push('<span class="acp-modal-stat ' + ACP.escapeHtml(operationTone) + '">' + ACP.escapeHtml(entry.operationLabel || "") + "</span>");
        html.push('<span class="acp-modal-stat is-scheduled">' + ACP.escapeHtml(ACP.plural("{count} items submitted", entry.requestedCount || 0)) + "</span>");
        html.push("</div>");
        html.push("</div>");
        if (entry.message) {
          html.push('<div class="acp-simple-list-message">' + ACP.escapeHtml(entry.message || "") + "</div>");
        }
        if ($.isArray(entry.pathsPreview) && entry.pathsPreview.length) {
          html.push('<div class="acp-audit-path-preview">');
          $.each(entry.pathsPreview, function(_, preview) {
            var statusMeta = formatAuditResultStatus(strings, preview.status, entry.operation);
            html.push('<div class="acp-audit-path-preview-row"><span class="acp-modal-stat ' + ACP.escapeHtml(statusMeta.tone) + '">' + ACP.escapeHtml(statusMeta.label) + '</span><code class="acp-modal-path">' + ACP.escapeHtml(preview.path || "") + "</code></div>");
          });
          if (Number(entry.pathCount || 0) > entry.pathsPreview.length) {
            html.push('<div class="acp-modal-list-more">' + ACP.escapeHtml(ACP.plural("{count} more paths", Number(entry.pathCount || 0) - entry.pathsPreview.length)) + "</div>");
          }
          html.push("</div>");
        }
        html.push('<div class="acp-modal-stats">');
        $.each(entry.summary || {}, function(status, count) {
          var statusMeta;
          if (!count) {
            return;
          }
          statusMeta = formatAuditResultStatus(strings, status, entry.operation);
          html.push('<span class="acp-modal-stat ' + ACP.escapeHtml(statusMeta.tone) + '">' + ACP.escapeHtml(statusMeta.label) + ": " + ACP.escapeHtml(ACP.formatCount(count)) + "</span>");
        });
        html.push("</div>");

        if ($.isArray(entry.results) && entry.results.length) {
          html.push('<details class="acp-simple-disclosure acp-simple-list-details"><summary>' + ACP.escapeHtml(ACP.t(strings, "auditHistoryResultsLabel", "Item results")) + "</summary>");
          html.push('<div class="acp-audit-results">');
          $.each(entry.results, function(_, result) {
            var statusMeta = formatAuditResultStatus(strings, result.status, entry.operation);
            html.push('<div class="acp-audit-result">');
            html.push('<div class="acp-audit-result-head"><span class="acp-modal-stat ' + ACP.escapeHtml(statusMeta.tone) + '">' + ACP.escapeHtml(statusMeta.label) + "</span></div>");
            html.push('<code class="acp-modal-path">' + ACP.escapeHtml(result.displayPath || result.sourcePath || result.path || result.destination || "") + "</code>");
            if (result.destination && result.destination !== (result.displayPath || result.path || "")) {
              html.push('<div class="acp-audit-destination"><span class="acp-modal-result-label">' + ACP.escapeHtml(ACP.t(strings, "destinationLabel", "Destination")) + '</span><code class="acp-modal-path acp-modal-path-secondary">' + ACP.escapeHtml(result.destination) + "</code></div>");
            }
            if (result.message) {
              html.push('<div class="acp-audit-result-message">' + ACP.escapeHtml(result.message) + "</div>");
            }
            html.push("</div>");
          });
          html.push("</div>");
          html.push("</details>");
        }

        html.push("</article>");
      });
      html.push("</div>");
    }

    html.push("</div></section></div>");
    return html.join("");
  };

  function buildModalFieldHtml(label, value, options) {
    var settings = $.isPlainObject(options) ? options : {};
    var text = $.trim(String(value || ""));

    if (!text) {
      text = ACP.t(settings.strings || {}, "rowDetailsNoneLabel", "None");
    }

    return (
      '<div class="acp-detail-item">' +
        '<div class="acp-detail-label">' + ACP.escapeHtml(label || "") + (typeof settings.count === "number" && isFinite(settings.count) && settings.count >= 0 ? ' <span class="acp-detail-count">' + ACP.escapeHtml(ACP.formatCount(settings.count)) + '</span>' : '') + "</div>" +
        (
          settings.code
            ? ('<code class="acp-modal-path' + (settings.secondary ? ' acp-modal-path-secondary' : '') + '">' + ACP.escapeHtml(text) + "</code>")
            : ('<div class="acp-detail-value">' + ACP.escapeHtml(text) + "</div>")
        ) +
      "</div>"
    );
  }

  function buildModalFieldListHtml(items) {
    var html = ['<div class="acp-detail-list">'];

    $.each(items || [], function(_, item) {
      if (!item || !item.label) {
        return;
      }

      if ($.isArray(item.values)) {
        var values = $.grep($.map(item.values, function(value) {
          return $.trim(String(value || ""));
        }), function(value) {
          return !!value;
        });

        if (!values.length) {
          html.push(buildModalFieldHtml(item.label, "", item));
          return;
        }

        html.push(
          '<div class="acp-detail-item">' +
            '<div class="acp-detail-label">' + ACP.escapeHtml(item.label || "") + (typeof item.count === "number" && isFinite(item.count) && item.count >= 0 ? ' <span class="acp-detail-count">' + ACP.escapeHtml(ACP.formatCount(item.count)) + '</span>' : '') + "</div>" +
            '<div class="acp-detail-stack">' +
              $.map(values, function(value) {
                return item.code
                  ? ('<code class="acp-modal-path' + (item.secondary ? ' acp-modal-path-secondary' : '') + '">' + ACP.escapeHtml(value) + "</code>")
                  : ('<div class="acp-detail-value">' + ACP.escapeHtml(value) + "</div>");
              }).join("") +
            "</div>" +
          "</div>"
        );
        return;
      }

      html.push(buildModalFieldHtml(item.label, item.value, item));
    });

    html.push("</div>");
    return html.join("");
  }

  function buildRowTemplateEvidence(row) {
    var templateRefs = $.isArray(row.templateRefs) ? row.templateRefs : [];
    var sourceNames = $.isArray(row.sourceNames) ? row.sourceNames : [];
    var targetPaths = $.isArray(row.targetPaths) ? row.targetPaths : [];
    var parts = [];

    if (sourceNames.length) {
      parts.push(ACP.tr("Saved templates: {names}", {names: sourceNames.join(", ")}));
    } else if (row.sourceSummary || row.sourceDisplay) {
      parts.push(ACP.tr("Source: {source}", {source: row.sourceSummary || row.sourceDisplay}));
    }

    if (targetPaths.length) {
      parts.push(ACP.tr("Template target paths: {paths}", {paths: targetPaths.join(", ")}));
    } else if (row.targetSummary) {
      parts.push(ACP.tr("Template target paths: {paths}", {paths: row.targetSummary}));
    }

    if (templateRefs.length) {
      parts.push(ACP.tr("References: {references}", {references: $.map(templateRefs, function(ref) {
        return (ref && ref.name ? ref.name : ACP.tr("Template")) + (ref && ref.target ? " -> " + ref.target : "");
      }).join(", ")}));
    }

    return parts.join(" ");
  }

  function buildRowPathEvidence(row) {
    var parts = [];

    if (row.displayPath || row.path) {
      parts.push(ACP.tr("Path: {path}", {path: row.displayPath || row.path}));
    }

    if (row.realPath && row.realPath !== (row.displayPath || row.path)) {
      parts.push(ACP.tr("Canonical path: {path}", {path: row.realPath}));
    }

    if (row.sourceRoot) {
      parts.push(ACP.tr("Matched scan root: {path}", {path: row.sourceRoot}));
    }

    if (row.shareName) {
      parts.push(ACP.tr("Share: {name}", {name: row.shareName}));
    }

    return parts.join(" ");
  }

  function buildRowZfsEvidence(row) {
    var parts = [];

    if (row.storageKind === "zfs") {
      parts.push(ACP.tr("ZFS dataset: {dataset}", {dataset: row.datasetName || row.datasetMountpoint || ACP.tr("Detected")}));

      if (row.datasetMountpoint) {
        parts.push(ACP.tr("Mountpoint: {path}", {path: row.datasetMountpoint}));
      }

      if (row.zfsImpactSummary) {
        parts.push(row.zfsImpactSummary);
      }
    } else if (row.zfsMappingMatched) {
      parts.push(row.zfsResolutionDetail || row.zfsResolutionMessage || ACP.tr("A ZFS path mapping matched, but the row did not resolve to an exact dataset mountpoint."));
    }

    return parts.join(" ");
  }

  function getRowExplanationBase(strings, row) {
    if (row.ignored) {
      return row.ignoredReason || ACP.t(strings, "rowExplainIgnored", "This row is hidden by the ignore list.");
    }

    if (row.scanVerificationLocked || row.status === "unverified") {
      return row.policyReason || row.riskReason || ACP.getRowDetectionReason(row);
    }

    if ((row.mountEvidence || []).length) {
      return ACP.getRowDetectionReason(row);
    }

    if (row.securityLockReason) {
      return row.securityLockReason;
    }

    if (row.risk === "blocked") {
      return row.riskReason || row.policyReason || ACP.t(strings, "rowExplainBlocked", "This path is protected by a safety rule.");
    }

    if (row.storageKind === "zfs" && (row.policyLocked || !row.enablePermanentDelete)) {
      return row.policyReason || ACP.t(strings, "selectionHintZfsMode", "ZFS dataset-backed rows require permanent delete mode and cannot be quarantined.");
    }

    if (row.policyLocked) {
      return row.policyReason || row.riskReason || ACP.t(strings, "rowExplainPolicyLocked", "This row is blocked by the current cleanup options.");
    }

    if (!row.canDelete) {
      return row.reason || row.riskReason || ACP.tr("Cleanup is unavailable for this item under the current scan.");
    }

    if (row.zfsMappingMatched && row.storageKind !== "zfs") {
      return row.zfsResolutionDetail || row.zfsResolutionMessage || ACP.t(strings, "rowDetailsOutcomeMappedNoExactDataset", "Mapped share path did not resolve to an exact dataset");
    }

    if (row.storageKind === "zfs") {
      return ACP.t(strings, "rowExplainZfsReady", "This row resolves to an exact ZFS dataset and uses dataset destroy instead of folder quarantine.");
    }

    return row.reason || row.riskReason || ACP.t(strings, "rowExplainReady", "This row is ready under the current cleanup settings.");
  }

  function getRowExplanationUnlockability(strings, row) {
    if (row.ignored) {
      return getRowDetailsNextStep(strings, row);
    }

    if (ACP.getRowBlockType(row) === "safety") {
      return ACP.tr("Safety protection cannot be overridden by cleanup settings.");
    }

    if (ACP.getRowBlockType(row) === "options") {
      return getRowDetailsNextStep(strings, row);
    }

    return row.canDelete
      ? ACP.t(strings, "rowUnlockabilityReady", "Actionable under the current settings.")
      : ACP.t(strings, "rowUnlockabilityUnavailable", "No cleanup action is currently available.");
  }

  ACP.getRowBlockType = function(row) {
    if (!row) {
      return "";
    }

    if (row.securityLockReason || row.risk === "blocked") {
      return "safety";
    }

    if (
      row.storageKind === "zfs" &&
      row.policyLocked &&
      row.policyReasonCode === "permanent_delete"
    ) {
      return "options";
    }

    if (row.policyLocked) {
      return "options";
    }

    return "";
  };

  ACP.buildRowReviewExplanation = function(context, row) {
    var strings = (context && context.strings) || {};
    var settings = (context && context.state && context.state.settings) || {};
    var detailRow = $.extend({}, row || {}, settings);
    var blockType = ACP.getRowBlockType(detailRow);
    var isProtected = !!blockType || !!detailRow.scanVerificationLocked || detailRow.status === "unverified" || !!(detailRow.mountEvidence || []).length || !detailRow.canDelete || (detailRow.storageKind === "zfs" && !detailRow.enablePermanentDelete);
    var label;
    if (detailRow.ignored) {
      label = ACP.t(strings, "ignoredLabel", "Ignored");
    } else if (detailRow.scanVerificationLocked || detailRow.status === "unverified") {
      label = ACP.tr("Verification incomplete");
    } else if (detailRow.securityLockReason || detailRow.risk === "blocked" || (detailRow.mountEvidence || []).length) {
      label = ACP.tr("Protected");
    } else if (detailRow.storageKind === "zfs" && !detailRow.enablePermanentDelete) {
      label = ACP.tr("Requires permanent delete");
    } else {
      label = isProtected ? ACP.t(strings, "cardBlocked", "Blocked") : ACP.t(strings, "cardDeletable", "Ready");
    }
    var why = getRowExplanationBase(strings, detailRow);
    var how = getRowDetailsNextStep(strings, detailRow);
    var evidence = $.grep([
      buildRowTemplateEvidence(detailRow),
      buildRowPathEvidence(detailRow),
      buildRowZfsEvidence(detailRow)
    ], function(value) {
      return !!$.trim(String(value || ""));
    }).join(" ");

    return {
      state: isProtected ? "protected" : "ready",
      label: label,
      title: isProtected
        ? (blockType === "options"
          ? ACP.t(strings, "rowDetailsOptionsBlockedExplanationTitle", "Why this row needs permanent delete mode")
          : ACP.t(strings, "rowDetailsProtectedExplanationTitle", "Why this row is blocked for safety"))
        : ACP.t(strings, "rowDetailsExplanationTitle", "Current explanation"),
      why: why,
      how: how,
      evidence: evidence,
      blockType: blockType,
      unlockability: getRowExplanationUnlockability(strings, detailRow)
    };
  };

  function getRowDetailsOutcome(strings, row) {
    if (row.ignored) {
      return ACP.t(strings, "rowDetailsOutcomeIgnored", "Ignored until you stop ignoring it");
    }

    if (row.scanVerificationLocked || row.status === "unverified") {
      return ACP.tr("Verification incomplete");
    }

    if (row.securityLockReason || row.risk === "blocked" || (row.mountEvidence || []).length) {
      return ACP.t(strings, "rowDetailsOutcomeHardLocked", "Protected by safety rules");
    }

    if (row.storageKind === "zfs" && (row.policyLocked || !row.enablePermanentDelete)) {
      if (!row.enablePermanentDelete) {
        return ACP.t(strings, "rowDetailsOutcomePermanentDeleteRequired", "Blocked until permanent delete mode is enabled");
      }
    }

    if (row.zfsMappingMatched && row.storageKind !== "zfs") {
      return ACP.t(strings, "rowDetailsOutcomeMappedNoExactDataset", "Mapped share path did not resolve to an exact dataset");
    }

    if (!row.canDelete || row.policyLocked) {
      return ACP.tr("Cleanup is unavailable for this item under the current scan.");
    }

    if (row.storageKind === "zfs") {
      return ACP.t(strings, "rowDetailsOutcomeZfsReady", "Ready for ZFS dataset destroy");
    }

    return ACP.t(strings, "rowDetailsOutcomeReady", "Ready under current safety settings");
  }

  function getRowDetailsNextStep(strings, row) {
    if (row.ignored) {
      return ACP.t(strings, "rowDetailsNextStepIgnored", "Use Stop ignoring to include this folder in scan results again. This does not move or restore files.");
    }

    if (row.scanVerificationLocked || row.status === "unverified") {
      return ACP.tr("Rescan to repeat the ownership checks. If verification still fails, download diagnostics from Tools. Changing Safe Mode does not complete these checks.");
    }

    if ((row.mountEvidence || []).length) {
      return ACP.tr("In Details, open “{section}”. Keep required mappings. Correct obsolete mappings in the container configuration, then rescan. This protection still applies to stopped containers and in every cleanup mode.", {
        section: ACP.tr("Docker path mappings")
      });
    }

    if (row.securityLockReason || row.risk === "blocked") {
      if (row.securityReasonCode === "symlink") {
        return ACP.tr("This path includes a symbolic link. Review its actual storage location; the plugin will not clean through linked paths.");
      }
      if (row.securityReasonCode === "mount_point" || row.securityReasonCode === "root_path") {
        return ACP.tr("This path is a mount point or storage root. Leave it protected and review the intended appdata folder.");
      }
      if (row.securityReasonCode === "unsafe_path") {
        return ACP.tr("The storage path could not be verified safely. Check that the expected storage is mounted and available, then rescan.");
      }
      return ACP.tr("Review the safety reason above. If it appears incorrect, rescan and download diagnostics from Tools. Changing Safe Mode does not override safety protection.");
    }

    if (row.storageKind === "zfs" && !row.enablePermanentDelete) {
      return ACP.t(strings, "rowDetailsNextStepEnablePermanentDelete", "Disable Safe Mode only if you intend to permanently destroy this ZFS dataset. Review child datasets and snapshots first. This does not bypass safety protection.");
    }

    if (row.zfsMappingMatched && row.storageKind !== "zfs") {
      return ACP.t(strings, "rowDetailsNextStepMappedNoExactDataset", "Correct the ZFS mapping so the dataset mount root matches exactly, or continue as a normal folder.");
    }

    if (!row.canDelete || row.policyLocked) {
      return ACP.tr("Rescan and review the updated reason before selecting this item. If cleanup remains unavailable, download diagnostics from Tools.");
    }

    if (row.storageKind === "zfs") {
      return ACP.t(strings, "rowDetailsNextStepZfsReady", "Only permanent delete mode is supported for ZFS-backed rows. Review the destroy impact below before proceeding.");
    }

    return row.enablePermanentDelete
      ? ACP.tr("Review this folder, then choose Select folder to include it in the permanent delete review.")
      : ACP.tr("Review this folder, then choose Select folder to include it in the quarantine review.");
  }

  ACP.selectedTemplateBackupIds = function(manager) {
    manager = manager || {};
    var backups = (manager.status || {}).backups || [];
    return $.map(manager.selected ? $.grep(backups, function(row) { return !!manager.selected[row.id]; }) : backups.slice(0, 50), function(row) { return row.id; }).slice(0, 50);
  };

  ACP.buildTemplateManagerHtml = function(manager) {
    manager = manager || {};
    var status = manager.status || {};
    var selectedIds = ACP.selectedTemplateBackupIds(manager);
    var html = ['<p>' + ACP.escapeHtml(ACP.tr("Review saved templates whose containers are no longer installed. Archiving keeps a restorable backup and does not change appdata, images, or containers.")) + '</p>'];
    if (manager.message || status.message) html.push('<p role="status">' + ACP.escapeHtml(manager.message || status.message) + '</p>');
    if (manager.status) {
      html.push('<div class="acp-template-list" tabindex="0" role="region" aria-label="' + ACP.escapeHtml(ACP.tr("Review templates and backups")) + '">');
      html.push('<h4>' + ACP.escapeHtml(ACP.tr("Saved templates without installed containers")) + '</h4>');
      if (!(status.templates || []).length) html.push('<p>' + ACP.escapeHtml(ACP.tr("No stale templates are available.")) + '</p>');
      $.each(status.templates || [], function(_, row) {
        html.push('<div class="acp-template-row"><div><strong>' + ACP.escapeHtml(row.name) + '</strong><code class="acp-modal-path">' + ACP.escapeHtml(row.filename) + '</code></div><button type="button" class="acp-button acp-button-secondary" data-action="archive-template" data-template-id="' + ACP.escapeHtml(row.id) + '"' + (manager.loading ? ' disabled' : '') + '>' + ACP.escapeHtml(ACP.tr("Archive template")) + '</button></div>');
      });
      html.push('<h4>' + ACP.escapeHtml(ACP.tr("Template backups")) + '</h4>');
      html.push('<p>' + ACP.escapeHtml(ACP.tr("Configuration and backups survive uninstall. Private backup exports may contain credentials; keep them secure and do not attach them to support reports.")) + '</p>');
      if ((status.backups || []).length) {
        html.push('<p>' + ACP.escapeHtml(ACP.tr("Select up to 50 backups for export or removal.")) + '</p><div class="acp-modal-inline-actions"><span>' + ACP.escapeHtml(ACP.tr("Selected")) + ': ' + ACP.escapeHtml(ACP.formatCount(selectedIds.length)) + ' / ' + ACP.escapeHtml(ACP.formatCount(50)) + '</span>');
        if (status.backups.length > 50) {
          html.push('<select class="acp-select" data-action="select-template-backup-batch" aria-label="' + ACP.escapeHtml(ACP.tr("Template backups")) + '"' + (manager.loading ? ' disabled' : '') + '><option value=""' + (manager.selected ? ' selected' : '') + '>' + ACP.escapeHtml(ACP.tr("Selected")) + '</option>');
          for (var start = 0; start < status.backups.length; start += 50) html.push('<option value="' + start + '"' + (!manager.selected && start === 0 ? ' selected' : '') + '>' + ACP.escapeHtml(ACP.formatCount(start + 1)) + '–' + ACP.escapeHtml(ACP.formatCount(Math.min(start + 50, status.backups.length))) + '</option>');
          html.push('</select>');
        }
        html.push('<button type="button" class="acp-button acp-button-secondary" data-action="clear-template-backup-selection"' + (manager.loading || !selectedIds.length ? ' disabled' : '') + '>' + ACP.escapeHtml(ACP.tr("Clear selection")) + '</button></div>');
      }
      html.push('<div class="acp-modal-inline-actions"><button type="button" class="acp-button acp-button-secondary" data-action="export-template-backups"' + (manager.loading || !selectedIds.length ? ' disabled' : '') + '>' + ACP.escapeHtml(ACP.tr("Export backups")) + '</button>' +
        '<button type="button" class="acp-button acp-button-secondary" data-action="import-template-backups"' + (manager.loading ? ' disabled' : '') + '>' + ACP.escapeHtml(ACP.tr("Import backups")) + '</button>' +
        '<input type="file" id="acp-template-backup-file" accept=".json,application/json" hidden />' +
        '<button type="button" class="acp-button acp-button-secondary" data-action="remove-template-backups"' + (manager.loading || !selectedIds.length ? ' disabled' : '') + '>' + ACP.escapeHtml(ACP.tr("Remove template backups")) + '</button></div>');
      if (!(status.backups || []).length) html.push('<p>' + ACP.escapeHtml(ACP.tr("No template backups are available.")) + '</p>');
      $.each(status.backups || [], function(_, row) {
        html.push('<div class="acp-template-row"><div><label><input type="checkbox" data-action="select-template-backup" data-backup-id="' + ACP.escapeHtml(row.id) + '"' + ($.inArray(row.id, selectedIds) !== -1 ? ' checked' : '') + (manager.loading ? ' disabled' : '') + ' /> <strong>' + ACP.escapeHtml(row.name) + '</strong></label><code class="acp-modal-path">' + ACP.escapeHtml(row.filename) + '</code><small>' + ACP.escapeHtml(row.timestampLabel || row.archivedAt || '') + '</small></div><div class="acp-modal-inline-actions"><button type="button" class="acp-button acp-button-secondary" data-action="restore-template" data-template-id="' + ACP.escapeHtml(row.id) + '"' + (manager.loading || !row.canRestore ? ' disabled' : '') + '>' + ACP.escapeHtml(row.canRestore ? ACP.tr("Restore template") : ACP.tr("Template already exists")) + '</button>' +
          '<button type="button" class="acp-button acp-button-secondary" data-action="export-template-backups" data-backup-id="' + ACP.escapeHtml(row.id) + '"' + (manager.loading ? ' disabled' : '') + '>' + ACP.escapeHtml(ACP.tr("Export backups")) + '</button>' +
          '<button type="button" class="acp-button acp-button-secondary" data-action="remove-template-backups" data-backup-id="' + ACP.escapeHtml(row.id) + '"' + (manager.loading ? ' disabled' : '') + '>' + ACP.escapeHtml(ACP.tr("Remove template backups")) + '</button></div></div>');
      });
      html.push('</div>');
    }
    return html.join('');
  };

  ACP.getRowDetectionReason = function(row) {
    var isDataset = row.storageKind === "zfs";
    if (row.scanVerificationLocked) return isDataset
      ? ACP.tr("ZFS dataset ownership is unverified; cleanup is blocked until checks complete.")
      : ACP.tr("Folder ownership is unverified; cleanup is blocked until checks complete.");
    if ((row.mountEvidence || []).length) return isDataset
      ? ACP.tr("An installed container mounts this ZFS dataset or a related path; cleanup is blocked even if stopped.")
      : ACP.tr("An installed container mounts this folder or a related path; cleanup is blocked even if stopped.");
    var reason;
    if (row.sourceKind === "filesystem") {
      reason = isDataset
        ? ACP.tr("Exact ZFS dataset with no installed container mount or saved template reference.")
        : ACP.tr("Appdata folder with no installed container mount or saved template reference.");
    } else {
      reason = isDataset
        ? ACP.tr("A saved template references this ZFS dataset; no installed container mounts it.")
        : ACP.tr("A saved template references this folder; no installed container mounts it.");
    }
    if (!isDataset && row.zfsMappingMatched) reason += " " + ACP.tr("ZFS mapping has no exact dataset match; treated as a folder.");
    return reason;
  };

  ACP.buildMountEvidenceHtml = function(evidence, broadAccess, expanded, detailLayout) {
    if (!$.isArray(evidence) || !evidence.length) return '';
    var title = broadAccess
      ? (detailLayout ? ACP.tr("Other containers with access") : ACP.tr("Broad container access"))
      : ACP.tr("Docker path mappings");
    var explanation = broadAccess ? ACP.tr("These containers can access this folder through a mount above the appdata source. This does not establish ownership and does not block cleanup.") : ACP.tr("These containers mount this folder or a related path within an appdata source. Cleanup is blocked, including when the containers are stopped.");
    var html = ['<details class="acp-mount-evidence' + (detailLayout ? ' acp-mount-evidence-detail' : '') + '"' + (detailLayout ? ' data-detail-section="' + (broadAccess ? 'broad_access' : 'specific_mounts') + '"' : '') + (expanded ? ' open' : '') + '><summary>' + ACP.escapeHtml(title) + (detailLayout ? ' <span class="acp-mount-count">' + ACP.escapeHtml(ACP.formatCount(evidence.length)) + '</span>' : '') + '</summary><p>' + ACP.escapeHtml(explanation) + '</p>'];
    $.each(evidence, function(_, entry) {
      html.push('<div' + (detailLayout ? ' class="acp-mount-entry"' : '') + '><strong' + (detailLayout ? ' class="acp-mount-name"' : '') + '>' + ACP.escapeHtml(entry.name || ACP.tr("Unnamed Docker entry")) + '</strong>');
      if (detailLayout) html.push('<div class="acp-mount-paths">');
      $.each(entry.paths || [], function(_, path) { html.push('<code class="acp-modal-path">' + ACP.escapeHtml(path) + '</code>'); });
      if (detailLayout) html.push('</div>');
      html.push('</div>');
    });
    return html.join('') + '</details>';
  };

  ACP.buildTemplateManagerModalHtml = function(context) {
    var manager = (context.state || {}).templateManager || {};
    return '<div class="acp-simple-modal-shell">' + buildSimpleModalCard(
      ACP.tr("Review templates and backups"),
      ACP.buildTemplateManagerHtml(manager),
      '<button type="button" class="acp-button acp-button-secondary" data-action="review-templates"' + (manager.loading ? ' disabled' : '') + '>' + ACP.escapeHtml(ACP.tr("Refresh")) + '</button>',
      "acp-template-card"
    ) + '</div>';
  };

  ACP.buildDiagnosticsExportSummaryHtml = function(context) {
    var exported = context.diagnosticsExport || {};
    var summary = exported.summary;
    if (!summary || typeof summary !== "object") return '';
    var counts = summary.counts || {};
    var versions = summary.versions || {};
    var freshness = summary.freshness || {};
    var unavailable = ACP.tr("Unavailable");
    var findings = $.isArray(summary.findings) ? summary.findings.slice(0, 10) : [];
    var limitations = $.isArray(summary.limitations) ? summary.limitations.slice(0, 10) : [];
    var healthLabels = {ok: ACP.tr("No issues reported"), warning: ACP.tr("Needs review"), error: ACP.tr("Errors reported"), unknown: ACP.tr("Unknown")};
    var nextSteps = {
      reload: ACP.tr("Reload the page and verify the installed version."),
      rescan: ACP.tr("Run a new scan before acting."),
      review_details: ACP.tr("Open Details to review the reason and next step."),
      review_collection: ACP.tr("Review missing or limited sections before sharing."),
      review_diagnostics: ACP.tr("Review the diagnostic evidence before sharing.")
    };
    var sections = {
      browser: ACP.tr("Browser information"), server: ACP.tr("Server information"),
      rows: ACP.tr("Scan rows"), visibleRows: ACP.tr("Visible rows"), selectedRows: ACP.tr("Selected rows"), activity: ACP.tr("Activity history"),
      recentFailures: ACP.tr("Recent failed requests"),
      auditHistory: ACP.tr("Audit history"), logs: ACP.tr("Support logs"), supportLogs: ACP.tr("Support logs"),
      runtime: ACP.tr("Runtime information"), currentSnapshot: ACP.tr("Current scan snapshot"),
      latestScanMetrics: ACP.tr("Latest scan metrics"), troubleshooting: ACP.tr("Health checks"),
      snapshots: ACP.tr("Recent snapshots"), mountInventoryCurrent: ACP.tr("Current mount inventory"),
      quarantineRegistry: ACP.tr("Quarantine registry"), ignoredCandidates: ACP.tr("Ignored items"), fixtureRoot: ACP.tr("Test data location"),
      safetySettings: ACP.tr("Safety settings"), runtimeLocks: ACP.tr("Runtime locks"), statsCache: ACP.tr("Statistics cache")
    };
    var reasons = {
      bounded_collection: ACP.tr("Collection limit reached"), record_limit: ACP.tr("Record limit reached"),
      byte_limit: ACP.tr("Byte limit reached"), size_limit: ACP.tr("Input size limit reached"),
      source_unavailable: ACP.tr("Source unavailable"), collection_failed: ACP.tr("Collection failed"),
      invalid_records: ACP.tr("Some records could not be read"), invalid_response: ACP.tr("Invalid server response"),
      not_loaded: ACP.tr("Not collected in this session"), request_failed: ACP.tr("Server request failed"), unknown: ACP.tr("Limited or unavailable")
    };
    function count(value) {
      return typeof value === "number" && isFinite(value) && value >= 0 ? ACP.formatCount(value) : unavailable;
    }
    function field(label, value) {
      return '<div class="acp-diagnostics-field"><span>' + ACP.escapeHtml(label) + '</span><strong>' + ACP.escapeHtml(value) + '</strong></div>';
    }
    function match(value) {
      return value === "match" || value === true ? ACP.tr("Matched") : (value === "mismatch" || value === false ? ACP.tr("Different") : ACP.tr("Unknown"));
    }
    var snapshotLabels = {valid: ACP.tr("Valid"), empty: ACP.tr("No scan candidates"), expired: ACP.tr("Expired"), missing: ACP.tr("Unavailable"), unreadable: ACP.tr("Unreadable"), unavailable: ACP.tr("Unavailable"), invalid: ACP.tr("Invalid"), unknown: ACP.tr("Unknown")};
    var partial = summary.status !== "complete";
    var health = Object.prototype.hasOwnProperty.call(healthLabels, summary.health) ? summary.health : "unknown";
    var html = [
      '<details class="acp-diagnostics-summary" data-tools-section="export_summary" open><summary>' + ACP.escapeHtml(ACP.tr("Latest export")) + '</summary>',
      '<div class="acp-diagnostics-summary-body"><div class="acp-diagnostics-badges"><span class="acp-modal-stat acp-diagnostics-collection">' + ACP.escapeHtml(partial ? ACP.tr("Partial collection") : ACP.tr("Complete collection")) + '</span><span class="acp-modal-stat' + (health === "warning" || health === "error" ? ' is-review' : '') + '">' + ACP.escapeHtml(ACP.tr("Health")) + ': ' + ACP.escapeHtml(healthLabels[health]) + '</span></div>',
      (summary.headline ? '<p class="acp-diagnostics-headline">' + ACP.escapeHtml(ACP.tr(String(summary.headline))) + '</p>' : ''),
      '<div class="acp-diagnostics-counts">' + field(ACP.tr("Detected"), count(counts.detected)) + field(ACP.tr("Selected"), count(counts.selected)) + field(ACP.tr("Blocked"), count(counts.blocked)) + '</div>',
      '<div class="acp-diagnostics-fields">' +
        field(ACP.tr("Export time"), summary.completedAt || summary.generatedAt || unavailable) +
        field(ACP.tr("Browser version"), versions.browser || unavailable) +
        field(ACP.tr("Server version"), versions.server || unavailable) +
        field(ACP.tr("Version comparison"), match(versions.match)) +
        field(ACP.tr("Scan comparison"), match(freshness.scanMatch)) +
        field(ACP.tr("Current scan snapshot"), Object.prototype.hasOwnProperty.call(snapshotLabels, freshness.currentSnapshot) ? snapshotLabels[freshness.currentSnapshot] : ACP.tr("Unknown")) +
        field(ACP.tr("Included rows"), count(counts.reportedRows)) +
        field(ACP.tr("Omitted rows"), count(counts.omittedRows)) +
        field(ACP.tr("Activity events"), count(counts.activityEvents)) +
        field(ACP.tr("Earlier events omitted"), count(counts.omittedEvents)) +
      '</div>'
    ];
    if (findings.length) {
      html.push('<div class="acp-diagnostics-findings"><h4>' + ACP.escapeHtml(ACP.tr("Findings and next steps")) + '</h4><ul>');
      $.each(findings, function(_, finding) {
        if (!finding || typeof finding !== "object") return;
        html.push('<li><p>' + ACP.escapeHtml(ACP.tr(String(finding.summary || ACP.tr("Review the diagnostic evidence before sharing.")))) + '</p><p class="acp-diagnostics-next-step">' + ACP.escapeHtml(Object.prototype.hasOwnProperty.call(nextSteps, finding.nextStep) ? nextSteps[finding.nextStep] : nextSteps.review_diagnostics) + '</p></li>');
      });
      html.push('</ul></div>');
    }
    if (limitations.length) {
      html.push('<div class="acp-diagnostics-limitations"><h4>' + ACP.escapeHtml(ACP.tr("Collection limits")) + '</h4><p>' + ACP.escapeHtml(ACP.tr("Some sections are limited or unavailable. The export retains the evidence that could be collected.")) + '</p><ul>');
      $.each(limitations, function(_, limitation) {
        if (!limitation || typeof limitation !== "object") return;
        var section = Object.prototype.hasOwnProperty.call(sections, limitation.section) ? sections[limitation.section] : (/^log-(?:[1-9]|10)$/.test(String(limitation.section)) ? ACP.tr("Support logs") : ACP.tr("Other evidence"));
        var reason = Object.prototype.hasOwnProperty.call(reasons, limitation.reason) ? reasons[limitation.reason] : ACP.tr("Limited or unavailable");
        html.push('<li><strong>' + ACP.escapeHtml(section) + '</strong>: ' + ACP.escapeHtml(reason) + '</li>');
      });
      html.push('</ul></div>');
    }
    html.push('</div></details>');
    return html.join('');
  };

  ACP.buildToolsModalHtml = function(context) {
    var state = context.state || {};
    var strings = context.strings || {};
    var settings = state.settings || {};
    var fixtureTools = state.fixtureTools || {};
    var fixtureStatus = fixtureTools.status || {};
    var fixtureRoot = fixtureStatus.root || (fixtureTools.loading ? ACP.tr("Loading test data status.") : (fixtureTools.status ? ACP.tr("No usable fixture root") : ACP.tr("Test data status unavailable.")));
    var unavailable = ACP.tr("Unavailable");
    var fixtures = $.isArray(fixtureStatus.fixtures) ? fixtureStatus.fixtures : [];
    var mappings = $.isArray(settings.zfsPathMappings) ? settings.zfsPathMappings : [];
    var fixtureDisabled = state.busy || fixtureTools.loading ? ' disabled' : '';
    var primaryDisabled = state.busy ? ' disabled' : '';
    var diagnosticsExport = context.diagnosticsExport || {};
    var exportDisabled = state.busy || diagnosticsExport.loading ? ' disabled' : '';
    var fixtureRows = [];
    var rootUnavailable = !!fixtureStatus.rootReasonCode && fixtureStatus.rootReasonCode !== "ready";
    var fixtureMutationDisabled = fixtureDisabled || !fixtureStatus.root || rootUnavailable ? ' disabled' : '';
    var createdCount = typeof fixtureStatus.createdCount === "number" && isFinite(fixtureStatus.createdCount) && fixtureStatus.createdCount >= 0 ? ACP.formatCount(fixtureStatus.createdCount) : unavailable;
    var templateState = fixtureStatus.templateExists === true ? ACP.tr("Created") : (fixtureStatus.templateExists === false ? ACP.tr("Not created") : unavailable);

    $.each(fixtures, function(_, fixture) {
      var statusLabel = fixture.exists === true ? ACP.tr("Created") : (fixture.exists === false ? ACP.tr("Not created") : unavailable);
      fixtureRows.push(
        '<div class="acp-fixture-row">' +
          '<div class="acp-tools-fixture-copy"><strong>' + ACP.escapeHtml(fixture.name || unavailable) + '</strong>' +
          (fixture.type ? '<span>' + ACP.escapeHtml(fixture.key === "template" ? ACP.tr("Template folder") : ACP.tr(fixture.type)) + '</span>' : '') +
          (fixture.path ? '<code class="acp-modal-path">' + ACP.escapeHtml(fixture.path) + '</code>' : '') +
          (fixture.description ? '<small class="acp-tools-fixture-description">' + ACP.escapeHtml(fixture.description) + '</small>' : '') + '</div>' +
          '<span class="acp-modal-stat ' + (fixture.exists === true ? 'is-safe' : 'acp-tools-not-created') + '">' + ACP.escapeHtml(statusLabel) + '</span>' +
        '</div>'
      );
    });

    return [
      '<div class="acp-tools-shell"><div class="acp-tools-body">',
      '<section class="acp-tools-intro"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M14.7 6.3a4 4 0 0 0-5 5L4 17v3h3l5.7-5.7a4 4 0 0 0 5-5l-2.6 2.6-2.9-2.9Z"></path></svg><div><h3>' + ACP.escapeHtml(ACP.tr("Support and advanced tools")) + '</h3><p>' + ACP.escapeHtml(ACP.tr("Download support information, configure ZFS mappings, or manage optional test data.")) + '</p></div></section>',
      '<div class="acp-tools-primary-grid">',
      '<section class="acp-tools-card acp-tools-diagnostics"><h3>' + ACP.escapeHtml(ACP.tr("Diagnostics")) + '</h3><p class="acp-tools-description">' + ACP.escapeHtml(ACP.tr("Download a redacted troubleshooting bundle for support.")) + '</p>',
      '<button type="button" class="acp-button acp-button-primary" data-action="export-diagnostics"' + exportDisabled + '>' + ACP.escapeHtml(diagnosticsExport.loading ? ACP.tr("Collecting diagnostics...") : ACP.t(strings, "toolsDiagnosticsExportLabel", "Download diagnostics")) + '</button>',
      (diagnosticsExport.loading ? '<p class="acp-diagnostics-export-status" role="status">' + ACP.escapeHtml(ACP.tr("Collecting diagnostics...")) + '</p>' : (diagnosticsExport.result === "failed" ? '<p class="acp-diagnostics-export-status is-error" role="status">' + ACP.escapeHtml(ACP.tr("The diagnostics file could not be created. Try downloading it again.")) + '</p>' : (diagnosticsExport.result === "downloaded" ? '<p class="acp-diagnostics-export-status" role="status">' + ACP.escapeHtml(ACP.tr("Diagnostics file created. Review it before sharing.")) + '</p>' : ''))),
      '<p class="acp-tools-review-note">' + ACP.escapeHtml(ACP.tr("Review before sharing.")) + '</p>',
      '<details class="acp-tools-disclosure" data-tools-section="diagnostics_privacy"><summary>' + ACP.escapeHtml(ACP.tr("What's included and redacted?")) + '</summary><p>' + ACP.escapeHtml(ACP.t(strings, "toolsDiagnosticsMessage", "Downloads a structured troubleshooting bundle with health checks, state-file validity and permissions, runtime locks, PHP limits, scan timing, quarantine health, current UI state, and bounded support-log excerpts.")) + '</p><p>' + ACP.escapeHtml(ACP.t(strings, "toolsDiagnosticsPrivacyNote", "The export uses allowlisted state summaries and export-only aliases. App names, template filenames, full paths, search text, stable row IDs, hosts, network addresses, credentials, and tokens are removed or redacted. Review before sharing.")) + '</p></details>',
      ACP.buildDiagnosticsExportSummaryHtml(context) + '</section>',
      '<section class="acp-tools-card acp-tools-mappings"><h3>' + ACP.escapeHtml(ACP.tr("ZFS path mappings")) + '</h3><p class="acp-tools-description">' + ACP.escapeHtml(ACP.tr("Map the user-share appdata root to the dataset mount root so scan results can resolve exact ZFS datasets safely.")) + '</p>',
      '<p class="acp-tools-mapping-status">' + (state.scanToken ? ACP.escapeHtml(ACP.tr("Configured mappings")) + ' <strong class="acp-tools-mapping-count">' + ACP.escapeHtml(ACP.formatCount(mappings.length)) + '</strong>' : ACP.escapeHtml(ACP.tr("Mapping status unavailable"))) + '</p>',
      '<button type="button" class="acp-button acp-button-secondary" data-action="open-zfs-path-mappings"' + primaryDisabled + '>' + ACP.escapeHtml(ACP.tr("Manage mappings")) + '</button></section></div>',
      '<details class="acp-tools-advanced acp-fixture-card" data-tools-section="test_data"><summary><span class="acp-tools-advanced-title">' + ACP.escapeHtml(ACP.tr("Test data (advanced)")) + '</span><span class="acp-tools-advanced-description">' + ACP.escapeHtml(ACP.tr("Optional folders for testing scan and cleanup workflows.")) + '</span></summary>',
      '<div class="acp-tools-fixture-content"><p>' + ACP.escapeHtml(ACP.tr("Use these reserved test folders only for testing; do not store needed data in them.")) + '</p>',
      '<div class="acp-fixture-status"><div class="acp-fixture-root"><span>' + ACP.escapeHtml(ACP.tr("Test data location")) + '</span><code class="acp-modal-path">' + ACP.escapeHtml(fixtureRoot) + '</code></div>',
      (fixtureStatus.rootReasonCode ? '<div class="acp-tools-root-reason' + (rootUnavailable ? ' is-error' : '') + '"><span>' + ACP.escapeHtml(ACP.tr("Test data location check")) + '</span> <code>' + ACP.escapeHtml(fixtureStatus.rootReasonCode) + '</code></div>' : ''),
      (fixtureStatus.rootMessage ? '<p class="acp-modal-hint' + (rootUnavailable ? ' is-error' : '') + '">' + ACP.escapeHtml(fixtureStatus.rootMessage) + '</p>' : ''),
      '<div class="acp-tools-created-count"><span>' + ACP.escapeHtml(ACP.tr("Created folders")) + '</span> <strong>' + ACP.escapeHtml(createdCount) + '</strong></div>',
      (fixtureRows.length ? '<div class="acp-fixture-list">' + fixtureRows.join('') + '</div>' : '<p class="acp-modal-hint">' + ACP.escapeHtml(ACP.tr("Refresh status to check the test data location and folders.")) + '</p>'),
      '<div class="acp-tools-template-status"><span>' + ACP.escapeHtml(ACP.tr("Saved test template")) + '</span><span class="acp-modal-stat ' + (fixtureStatus.templateExists === true ? 'is-safe' : 'acp-tools-not-created') + '">' + ACP.escapeHtml(templateState) + '</span>' + (fixtureStatus.templatePath ? '<code class="acp-modal-path">' + ACP.escapeHtml(fixtureStatus.templatePath) + '</code>' : '') + '</div>',
      (fixtureStatus.zfsNote ? '<p class="acp-modal-hint">' + ACP.escapeHtml(fixtureStatus.zfsNote) + '</p>' : ''),
      '</div>',
      (fixtureTools.message ? '<div class="acp-modal-feedback ' + (fixtureTools.ok === false ? 'is-error' : (fixtureTools.ok === true && fixtureStatus.rootReasonCode === "ready" && !!fixtureStatus.root ? 'is-success' : '')) + '" role="status">' + ACP.escapeHtml(fixtureTools.message) + '</div>' : ''),
      '<p class="acp-tools-remove-note">' + ACP.escapeHtml(ACP.tr("Remove test data deletes the listed test folders and their contents, plus the saved test template.")) + '</p>',
      '<div class="acp-tools-fixture-actions"><button type="button" class="acp-button acp-button-secondary" data-action="create-test-fixtures"' + fixtureMutationDisabled + '>' + ACP.escapeHtml(ACP.tr("Create test data")) + '</button><button type="button" class="acp-button acp-button-secondary acp-tools-remove" data-action="remove-test-fixtures"' + fixtureMutationDisabled + '>' + ACP.escapeHtml(ACP.tr("Remove test data")) + '</button><button type="button" class="acp-button acp-button-secondary" data-action="refresh-test-fixtures"' + fixtureDisabled + '>' + ACP.escapeHtml(ACP.tr("Refresh status")) + '</button></div>',
      '</div></details></div></div>'
    ].join('');
  };
  ACP.buildRowDetailsModalHtml = function(context, row) {
    var strings = context.strings || {};
    var settings = (context.state && context.state.settings) || {};
    var detailRow = $.extend({}, row, settings);
    var templateRefs = $.isArray(row.templateRefs) ? row.templateRefs : [];
    var sourceNames = $.isArray(row.sourceNames) ? row.sourceNames : [];
    var targetPaths = $.isArray(row.targetPaths) ? row.targetPaths : [];
    var childDatasets = $.isArray(row.zfsChildDatasets) ? row.zfsChildDatasets : [];
    var snapshots = $.isArray(row.zfsSnapshots) ? row.zfsSnapshots : [];
    var resolutionVariants = $.isArray(row.zfsResolutionVariants) ? row.zfsResolutionVariants : [];
    var explanation = ACP.buildRowReviewExplanation(context, row);
    var sourceExplanation = ACP.getRowDetectionReason(row);
    var summaryMessage = explanation.state === "ready" ? sourceExplanation : (explanation.why || sourceExplanation);
    var nextStepMessage = explanation.how || getRowDetailsNextStep(strings, detailRow);
    var name = row.name || (row.displayPath || row.path || "").split("/").pop() || ACP.t(strings, "rowDetailsUnknownName", "Unknown folder");
    var sourceLabel = row.sourceLabel || (row.sourceKind === "filesystem" ? ACP.t(strings, "discoveryLabel", "Discovery") : ACP.t(strings, "templateLabel", "Template"));
    var sourceTone = row.sourceKind === "filesystem" ? "discovery" : "template";
    var statusTone = row.ignored ? "neutral" : (explanation.state === "protected" ? "locked" : "ready");
    var unavailable = ACP.tr("Unavailable");
    var unknown = ACP.tr("Unknown");
    var isDataset = row.storageKind === "zfs";
    var resolutionKind = String(row.zfsResolutionKind || "");
    var hasZfsEvidence = isDataset || row.zfsMappingMatched || row.datasetName || row.datasetMountpoint || row.zfsMatchedShareRoot || row.zfsMatchedDatasetRoot || row.zfsResolutionDetail || row.zfsResolutionMessage || row.zfsPreviewLoaded || row.zfsRecursiveDestroy || row.zfsPreviewError || row.zfsImpactSummary || childDatasets.length || snapshots.length || Number(row.zfsChildDatasetCount || 0) > 0 || Number(row.zfsSnapshotCount || 0) > 0 || (resolutionKind && resolutionKind !== "filesystem");
    var ordinaryFilesystem = (row.storageKind === "filesystem" || row.storageKind === "folder") && !hasZfsEvidence && !row.detailLoading && !row.detailError;
    var impactMessage = row.zfsImpactSummary || unavailable;
    var actionExplanation;
    var actionButtons = [];
    var locationItems = [
      { label: ACP.t(strings, "rowDetailsCurrentPathLabel", "Current path"), value: row.path || row.displayPath || unavailable, code: true },
      { label: ACP.t(strings, "rowDetailsRealPathLabel", "Canonical path"), value: row.realPath || unavailable, code: true },
      { label: ACP.t(strings, "rowDetailsSourceRootLabel", "Matched source root"), value: row.sourceRoot || (row.insideConfiguredSource === false ? ACP.t(strings, "rowDetailsNoneLabel", "None") : unknown), code: true },
      { label: ACP.t(strings, "rowDetailsInsideSourceLabel", "Inside configured source"), value: typeof row.insideConfiguredSource === "boolean" ? (row.insideConfiguredSource ? ACP.t(strings, "rowDetailsYesLabel", "Yes") : ACP.t(strings, "rowDetailsNoLabel", "No")) : unknown },
      { label: ACP.t(strings, "rowDetailsOutcomeLabel", "Current outcome"), value: getRowDetailsOutcome(strings, detailRow) }
    ];
    var sourceItems = [
      { label: ACP.t(strings, "sourceLabel", "Source"), value: row.sourceDisplay || row.sourceSummary || sourceLabel }
    ];
    var zfsItems = [];
    var visibleErrors = [];

    if (row.shareName) locationItems.push({ label: ACP.t(strings, "rowDetailsShareLabel", "Share"), value: row.shareName });
    if (typeof row.depth === "number") locationItems.push({ label: ACP.t(strings, "rowDetailsDepthLabel", "Depth"), value: ACP.formatCount(row.depth) });
    if (row.policyReason) locationItems.push({ label: ACP.t(strings, "rowDetailsPolicyLabel", "Policy"), value: row.policyReason });
    if (row.securityLockReason) locationItems.push({ label: ACP.t(strings, "rowDetailsSecurityLabel", "Security"), value: row.securityLockReason });
    if (row.riskReason && row.riskReason !== row.policyReason && row.riskReason !== row.securityLockReason) locationItems.push({ label: ACP.t(strings, "rowDetailsRiskLabel", "Risk"), value: row.riskReason });
    if (row.storageDetail) locationItems.push({ label: ACP.tr("Storage detail"), value: row.storageDetail });
    if (resolutionVariants.length) locationItems.push({ label: ACP.t(strings, "rowDetailsCheckedPathsLabel", "Checked paths"), values: resolutionVariants, code: true });
    if (sourceExplanation !== summaryMessage) sourceItems.push({ label: ACP.tr("Detection reason"), value: sourceExplanation });
    if (row.reason && row.reason !== summaryMessage && row.reason !== sourceExplanation) sourceItems.push({ label: ACP.tr("Scan evidence"), value: row.reason });
    if (sourceNames.length) sourceItems.push({ label: ACP.t(strings, "rowDetailsSourceNamesLabel", "Source names"), values: sourceNames });
    if (targetPaths.length) sourceItems.push({ label: ACP.t(strings, "rowDetailsTargetsLabel", "Targets"), values: targetPaths, code: true });
    if (templateRefs.length) sourceItems.push({ label: ACP.t(strings, "rowDetailsTemplateRefsLabel", "Template refs"), values: $.map(templateRefs, function(ref) { return (ref && ref.name ? ref.name : "") + (ref && ref.target ? " -> " + ref.target : ""); }), code: true });

    if (row.detailError) visibleErrors.push(row.detailError);
    if (row.zfsPreviewError && $.inArray(row.zfsPreviewError, visibleErrors) === -1) visibleErrors.push(row.zfsPreviewError);
    if ((row.storageKind === "zfs_unavailable" || resolutionKind === "zfs_unavailable") && (row.zfsResolutionDetail || row.zfsResolutionMessage)) {
      var resolutionError = row.zfsResolutionDetail || row.zfsResolutionMessage;
      if ($.inArray(resolutionError, visibleErrors) === -1) visibleErrors.push(resolutionError);
    }

    if (row.detailLoading) {
      impactMessage = ACP.t(strings, "rowDetailsLoadingLabel", "Loading latest ZFS detail...");
    } else if (row.zfsPreviewLoaded && !row.zfsImpactSummary && !row.zfsPreviewError && !childDatasets.length && !snapshots.length && !Number(row.zfsChildDatasetCount || 0) && !Number(row.zfsSnapshotCount || 0)) {
      impactMessage = ACP.t(strings, "rowDetailsNoImpactLabel", "No descendant datasets or snapshots are currently expected.");
    }

    if (!ordinaryFilesystem) {
      zfsItems.push({ label: ACP.t(strings, "rowDetailsStorageKindLabel", "Storage kind"), value: row.storageLabel || row.storageKind || unknown });
      if (isDataset || row.datasetName) zfsItems.push({ label: ACP.t(strings, "rowDetailsDatasetLabel", "Dataset"), value: row.datasetName || unavailable });
      if (isDataset || row.datasetMountpoint) zfsItems.push({ label: ACP.t(strings, "rowDetailsMountpointLabel", "Mountpoint"), value: row.datasetMountpoint || unavailable, code: true });
      zfsItems.push({ label: ACP.tr("Resolution type"), value: resolutionKind || unavailable, code: true });
      if (row.zfsMatchedShareRoot) zfsItems.push({ label: ACP.t(strings, "rowDetailsMatchedShareRootLabel", "Matched share root"), value: row.zfsMatchedShareRoot, code: true });
      if (row.zfsMatchedDatasetRoot) zfsItems.push({ label: ACP.t(strings, "rowDetailsMatchedDatasetRootLabel", "Matched dataset root"), value: row.zfsMatchedDatasetRoot, code: true });
      if (row.zfsResolutionDetail) zfsItems.push({ label: ACP.t(strings, "rowDetailsResolutionLabel", "Resolution"), value: row.zfsResolutionDetail });
      if (row.zfsResolutionMessage && row.zfsResolutionMessage !== row.zfsResolutionDetail) zfsItems.push({ label: ACP.tr("Mapping note"), value: row.zfsResolutionMessage });
      if (isDataset || row.zfsPreviewLoaded || row.zfsRecursiveDestroy || row.zfsImpactSummary || row.zfsPreviewError) {
        zfsItems.push({ label: ACP.t(strings, "rowDetailsImpactLabel", "Destroy impact"), value: impactMessage });
        zfsItems.push({ label: ACP.t(strings, "zfsRecursiveDestroyLabel", "Destroy mode"), value: row.zfsPreviewLoaded ? (row.zfsRecursiveDestroy ? ACP.t(strings, "zfsRecursiveDestroyValue", "Recursive destroy") : ACP.t(strings, "zfsStandardDestroyValue", "Standard destroy")) : unavailable });
      }
      if (isDataset || childDatasets.length || Number(row.zfsChildDatasetCount || 0) > 0) zfsItems.push({ label: ACP.t(strings, "zfsChildDatasetsLabel", "Child datasets"), count: row.zfsChildDatasetCount, values: childDatasets.length ? childDatasets : null, value: Number(row.zfsChildDatasetCount || 0) > 0 ? ACP.tr("Reported count: {count}; names unavailable.", {count: ACP.formatCount(row.zfsChildDatasetCount)}) : (row.zfsPreviewLoaded ? ACP.t(strings, "rowDetailsNoneLabel", "None") : unavailable), code: true });
      if (isDataset || snapshots.length || Number(row.zfsSnapshotCount || 0) > 0) zfsItems.push({ label: ACP.t(strings, "zfsSnapshotsLabel", "Snapshots"), count: row.zfsSnapshotCount, values: snapshots.length ? snapshots : null, value: Number(row.zfsSnapshotCount || 0) > 0 ? ACP.tr("Reported count: {count}; names unavailable.", {count: ACP.formatCount(row.zfsSnapshotCount)}) : (row.zfsPreviewLoaded ? ACP.t(strings, "rowDetailsNoneLabel", "None") : unavailable), code: true });
    }

    if (row.ignored) {
      actionExplanation = ACP.tr("Ignoring hides this folder from normal results. It does not move or restore files.");
    } else if (explanation.state === "protected") {
      actionExplanation = ACP.t(strings, "rowDetailsActionBlocked", "No cleanup action is available for this folder right now.");
    } else if (isDataset) {
      actionExplanation = ACP.t(strings, "rowDetailsActionZfs", "Cleanup will destroy the matching ZFS dataset. ZFS rows cannot be moved to quarantine.");
    } else if (settings.enablePermanentDelete) {
      actionExplanation = ACP.t(strings, "rowDetailsActionDelete", "Cleanup will permanently delete this folder.");
    } else {
      actionExplanation = ACP.t(strings, "rowDetailsActionQuarantine", "Safe Mode will move this folder to quarantine so it can be restored later.");
    }

    var html = [
      '<div class="acp-row-details-shell" data-row-id="' + ACP.escapeHtml(row.id || "") + '">',
      '<div class="acp-row-details-hero">',
      '<div class="acp-row-details-icon" aria-hidden="true">' + ACP.buildRowFolderIconHtml(row) + '</div>',
      '<div class="acp-row-details-titleblock">',
      '<div class="acp-row-details-title">' + ACP.escapeHtml(name) + "</div>",
      '<code class="acp-modal-path">' + ACP.escapeHtml(row.displayPath || row.path || "") + "</code>",
      "</div>",
      '<div class="acp-row-details-badges">',
      '<span class="acp-badge acp-badge-tone-' + ACP.escapeHtml(statusTone) + '">' + ACP.escapeHtml(explanation.label) + "</span>",
      '<span class="acp-badge acp-badge-tone-' + ACP.escapeHtml(sourceTone) + '">' + ACP.escapeHtml(sourceLabel) + "</span>",
      "</div></div>",
      '<div class="acp-row-details-body">'
    ];

    if (row.detailLoading) html.push('<div class="acp-row-details-status" role="status">' + ACP.escapeHtml(ACP.tr("Loading current folder and storage details...")) + '</div>');
    $.each(visibleErrors, function(_, message) { html.push('<div class="acp-row-details-status is-error" role="status">' + ACP.escapeHtml(message) + '</div>'); });
    html.push(
      '<div class="acp-row-details-grid">',
      '<section class="acp-row-details-card">',
      '<div class="acp-row-details-card-title">' + ACP.escapeHtml(explanation.state === "protected" && !row.ignored ? ACP.tr("Why cleanup is unavailable") : ACP.t(strings, "rowDetailsWhyLabel", "Why")) + "</div>",
      '<p>' + ACP.escapeHtml(summaryMessage) + "</p></section>",
      '<section class="acp-row-details-card">',
      '<div class="acp-row-details-card-title">' + ACP.escapeHtml(ACP.tr("Current cleanup action")) + "</div>",
      '<p>' + ACP.escapeHtml(actionExplanation) + "</p>",
      '<div class="acp-row-details-next-step"><strong>' + ACP.escapeHtml(ACP.tr("What to check next")) + '</strong><p>' + ACP.escapeHtml(nextStepMessage) + "</p></div>",
      "</section></div>",
      '<section class="acp-row-details-card acp-row-details-facts">',
      buildModalFieldHtml(ACP.t(strings, "sizeLabel", "Size"), row.statsPending ? ACP.t(strings, "sizeLoadingLabel", "Loading...") : (row.sizeLabel || unavailable)),
      '<div class="acp-detail-item"><div class="acp-detail-label acp-detail-label-with-help">' + ACP.escapeHtml(ACP.tr("Last modified")) +
        '<details class="acp-timestamp-help" data-detail-section="timestamp"><summary aria-label="' + ACP.escapeHtml(ACP.tr("Timestamp meaning")) + '"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"></circle><path d="M12 10.5v6M12 7.5h.01"></path></svg></summary><p>' + ACP.escapeHtml(ACP.tr("Filesystem modification time does not show when a container last used this folder.")) + '</p></details></div><div class="acp-detail-value">' + ACP.escapeHtml(row.lastModifiedExact || row.lastModifiedLabel || unavailable) + '</div></div>',
      buildModalFieldHtml(ACP.t(strings, "sourceLabel", "Source"), sourceLabel),
      buildModalFieldHtml(ACP.t(strings, "storageLabel", "Storage"), row.storageLabel || row.storageKind || unknown),
      "</section>",
      ACP.buildMountEvidenceHtml(row.mountEvidence, false, true, true),
      ACP.buildMountEvidenceHtml(row.broadMountEvidence, true, false, true)
    );

    if (isDataset) html.push('<section class="acp-row-details-card acp-row-details-zfs-impact"><div class="acp-row-details-card-title">' + ACP.escapeHtml(ACP.t(strings, "rowDetailsImpactLabel", "Destroy impact")) + '</div><p>' + ACP.escapeHtml(impactMessage) + '</p></section>');
    html.push(
      '<details class="acp-row-details-technical" data-detail-section="technical">',
      '<summary>' + ACP.escapeHtml(ACP.t(strings, "rowDetailsTechnicalTitle", "Technical details")) + "</summary>",
      '<section class="acp-row-details-technical-group"><h4>' + ACP.escapeHtml(ACP.tr("Location")) + '</h4>' + buildModalFieldListHtml(locationItems) + "</section>",
      '<section class="acp-row-details-technical-group"><h4>' + ACP.escapeHtml(ACP.t(strings, "rowDetailsSourceTitle", "Source evidence")) + '</h4>' + buildModalFieldListHtml(sourceItems) + "</section>",
      '<section class="acp-row-details-technical-group"><h4>' + ACP.escapeHtml(ACP.tr("ZFS details")) + '</h4>' + (ordinaryFilesystem ? '<p>' + ACP.escapeHtml(ACP.tr("Not applicable to this folder.")) + '</p>' : buildModalFieldListHtml(zfsItems)) + "</section>",
      "</details></div>"
    );

    if (!context.state.scanStale && row.canDelete && !row.ignored) {
      actionButtons.push('<button type="button" class="acp-button acp-button-primary" data-action="row-detail-select" data-row-id="' + ACP.escapeHtml(row.id || "") + '">' + ACP.escapeHtml(ACP.t(strings, "selectFolderLabel", "Select folder")) + "</button>");
    }
    if (!context.state.scanStale && row.ignored) {
      actionButtons.push('<button type="button" class="acp-button acp-button-secondary" data-action="row-detail-restore" data-row-id="' + ACP.escapeHtml(row.id || "") + '">' + ACP.escapeHtml(ACP.t(strings, "restoreActionLabel", "Stop ignoring")) + "</button>");
    } else if (!context.state.scanStale) {
      actionButtons.push('<button type="button" class="acp-button acp-button-secondary" data-action="row-detail-ignore" data-row-id="' + ACP.escapeHtml(row.id || "") + '">' + ACP.escapeHtml(ACP.t(strings, "ignoreActionLabel", "Ignore")) + "</button>");
    }
    html.push('<div class="acp-row-details-actions">' + actionButtons.join("") + "</div></div>");
    return html.join("");
  };
  ACP.buildAppdataSourcesModalHtml = function(context) {
    var state = context.state || {};
    var strings = context.strings || {};
    var settings = state.settings || {};
    var sourceInfo = state.appdataSources || {};
    var browser = state.appdataSourceBrowser || {};
    var detected = $.isArray(sourceInfo.detected) ? sourceInfo.detected : [];
    var manual = $.isArray(browser.manual) ? browser.manual : ($.isArray(settings.manualAppdataSources) ? settings.manualAppdataSources : []);
    var effective = [];
    var effectiveSeen = {};
    var breadcrumbs = $.isArray(browser.breadcrumbs) ? browser.breadcrumbs : [];
    var entries = $.isArray(browser.entries) ? browser.entries : [];
    var currentPath = String(browser.currentPath || browser.root || "/mnt");
    var feedbackMessage = String(browser.feedbackMessage || "");
    var currentValidationMessage = String(browser.validationMessage || "");
    var alreadyAdded = $.inArray(currentPath, manual) !== -1;
    var canAddCurrentPath = !!browser.canAdd && !alreadyAdded;
    var disabledAttr = (state.busy || browser.loading) ? ' disabled="disabled"' : "";
    var browserEntryAttr = (state.busy || browser.loading)
      ? ' aria-disabled="true" tabindex="-1"'
      : ' role="button" tabindex="0"';
    var pathStatusMessage = "";
    var pathStatusClass = "acp-appdata-browser-status";
    var trailHtml = [];
    var manualHtml = [];
    var entryHtml = [];
    var browserListHtml = [];
    var html = [
      '<div class="acp-simple-modal-shell acp-simple-modal-sources">',
      buildSimpleModalIntro(
        "S",
        ACP.t(strings, "appdataSourcesTitle", "Appdata sources"),
        ACP.t(strings, "appdataSourcesLead", "Use this only when your appdata folder is somewhere custom. Docker's appdata root is detected automatically when available."),
        '<button type="button" class="acp-button acp-button-secondary" data-action="save-appdata-sources"' + disabledAttr + '>' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesSaveLabel", "Save sources")) + "</button>"
      )
    ];

    $.each(detected.concat(manual), function(_, path) {
      var normalizedPath = $.trim(String(path || ""));

      if (!normalizedPath || effectiveSeen[normalizedPath]) {
        return;
      }

      effectiveSeen[normalizedPath] = true;
      effective.push(normalizedPath);
    });

    html.push('<section class="acp-simple-modal-card">');
    html.push('<div class="acp-simple-modal-card-head"><div class="acp-simple-modal-card-title">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesDetectedTitle", "Detected source")) + "</div></div>");
    html.push('<div class="acp-simple-modal-card-body">');
    if (!detected.length) {
      html.push('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesDetectedEmpty", "No Docker appdata source is auto-detected right now.")) + "</div>");
    } else {
      html.push('<div class="acp-appdata-source-list">');
      $.each(detected, function(_, path) {
        html.push('<code class="acp-modal-path">' + ACP.escapeHtml(path || "") + "</code>");
      });
      html.push("</div>");
    }
    html.push("</div></section>");

    if (browser.loading) {
      pathStatusMessage = ACP.t(strings, "appdataSourcesBrowseLoadingMessage", "Loading folders from the selected path.");
      pathStatusClass += " is-loading";
    } else if (alreadyAdded) {
      pathStatusMessage = ACP.t(strings, "appdataSourcesAlreadyAddedMessage", "This path is already in the manual source list.");
      pathStatusClass += " is-info";
    } else if (browser.canAdd) {
      pathStatusMessage = ACP.t(strings, "appdataSourcesReadyMessage", "This path can be added as a manual appdata source.");
      pathStatusClass += " is-ready";
    } else if (currentValidationMessage) {
      pathStatusMessage = currentValidationMessage;
      pathStatusClass += " is-warning";
    }

    $.each(manual, function(_, path) {
      manualHtml.push(
        '<div class="acp-appdata-source-manual-item">' +
          '<code class="acp-modal-path">' + ACP.escapeHtml(path || "") + "</code>" +
          '<button type="button" class="acp-button acp-button-secondary" data-action="remove-manual-appdata-source" data-path="' + ACP.escapeHtml(path || "") + '"' + disabledAttr + '>' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesRemoveLabel", "Remove")) + "</button>" +
        "</div>"
      );
    });

    $.each(breadcrumbs, function(_, crumb) {
      trailHtml.push(
        '<span class="acp-appdata-browser-trail-part">' + ACP.escapeHtml(String((crumb && crumb.label) || "")) + "</span>"
      );
    });

    if (browser.parentPath) {
      browserListHtml.push(
        '<div class="acp-appdata-browser-entry acp-appdata-browser-entry-parent" data-action="browse-appdata-source-parent"' + browserEntryAttr + '>' +
          '<span class="acp-appdata-browser-entry-name">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesBrowseParentLabel", "...")) + "</span>" +
          '<span class="acp-appdata-browser-entry-path">' + ACP.escapeHtml(String(browser.parentPath || "")) + "</span>" +
        "</div>"
      );
    }

    $.each(entries, function(_, entry) {
      entryHtml.push(
        '<div class="acp-appdata-browser-entry" data-action="browse-appdata-source" data-path="' + ACP.escapeHtml(String((entry && entry.path) || "")) + '"' + browserEntryAttr + '>' +
          '<span class="acp-appdata-browser-entry-name">' + ACP.escapeHtml(String((entry && entry.name) || "")) + "</span>" +
          '<span class="acp-appdata-browser-entry-path">' + ACP.escapeHtml(String((entry && entry.path) || "")) + "</span>" +
        "</div>"
      );
    });
    browserListHtml = browserListHtml.concat(entryHtml);

    html.push(
      '<section class="acp-simple-modal-card acp-simple-modal-list-card">',
      '<div class="acp-simple-modal-card-head"><div class="acp-simple-modal-card-title">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesManualTitle", "Manual source paths")) + "</div></div>",
      '<div class="acp-simple-modal-card-body">',
      manualHtml.length
        ? ('<div class="acp-appdata-source-manual-list">' + manualHtml.join("") + "</div>")
        : ('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesManualEmpty", "No manual appdata source paths have been added yet.")) + "</div>"),
      "</div>",
      "</section>",
      '<section class="acp-simple-modal-card">',
      '<div class="acp-simple-modal-card-head"><div class="acp-simple-modal-card-title">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesAddTitle", "Add a source")) + "</div></div>",
      '<div class="acp-simple-modal-card-body">',
      '<p class="acp-simple-modal-copyline">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesHint", "Only add dedicated appdata roots. Direct child folders under each root are treated as cleanup candidates.")) + "</p>",
      '<div class="acp-appdata-browser-shell">',
      '<div class="acp-appdata-browser-current">',
      '<div class="acp-modal-result-label">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesCurrentPathLabel", "Current path")) + "</div>",
      '<div class="acp-appdata-browser-current-path"><code class="acp-modal-path">' + ACP.escapeHtml(currentPath) + "</code></div>",
      "</div>",
      trailHtml.length
        ? ('<div class="acp-appdata-browser-trail">' + trailHtml.join("") + "</div>")
        : "",
      '<div class="' + ACP.escapeHtml(pathStatusClass) + '">' + ACP.escapeHtml(pathStatusMessage || ACP.t(strings, "appdataSourcesManualHint", "Select a folder path and add it when you reach the full appdata root.")) + "</div>",
      browserListHtml.length
        ? ('<div class="acp-appdata-browser-list">' + browserListHtml.join("") + "</div>")
        : ('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesBrowseEmptyMessage", "No child folders are available under the current path.")) + "</div>"),
      '<div class="acp-appdata-browser-actions">',
      '<button type="button" class="acp-button acp-button-secondary" data-action="add-current-appdata-source"' + ((!canAddCurrentPath || state.busy || browser.loading) ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesAddCurrentLabel", "Add selected path")) + "</button>",
      "</div>",
      '<div class="acp-modal-feedback" data-role="appdata-sources-feedback">' + ACP.escapeHtml(feedbackMessage) + "</div>",
      "</div>",
      "</div>",
      "</section>",
      '<details class="acp-simple-disclosure acp-simple-modal-wide-disclosure">',
      '<summary>' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesEffectiveTitle", "Effective scan roots")) + "</summary>"
    );

    if (!effective.length) {
      html.push('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesEffectiveEmpty", "No appdata sources are currently available.")) + "</div>");
    } else {
      html.push('<div class="acp-appdata-source-list">');
      $.each(effective, function(_, path) {
        html.push('<code class="acp-modal-path">' + ACP.escapeHtml(path || "") + "</code>");
      });
      html.push("</div>");
    }

    html.push("</details></div>");
    return html.join("");
  };

  ACP.buildZfsPathMappingsModalHtml = function(context) {
    var state = context.state || {};
    var strings = context.strings || {};
    var settings = state.settings || {};
    var browser = state.zfsPathMappingBrowser || {};
    var mappings = $.isArray(browser.mappings) ? browser.mappings : ($.isArray(settings.zfsPathMappings) ? settings.zfsPathMappings : []);
    var savedMappings = $.isArray(settings.zfsPathMappings) ? settings.zfsPathMappings : [];
    var suggestions = (state.appdataSources && $.isArray(state.appdataSources.zfsPathMappingSuggestions)) ? state.appdataSources.zfsPathMappingSuggestions : [];
    var draft = $.isPlainObject(browser.draft) ? browser.draft : {};
    var breadcrumbs = $.isArray(browser.breadcrumbs) ? browser.breadcrumbs : [];
    var entries = $.isArray(browser.entries) ? browser.entries : [];
    var currentPath = String(browser.currentPath || browser.root || "/mnt");
    var activeField = String(browser.activeField || "shareRoot") === "datasetRoot" ? "datasetRoot" : "shareRoot";
    var feedbackMessage = String(browser.feedbackMessage || "");
    var disabledAttr = (state.busy || browser.loading) ? ' disabled="disabled"' : "";
    var browserEntryAttr = (state.busy || browser.loading)
      ? ' aria-disabled="true" tabindex="-1"'
      : ' role="button" tabindex="0"';
    var trailHtml = [];
    var mappingHtml = [];
    var suggestionHtml = [];
    var browserListHtml = [];
    var shareRoot = String(draft.shareRoot || "");
    var datasetRoot = String(draft.datasetRoot || "");
    var shareRootLabel = ACP.t(strings, "zfsPathMappingsShareRootLabel", "Unraid share root");
    var datasetRootLabel = ACP.t(strings, "zfsPathMappingsDatasetRootLabel", "ZFS dataset mount root");
    var shareRootDisplay = shareRoot || ACP.t(strings, "notSelectedLabel", "Not selected");
    var datasetRootDisplay = datasetRoot || ACP.t(strings, "notSelectedLabel", "Not selected");
    var draftPartial = (!!shareRoot || !!datasetRoot) && (!shareRoot || !datasetRoot || shareRoot === datasetRoot);
    var draftComplete = !!shareRoot && !!datasetRoot && shareRoot !== datasetRoot;
    var draftKey = shareRoot + "=>" + datasetRoot;
    var draftDuplicate = false;
    var effectiveMappings = [];
    var savedMappingKeys = $.map(savedMappings, function(mapping) {
      return String((mapping && mapping.shareRoot) || "") + "=>" + String((mapping && mapping.datasetRoot) || "");
    });
    var currentMappingKeys = $.map(mappings, function(mapping) {
      return String((mapping && mapping.shareRoot) || "") + "=>" + String((mapping && mapping.datasetRoot) || "");
    });
    var draftStatusMessage = "";
    var draftStatusClass = "acp-modal-hint";
    var canAddMapping = draftComplete;
    var canSaveMappings = false;

    draftDuplicate = $.inArray(draftKey, currentMappingKeys) !== -1;
    if (draftComplete && !draftDuplicate) {
      effectiveMappings = mappings.concat([{
        shareRoot: shareRoot,
        datasetRoot: datasetRoot
      }]);
    } else {
      effectiveMappings = mappings.slice(0);
    }

    if (draftPartial) {
      draftStatusMessage = ACP.t(strings, "zfsPathMappingsDraftPartialMessage", "Finish both roots before saving. ZFS mappings only affect dataset delete resolution, not scan discovery.");
      draftStatusClass += " is-warning";
    } else if (draftComplete && !draftDuplicate) {
      draftStatusMessage = ACP.t(strings, "zfsPathMappingsDraftPendingSaveMessage", "Save mappings will add the current draft automatically. Mappings change ZFS dataset resolution only; they do not change which rows are discovered.");
    } else {
      draftStatusMessage = ACP.t(strings, "zfsPathMappingsResolutionHint", "Mappings change ZFS dataset resolution only. They do not change whether orphan rows are discovered.");
    }

    canSaveMappings = !state.busy &&
      !browser.loading &&
      !draftPartial &&
      JSON.stringify(effectiveMappings) !== JSON.stringify(savedMappings);
    var html = [
      '<div class="acp-modal-summary">',
      '<div class="acp-modal-copy">',
      '<div class="acp-modal-subcopy">' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsLead", "Map the Unraid share root to the real dataset mount root so matched orphan rows can resolve exact ZFS datasets safely.")) + "</div>",
      '<div class="acp-modal-hint">' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsHint", "Choose the share root first, then the matching dataset mount root. Only exact dataset mountpoint matches become ZFS-backed delete candidates.")) + "</div>",
      "</div>",
      '<div class="acp-modal-actions-row">',
      '<button type="button" class="acp-button acp-button-secondary" data-action="save-zfs-path-mappings"' + ((!canSaveMappings || state.busy || browser.loading) ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsSaveLabel", "Save mappings")) + "</button>",
      "</div>",
      "</div>",
      '<div class="acp-modal-panel">',
      '<div class="acp-modal-panel-title">' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsExistingTitle", "Configured mappings")) + "</div>"
    ];

    $.each(mappings, function(_, mapping) {
      var share = String((mapping && mapping.shareRoot) || "");
      var dataset = String((mapping && mapping.datasetRoot) || "");

      if (!share || !dataset) {
        return;
      }

      mappingHtml.push(
        '<div class="acp-zfs-mapping-item">' +
          '<div class="acp-zfs-mapping-paths">' +
            '<div class="acp-modal-result-destination">' +
              '<span class="acp-modal-result-label">' + ACP.escapeHtml(shareRootLabel) + '</span>' +
              '<code class="acp-modal-path">' + ACP.escapeHtml(share) + "</code>" +
            "</div>" +
            '<div class="acp-modal-result-destination">' +
              '<span class="acp-modal-result-label">' + ACP.escapeHtml(datasetRootLabel) + '</span>' +
              '<code class="acp-modal-path acp-modal-path-secondary">' + ACP.escapeHtml(dataset) + "</code>" +
            "</div>" +
          "</div>" +
          '<button type="button" class="acp-button acp-button-secondary" data-action="remove-zfs-path-mapping" data-share-root="' + ACP.escapeHtml(share) + '" data-dataset-root="' + ACP.escapeHtml(dataset) + '"' + disabledAttr + '>' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsRemoveLabel", "Remove")) + "</button>" +
        "</div>"
      );
    });

    if (!mappingHtml.length) {
      html.push('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsEmpty", "No ZFS path mappings have been added yet.")) + "</div>");
    } else {
      html.push('<div class="acp-zfs-mapping-list">' + mappingHtml.join("") + "</div>");
    }

    html.push("</div>");

    $.each(suggestions, function(_, suggestion) {
      var share = String((suggestion && suggestion.shareRoot) || "");
      var dataset = String((suggestion && suggestion.datasetRoot) || "");
      var datasetName = String((suggestion && suggestion.datasetName) || "");
      var suggestionKey = share + "=>" + dataset;

      if (!share || !dataset || $.inArray(suggestionKey, currentMappingKeys) !== -1) {
        return;
      }

      suggestionHtml.push(
        '<div class="acp-zfs-suggestion-item">' +
          '<div class="acp-zfs-mapping-paths">' +
            '<div class="acp-modal-result-destination">' +
              '<span class="acp-modal-result-label">' + ACP.escapeHtml(shareRootLabel) + '</span>' +
              '<code class="acp-modal-path">' + ACP.escapeHtml(share) + "</code>" +
            "</div>" +
            '<div class="acp-modal-result-destination">' +
              '<span class="acp-modal-result-label">' + ACP.escapeHtml(datasetRootLabel) + '</span>' +
              '<code class="acp-modal-path acp-modal-path-secondary">' + ACP.escapeHtml(dataset) + "</code>" +
            "</div>" +
            (datasetName ? ('<div class="acp-modal-hint">' + ACP.escapeHtml(datasetName) + "</div>") : "") +
          "</div>" +
          '<button type="button" class="acp-button acp-button-secondary" data-action="use-zfs-path-mapping-suggestion" data-share-root="' + ACP.escapeHtml(share) + '" data-dataset-root="' + ACP.escapeHtml(dataset) + '"' + disabledAttr + '>' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsSuggestionUseLabel", "Use suggestion")) + "</button>" +
        "</div>"
      );
    });

    if (suggestionHtml.length) {
      html.push(
        '<div class="acp-modal-panel">',
        '<div class="acp-modal-panel-title">' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsSuggestedTitle", "Suggested mappings")) + "</div>",
        '<div class="acp-modal-hint">' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsSuggestedHint", "These pairings were inferred from your effective scan roots and detected ZFS mountpoints. Review them before saving.")) + "</div>",
        '<div class="acp-zfs-suggestion-list">' + suggestionHtml.join("") + "</div>",
        "</div>"
      );
    }

    $.each(breadcrumbs, function(_, crumb) {
      trailHtml.push('<span class="acp-appdata-browser-trail-part">' + ACP.escapeHtml(String((crumb && crumb.label) || "")) + "</span>");
    });

    if (browser.parentPath) {
      browserListHtml.push(
        '<div class="acp-appdata-browser-entry acp-appdata-browser-entry-parent" data-action="browse-zfs-mapping-parent"' + browserEntryAttr + '>' +
          '<span class="acp-appdata-browser-entry-name">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesBrowseParentLabel", "...")) + "</span>" +
          '<span class="acp-appdata-browser-entry-path">' + ACP.escapeHtml(String(browser.parentPath || "")) + "</span>" +
        "</div>"
      );
    }

    $.each(entries, function(_, entry) {
      browserListHtml.push(
        '<div class="acp-appdata-browser-entry" data-action="browse-zfs-mapping-path" data-path="' + ACP.escapeHtml(String((entry && entry.path) || "")) + '"' + browserEntryAttr + '>' +
          '<span class="acp-appdata-browser-entry-name">' + ACP.escapeHtml(String((entry && entry.name) || "")) + "</span>" +
          '<span class="acp-appdata-browser-entry-path">' + ACP.escapeHtml(String((entry && entry.path) || "")) + "</span>" +
        "</div>"
      );
    });

    html.push(
      '<div class="acp-modal-panel">',
      '<div class="acp-modal-panel-title">' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsDraftTitle", "Add mapping")) + "</div>",
      '<div class="acp-zfs-mapping-draft-grid">',
      '<div class="acp-zfs-mapping-field">',
      '<span class="acp-modal-result-label">' + ACP.escapeHtml(shareRootLabel) + "</span>",
      '<code class="acp-modal-path">' + ACP.escapeHtml(shareRootDisplay) + "</code>",
      "</div>",
      '<div class="acp-zfs-mapping-field">',
      '<span class="acp-modal-result-label">' + ACP.escapeHtml(datasetRootLabel) + "</span>",
      '<code class="acp-modal-path acp-modal-path-secondary">' + ACP.escapeHtml(datasetRootDisplay) + "</code>",
      "</div>",
      "</div>",
      '<div class="' + ACP.escapeHtml(draftStatusClass) + '">' + ACP.escapeHtml(draftStatusMessage) + "</div>",
      '<div class="acp-modal-result-destination">',
      '<span class="acp-modal-result-label">' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsCurrentTargetLabel", "Picker target")) + "</span>",
      '<div class="acp-zfs-mapping-target-actions">',
      '<button type="button" class="acp-button ' + (activeField === "shareRoot" ? "acp-button-primary" : "acp-button-secondary") + '" data-action="set-zfs-browser-field" data-field="shareRoot"' + disabledAttr + '>' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsBrowseShareLabel", "Browse share root")) + "</button>",
      '<button type="button" class="acp-button ' + (activeField === "datasetRoot" ? "acp-button-primary" : "acp-button-secondary") + '" data-action="set-zfs-browser-field" data-field="datasetRoot"' + disabledAttr + '>' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsBrowseDatasetLabel", "Browse ZFS mount root")) + "</button>",
      "</div>",
      "</div>",
      '<div class="acp-appdata-browser-actions">',
      '<button type="button" class="acp-button acp-button-secondary" data-action="use-current-zfs-mapping-path"' + disabledAttr + '>' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsUseCurrentLabel", "Use current path")) + "</button>",
      '<button type="button" class="acp-button acp-button-secondary" data-action="clear-zfs-mapping-draft"' + disabledAttr + '>' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsClearDraftLabel", "Clear draft")) + "</button>",
      '<button type="button" class="acp-button acp-button-primary" data-action="add-zfs-path-mapping"' + ((!canAddMapping || state.busy || browser.loading) ? ' disabled="disabled"' : "") + '>' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsAddLabel", "Add mapping")) + "</button>",
      "</div>",
      "</div>",
      '<div class="acp-modal-panel">',
      '<div class="acp-modal-panel-title">' + ACP.escapeHtml(ACP.t(strings, "zfsPathMappingsBrowserTitle", "Folder picker")) + "</div>",
      '<div class="acp-appdata-browser-shell">',
      '<div class="acp-appdata-browser-current">',
      '<div class="acp-modal-result-label">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesCurrentPathLabel", "Current path")) + "</div>",
      '<div class="acp-appdata-browser-current-path"><code class="acp-modal-path">' + ACP.escapeHtml(currentPath) + "</code></div>",
      "</div>",
      trailHtml.length ? ('<div class="acp-appdata-browser-trail">' + trailHtml.join("") + "</div>") : "",
      browser.loading
        ? ('<div class="acp-appdata-browser-status is-loading">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesBrowseLoadingMessage", "Loading folders from the selected path.")) + "</div>")
        : "",
      browserListHtml.length
        ? ('<div class="acp-appdata-browser-list">' + browserListHtml.join("") + "</div>")
        : ('<div class="acp-utility-empty">' + ACP.escapeHtml(ACP.t(strings, "appdataSourcesBrowseEmptyMessage", "No child folders are available under the current path.")) + "</div>"),
      '<div class="acp-modal-feedback" data-role="zfs-path-mappings-feedback">' + ACP.escapeHtml(feedbackMessage) + "</div>",
      "</div>",
      "</div>"
    );

    return html.join("");
  };
})(window, document, jQuery);
