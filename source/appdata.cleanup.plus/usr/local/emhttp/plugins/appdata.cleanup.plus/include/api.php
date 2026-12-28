<?php

function appdataCleanupPlusBuildDashboardPayload($dockerRunning, $settings, $rows, $summary, $scanToken, $scanWarningMessage="", $scanMetrics=array()) {
  return array(
    "ok" => true,
    "payload" => array(
      "ok" => true,
      "dockerRunning" => $dockerRunning,
      "summary" => $summary,
      "rows" => $rows,
      "scanToken" => $scanToken,
      "scanWarningMessage" => $scanWarningMessage,
      "scanMetrics" => is_array($scanMetrics) ? $scanMetrics : array(),
      "scanVerification" => appdataCleanupPlusScanVerification($scanMetrics),
      "settings" => $settings,
      "appdataSourceInfo" => buildAppdataCleanupPlusSourceInfo($settings)
    )
  );
}

function appdataCleanupPlusCreateScanMetrics() {
  $started = microtime(true);
  $store =& appdataCleanupPlusRuntimeStore();
  $store["scanMountInspection"] = array("reasonCounts" => array());

  return array(
    "startedAt" => date("c"),
    "startedMicrotime" => $started,
    "lastMicrotime" => $started,
    "phases" => array()
  );
}

function appdataCleanupPlusMarkScanPhase(&$metrics, $name, $extra=array()) {
  $now = microtime(true);
  $started = isset($metrics["startedMicrotime"]) ? (float)$metrics["startedMicrotime"] : $now;
  $last = isset($metrics["lastMicrotime"]) ? (float)$metrics["lastMicrotime"] : $started;
  $phase = array(
    "name" => (string)$name,
    "durationMs" => (int)round(($now - $last) * 1000),
    "elapsedMs" => (int)round(($now - $started) * 1000)
  );

  foreach ( is_array($extra) ? $extra : array() as $key => $value ) {
    if ( is_scalar($value) || $value === null ) {
      $phase[$key] = $value;
    }
  }

  $metrics["phases"][] = $phase;
  $metrics["lastMicrotime"] = $now;
}

function appdataCleanupPlusFinalizeScanMetrics($metrics) {
  $store =& appdataCleanupPlusRuntimeStore();
  $mountInspection = appdataCleanupPlusSanitizeMountInspection($store["scanMountInspection"] ?? array());
  unset($store["scanMountInspection"]);
  $now = microtime(true);
  $started = isset($metrics["startedMicrotime"]) ? (float)$metrics["startedMicrotime"] : $now;
  $phases = isset($metrics["phases"]) && is_array($metrics["phases"]) ? $metrics["phases"] : array();

  $result = array(
    "startedAt" => isset($metrics["startedAt"]) ? (string)$metrics["startedAt"] : "",
    "totalMs" => (int)round(($now - $started) * 1000),
    "phases" => $phases,
    "dockerInventory" => appdataCleanupPlusSanitizeDockerDiagnostics($metrics["dockerInventory"] ?? array()),
    "mountInspection" => $mountInspection
  );
  if (isset($store["scanPathComparison"])) {
    $cache = $store["scanPathComparison"];
    $result["pathComparisonCache"] = array("hitCount" => $cache["hitCount"], "missCount" => $cache["missCount"],
      "entryCount" => count($cache["entries"]), "capacityReached" => $cache["capacityReached"]);
  }
  return $result;
}

function appdataCleanupPlusScanVerification($metrics) {
  if (empty($metrics["phases"])) return "not_checked";
  if (($metrics["dockerInventory"]["reasonCode"] ?? "not_checked") !== "not_checked" && empty($metrics["dockerInventory"]["verified"])) return "incomplete";
  foreach ($metrics["phases"] ?? array() as $phase) {
    if (!empty($phase["dockerInventoryUnverified"]) || !empty($phase["composeInventoryUncertain"])) return "incomplete";
  }
  return "verified";
}

// Persisted telemetry is not trusted. Export only the known timing/counter
// schema so future fields and user-controlled keys cannot leak into a bundle.
function appdataCleanupPlusSanitizeScanMetrics($metrics) {
  $metrics = is_array($metrics) ? $metrics : array();
  $out = array("startedAt" => "", "totalMs" => is_numeric($metrics["totalMs"] ?? null) ? max(0, min(100000000, (int)$metrics["totalMs"])) : 0, "phases" => array());
  if (is_string($metrics["startedAt"] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $metrics["startedAt"])) $out["startedAt"] = $metrics["startedAt"];
  $names = array("settings", "template_glob", "docker_state", "docker_query", "template_scan", "compose_scan", "filesystem_discovery", "candidate_filtering", "row_build", "snapshot_write", "fallback_heavy_row_build", "filter_installed", "filter_compose", "filter_existing", "filter_parent", "filter_parent_mounts", "filter_vm");
  $counts = array("durationMs", "elapsedMs", "templateFileCount", "containerCount", "templateVolumeCount", "projectCount", "fileCount", "protectedPathCount", "filesystemVolumeCount", "directChildDirectoryCount", "beforeCount", "afterCount", "rowCount");
  $flags = array("dockerRunning", "engineReachable", "truncated", "rootMounted", "uncertain", "dockerInventoryUnverified", "composeInventoryUncertain", "snapshotWritten");
  foreach (array_slice(is_array($metrics["phases"] ?? null) ? $metrics["phases"] : array(), 0, 32) as $phase) {
    if (!is_array($phase) || !in_array($phase["name"] ?? "", $names, true)) continue;
    $next = array("name" => $phase["name"]);
    foreach ($counts as $key) if (isset($phase[$key]) && is_numeric($phase[$key])) $next[$key] = max(0, min(100000000, (int)$phase[$key]));
    foreach ($flags as $key) if (isset($phase[$key]) && is_bool($phase[$key])) $next[$key] = $phase[$key];
    switch ($phase["name"]) {
      case "row_build":
      case "fallback_heavy_row_build":
        $detailKeys = array("pathClassificationMs", "storageResolutionMs", "pathSafetyMs", "folderStatsMs", "mountEvidenceMs");
        break;
      case "filesystem_discovery":
        $detailKeys = array("checkedSourceCount", "unavailableSourceCount");
        break;
      case "snapshot_write":
        $detailKeys = array("pruneMs", "commitMs", "pruneInspectedCount");
        break;
      default:
        $detailKeys = array();
    }
    foreach ($detailKeys as $key) {
      if (is_int($phase[$key] ?? null)) $next[$key] = max(0, min(100000000, $phase[$key]));
    }
    $out["phases"][] = $next;
  }
  if (is_array($metrics["pathComparisonCache"] ?? null)) {
    $cache = $metrics["pathComparisonCache"];
    $out["pathComparisonCache"] = array();
    foreach (array("hitCount", "missCount", "entryCount") as $key) {
      if (is_int($cache[$key] ?? null)) $out["pathComparisonCache"][$key] = max(0, min(100000000, $cache[$key]));
    }
    if (is_bool($cache["capacityReached"] ?? null)) $out["pathComparisonCache"]["capacityReached"] = $cache["capacityReached"];
  }
  $out["dockerInventory"] = appdataCleanupPlusSanitizeDockerDiagnostics($metrics["dockerInventory"] ?? array());
  $out["mountInspection"] = appdataCleanupPlusSanitizeMountInspection($metrics["mountInspection"] ?? array());
  return $out;
}

function appdataCleanupPlusPersistLatestScanMetrics($metrics) {
  if ( ! is_array($metrics) || empty($metrics["phases"]) ) {
    return false;
  }

  return writeAppdataCleanupPlusJsonFile(appdataCleanupPlusLatestScanMetricsFile(), $metrics);
}

function buildAuditHistoryPayload($limit=0) {
  $effectiveLimit = max(0, (int)$limit);
  $history = getAppdataCleanupPlusAuditHistory($effectiveLimit > 0 ? ($effectiveLimit + 1) : 0);
  $hasMore = false;

  if ( $effectiveLimit > 0 && count($history) > $effectiveLimit ) {
    $history = array_slice($history, 0, $effectiveLimit);
    $hasMore = true;
  }

  return array(
    "auditHistory" => buildAuditHistoryRowsFromEntries($history),
    "hasMore" => $hasMore
  );
}

function buildDashboardQuarantineSummaryPayload() {
  return buildQuarantineManagerPayload(false)["summary"];
}

function appdataCleanupPlusOperationProgressDir() {
  return appdataCleanupPlusRuntimeDir() . "/operation-progress";
}

function appdataCleanupPlusSetActiveOperation($id) {
  $file = appdataCleanupPlusRuntimeDir() . "/active-operation.json";
  $ok = writeAppdataCleanupPlusJsonFile($file, array("id" => (string)$id));
  if ( $ok ) @chmod($file, 0600);
  return $ok;
}

function appdataCleanupPlusOperationProgressId($rawId="") {
  $id = (string)$rawId;
  return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/D', $id) ? $id : "";
}

function appdataCleanupPlusOperationProgressFile($progressId) {
  $id = appdataCleanupPlusOperationProgressId($progressId);

  if ( $id === "" ) {
    return "";
  }

  return appdataCleanupPlusOperationProgressDir() . "/" . $id . ".json";
}

function appdataCleanupPlusDefaultOperationProgress($progressId, $operation="delete", $requestedCount=0) {
  return array(
    "id" => appdataCleanupPlusOperationProgressId($progressId),
    "operation" => (string)$operation,
    "status" => "running",
    "startedAt" => date("c"),
    "updatedAt" => date("c"),
    "message" => "Preparing cleanup operation.",
    "requestedCount" => max(0, (int)$requestedCount),
    "totalRoots" => max(0, (int)$requestedCount),
    "completedRoots" => 0,
    "totalItems" => 0,
    "processedItems" => 0,
    "currentPath" => "",
    "recent" => array(),
    "results" => array(),
    "acknowledged" => false,
    "summary" => null
  );
}

function appdataCleanupPlusReadOperationProgress($progressId) {
  $file = appdataCleanupPlusOperationProgressFile($progressId);
  $payload = $file && ! is_link($file) && is_file($file) && filesize($file) <= 16777216
    ? readAppdataCleanupPlusJsonFile($file, array()) : array();

  return is_array($payload) ? $payload : array();
}

function appdataCleanupPlusWriteOperationProgress($progressId, $payload) {
  $file = appdataCleanupPlusOperationProgressFile($progressId);

  if ( ! $file ) {
    return false;
  }

  if ( is_link($file) || pathHasSymlinkSegment(dirname($file)) ) return false;
  while ( strlen(appdataCleanupPlusJsonEncode($payload, JSON_PRETTY_PRINT)) > 16777200 ) {
    $results = (array)($payload["results"] ?? array());
    if ( ! $results ) return false;
    $payload["results"] = array_slice($results, max(1, (int)ceil(count($results) / 2)));
    $payload["resultsLimited"] = true;
  }
  $written = writeAppdataCleanupPlusJsonFile($file, $payload);
  return $written;
}

function appdataCleanupPlusInitializeOperationProgress($progressId, $operation, $requestedCount) {
  $id = appdataCleanupPlusOperationProgressId($progressId);

  if ( $id === "" || file_exists(appdataCleanupPlusOperationProgressFile($id)) || is_link(appdataCleanupPlusOperationProgressFile($id)) ) {
    return "";
  }

  ensureAppdataCleanupPlusDirectory(appdataCleanupPlusOperationProgressDir());
  // Match progress to the actual cleanup lock, not merely an old PID. Status
  // readers never acquire/recover the lock or resume filesystem work.
  $store =& appdataCleanupPlusRuntimeStore();
  $handle = $store["runtimeLocks"]["cleanup-operation"] ?? null;
  if ( is_resource($handle) ) {
    @rewind($handle);
    $lockPayload = json_decode((string)stream_get_contents($handle), true);
    $metadata = is_array($lockPayload["metadata"] ?? null) ? $lockPayload["metadata"] : array();
    $metadata["operationProgressId"] = $id;
    @ftruncate($handle, 0);
    @rewind($handle);
    @fwrite($handle, appdataCleanupPlusJsonEncode(array("name" => "cleanup-operation", "pid" => getmypid(), "startedAt" => $lockPayload["startedAt"] ?? date("c"), "metadata" => $metadata)) . "\n");
    @fflush($handle);
  }
  if ( ! appdataCleanupPlusSetActiveOperation($id) || ! appdataCleanupPlusWriteOperationProgress($id, appdataCleanupPlusDefaultOperationProgress($id, $operation, $requestedCount)) ) return "";
  $GLOBALS["appdataCleanupPlusActiveOperation"] = $id;
  ignore_user_abort(true);
  appdataCleanupPlusPruneOperationProgress($id);

  return $id;
}

function appdataCleanupPlusUpdateOperationProgress($progressId, $patch=array(), $force=false) {
  $id = appdataCleanupPlusOperationProgressId($progressId);
  $payload = array();

  if ( $id === "" ) {
    return false;
  }

  $payload = appdataCleanupPlusReadOperationProgress($id);
  if ( empty($payload) ) {
    $payload = appdataCleanupPlusDefaultOperationProgress($id);
  }

  foreach ( is_array($patch) ? $patch : array() as $key => $value ) {
    $payload[$key] = $value;
  }

  $payload["updatedAt"] = date("c");

  return appdataCleanupPlusWriteOperationProgress($id, $payload);
}

function appdataCleanupPlusOperationProgressAddTotal($progressId, $count) {
  $id = appdataCleanupPlusOperationProgressId($progressId);
  $payload = $id ? appdataCleanupPlusReadOperationProgress($id) : array();

  if ( empty($payload) ) {
    return false;
  }

  $payload["totalItems"] = max(0, (int)($payload["totalItems"] ?? 0)) + max(0, (int)$count);

  return appdataCleanupPlusUpdateOperationProgress($id, array(
    "totalItems" => $payload["totalItems"]
  ), true);
}

function appdataCleanupPlusOperationProgressRecordItem($progressId, $path, $type="file", $status="deleted") {
  $id = appdataCleanupPlusOperationProgressId($progressId);
  $payload = $id ? appdataCleanupPlusReadOperationProgress($id) : array();
  $recent = array();

  if ( empty($payload) ) {
    return false;
  }

  $recent = isset($payload["recent"]) && is_array($payload["recent"]) ? $payload["recent"] : array();
  $recent[] = array(
    "path" => (string)$path,
    "type" => (string)$type,
    "status" => (string)$status,
    "at" => date("c")
  );

  if ( count($recent) > 100 ) {
    $recent = array_slice($recent, -100);
  }

  $payload["processedItems"] = max(0, (int)($payload["processedItems"] ?? 0)) + 1;
  $payload["currentPath"] = (string)$path;
  $payload["recent"] = $recent;

  return appdataCleanupPlusUpdateOperationProgress($id, array(
    "processedItems" => $payload["processedItems"],
    "currentPath" => $payload["currentPath"],
    "recent" => $payload["recent"],
    "message" => "Deleting files."
  ), false);
}

function appdataCleanupPlusOperationProgressCompleteRoot($progressId, $path, $status="deleted") {
  $id = appdataCleanupPlusOperationProgressId($progressId);
  $payload = $id ? appdataCleanupPlusReadOperationProgress($id) : array();

  if ( empty($payload) ) {
    return false;
  }

  $payload["completedRoots"] = max(0, (int)($payload["completedRoots"] ?? 0)) + 1;
  $payload["currentPath"] = (string)$path;

  return appdataCleanupPlusUpdateOperationProgress($id, array(
    "completedRoots" => $payload["completedRoots"],
    "currentPath" => $payload["currentPath"],
    "message" => $status === "error" ? "Cleanup hit an error." : "Cleanup is still running."
  ), true);
}

function appdataCleanupPlusFinalizeOperationProgress($progressId, $status, $message="", $summary=null) {
  $id = appdataCleanupPlusOperationProgressId($progressId);
  $patch = array(
    "status" => (string)$status,
    "message" => (string)$message
  );

  if ( is_array($summary) ) {
    $patch["summary"] = $summary;
  }

  return $id !== "" ? appdataCleanupPlusUpdateOperationProgress($id, $patch, true) : false;
}

function appdataCleanupPlusOperationProgressRecordResult($progressId, $result) {
  if ( ! $progressId ) return;
  $payload = appdataCleanupPlusReadOperationProgress($progressId);
  $result = array_intersect_key($result, array_flip(array("path", "displayPath", "sourcePath", "destination", "restoredPath", "status", "message", "datasetName", "datasetMountpoint", "recursive", "zfsImpactSummary", "zfsChildDatasets", "zfsSnapshots", "zfsChildDatasetCount", "zfsSnapshotCount")));
  foreach ( array("zfsChildDatasets", "zfsSnapshots") as $key ) {
    if ( isset($result[$key]) && count($result[$key]) > 100 ) {
      $result[$key] = array_slice($result[$key], 0, 100);
      $payload["resultsLimited"] = true;
    }
  }
  $results = (array)($payload["results"] ?? array());
  $results[] = $result;
  $summary = is_array($payload["summary"] ?? null) ? $payload["summary"] :
    (in_array($payload["operation"] ?? "", array("restore", "purge"), true) ? buildQuarantineManagerActionSummary(array()) : buildOperationSummary(array()));
  $key = array("error" => "errors", "conflict" => "conflicts")[$result["status"] ?? ""] ?? ($result["status"] ?? "");
  if ( isset($summary[$key]) ) $summary[$key]++;
  appdataCleanupPlusUpdateOperationProgress($progressId, array("summary" => $summary, "results" => array_slice($results, -500), "resultsLimited" => ! empty($payload["resultsLimited"]) || count($results) > 500), true);
}

function appdataCleanupPlusFinalizeOperationResults($progressId, $summary) {
  $hasWarnings = false;
  foreach ( array("errors", "blocked", "missing", "skipped", "conflicts") as $key ) {
    if ( (int)($summary[$key] ?? 0) > 0 ) $hasWarnings = true;
  }
  return appdataCleanupPlusFinalizeOperationProgress($progressId, $hasWarnings ? "warning" : "complete", $hasWarnings ? "Cleanup finished with warnings." : "Cleanup finished.", $summary);
}

function appdataCleanupPlusRecoverOperationProgress($payload) {
  if ( ($payload["status"] ?? "") !== "running" ) return $payload;
  $file = appdataCleanupPlusRuntimeLockFile("cleanup-operation");
  $lock = is_file($file) ? appdataCleanupPlusInspectRuntimeLockFile($file) : array();
  // Windows locks prevent reading the lock's bytes while it is held. An
  // atomic pointer outside the locked file is reset on every lock acquisition.
  $active = readAppdataCleanupPlusJsonFile(appdataCleanupPlusRuntimeDir() . "/active-operation.json", array());
  $activeId = ! empty($lock["metadata"]) ? ($lock["metadata"]["operationProgressId"] ?? "") : ($active["id"] ?? "");
  if ( (array_key_exists("held", $lock) && $lock["held"] === false) || ! $lock || $activeId !== ($payload["id"] ?? "") ) {
    $payload["status"] = "interrupted";
    $payload["message"] = "The operation stopped before its final result was recorded. Review recorded results and audit history, then rescan before taking further action.";
  }
  return $payload;
}

function appdataCleanupPlusRecentOperations() {
  if ( ! appdataCleanupPlusValidateRuntimeDirectory(appdataCleanupPlusOperationProgressDir()) ) return array();
  $files = (array)glob(appdataCleanupPlusOperationProgressDir() . "/*.json");
  usort($files, function($a, $b) { return filemtime($b) <=> filemtime($a); });
  $operations = array();
  foreach ( array_slice($files, 0, 100) as $file ) {
    $payload = appdataCleanupPlusReadOperationProgress(basename($file, ".json"));
    if ( ! $payload || ! empty($payload["acknowledged"]) || strtotime($payload["updatedAt"] ?? "") < time() - 86400 ) continue;
    $payload = appdataCleanupPlusRecoverOperationProgress($payload);
    // Lists contain only a bounded summary. Detailed results use the ID endpoint.
    unset($payload["results"], $payload["recent"], $payload["currentPath"]);
    $operations[] = $payload;
  }
  usort($operations, function($a, $b) { return strcmp($b["startedAt"], $a["startedAt"]); });
  return array_slice($operations, 0, 20);
}

function appdataCleanupPlusPruneOperationProgress($activeId) {
  if ( ! appdataCleanupPlusValidateRuntimeDirectory(appdataCleanupPlusOperationProgressDir()) ) return;
  $files = (array)glob(appdataCleanupPlusOperationProgressDir() . "/*.json");
  usort($files, function($a, $b) { return filemtime($b) <=> filemtime($a); });
  $kept = 0;
  foreach ( $files as $file ) {
    $id = basename($file, ".json");
    if ( $id === $activeId || is_link($file) ) continue;
    if ( $kept >= 99 || filemtime($file) < time() - 86400 ) {
      @unlink($file);
      if ( is_file($file . ".lock") && ! is_link($file . ".lock") ) @unlink($file . ".lock");
    } else $kept++;
  }
}

function appdataCleanupPlusInterruptActiveOperation() {
  $id = $GLOBALS["appdataCleanupPlusActiveOperation"] ?? "";
  if ( $id && (appdataCleanupPlusReadOperationProgress($id)["status"] ?? "") === "running" ) {
    appdataCleanupPlusFinalizeOperationProgress($id, "interrupted", "The operation stopped before its final result was recorded. Review recorded results and audit history, then rescan before taking further action.");
  }
}

function handleGetRecentOperations() {
  jsonResponse(array("ok" => true, "operations" => appdataCleanupPlusRecentOperations()));
}

function handleAcknowledgeOperation() {
  $id = appdataCleanupPlusOperationProgressId(getPostedString("operationProgressId"));
  $payload = appdataCleanupPlusReadOperationProgress($id);
  if ( ! $payload || (appdataCleanupPlusRecoverOperationProgress($payload)["status"] ?? "") === "running" ) {
    jsonResponse(array("ok" => false, "message" => "An active operation cannot be dismissed."), 409);
  }
  // Retain the record and all audit evidence; only remove the reminder.
  $ok = appdataCleanupPlusUpdateOperationProgress($id, array("acknowledged" => true));
  jsonResponse(array("ok" => $ok), $ok ? 200 : 500);
}

function handleGetOperationProgress() {
  $progressId = appdataCleanupPlusOperationProgressId(getPostedString("operationProgressId"));
  $payload = $progressId ? appdataCleanupPlusRecoverOperationProgress(appdataCleanupPlusReadOperationProgress($progressId)) : array();

  if ( empty($payload) ) {
    jsonResponse(array(
      "ok" => true,
      "progress" => array(
        "id" => $progressId,
        "status" => "missing",
        "message" => "No progress is available for this operation."
      )
    ));
  }

  jsonResponse(array(
    "ok" => true,
    "progress" => $payload
  ));
}

function appdataCleanupPlusDiagnosticsString($value) {
  return is_scalar($value) || $value === null ? (string)$value : "";
}

function appdataCleanupPlusDiagnosticsRedactPath($path) {
  $raw = trim(str_replace("\\", "/", appdataCleanupPlusDiagnosticsString($path)));
  $segments = array();

  if ( $raw === "" ) {
    return $raw;
  }

  if ( preg_match('/^[A-Z]:\//i', $raw) ) {
    return "<path>";
  }

  if ( $raw[0] !== "/" ) {
    return $raw;
  }

  $segments = explode("/", $raw);

  if ( strpos($raw, "/mnt/") === 0 ) {
    if ( isset($segments[2]) && $segments[2] !== "" && ! preg_match('/^(user|user0|cache|disk\d+)$/i', $segments[2]) ) {
      $segments[2] = "<mount>";
    }

    if ( isset($segments[3]) && $segments[3] !== "" && ! preg_match('/^(appdata|system|domains|isos)$/i', $segments[3]) ) {
      $segments[3] = "<share>";
    }

    for ( $index = 4; $index < count($segments); $index++ ) {
      if ( $segments[$index] !== "" ) {
        $segments[$index] = "<path>";
      }
    }

    return implode("/", $segments);
  }

  // Preserve only reviewed system/container roots, never arbitrary flash names.
  $safeRoots = array("mnt", "boot", "config", "data", "downloads", "media", "cache", "tmp", "temp", "transcode", "movies", "tv", "music", "backup", "backups", "home", "root", "srv", "opt", "var", "etc", "usr");
  foreach ($segments as $index => $segment) {
    if ($segment === "" || preg_match('/^<(?:path|mount|share)(?:-\d+)?>$/D', $segment)) continue;
    if ($index === 1 && in_array($segment, $safeRoots, true)) continue;
    if ($index === 2 && ($segments[1] ?? "") === "boot" && $segment === "config") continue;
    if ($index === 3 && ($segments[1] ?? "") === "boot" && ($segments[2] ?? "") === "config" && $segment === "plugins") continue;
    $segments[$index] = "<path>";
  }
  return implode("/", $segments);
}

function appdataCleanupPlusDiagnosticsRedactText($value) {
  $text = appdataCleanupPlusDiagnosticsString($value);

  if ( $text === "" ) {
    return "";
  }

  // Strip complete URLs before path redaction can consume their scheme.
  // Accept previously redacted scheme fragments as well.
  $text = preg_replace('#(?:\b(?:https?|wss?|ftp|file):|<path(?:-\d+)?>:)//[^\s<>"\']+#i', '<url>', $text);

  // Quoted paths may contain spaces and punctuation. For unquoted error
  // arguments, keep consuming spaces up to the next argument/line delimiter.
  $text = preg_replace_callback('#([\'"])(/[^\\r\\n]*?)\\1#', function($matches) {
    return $matches[1] . appdataCleanupPlusDiagnosticsRedactPath($matches[2]) . $matches[1];
  }, $text);
  $alias = '<(?:audit-)?(?:path|mount|share|app|name|container|dataset|snapshot|row|template)(?:-\d+)?>';
  $text = preg_replace_callback('#(?<![A-Za-z0-9_<>/])/(?:' . $alias . '|[^\\s\'"<>\\[\\]{}(),;:])(?:' . $alias . '|[^\\r\\n\'"<>\\[\\]{}(),;:])*#', function($matches) {
    $candidate = $matches[0];
    preg_match('#(\s+(?:Permission denied|No such file or directory|Input/output error|Read-only file system|Operation not permitted|No space left on device|Device or resource busy|File exists|Directory not empty|Not a directory|Is a directory|Too many open files|Connection timed out|is missing|is unavailable|was not found|could not be read|failed)[.!?]?)\s*$#i', $candidate, $reason);
    $suffix = $reason[0] ?? "";
    if ($suffix === "" && preg_match('/\s+$/', $candidate, $trailing)) $suffix = $trailing[0];
    return appdataCleanupPlusDiagnosticsRedactPath($suffix === "" ? $candidate : substr($candidate, 0, -strlen($suffix))) . $suffix;
  }, $text);
  $text = preg_replace('/(\\b(?:authorization|proxy-authorization)\\s*[:=]\\s*)(?:bearer\\s+)?[^\\s,;]+/i', '$1<redacted>', $text);
  $text = preg_replace('/(\\b(?:cookie|set-cookie)\\s*:\\s*)[^\\r\\n]+/i', '$1<redacted>', $text);
  $text = preg_replace('/([?&](?:csrf|token|key|password|passwd|pass|secret|session|auth|api[_-]?key|access[_-]?token|refresh[_-]?token)[^=\\s]*=)[^\\s&]+/i', '$1<redacted>', $text);
  $text = preg_replace('/(\\b(?:csrf|token|api[_-]?key|access[_-]?token|refresh[_-]?token|password|passwd|secret|session|auth|credential|client[_-]?secret)\\b\\s*[:=]\\s*)(?:"[^"]*"|\'[^\']*\'|[^\\s,;&]+)/i', '$1<redacted>', $text);
  $text = preg_replace('#(\\b(?:https?|wss?)://)(?:[^/@\\s]+@)?\\[[^\\]\\s]+\\](?::\\d+)?#i', '$1<host>', $text);
  $text = preg_replace('#(\\b(?:https?|wss?)://)(?:[^/@\\s]+@)?[^/\\s:]+(?::\\d+)?#i', '$1<host>', $text);
  $text = preg_replace('/\\beyJ[A-Za-z0-9_-]{5,}\\.[A-Za-z0-9_-]{5,}\\.[A-Za-z0-9_-]{5,}\\b/', '<jwt>', $text);
  $text = preg_replace('/\\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\\.[A-Z]{2,}\\b/i', '<email>', $text);
  $text = preg_replace('/\\b(?:\\d{1,3}\\.){3}\\d{1,3}\\b/', '<ipv4>', $text);
  $text = preg_replace_callback('/(?<![A-Za-z0-9])(?:[A-F0-9]{0,4}:){2,7}[A-F0-9]{0,4}(?![A-Za-z0-9])/i', function($matches) {
    return filter_var($matches[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '<ipv6>' : $matches[0];
  }, $text);
  $text = preg_replace('/\\b(?:[A-F0-9]{2}:){5}[A-F0-9]{2}\\b/i', '<mac>', $text);
  $text = preg_replace('/\\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\\b/i', '<uuid>', $text);
  $text = preg_replace('/\\b[0-9a-f]{32,}\\b/i', '<hex>', $text);
  $text = preg_replace('/\\b[A-Za-z0-9_-]{40,}\\b/', '<token>', $text);
  $text = preg_replace('/(\\b(?:host|hostname|server[_-]?name|tower[_-]?name|name)\\b\\s*[:=]\\s*)[^\\s,;]+/i', '$1<host>', $text);
  $text = preg_replace('/\\b[A-Z0-9][A-Z0-9.-]*\\.(?:local|lan|home|internal)\\b/i', '<host>', $text);
  $text = preg_replace('/^([A-Z][a-z]{2}\\s+\\d{1,2}\\s+\\d{2}:\\d{2}:\\d{2}\\s+)\\S+/', '$1<host>', $text);

  return $text;
}

function appdataCleanupPlusDiagnosticsKeyIsSensitive($key) {
  $normalized = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', (string)$key);
  return preg_match('/(?:^|[_-])(?:authorization|cookie|csrf|token|api[_-]?key|access[_-]?token|refresh[_-]?token|password|passwd|secret|session|auth|credential|client[_-]?secret)(?:$|[_-])/i', $normalized) === 1;
}

function appdataCleanupPlusDiagnosticsKeyLooksLikePath($key) {
  return preg_match('/(?:path|root|directory|dir|mountpoint|destination|source|target)$/i', (string)$key) === 1;
}

function appdataCleanupPlusDiagnosticsRedactValue($value, $keyName="") {
  if ( appdataCleanupPlusDiagnosticsKeyIsSensitive($keyName) ) {
    if ( preg_match('/(?:present|count|enabled|exists)$/i', (string)$keyName) && (is_bool($value) || is_int($value) || is_float($value)) ) {
      return $value;
    }

    return "<redacted>";
  }

  if ( is_array($value) ) {
    $redacted = array();

    foreach ( $value as $key => $item ) {
      $redactedKey = is_string($key) ? appdataCleanupPlusDiagnosticsRedactText($key) : $key;
      $redacted[$redactedKey] = appdataCleanupPlusDiagnosticsRedactValue($item, is_string($key) ? $key : "");
    }

    return $redacted;
  }

  if ( is_string($value) ) {
    if ( appdataCleanupPlusDiagnosticsKeyLooksLikePath($keyName) ) {
      return appdataCleanupPlusDiagnosticsRedactPath($value);
    }

    return appdataCleanupPlusDiagnosticsRedactText($value);
  }

  return $value;
}

function appdataCleanupPlusDiagnosticsStateFileEnvelope($path, $data, $count, $limit=0, $read=null, $invalidCount=0) {
  $read = is_array($read) ? $read : appdataCleanupPlusDiagnosticsReadJsonFile($path);
  $included = $read["valid"] ? ($limit > 0 ? count($data) : $count) : 0;
  $omitted = $count === null ? null : max(0, $count - $included);
  $out = array(
    "status" => $read["status"] === "complete" && ($invalidCount > 0 || $omitted > 0) ? "partial" : $read["status"],
    "reasonCode" => $read["reasonCode"],
    "includedCount" => $included,
    "omittedCount" => $omitted,
    "invalidRecordCount" => (int)$invalidCount,
    "path" => appdataCleanupPlusDiagnosticsRedactPath($path),
    "exists" => $read["exists"],
    "readable" => $read["readable"],
    "validation" => $read["validation"],
    "count" => $count,
    "truncated" => $limit > 0 && $count !== null && $count - $invalidCount > $included,
    "data" => $data
  );
  if ($read["status"] !== "complete") $out["omissionReason"] = $read["reasonCode"];
  elseif ($invalidCount > 0) $out["omissionReason"] = "invalid_records";
  elseif ($omitted > 0) $out["omissionReason"] = "bounded_collection";
  return $out;
}

function appdataCleanupPlusDiagnosticsSafetySettingsSummary() {
  $path = appdataCleanupPlusSafetySettingsFile();
  $read = appdataCleanupPlusDiagnosticsReadJsonFile($path);
  $settings = normalizeAppdataCleanupPlusSafetySettings($read["data"]);
  $manualSources = array();
  $zfsMappings = array();

  foreach ( isset($settings["manualAppdataSources"]) && is_array($settings["manualAppdataSources"]) ? $settings["manualAppdataSources"] : array() as $source ) {
    $manualSources[] = appdataCleanupPlusDiagnosticsRedactPath($source);
  }

  foreach ( isset($settings["zfsPathMappings"]) && is_array($settings["zfsPathMappings"]) ? $settings["zfsPathMappings"] : array() as $mapping ) {
    if ( ! is_array($mapping) ) {
      continue;
    }

    $zfsMappings[] = array(
      "shareRoot" => appdataCleanupPlusDiagnosticsRedactPath(isset($mapping["shareRoot"]) ? $mapping["shareRoot"] : ""),
      "datasetRoot" => appdataCleanupPlusDiagnosticsRedactPath(isset($mapping["datasetRoot"]) ? $mapping["datasetRoot"] : "")
    );
  }

  $summary = array(
    "enablePermanentDelete" => ! empty($settings["enablePermanentDelete"]),
    "enableZfsDatasetDelete" => ! empty($settings["enableZfsDatasetDelete"]),
    "quarantineRoot" => appdataCleanupPlusDiagnosticsRedactPath(isset($settings["quarantineRoot"]) ? $settings["quarantineRoot"] : ""),
    "defaultQuarantinePurgeDays" => isset($settings["defaultQuarantinePurgeDays"]) ? (int)$settings["defaultQuarantinePurgeDays"] : 0,
    "manualAppdataSources" => $manualSources,
    "zfsPathMappings" => $zfsMappings
  );

  return appdataCleanupPlusDiagnosticsStateFileEnvelope($path, $summary, $read["valid"] ? count($summary) : null, 0, $read);
}

function appdataCleanupPlusDiagnosticsQuarantineRegistrySummary($limit=50) {
  $path = appdataCleanupPlusQuarantineRegistryFile();
  $read = appdataCleanupPlusDiagnosticsReadJsonFile($path);
  $registry = $read["data"];
  $records = array();
  $count = $read["valid"] ? count($registry) : null;
  $index = 0;
  $invalidCount = 0;

  foreach ( $registry as $record ) {
    if ( ! is_array($record) ) {
      $invalidCount++;
      continue;
    }
    if ( $limit > 0 && count($records) >= $limit ) continue;

    $index++;
    $records[] = array(
      "id" => "<quarantine-" . $index . ">",
      "sourcePath" => appdataCleanupPlusDiagnosticsRedactPath(isset($record["sourcePath"]) ? $record["sourcePath"] : ""),
      "destination" => appdataCleanupPlusDiagnosticsRedactPath(isset($record["destination"]) ? $record["destination"] : ""),
      "quarantineRoot" => appdataCleanupPlusDiagnosticsRedactPath(isset($record["quarantineRoot"]) ? $record["quarantineRoot"] : ""),
      "quarantinedAt" => isset($record["quarantinedAt"]) ? (string)$record["quarantinedAt"] : "",
      "purgeAt" => isset($record["purgeAt"]) ? (string)$record["purgeAt"] : "",
      "purgeScheduleSource" => isset($record["purgeScheduleSource"]) ? (string)$record["purgeScheduleSource"] : "",
      "purgeErrorAt" => isset($record["purgeErrorAt"]) ? (string)$record["purgeErrorAt"] : "",
      "purgeErrorPresent" => ! empty($record["purgeErrorMessage"]),
      "sourceKind" => isset($record["sourceKind"]) ? appdataCleanupPlusDiagnosticsRedactText($record["sourceKind"]) : "",
      "sizeBytes" => isset($record["sizeBytes"]) && $record["sizeBytes"] !== "" ? (int)$record["sizeBytes"] : null
    );
  }

  return appdataCleanupPlusDiagnosticsStateFileEnvelope($path, $records, $count, $limit, $read, $invalidCount);
}

function appdataCleanupPlusDiagnosticsIgnoredCandidatesSummary($limit=50) {
  $path = appdataCleanupPlusIgnoreListFile();
  $read = appdataCleanupPlusDiagnosticsReadJsonFile($path);
  $ignoredCandidates = $read["data"];
  $records = array();
  $count = $read["valid"] ? count($ignoredCandidates) : null;
  $index = 0;
  $invalidCount = 0;

  foreach ( $ignoredCandidates as $key => $record ) {
    if (!is_array($record)) { $invalidCount++; continue; }
    if ($limit > 0 && count($records) >= $limit) continue;
    $index++;
    $records[] = array(
      "id" => "<ignored-" . $index . ">",
      "path" => appdataCleanupPlusDiagnosticsRedactPath(isset($record["path"]) ? $record["path"] : $key),
      "ignoredAt" => isset($record["ignoredAt"]) ? (string)$record["ignoredAt"] : ""
    );
  }

  return appdataCleanupPlusDiagnosticsStateFileEnvelope($path, $records, $count, $limit, $read, $invalidCount);
}

function appdataCleanupPlusDiagnosticsLogPaths() {
  $paths = array();
  $override = trim((string)getenv("APPDATA_CLEANUP_PLUS_SYSLOG_PATH"));

  if ( $override !== "" ) {
    foreach ( explode(PATH_SEPARATOR, $override) as $path ) {
      $path = trim(str_replace("\\", "/", (string)$path));
      if ( $path !== "" ) {
        $paths[] = $path;
      }
    }
  }

  $paths[] = "/var/log/syslog";
  $paths[] = "/var/log/nginx/error.log";
  $paths[] = "/boot/logs/syslog";

  return array_values(array_unique($paths));
}

function appdataCleanupPlusDiagnosticsLineMatches($line) {
  $normalized = strtolower((string)$line);

  if (
    strpos($normalized, "appdata cleanup plus") !== false ||
    strpos($normalized, "appdata.cleanup.plus") !== false ||
    strpos($normalized, "php-fpm") !== false ||
    strpos($normalized, "max children") !== false ||
    strpos($normalized, "gateway timeout") !== false ||
    strpos($normalized, "upstream timed out") !== false ||
    preg_match('/\\b504\\b/', $normalized)
  ) {
    return true;
  }

  if (
    preg_match('/\\bemhttpd?:/', $normalized) &&
    preg_match('/\\b(?:appdata cleanup plus|appdata\\.cleanup\\.plus|cmd:|error|warning|php|php-fpm|nginx|plugin|timeout|timed out|gateway|upstream|update_version|504)\\b/', $normalized)
  ) {
    return true;
  }

  if (
    strpos($normalized, "nginx") !== false &&
    preg_match('/\\b(?:504|gateway|upstream|timeout|timed out|error|crit|emerg|alert)\\b/', $normalized)
  ) {
    return true;
  }

  return false;
}

function appdataCleanupPlusDiagnosticsRedactAuditHistory($history) {
  $entries = array();
  $zfsAliases = array();
  // Collect the whole history first: entry messages can reference identifiers
  // present in later results, independently of the current scan.
  foreach ( is_array($history) ? $history : array() as $entry ) {
    foreach ( is_array($entry["results"] ?? null) ? $entry["results"] : array() as $result ) {
      foreach (array("datasetName" => "audit-dataset", "zfsChildDatasets" => "audit-dataset", "zfsSnapshots" => "audit-snapshot") as $field => $label) {
        $values = $field === "datasetName" ? array($result[$field] ?? "") : ($result[$field] ?? array());
        foreach (is_array($values) ? $values : array() as $value) {
          if (is_string($value) && $value !== "" && !isset($zfsAliases[$value])) $zfsAliases[$value] = "<" . $label . "-" . (count($zfsAliases) + 1) . ">";
        }
      }
    }
  }

  foreach ( is_array($history) ? $history : array() as $entry ) {
    $nextEntry = is_array($entry) ? $entry : array();
    $nextResults = array();

    foreach ( isset($nextEntry["results"]) && is_array($nextEntry["results"]) ? $nextEntry["results"] : array() as $result ) {
      $nextResult = is_array($result) ? $result : array();

      if ( isset($nextResult["name"]) ) {
        $nextResult["name"] = "<app>";
      }
      if (isset($nextResult["datasetName"])) $nextResult["datasetName"] = is_string($result["datasetName"]) ? ($zfsAliases[$result["datasetName"]] ?? "") : "";
      foreach (array("zfsChildDatasets", "zfsSnapshots") as $field) {
        if (isset($nextResult[$field])) $nextResult[$field] = array_map(function($value) use ($zfsAliases) {
          return is_string($value) ? ($zfsAliases[$value] ?? "") : "";
        }, is_array($result[$field]) ? $result[$field] : array());
      }
      if (isset($nextResult["datasetMountpoint"])) $nextResult["datasetMountpoint"] = appdataCleanupPlusDiagnosticsRedactPath($nextResult["datasetMountpoint"]);
      if (isset($nextResult["zfsImpactSummary"])) $nextResult["zfsImpactSummary"] = appdataCleanupPlusDiagnosticsRedactText(strtr(appdataCleanupPlusDiagnosticsString($nextResult["zfsImpactSummary"]), $zfsAliases));

      foreach ( array("sourcePath", "destination", "restoredPath", "displayPath", "path") as $pathKey ) {
        if ( isset($nextResult[$pathKey]) ) {
          $nextResult[$pathKey] = appdataCleanupPlusDiagnosticsRedactPath($nextResult[$pathKey]);
        }
      }

      if ( isset($nextResult["message"]) ) {
        $message = appdataCleanupPlusDiagnosticsRedactText(strtr(appdataCleanupPlusDiagnosticsString($nextResult["message"]), $zfsAliases));
        if ( isset($result["name"]) && trim((string)$result["name"]) !== "" ) {
          $parts = preg_split('/(<(?:audit-)?[a-z]+(?:-\d+)?>)/', $message, -1, PREG_SPLIT_DELIM_CAPTURE);
          foreach ($parts as $index => $part) {
            if ($index % 2 === 0) $parts[$index] = str_replace((string)$result["name"], "<app>", $part);
          }
          $message = implode("", $parts);
        }
        $nextResult["message"] = $message;
      }

      unset($nextResult["id"], $nextResult["row"]);
      $nextResults[] = appdataCleanupPlusDiagnosticsRedactValue($nextResult);
    }

    $nextEntry["results"] = $nextResults;
    unset($nextEntry["requestedIds"]);
    if ( isset($nextEntry["message"]) ) {
      $nextEntry["message"] = appdataCleanupPlusDiagnosticsRedactText(strtr(appdataCleanupPlusDiagnosticsString($nextEntry["message"]), $zfsAliases));
    }

    $entries[] = appdataCleanupPlusDiagnosticsRedactValue($nextEntry);
  }

  return $entries;
}

function appdataCleanupPlusDiagnosticsAuditHistory($limit=50, $path=null) {
  $path = $path === null ? appdataCleanupPlusAuditLogFile() : $path;
  $limit = max(1, min(50, (int)$limit));
  $out = array("status" => "unavailable", "reasonCode" => "missing", "path" => appdataCleanupPlusDiagnosticsRedactPath($path),
    "exists" => is_file($path), "readable" => null, "valid" => null, "validation" => "missing",
    "includedCount" => 0, "omittedCount" => null, "invalidRecordCount" => 0, "inspectedLineCount" => 0,
    "scannedByteCount" => 0, "scannedByteLimit" => 2097152, "recordLimit" => $limit, "data" => array());
  if (!$out["exists"]) return $out;
  $tail = appdataCleanupPlusReadBoundedFileTail($path, $limit + 1, $out["scannedByteLimit"]);
  $out["readable"] = !empty($tail["ok"]);
  if (!$out["readable"]) {
    $out["status"] = "failed"; $out["reasonCode"] = "unreadable"; $out["validation"] = "unreadable";
    return $out;
  }
  $out["scannedByteCount"] = (int)($tail["scannedByteCount"] ?? 0);
  $lines = array_values(array_filter(array_reverse($tail["lines"]), function($line) { return trim($line) !== ""; }));
  $bounded = !empty($tail["truncated"]) || count($lines) > $limit;
  $entries = array();
  foreach (array_slice($lines, 0, $limit) as $line) {
    $out["inspectedLineCount"]++;
    $entry = json_decode($line, true);
    if (!is_array($entry) || json_last_error() !== JSON_ERROR_NONE) { $out["invalidRecordCount"]++; continue; }
    $entries[] = $entry;
  }
  $out["data"] = appdataCleanupPlusDiagnosticsRedactAuditHistory($entries);
  $out["includedCount"] = count($entries);
  $out["omittedCount"] = $bounded ? null : $out["invalidRecordCount"];
  $out["valid"] = $out["invalidRecordCount"] === 0;
  $out["validation"] = $out["valid"] ? "valid" : "invalid";
  $out["status"] = $bounded || !$out["valid"] ? "partial" : "complete";
  $out["reasonCode"] = !$out["valid"] ? "invalid_records" : ($bounded ? "bounded_collection" : "verified");
  if ($out["status"] === "partial") $out["omissionReason"] = $out["reasonCode"];
  $out["truncated"] = $bounded;
  return $out;
}

function appdataCleanupPlusDiagnosticsReadMatchingLogTail($path, $matchLimit=500, $scanLimit=5000, $byteLimit=2097152) {
  $matches = array();
  $scanned = 0;
  $tail = array();

  if ( ! is_file($path) || ! is_readable($path) ) {
    return array(
      "path" => appdataCleanupPlusDiagnosticsRedactPath($path),
      "available" => false,
      "lines" => array(),
      "matchedLineCount" => 0,
      "scannedLineCount" => 0,
      "truncated" => false,
      "scannedLineLimit" => (int)$scanLimit,
      "scannedByteCount" => 0,
      "scannedByteLimit" => (int)$byteLimit
    );
  }

  $tail = appdataCleanupPlusReadBoundedFileTail($path, $scanLimit, $byteLimit);
  if ( empty($tail["ok"]) ) {
    return array(
      "path" => appdataCleanupPlusDiagnosticsRedactPath($path),
      "available" => false,
      "error" => "Log tail could not be read.",
      "lines" => array(),
      "matchedLineCount" => 0,
      "scannedLineCount" => 0,
      "truncated" => false,
      "scannedLineLimit" => (int)$scanLimit,
      "scannedByteCount" => isset($tail["scannedByteCount"]) ? (int)$tail["scannedByteCount"] : 0,
      "scannedByteLimit" => (int)$byteLimit
    );
  }

  foreach ( array_reverse($tail["lines"]) as $line ) {
    if ( count($matches) >= $matchLimit ) {
      break;
    }

    $scanned++;
    $line = trim((string)$line);
    if ( $line === "" || ! appdataCleanupPlusDiagnosticsLineMatches($line) ) {
      continue;
    }

    $matches[] = appdataCleanupPlusDiagnosticsRedactText($line);
  }

  $matches = array_reverse($matches);

  return array(
    "path" => appdataCleanupPlusDiagnosticsRedactPath($path),
    "available" => true,
    "lines" => $matches,
    "matchedLineCount" => count($matches),
    "scannedLineCount" => (int)$scanned,
    "truncated" => ! empty($tail["truncated"]) || count($matches) >= $matchLimit,
    "scannedLineLimit" => (int)$scanLimit,
    "scannedByteCount" => isset($tail["scannedByteCount"]) ? (int)$tail["scannedByteCount"] : 0,
    "scannedByteLimit" => (int)$byteLimit,
    "matchLimit" => (int)$matchLimit
  );
}

function appdataCleanupPlusDiagnosticsReadOptionalJsonFile($path, $limit=50) {
  $read = appdataCleanupPlusDiagnosticsReadJsonFile($path);
  $payload = $read["data"];
  $count = $read["valid"] ? count($payload) : null;
  if ($limit > 0) $payload = array_slice($payload, 0, $limit, true);
  return appdataCleanupPlusDiagnosticsStateFileEnvelope($path, appdataCleanupPlusDiagnosticsRedactValue($payload), $count, $limit, $read);
}

function appdataCleanupPlusDiagnosticsSnapshotSummary() {
  $dir = appdataCleanupPlusSnapshotStorageDir();
  $out = array("status" => "unavailable", "reasonCode" => "missing", "count" => null, "includedCount" => 0,
    "omittedCount" => null, "inspectedCount" => 0, "invalidRecordCount" => 0, "inspectionLimit" => 100,
    "recentLimit" => 10, "readByteLimitPerFile" => 5242880, "reasonCounts" => array(), "recent" => array());
  if (!is_dir($dir)) return $out;
  if (!is_readable($dir)) { $out["status"] = "failed"; $out["reasonCode"] = "unreadable"; return $out; }
  $snapshotFiles = glob($dir . "/*/*.json");
  $snapshots = array();
  if (!is_array($snapshotFiles)) { $out["status"] = "failed"; $out["reasonCode"] = "unreadable"; return $out; }
  $out["count"] = count($snapshotFiles);
  // Bound content reads. If inspection is capped, prefer recently modified
  // files before sorting their validated issue timestamps; disclose omissions.
  $modified = array();
  foreach ($snapshotFiles as $file) $modified[$file] = (int)@filemtime($file);
  arsort($modified, SORT_NUMERIC);
  foreach (array_slice(array_keys($modified), 0, $out["inspectionLimit"]) as $snapshotFile) {
    $out["inspectedCount"]++;
    $read = appdataCleanupPlusDiagnosticsReadJsonFile($snapshotFile);
    if (!$read["valid"]) {
      $out["invalidRecordCount"]++;
      $out["reasonCounts"][$read["reasonCode"]] = ($out["reasonCounts"][$read["reasonCode"]] ?? 0) + 1;
      continue;
    }
    $snapshot = $read["data"];
    if (!isset($snapshot["candidates"]) || !is_array($snapshot["candidates"])) {
      $out["invalidRecordCount"]++; $out["reasonCounts"]["invalid_records"] = ($out["reasonCounts"]["invalid_records"] ?? 0) + 1;
      continue;
    }
    $issued = is_string($snapshot["issuedAt"] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $snapshot["issuedAt"]) ? strtotime($snapshot["issuedAt"]) : false;
    $expires = is_string($snapshot["expiresAt"] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $snapshot["expiresAt"]) ? strtotime($snapshot["expiresAt"]) : false;
    $snapshots[] = array(
      "file" => appdataCleanupPlusDiagnosticsRedactPath($snapshotFile),
      "issuedAt" => $issued === false ? "" : date("c", $issued),
      "expiresAt" => $expires === false ? "" : date("c", $expires),
      "candidateCount" => count($snapshot["candidates"]),
      "timestampSource" => $issued === false ? "file_modified_at" : "issued_at",
      "modifiedAt" => $read["modifiedAt"],
      "sortTimestamp" => $issued === false ? $modified[$snapshotFile] : $issued
    );
  }
  usort($snapshots, function($a, $b) { return $b["sortTimestamp"] <=> $a["sortTimestamp"]; });
  $out["recent"] = array_slice($snapshots, 0, $out["recentLimit"]);
  foreach ($out["recent"] as &$snapshot) unset($snapshot["sortTimestamp"]);
  unset($snapshot);
  $out["includedCount"] = count($out["recent"]);
  $out["uninspectedCount"] = $out["count"] - $out["inspectedCount"];
  $out["selectionScope"] = $out["uninspectedCount"] > 0 ? "newest_among_inspected_files" : "all_snapshot_files";
  $out["omittedCount"] = $out["count"] - $out["includedCount"];
  $out["status"] = $out["omittedCount"] > 0 ? "partial" : "complete";
  $out["reasonCode"] = $out["invalidRecordCount"] ? "invalid_records" : ($out["omittedCount"] > 0 ? "bounded_collection" : "verified");
  if ($out["status"] === "partial") $out["omissionReason"] = $out["reasonCode"];
  return $out;
}

function appdataCleanupPlusDiagnosticsRuntimeLockSummary() {
  $locks = array();
  $dir = appdataCleanupPlusRuntimeLockDir();
  $reason = "verified";
  $verified = appdataCleanupPlusValidateRuntimeDirectory($dir, false, $reason);
  $files = $verified && is_readable($dir) ? glob($dir . "/*.lock") : false;
  if ($verified && $files === false) { $verified = false; $reason = "unreadable"; }
  $refused = 0;
  $reasonCounts = array();
  foreach ( is_array($files) ? $files : array() as $file ) {
    $fileReason = "verified";
    if (!appdataCleanupPlusRuntimeFileStat($file, $fileReason)) {
      $refused++;
      $reasonCounts[$fileReason] = ($reasonCounts[$fileReason] ?? 0) + 1;
      continue;
    }
    $lock = appdataCleanupPlusInspectRuntimeLockFile($file);
    if ($lock["held"] === null) { $refused++; $reasonCounts["unreadable"] = ($reasonCounts["unreadable"] ?? 0) + 1; }
    $metadata = isset($lock["metadata"]) && is_array($lock["metadata"]) ? $lock["metadata"] : array();
    $locks[] = array(
      "name" => isset($lock["name"]) ? (string)$lock["name"] : "",
      "path" => isset($lock["path"]) ? appdataCleanupPlusDiagnosticsRedactPath($lock["path"]) : "",
      "held" => isset($lock["held"]) ? $lock["held"] : null,
      "pidPresent" => ! empty($lock["pid"]),
      "pidRunning" => isset($lock["pidRunning"]) ? $lock["pidRunning"] : null,
      "startedAt" => isset($lock["startedAt"]) ? (string)$lock["startedAt"] : "",
      "ageSeconds" => isset($lock["ageSeconds"]) ? $lock["ageSeconds"] : null,
      "stale" => ! empty($lock["stale"]),
      "action" => isset($metadata["action"]) ? appdataCleanupPlusDiagnosticsRedactText($metadata["action"]) : ""
    );
  }

  return array(
    "status" => !$verified || $refused ? ($reason === "missing" ? "unavailable" : "partial") : "complete",
    "inspectionStatus" => !$verified ? ($reason === "missing" ? "missing" : "inspection_refused") : ($refused ? "inspection_refused" : (count($locks) ? "verified" : "verified_empty")),
    "reasonCode" => !$verified ? $reason : ($refused ? "inspection_refused" : "verified"),
    "refusedCount" => $refused,
    "reasonCounts" => $reasonCounts,
    "count" => count($locks),
    "staleSeconds" => appdataCleanupPlusRuntimeLockStaleSeconds(),
    "locks" => $locks
  );
}

function appdataCleanupPlusDiagnosticsPluginVersion() {
  $paths = array(
    "/boot/config/plugins/appdata.cleanup.plus.plg",
    dirname(__DIR__, 6) . "/plugins/appdata.cleanup.plus.plg"
  );

  foreach ( $paths as $path ) {
    if ( ! is_file($path) ) {
      continue;
    }

    $contents = @file_get_contents($path);
    if ( is_string($contents) && preg_match('/<!ENTITY version "([^"]+)">/', $contents, $matches) ) {
      return (string)$matches[1];
    }
  }

  return "";
}

function appdataCleanupPlusDiagnosticsUnraidVersion() {
  foreach ( array("/etc/unraid-version", "/var/local/emhttp/var.ini") as $path ) {
    if ( ! is_file($path) || ! is_readable($path) ) {
      continue;
    }

    $contents = @file_get_contents($path, false, null, 0, 4096);
    if ( ! is_string($contents) || trim($contents) === "" ) {
      continue;
    }

    $parsed = @parse_ini_string($contents);
    if ( is_array($parsed) ) {
      foreach ( array("version", "VERSION", "UnraidVersion") as $versionKey ) {
        if ( isset($parsed[$versionKey]) && trim((string)$parsed[$versionKey]) !== "" ) {
          return appdataCleanupPlusDiagnosticsRedactText(trim((string)$parsed[$versionKey]));
        }
      }
    }

    if ( preg_match('/(?:^|\n)\s*(?:version|UnraidVersion)\s*=\s*["\']?([^"\'\r\n]+)["\']?/i', $contents, $matches) ) {
      return appdataCleanupPlusDiagnosticsRedactText(trim((string)$matches[1]));
    }
  }

  return "";
}

function appdataCleanupPlusDiagnosticsDirectoryHealth($id, $path, $required=false) {
  if (appdataCleanupPlusIsRuntimePath($path)) {
    $verified = appdataCleanupPlusValidateRuntimeDirectory($path, false, $reason);
    if ($verified && !is_readable($path)) { $verified = false; $reason = "unreadable"; }
    return array("id" => (string)$id, "required" => (bool)$required, "path" => appdataCleanupPlusDiagnosticsRedactPath($path),
      "exists" => $verified ? true : ($reason === "missing" ? false : null),
      "readable" => $verified ? is_readable($path) : null, "writable" => $verified ? is_writable($path) : null,
      "freeBytes" => $verified && ($free = @disk_free_space($path)) !== false ? (int)$free : null,
      "inspectionStatus" => $verified ? "verified" : ($reason === "missing" ? "missing" : "inspection_refused"),
      "reasonCode" => $reason);
  }
  $exists = is_dir($path);
  $readable = $exists ? is_readable($path) : null;
  $writable = $exists ? is_writable($path) : null;
  $freeBytes = null;

  if ( $exists ) {
    $available = @disk_free_space($path);
    $freeBytes = $available === false ? null : (int)$available;
  }

  return array(
    "id" => (string)$id,
    "path" => appdataCleanupPlusDiagnosticsRedactPath($path),
    "required" => ! empty($required),
    "exists" => $exists,
    "readable" => $readable,
    "writable" => $writable,
    "freeBytes" => $freeBytes
  );
}

function appdataCleanupPlusDiagnosticsJsonFileHealth($id, $path, $required=false, $format="json") {
  $read = $format === "jsonl" ? appdataCleanupPlusDiagnosticsAuditHistory(50, $path) : appdataCleanupPlusDiagnosticsReadJsonFile($path);
  unset($read["data"]);
  if ($required && $read["exists"] === false) {
    $read["status"] = "failed";
    $read["reasonCode"] = "required_source_missing";
  }
  return array_merge(array("id" => (string)$id, "required" => (bool)$required, "format" => (string)$format), $read);
}

// Diagnostics use bounded reads without invoking ordinary state loaders, which
// may read complete files or recover state. Runtime files retain their stricter
// inode/ownership checks; persistent JSON is never created, repaired or pruned.
function appdataCleanupPlusDiagnosticsReadJsonFile($path) {
  if (appdataCleanupPlusIsRuntimePath($path)) return appdataCleanupPlusDiagnosticsReadRuntimeJson($path);
  clearstatcache(true, $path);
  $stat = @lstat($path);
  $out = array("status" => "unavailable", "reasonCode" => "missing", "inspectionStatus" => "missing",
    "exists" => false, "readable" => null, "writable" => null, "sizeBytes" => null, "modifiedAt" => "",
    "valid" => null, "validation" => "missing", "readByteCount" => 0, "readByteLimit" => 5242880,
    "path" => appdataCleanupPlusDiagnosticsRedactPath($path), "data" => array());
  if (!$stat) {
    for ($parent = dirname($path); $parent !== dirname($parent); $parent = dirname($parent)) {
      if (!is_dir($parent)) continue;
      if (!is_readable($parent)) {
        $out["exists"] = null; $out["status"] = "failed"; $out["reasonCode"] = "unreadable"; $out["validation"] = "unreadable";
      }
      break;
    }
    return $out;
  }
  $out["exists"] = true;
  $out["sizeBytes"] = (int)$stat["size"];
  $out["modifiedAt"] = date("c", $stat["mtime"]);
  if (($stat["mode"] & 0170000) !== 0100000) {
    $out["status"] = "failed"; $out["reasonCode"] = "inspection_refused";
    $out["inspectionStatus"] = "inspection_refused"; $out["validation"] = "inspection_refused";
    return $out;
  }
  $out["inspectionStatus"] = "verified";
  $out["readable"] = is_readable($path);
  $out["writable"] = is_writable($path);
  if (!$out["readable"]) {
    $out["status"] = "failed"; $out["reasonCode"] = "unreadable"; $out["validation"] = "unreadable";
    return $out;
  }
  if ($stat["size"] > $out["readByteLimit"]) {
    $out["status"] = "partial"; $out["reasonCode"] = "size_limit"; $out["validation"] = "skipped-large-file";
    return $out;
  }
  $handle = @fopen($path, "rb");
  if (!is_resource($handle)) {
    $out["status"] = "failed"; $out["reasonCode"] = "unreadable"; $out["validation"] = "unreadable"; $out["readable"] = false;
    return $out;
  }
  $opened = fstat($handle);
  if (!$opened || ($opened["mode"] & 0170000) !== 0100000 || $opened["dev"] !== $stat["dev"] || $opened["ino"] !== $stat["ino"]) {
    fclose($handle);
    $out["status"] = "failed"; $out["reasonCode"] = "inspection_refused"; $out["validation"] = "inspection_refused";
    return $out;
  }
  $contents = stream_get_contents($handle, $out["readByteLimit"] + 1);
  fclose($handle);
  $out["readByteCount"] = is_string($contents) ? strlen($contents) : 0;
  if ($out["readByteCount"] > $out["readByteLimit"]) {
    $out["status"] = "partial"; $out["reasonCode"] = "size_limit"; $out["validation"] = "skipped-large-file";
    return $out;
  }
  $data = is_string($contents) ? json_decode($contents, true) : null;
  $out["valid"] = is_array($data) && json_last_error() === JSON_ERROR_NONE;
  $out["status"] = $out["valid"] ? "complete" : "failed";
  $out["reasonCode"] = !is_string($contents) ? "unreadable" : ($out["valid"] ? "verified" : "invalid_json");
  $out["validation"] = !is_string($contents) ? "unreadable" : ($out["valid"] ? "valid" : "invalid");
  if ($out["valid"]) $out["data"] = $data;
  return $out;
}

// Read through the same inode/ownership checks as runtime operations. No
// create, chmod, recovery, cache loading or persistence is allowed here.
function appdataCleanupPlusDiagnosticsReadRuntimeJson($path) {
  $stat = appdataCleanupPlusRuntimeFileStat($path, $reason);
  $out = array("status" => "unavailable", "inspectionStatus" => "missing", "reasonCode" => $reason,
    "exists" => false, "readable" => null, "valid" => null, "validation" => "missing",
    "path" => appdataCleanupPlusDiagnosticsRedactPath($path), "writable" => null,
    "sizeBytes" => null, "modifiedAt" => "", "readByteCount" => 0, "readByteLimit" => 5242880, "data" => array());
  if (!$stat) {
    if ($reason !== "missing") {
      $out["status"] = "failed"; $out["inspectionStatus"] = "inspection_refused";
      $out["exists"] = null; $out["validation"] = "inspection_refused";
    }
    return $out;
  }
  $out["exists"] = true;
  $out["writable"] = is_writable($path);
  $out["sizeBytes"] = (int)$stat["size"];
  $out["modifiedAt"] = date("c", $stat["mtime"]);
  $out["inspectionStatus"] = "verified";
  if ($stat["size"] > 5242880) {
    $out["status"] = "partial"; $out["reasonCode"] = "size_limit"; $out["validation"] = "skipped-large-file";
    return $out;
  }
  $handle = appdataCleanupPlusOpenRuntimeFile($path);
  if (!$handle) {
    $out["status"] = "failed"; $out["inspectionStatus"] = "inspection_refused";
    $out["reasonCode"] = "unreadable"; $out["validation"] = "unreadable"; $out["readable"] = false;
    return $out;
  }
  $contents = stream_get_contents($handle, 5242881);
  fclose($handle);
  $out["readByteCount"] = is_string($contents) ? strlen($contents) : 0;
  $out["readable"] = is_string($contents);
  if (is_string($contents) && strlen($contents) > 5242880) {
    $out["status"] = "partial"; $out["reasonCode"] = "size_limit"; $out["validation"] = "skipped-large-file";
    return $out;
  }
  $data = is_string($contents) ? json_decode($contents, true) : null;
  $out["valid"] = is_array($data) && json_last_error() === JSON_ERROR_NONE;
  $out["status"] = $out["valid"] ? "complete" : "failed";
  $out["reasonCode"] = !$out["readable"] ? "unreadable" : ($out["valid"] ? "verified" : "invalid_json");
  $out["validation"] = !$out["readable"] ? "unreadable" : ($out["valid"] ? "valid" : "invalid");
  if ($out["valid"]) $out["data"] = $data;
  return $out;
}

function appdataCleanupPlusDiagnosticsStatsCacheSummary() {
  $read = appdataCleanupPlusDiagnosticsReadRuntimeJson(appdataCleanupPlusStatsCacheFile());
  $entries = $read["data"];
  unset($read["data"]);
  $read["storage"] = "runtime";
  $read["ttlSeconds"] = appdataCleanupPlusStatsCacheTtlSeconds();
  $read["entryCount"] = $read["valid"] ? count($entries) : null;
  $read["validEntryCount"] = $read["valid"] ? 0 : null;
  $read["expiredEntryCount"] = $read["valid"] ? 0 : null;
  $read["invalidEntryCount"] = $read["valid"] ? 0 : null;
  $now = time();
  foreach ($entries as $entry) {
    if (!is_array($entry) || !is_numeric($entry["cachedAt"] ?? null) || $entry["cachedAt"] <= 0 || $entry["cachedAt"] > $now) $read["invalidEntryCount"]++;
    elseif ($entry["cachedAt"] + $read["ttlSeconds"] < $now) $read["expiredEntryCount"]++;
    else $read["validEntryCount"]++;
  }
  return $read;
}

function appdataCleanupPlusDiagnosticsQuarantineHealth() {
  $read = appdataCleanupPlusDiagnosticsReadJsonFile(appdataCleanupPlusQuarantineRegistryFile());
  $registry = $read["data"];
  $now = time();
  $summary = array(
    "status" => $read["status"], "reasonCode" => $read["reasonCode"],
    "recordCount" => $read["valid"] ? count($registry) : null,
    "invalidRecordCount" => 0,
    "destinationMissingCount" => 0,
    "scheduledCount" => 0,
    "dueCount" => 0,
    "purgeErrorCount" => 0
  );

  foreach ( $registry as $record ) {
    if ( ! is_array($record) ) {
      $summary["invalidRecordCount"]++;
      continue;
    }

    $destination = isset($record["destination"]) ? trim((string)$record["destination"]) : "";
    $purgeAt = isset($record["purgeAt"]) ? trim((string)$record["purgeAt"]) : "";
    $purgeTimestamp = $purgeAt !== "" ? strtotime($purgeAt) : false;

    if ( $destination !== "" && ! file_exists($destination) && ! is_link($destination) ) {
      $summary["destinationMissingCount"]++;
    }
    if ( $purgeTimestamp !== false ) {
      $summary["scheduledCount"]++;
      if ( $purgeTimestamp <= $now ) {
        $summary["dueCount"]++;
      }
    }
    if ( ! empty($record["purgeErrorMessage"]) || ! empty($record["purgeErrorAt"]) ) {
      $summary["purgeErrorCount"]++;
    }
  }

  if ($summary["invalidRecordCount"] > 0) { $summary["status"] = "partial"; $summary["reasonCode"] = "invalid_records"; }
  return $summary;
}

function appdataCleanupPlusDiagnosticsLatestScanSummary() {
  $read = appdataCleanupPlusDiagnosticsReadJsonFile(appdataCleanupPlusLatestScanMetricsFile());
  $metrics = appdataCleanupPlusSanitizeScanMetrics($read["data"]);
  $phases = isset($metrics["phases"]) && is_array($metrics["phases"]) ? $metrics["phases"] : array();
  $slowestPhase = array("name" => "", "durationMs" => 0);
  $warningFlags = array();
  if ($metrics["mountInspection"]["failedCheckCount"] > 0) $warningFlags[] = "mount-inspection-incomplete";

  foreach ( $phases as $phase ) {
    if ( ! is_array($phase) ) {
      continue;
    }

    $durationMs = isset($phase["durationMs"]) ? (int)$phase["durationMs"] : 0;
    if ( $durationMs >= $slowestPhase["durationMs"] ) {
      $slowestPhase = array(
        "name" => isset($phase["name"]) ? appdataCleanupPlusDiagnosticsRedactText($phase["name"]) : "",
        "durationMs" => $durationMs
      );
    }
    if ( ! empty($phase["truncated"]) ) {
      $warningFlags[] = "filesystem-discovery-truncated";
    }
    if ( ! empty($phase["unavailableSourceCount"]) ) {
      $warningFlags[] = "filesystem-discovery-source-unavailable";
    }
    if ( array_key_exists("snapshotWritten", $phase) && empty($phase["snapshotWritten"]) ) {
      $warningFlags[] = "snapshot-write-failed";
    }
    if ( ! empty($phase["dockerInventoryUnverified"]) ) {
      $warningFlags[] = "docker-inventory-unverified";
    }
    if ( ! empty($phase["composeInventoryUncertain"]) ) {
      $warningFlags[] = "compose-inventory-uncertain";
    }
  }

  return array(
    "sourceStatus" => $read["status"], "sourceReasonCode" => $read["reasonCode"],
    "evidenceScope" => "latest_persisted_scan",
    "available" => count($phases) > 0,
    "startedAt" => isset($metrics["startedAt"]) ? (string)$metrics["startedAt"] : "",
    "ageSeconds" => isset($metrics["startedAt"]) && strtotime((string)$metrics["startedAt"]) !== false ? max(0, time() - strtotime((string)$metrics["startedAt"])) : null,
    "totalMs" => isset($metrics["totalMs"]) ? (int)$metrics["totalMs"] : 0,
    "phaseCount" => count($phases),
    "dockerInventory" => $metrics["dockerInventory"],
    "mountInspection" => $metrics["mountInspection"],
    "verification" => appdataCleanupPlusScanVerification($metrics),
    "slowestPhase" => $slowestPhase,
    "warningFlags" => array_values(array_unique($warningFlags))
  );
}

function appdataCleanupPlusDiagnosticsCheck($id, $status, $summary, $details=array()) {
  return array(
    "id" => (string)$id,
    "status" => in_array($status, array("ok", "info", "warning", "error"), true) ? $status : "info",
    "summary" => appdataCleanupPlusDiagnosticsRedactText($summary),
    "details" => appdataCleanupPlusDiagnosticsRedactValue(is_array($details) ? $details : array())
  );
}

function appdataCleanupPlusDiagnosticsTroubleshootingSummary($logs) {
  $directories = array(
    appdataCleanupPlusDiagnosticsDirectoryHealth("config", appdataCleanupPlusConfigDir(), true),
    appdataCleanupPlusDiagnosticsDirectoryHealth("runtime", appdataCleanupPlusRuntimeDir(), false),
    appdataCleanupPlusDiagnosticsDirectoryHealth("snapshot-storage", appdataCleanupPlusSnapshotStorageDir(), false),
    appdataCleanupPlusDiagnosticsDirectoryHealth("docker-runtime", appdataCleanupPlusDockerRuntimePath(), false)
  );
  $settingsRead = appdataCleanupPlusDiagnosticsReadJsonFile(appdataCleanupPlusSafetySettingsFile());
  $settings = normalizeAppdataCleanupPlusSafetySettings($settingsRead["data"]);
  $directories[] = appdataCleanupPlusDiagnosticsDirectoryHealth(
    "quarantine-root",
    isset($settings["quarantineRoot"]) ? $settings["quarantineRoot"] : "",
    false
  );
  $stateFiles = array(
    appdataCleanupPlusDiagnosticsJsonFileHealth("safety-settings", appdataCleanupPlusSafetySettingsFile(), false),
    appdataCleanupPlusDiagnosticsJsonFileHealth("quarantine-registry", appdataCleanupPlusQuarantineRegistryFile(), false),
    appdataCleanupPlusDiagnosticsJsonFileHealth("ignored-candidates", appdataCleanupPlusIgnoreListFile(), false),
    appdataCleanupPlusDiagnosticsJsonFileHealth("audit-history", appdataCleanupPlusAuditLogFile(), false, "jsonl"),
    appdataCleanupPlusDiagnosticsJsonFileHealth("stats-cache", appdataCleanupPlusStatsCacheFile(), false),
    appdataCleanupPlusDiagnosticsJsonFileHealth("latest-scan-metrics", appdataCleanupPlusLatestScanMetricsFile(), false)
  );
  $locks = appdataCleanupPlusDiagnosticsRuntimeLockSummary();
  $quarantine = appdataCleanupPlusDiagnosticsQuarantineHealth();
  $latestScan = appdataCleanupPlusDiagnosticsLatestScanSummary();
  $checks = array();
  $logAvailableCount = 0;
  $logMatchedCount = 0;

  foreach ( $logs as $log ) {
    if ( ! empty($log["available"]) ) {
      $logAvailableCount++;
    }
    $logMatchedCount += isset($log["matchedLineCount"]) ? (int)$log["matchedLineCount"] : 0;
  }

  $config = $directories[0];
  if ( empty($config["exists"]) ) {
    $checks[] = appdataCleanupPlusDiagnosticsCheck("config-directory", "error", "The plugin configuration directory is missing.", $config);
  } elseif ( empty($config["readable"]) || empty($config["writable"]) ) {
    $checks[] = appdataCleanupPlusDiagnosticsCheck("config-directory", "error", "The plugin configuration directory is not both readable and writable.", $config);
  } else {
    $checks[] = appdataCleanupPlusDiagnosticsCheck("config-directory", "ok", "The plugin configuration directory is readable and writable.", $config);
  }

  $invalidFiles = array_values(array_filter($stateFiles, function($file) {
    return $file["status"] === "failed" || $file["valid"] === false;
  }));
  $unknownFiles = array_values(array_filter($stateFiles, function($file) {
    return $file["exists"] !== false && $file["valid"] === null && $file["status"] !== "failed";
  }));
  $missingFiles = array_values(array_filter($stateFiles, function($file) {
    return $file["exists"] === false;
  }));
  $checks[] = appdataCleanupPlusDiagnosticsCheck(
    "state-files",
    count($invalidFiles) > 0 ? "error" : (count($unknownFiles) > 0 ? "warning" : (count($missingFiles) > 0 ? "info" : "ok")),
    count($invalidFiles) > 0 ? "One or more plugin state files are unreadable or invalid." : (count($unknownFiles) > 0 ? "Validation was incomplete for one or more plugin state files." : (count($missingFiles) > 0 ? "Available plugin state data passed bounded validation; optional state files are missing." : "Inspected plugin state data passed bounded JSON validation.")),
    array("invalidCount" => count($invalidFiles), "unknownCount" => count($unknownFiles), "missingCount" => count($missingFiles), "fileCount" => count($stateFiles), "auditValidationWindow" => 50)
  );

  $staleLockCount = count(array_filter(isset($locks["locks"]) ? $locks["locks"] : array(), function($lock) {
    return ! empty($lock["stale"]);
  }));
  $activeLockCount = count(array_filter(isset($locks["locks"]) ? $locks["locks"] : array(), function($lock) {
    return ! empty($lock["held"]);
  }));
  $lockUnknown = $locks["inspectionStatus"] === "inspection_refused";
  $lockMissing = $locks["inspectionStatus"] === "missing";
  $checks[] = appdataCleanupPlusDiagnosticsCheck(
    "runtime-locks",
    $lockUnknown || $staleLockCount > 0 ? "warning" : ($lockMissing || $activeLockCount > 0 ? "info" : "ok"),
    $lockUnknown ? "Runtime lock inspection was refused; lock state is unknown." : ($lockMissing ? "Runtime lock storage is missing; no lock inspection was performed." : ($staleLockCount > 0 ? "Stale operation locks may be blocking plugin actions." : ($activeLockCount > 0 ? "A plugin operation was active while diagnostics were collected." : "No active or stale operation locks were detected."))),
    array("inspectionStatus" => $locks["inspectionStatus"], "reasonCode" => $locks["reasonCode"], "refusedCount" => $locks["refusedCount"], "reasonCounts" => $locks["reasonCounts"], "activeCount" => $activeLockCount, "staleCount" => $staleLockCount, "staleSeconds" => $locks["staleSeconds"])
  );
  $runtimeHealth = $directories[1];
  $checks[] = appdataCleanupPlusDiagnosticsCheck("runtime-safety",
    $runtimeHealth["inspectionStatus"] === "inspection_refused" ? "error" : ($runtimeHealth["inspectionStatus"] === "missing" ? "info" : "ok"),
    "Runtime directory safety inspection; missing volatile storage can be normal after reboot.", $runtimeHealth);
  $cache = appdataCleanupPlusDiagnosticsStatsCacheSummary();
  $checks[] = appdataCleanupPlusDiagnosticsCheck("stats-cache",
    in_array($cache["status"], array("failed", "partial"), true) || $cache["invalidEntryCount"] > 0 ? "warning" : ($cache["status"] === "unavailable" ? "info" : "ok"),
    "Runtime statistics cache inspection; a missing disposable cache rebuilds on demand.", $cache);
  $mountInventory = appdataCleanupPlusDiagnosticsMountInventory();
  $checks[] = appdataCleanupPlusDiagnosticsCheck("mount-inventory-current",
    $mountInventory["status"] === "complete" ? "ok" : "warning",
    "Mount inventory checked at export time; latest-scan mount checks are reported separately.", $mountInventory);

  $quarantineStatus = $quarantine["status"] === "failed" || $quarantine["status"] === "partial" || $quarantine["purgeErrorCount"] > 0 || $quarantine["destinationMissingCount"] > 0
    ? "warning"
    : ($quarantine["status"] === "unavailable" || $quarantine["dueCount"] > 0 ? "info" : "ok");
  $checks[] = appdataCleanupPlusDiagnosticsCheck(
    "quarantine-state",
    $quarantineStatus,
    $quarantine["status"] !== "complete" ? "Quarantine registry inspection was incomplete or unavailable; review its reason code." : ($quarantineStatus === "warning" ? "Quarantine records contain failed purges or missing destinations." : ($quarantineStatus === "info" ? "Quarantine records are currently due for purge." : "Quarantine registry checks found no failed purge state.")),
    $quarantine
  );

  $dockerExists = is_dir(appdataCleanupPlusDockerRuntimePath());
  $checks[] = appdataCleanupPlusDiagnosticsCheck(
    "docker-runtime",
    $dockerExists ? "ok" : "info",
    $dockerExists ? "The Docker runtime path is available." : "The Docker runtime path is unavailable; scans may use saved-template information only.",
    array("available" => $dockerExists)
  );
  $checks[] = appdataCleanupPlusDiagnosticsCheck(
    "command-execution",
    function_exists("exec") ? "ok" : "error",
    function_exists("exec") ? "PHP command execution is available for size and ZFS checks." : "PHP command execution is unavailable; size and ZFS checks cannot run.",
    array("execAvailable" => function_exists("exec"))
  );
  $checks[] = appdataCleanupPlusDiagnosticsCheck(
    "support-logs",
    $logAvailableCount > 0 ? ($logMatchedCount > 0 ? "info" : "ok") : "warning",
    $logAvailableCount > 0 ? ($logMatchedCount > 0 ? "Relevant support-log events were captured for review." : "Support logs were readable but contained no matching recent events.") : "No configured support log source was readable.",
    array("availableSourceCount" => $logAvailableCount, "configuredSourceCount" => count($logs), "includedLineCount" => $logMatchedCount)
  );
  $checks[] = appdataCleanupPlusDiagnosticsCheck(
    "latest-scan",
    in_array($latestScan["sourceStatus"], array("failed", "partial"), true) || ! empty($latestScan["warningFlags"]) ? "warning" : (! empty($latestScan["available"]) ? "ok" : "info"),
    in_array($latestScan["sourceStatus"], array("failed", "partial"), true) ? "Persisted scan timing could not be fully inspected; review its source reason code." : (! empty($latestScan["warningFlags"]) ? "The latest scan recorded one or more incomplete or uncertain phases." : (! empty($latestScan["available"]) ? "The latest persisted scan completed without recorded warning flags." : "No persisted scan timing is available yet.")),
    $latestScan
  );
  $ownership = $latestScan["dockerInventory"];
  $checks[] = appdataCleanupPlusDiagnosticsCheck(
    "docker-ownership",
    $ownership["reasonCode"] === "not_checked" ? "info" : ($ownership["verified"] ? "ok" : "warning"),
    $ownership["reasonCode"] === "not_checked" ? "Rescan to collect Docker ownership diagnostics." : ($ownership["verified"] ? "Docker ownership was verified during the latest scan." : "Docker ownership verification failed. Cleanup remains blocked even when permanent deletion is enabled. Rescan and review the inventory reason code."),
    $ownership
  );

  $statusCounts = array("ok" => 0, "info" => 0, "warning" => 0, "error" => 0);
  foreach ( $checks as $check ) {
    $statusCounts[$check["status"]]++;
  }
  $overallStatus = $statusCounts["error"] > 0 ? "error" : ($statusCounts["warning"] > 0 ? "warning" : "ok");

  return array(
    "overview" => array(
      "status" => $overallStatus,
      "checkCount" => count($checks),
      "statusCounts" => $statusCounts,
      "headline" => $overallStatus === "error" ? "Diagnostics found conditions that can prevent plugin operations." : ($overallStatus === "warning" ? "Diagnostics found conditions worth reviewing." : "Core plugin health checks passed.")
    ),
    "checks" => $checks,
    "directories" => $directories,
    "stateFiles" => $stateFiles,
    "latestScan" => $latestScan,
    "quarantine" => $quarantine,
    "php" => array(
      "memoryLimit" => (string)ini_get("memory_limit"),
      "maxExecutionTimeSeconds" => (int)ini_get("max_execution_time"),
      "memoryUsageBytes" => memory_get_usage(true),
      "peakMemoryUsageBytes" => memory_get_peak_usage(true),
      "jsonExtensionLoaded" => extension_loaded("json"),
      "simpleXmlExtensionLoaded" => extension_loaded("simplexml"),
      "execAvailable" => function_exists("exec")
    )
  );
}

function appdataCleanupPlusDiagnosticsCurrentSnapshot($token) {
  if (!is_string($token) || $token === "") return array("status" => "unavailable");
  // Do not call the normal validator: it prunes expired snapshots.
  $file = appdataCleanupPlusSnapshotFile($token);
  if (!$file) return array("status" => "invalid");
  $read = appdataCleanupPlusDiagnosticsReadJsonFile($file);
  if (!$read["valid"]) return array("status" => $read["reasonCode"] === "missing" ? "missing" : ($read["reasonCode"] === "unreadable" ? "unreadable" : "unavailable"), "reasonCode" => $read["reasonCode"], "omissionReason" => $read["reasonCode"]);
  $snapshot = $read["data"];
  if (empty($snapshot["token"]) || !hash_equals((string)$snapshot["token"], $token) || empty($snapshot["scope"]) || !hash_equals((string)$snapshot["scope"], (string)appdataCleanupPlusSnapshotScopeKey())) return array("status" => "invalid");
  $expires = isset($snapshot["expiresAt"]) ? strtotime((string)$snapshot["expiresAt"]) : false;
  if (!$expires || !isset($snapshot["candidates"]) || !is_array($snapshot["candidates"])) return array("status" => "invalid");
  return array("status" => $expires < time() ? "expired" : (empty($snapshot["candidates"]) ? "empty" : "valid"), "issuedAt" => (string)($snapshot["issuedAt"] ?? ""), "expiresAt" => date("c", $expires), "candidateCount" => count($snapshot["candidates"]));
}

function appdataCleanupPlusDiagnosticsCollect($callback, &$metadata) {
  $started = microtime(true);
  try {
    $data = $callback();
    $status = is_array($data) && isset($data["status"]) && in_array($data["status"], array("complete", "partial", "unavailable", "failed"), true) ? $data["status"] : "complete";
    if (is_array($data) && ($data["status"] ?? "") === "missing") $status = "unavailable";
    if (is_array($data) && in_array($data["status"] ?? "", array("invalid", "unreadable"), true)) $status = "failed";
    if (is_array($data) && array_key_exists("available", $data) && !$data["available"]) $status = "unavailable";
    if (is_array($data) && !empty($data["truncated"]) && $status === "complete") $status = "partial";
    $metadata = array("status" => $status, "durationMs" => (int)round((microtime(true)-$started)*1000));
    if (isset($data["lines"])) { $metadata["includedCount"] = count($data["lines"]); $metadata["omittedCount"] = !empty($data["truncated"]) ? null : 0; }
    foreach (array("includedCount", "omittedCount", "invalidRecordCount", "inspectedLineCount", "inspectedCount", "omissionReason", "reasonCode") as $key) if (is_array($data) && array_key_exists($key, $data)) $metadata[$key] = $data[$key];
    return $data;
  } catch (Throwable $error) {
    $metadata = array("status" => "failed", "category" => "collection_failed", "durationMs" => (int)round((microtime(true)-$started)*1000));
    return array(); // Never export exception messages, arguments, paths or traces.
  }
}

function appdataCleanupPlusDiagnosticsMountInventory() {
  $paths = appdataCleanupPlusReadMountInfoPaths($reason);
  return array("status" => $paths === null ? "unavailable" : "complete", "reasonCode" => $reason,
    "collectedAt" => date("c"), "mountCount" => $paths === null ? null : count($paths));
}

function appdataCleanupPlusDiagnosticsFixtureRootSummary() {
  $read = appdataCleanupPlusDiagnosticsReadJsonFile(appdataCleanupPlusSafetySettingsFile());
  $info = appdataCleanupPlusResolveFixtureRootInfo(normalizeAppdataCleanupPlusSafetySettings($read["data"]));
  $counts = array_fill_keys(array("ready", "missing", "not_writable", "unsafe_symlink", "unsafe_path", "no_sources"), 0);
  $symlinkCount = 0;
  foreach ($info["checks"] as $check) {
    if (isset($counts[$check["reasonCode"]])) $counts[$check["reasonCode"]]++;
    if (!empty($check["symlink"])) $symlinkCount++;
  }
  return array(
    "rootAvailable" => $info["root"] !== "",
    "reasonCode" => isset($counts[$info["reasonCode"]]) ? $info["reasonCode"] : "unknown",
    "candidateCount" => count($info["checks"]),
    "symlinkCount" => $symlinkCount,
    "reasonCounts" => $counts
  );
}

function buildAppdataCleanupPlusDiagnosticsBundle($token="") {
  $startedAt = microtime(true);
  $logs = array();
  $bundle = array();
  $sections = array();
  $collect = function($id, $callback) use (&$sections) {
    return appdataCleanupPlusDiagnosticsCollect($callback, $sections[$id]);
  };

  foreach ( appdataCleanupPlusDiagnosticsLogPaths() as $path ) {
    $logs[] = $collect("log-" . (count($logs) + 1), function() use ($path) { return appdataCleanupPlusDiagnosticsReadMatchingLogTail($path, 100, 5000); });
  }
  $auditHistory = $collect("auditHistory", function() { return appdataCleanupPlusDiagnosticsAuditHistory(50); });

  $bundle = array(
    "ok" => true,
    "schemaVersion" => 5,
    "currentSnapshot" => $collect("currentSnapshot", function() use ($token) { return appdataCleanupPlusDiagnosticsCurrentSnapshot($token); }),
    "generatedAt" => date("c"),
    "redaction" => array(
      "enabled" => true,
      "version" => 3,
      "strategy" => "Server diagnostics use schema allowlists for sensitive state, alias record IDs, and redact paths, hosts, network addresses, emails, credentials, tokens, UUIDs, and opaque identifiers. Review before sharing."
    ),
    "runtime" => $collect("runtime", function() { return array(
      "pluginVersion" => appdataCleanupPlusDiagnosticsPluginVersion(),
      "phpVersion" => PHP_VERSION,
      "phpSapi" => PHP_SAPI,
      "unraidVersion" => appdataCleanupPlusDiagnosticsUnraidVersion(),
      "configDir" => appdataCleanupPlusDiagnosticsRedactPath(appdataCleanupPlusConfigDir()),
      "runtimeDir" => appdataCleanupPlusDiagnosticsRedactPath(appdataCleanupPlusRuntimeDir()),
      "dockerRuntimeExists" => is_dir(appdataCleanupPlusDockerRuntimePath())
    ); }),
    "troubleshooting" => $collect("troubleshooting", function() use ($logs) { return appdataCleanupPlusDiagnosticsTroubleshootingSummary($logs); }),
    "state" => array(
      "fixtureRoot" => $collect("fixtureRoot", function() { return appdataCleanupPlusDiagnosticsFixtureRootSummary(); }),
      "safetySettings" => $collect("safetySettings", function() { return appdataCleanupPlusDiagnosticsSafetySettingsSummary(); }),
      "quarantineRegistry" => $collect("quarantineRegistry", function() { return appdataCleanupPlusDiagnosticsQuarantineRegistrySummary(50); }),
      "ignoredCandidates" => $collect("ignoredCandidates", function() { return appdataCleanupPlusDiagnosticsIgnoredCandidatesSummary(50); }),
      "auditHistory" => $auditHistory["data"] ?? array(),
      "runtimeLocks" => $collect("runtimeLocks", function() { return appdataCleanupPlusDiagnosticsRuntimeLockSummary(); }),
      "statsCache" => $collect("statsCache", function() { return appdataCleanupPlusDiagnosticsStatsCacheSummary(); }),
      "mountInventoryCurrent" => $collect("mountInventoryCurrent", function() { return appdataCleanupPlusDiagnosticsMountInventory(); }),
      "latestScanMetrics" => $collect("latestScanMetrics", function() {
        $path = appdataCleanupPlusLatestScanMetricsFile();
        $read = appdataCleanupPlusDiagnosticsReadJsonFile($path);
        return appdataCleanupPlusDiagnosticsStateFileEnvelope($path, appdataCleanupPlusSanitizeScanMetrics($read["data"]), $read["valid"] ? 1 : null, 0, $read);
      }),
      "snapshots" => $collect("snapshots", function() { return appdataCleanupPlusDiagnosticsSnapshotSummary(); })
    ),
    "logs" => $logs,
    "collector" => array(
      "durationMs" => 0,
      "logSourceLimit" => count($logs),
      "logMatchLimitPerSource" => 100,
      "logScanLimitPerSource" => 5000,
      "logScanByteLimitPerSource" => 2097152,
      "auditEntryLimit" => 50,
      "stateRecordLimit" => 50,
      "jsonReadByteLimitPerFile" => 5242880,
      "snapshotInspectionLimit" => 100
    )
  );

  $bundle["collector"]["durationMs"] = (int)round((microtime(true) - $startedAt) * 1000);
  $bundle["collector"]["availableLogSourceCount"] = count(array_filter($logs, function($log) {
    return ! empty($log["available"]);
  }));
  $bundle["collector"]["includedLogLineCount"] = array_sum(array_map(function($log) {
    return isset($log["matchedLineCount"]) ? (int)$log["matchedLineCount"] : 0;
  }, $logs));
  $bundle["collector"]["truncatedLogSourceCount"] = count(array_filter($logs, function($log) {
    return ! empty($log["truncated"]);
  }));

  foreach ($sections as &$section) {
    if ($section["status"] !== "complete" && !isset($section["omissionReason"])) $section["omissionReason"] = $section["status"] === "partial" ? "bounded_collection" : ($section["status"] === "unavailable" ? "source_unavailable" : "collection_failed");
  }
  unset($section);
  $bundle["collection"] = array("status" => count(array_filter($sections, function($section) { return $section["status"] !== "complete"; })) ? "partial" : "complete", "sections" => $sections);
  return appdataCleanupPlusDiagnosticsRedactValue($bundle);
}

function resolveSnapshotCandidates($token, $candidateIds) {
  if ( empty($candidateIds) ) {
    return array(
      "ok" => false,
      "message" => "No candidates were selected.",
      "statusCode" => 400
    );
  }

  $snapshot = getValidatedAppdataCleanupPlusSnapshot($token);
  if ( ! $snapshot ) {
    return array(
      "ok" => false,
      "message" => "This scan expired or is no longer valid. Rescan and try again.",
      "statusCode" => 409
    );
  }

  $resolvedCandidates = array();
  foreach ( $candidateIds as $candidateId ) {
    if ( empty($snapshot["candidates"][$candidateId]) || ! is_array($snapshot["candidates"][$candidateId]) ) {
      return array(
        "ok" => false,
        "message" => "One or more selected candidates are no longer valid. Rescan and try again.",
        "statusCode" => 409
      );
    }

    $resolvedCandidates[] = $snapshot["candidates"][$candidateId];
  }

  return array(
    "ok" => true,
    "snapshot" => $snapshot,
    "candidates" => $resolvedCandidates
  );
}

function buildDashboardPayload() {
  $store =& appdataCleanupPlusRuntimeStore();
  $store["scanPathComparison"] = array("entries" => array(), "hitCount" => 0, "missCount" => 0,
    "estimatedBytes" => 0, "capacityReached" => false);
  try {
    return appdataCleanupPlusBuildDashboardScan();
  } finally {
    unset($store["scanPathComparison"], $store["scanMountInspection"]);
  }
}

function appdataCleanupPlusBuildProfiledScanRows($volumes, $containers, $dockerRunning, $settings, $includeHeavyStats, &$timing) {
  $timing = array();
  $rows = buildCandidateRows($volumes, $dockerRunning, $settings, $includeHeavyStats, $timing);
  $started = microtime(true);
  $rows = appdataCleanupPlusApplyMountEvidence($rows, $containers, $settings);
  $timing["mountEvidenceMs"] = (microtime(true) - $started) * 1000;
  $timing = array_map(function($value) { return (int)round($value); }, $timing);
  return $rows;
}

function appdataCleanupPlusBuildDashboardScan() {
  $scanMetrics = appdataCleanupPlusCreateScanMetrics();
  $filesystemDiscoveryMeta = array();
  $composeMeta = array();
  $settings = getAppdataCleanupPlusSafetySettings();
  getAppdataCleanupPlusQuarantineRegistry();
  appdataCleanupPlusMarkScanPhase($scanMetrics, "settings");

  $allFiles = glob(appdataCleanupPlusDockerTemplateDir() . "/*.xml");
  appdataCleanupPlusMarkScanPhase($scanMetrics, "template_glob", array(
    "templateFileCount" => is_array($allFiles) ? count($allFiles) : 0
  ));

  $dockerRunning = is_dir(appdataCleanupPlusDockerRuntimePath());
  appdataCleanupPlusMarkScanPhase($scanMetrics, "docker_state", array(
    "dockerRunning" => $dockerRunning
  ));

  $dockerInventory = appdataCleanupPlusDockerInventory();
  $scanMetrics["dockerInventory"] = $dockerInventory["diagnostics"];
  $containers = $dockerInventory["containers"];
  $dockerEngineReachable = $dockerInventory["diagnostics"]["querySucceeded"];
  appdataCleanupPlusMarkScanPhase($scanMetrics, "docker_query", array(
    "containerCount" => is_array($containers) ? count($containers) : 0,
    "engineReachable" => $dockerEngineReachable
  ));

  if ( ! is_array($allFiles) ) {
    $allFiles = array();
  }

  $templateVolumes = buildCandidateMap($allFiles, $settings);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "template_scan", array(
    "templateVolumeCount" => count($templateVolumes)
  ));
  $dockerInventoryUnverified = ! $dockerInventory["ok"];

  $composeProtectedPaths = appdataCleanupPlusComposeReferencedPaths($settings, $composeMeta);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "compose_scan", array(
    "projectCount" => isset($composeMeta["projectCount"]) ? (int)$composeMeta["projectCount"] : 0,
    "fileCount" => isset($composeMeta["fileCount"]) ? (int)$composeMeta["fileCount"] : 0,
    "protectedPathCount" => count($composeProtectedPaths),
    "uncertain" => ! empty($composeMeta["uncertain"])
  ));

  $filesystemVolumes = buildFilesystemCandidateMap($templateVolumes, $containers, $settings, $dockerRunning, $filesystemDiscoveryMeta, $composeProtectedPaths);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "filesystem_discovery", array(
    "filesystemVolumeCount" => count($filesystemVolumes),
    "directChildDirectoryCount" => isset($filesystemDiscoveryMeta["directChildDirectoryCount"]) ? (int)$filesystemDiscoveryMeta["directChildDirectoryCount"] : 0,
    "checkedSourceCount" => $filesystemDiscoveryMeta["checkedSourceCount"],
    "unavailableSourceCount" => $filesystemDiscoveryMeta["unavailableSourceCount"],
    "truncated" => ! empty($filesystemDiscoveryMeta["truncated"]),
    "rootMounted" => ! empty($filesystemDiscoveryMeta["rootMounted"])
  ));

  $availableVolumes = $templateVolumes + $filesystemVolumes;
  $preFilterCount = count($availableVolumes);

  $availableVolumes = removeInstalledVolumeMatches($availableVolumes, $containers);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "filter_installed", array("afterCount" => count($availableVolumes)));
  $availableVolumes = removeComposeReferencedCandidates($availableVolumes, $composeProtectedPaths, $settings);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "filter_compose", array("afterCount" => count($availableVolumes)));
  $availableVolumes = filterToExistingCandidates($availableVolumes);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "filter_existing", array("afterCount" => count($availableVolumes)));
  $availableVolumes = removeParentCandidates($availableVolumes);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "filter_parent", array("afterCount" => count($availableVolumes)));
  $availableVolumes = removeParentsUsedByInstalledContainers($availableVolumes, $containers);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "filter_parent_mounts", array("afterCount" => count($availableVolumes)));
  $availableVolumes = removeVmManagerManagedCandidates($availableVolumes);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "filter_vm", array("afterCount" => count($availableVolumes)));
  appdataCleanupPlusMarkScanPhase($scanMetrics, "candidate_filtering", array(
    "beforeCount" => $preFilterCount,
    "afterCount" => count($availableVolumes)
  ));

  $rows = appdataCleanupPlusBuildProfiledScanRows($availableVolumes, $containers, $dockerRunning, $settings, false, $rowTiming);
  if ( $dockerInventoryUnverified ) {
    $rows = appdataCleanupPlusApplyDockerInventorySafetyToRows($rows);
  }
  if ( ! empty($composeMeta["uncertain"]) ) {
    $rows = appdataCleanupPlusApplyDockerInventorySafetyToRows($rows, appdataCleanupPlusComposeInventoryUncertainMessage());
  }
  $summary = buildSummary($rows);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "row_build", array(
    "rowCount" => count($rows),
    "dockerInventoryUnverified" => $dockerInventoryUnverified,
    "composeInventoryUncertain" => ! empty($composeMeta["uncertain"])
  ) + $rowTiming);

  $snapshotTiming = array();
  $snapshot = writeAppdataCleanupPlusSnapshot(buildSnapshotCandidateMap($rows), $snapshotTiming);
  appdataCleanupPlusMarkScanPhase($scanMetrics, "snapshot_write", array(
    "snapshotWritten" => (bool)$snapshot
  ) + $snapshotTiming);

  $scanWarningMessage = "";

  if ( ! empty($filesystemDiscoveryMeta["truncated"]) ) {
    $scanWarningMessage = acpMessage("Filesystem discovery reached the safety limit of {count} direct appdata candidates. Partial results are shown; narrow Appdata sources and rescan if expected folders are missing.", array("count" => (int)$filesystemDiscoveryMeta["candidateLimit"]));
  }

  if ( ! empty($filesystemDiscoveryMeta["rootMounted"]) ) {
    $scanWarningMessage = acpJoinMessages(array("Folder discovery was skipped because an installed container maps the configured appdata root. Review its Docker path mappings; keep required mappings. Saved-template results may still appear. Stopped containers are checked too.", $scanWarningMessage));
  }

  if ( ! empty($filesystemDiscoveryMeta["unavailableSourceCount"]) ) {
    $scanWarningMessage = acpJoinMessages(array("One or more appdata sources could not be read. Check Appdata Sources and rescan.", $scanWarningMessage));
  }

  if ( ! empty($composeMeta["uncertain"]) ) {
    $scanWarningMessage = acpJoinMessages(array(appdataCleanupPlusComposeInventoryUncertainMessage(), $scanWarningMessage));
  }

  if ( $dockerInventoryUnverified ) {
    $scanWarningMessage = acpJoinMessages(array(appdataCleanupPlusDockerInventoryUnverifiedMessage(), $scanWarningMessage));
  }

  if ( ! $snapshot ) {
    error_log("Appdata Cleanup Plus could not persist a scan snapshot. Returning read-only dashboard payload.");
    $rows = appdataCleanupPlusBuildProfiledScanRows($availableVolumes, $containers, $dockerRunning, $settings, true, $rowTiming);
    if ( $dockerInventoryUnverified ) {
      $rows = appdataCleanupPlusApplyDockerInventorySafetyToRows($rows);
    }
    if ( ! empty($composeMeta["uncertain"]) ) {
      $rows = appdataCleanupPlusApplyDockerInventorySafetyToRows($rows, appdataCleanupPlusComposeInventoryUncertainMessage());
    }
    $summary = buildSummary($rows);
    $scanWarningMessage = acpJoinMessages(array($scanWarningMessage, "Scan results loaded, but actions are disabled because a secure snapshot could not be created right now."));
    appdataCleanupPlusMarkScanPhase($scanMetrics, "fallback_heavy_row_build", array(
      "rowCount" => count($rows)
    ) + $rowTiming);
  }

  $finalScanMetrics = appdataCleanupPlusFinalizeScanMetrics($scanMetrics);
  appdataCleanupPlusPersistLatestScanMetrics($finalScanMetrics);

  $dashboard = appdataCleanupPlusBuildDashboardPayload(
    $dockerRunning,
    $settings,
    $rows,
    $summary,
    $snapshot ? (string)$snapshot["token"] : "",
    $scanWarningMessage,
    $finalScanMetrics
  );
  // Local UI details. Keep stack names out of persistent metrics and exports.
  $dashboard["payload"]["composeUnverifiedProjects"] = $composeMeta["unverifiedProjects"];
  return $dashboard;
}

function handleGetOrphanAppdata() {
  $dashboard = buildDashboardPayload();

  if ( ! $dashboard["ok"] ) {
    jsonResponse(array(
      "ok" => false,
      "message" => $dashboard["message"]
    ), $dashboard["statusCode"]);
  }

  jsonResponse($dashboard["payload"]);
}

function handleGetAuditHistory() {
  $limit = (int)getPostedString("limit");
  $payload = buildAuditHistoryPayload($limit);

  jsonResponse(array(
    "ok" => true,
    "auditHistory" => $payload["auditHistory"],
    "hasMore" => ! empty($payload["hasMore"])
  ));
}

function handleFixtureManagerAction() {
  $managerAction = strtolower(trim(getPostedString("managerAction")));
  if ( $managerAction === "" ) {
    $managerAction = "status";
  }

  switch ( $managerAction ) {
    case "create":
      $result = appdataCleanupPlusCreateTestFixtures();
      break;

    case "remove":
      $result = appdataCleanupPlusRemoveTestFixtures();
      break;

    case "status":
      $result = array(
        "ok" => true,
        "message" => "Test fixture status loaded.",
        "status" => appdataCleanupPlusGetTestFixtureStatus()
      );
      break;

    default:
      jsonResponse(array(
        "ok" => false,
        "message" => "Unsupported test fixture action."
      ), 400);
      return;
  }

  jsonResponse(array_merge(array(
    "ok" => ! empty($result["ok"])
  ), $result), ! empty($result["ok"]) ? 200 : 500);
}

function handleGetQuarantineSummary() {
  jsonResponse(array(
    "ok" => true,
    "quarantineSummary" => buildDashboardQuarantineSummaryPayload()
  ));
}

function handleGetDiagnosticsBundle() {
  jsonResponse(array(
    "ok" => true,
    "bundle" => buildAppdataCleanupPlusDiagnosticsBundle(getPostedString("scanToken"))
  ));
}

function handleHydrateCandidateStats() {
  $token = getRequestedToken();
  $candidateIds = parseCandidateIds(getPostedString("candidateIds"));
  $resolvedCandidates = array();
  $rows = array();

  if ( empty($candidateIds) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "No candidates were selected."
    ), 400);
  }

  $resolvedCandidates = resolveSnapshotCandidates($token, $candidateIds);

  if ( ! $resolvedCandidates["ok"] ) {
    jsonResponse(array(
      "ok" => false,
      "message" => $resolvedCandidates["message"]
    ), $resolvedCandidates["statusCode"]);
  }

  foreach ( $resolvedCandidates["candidates"] as $candidate ) {
    $rows[] = buildHydratedCandidateStatRow($candidate);
  }

  jsonResponse(array(
    "ok" => true,
    "rows" => $rows
  ));
}

function handleGetCandidateDetails() {
  $token = getRequestedToken();
  $candidateId = trim((string)getPostedString("candidateId"));
  $resolvedCandidates = array();

  if ( $candidateId === "" ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "No candidate was selected."
    ), 400);
  }

  $resolvedCandidates = resolveSnapshotCandidates($token, array($candidateId));

  if ( ! $resolvedCandidates["ok"] ) {
    jsonResponse(array(
      "ok" => false,
      "message" => $resolvedCandidates["message"]
    ), $resolvedCandidates["statusCode"]);
  }

  jsonResponse(array(
    "ok" => true,
    "row" => appdataCleanupPlusBuildCandidateDetailPayload($resolvedCandidates["candidates"][0], getAppdataCleanupPlusSafetySettings())
  ));
}

function handleSaveSafetySettings() {
  $currentSettings = getAppdataCleanupPlusSafetySettings();
  if (isset($_POST["defaultQuarantinePurgeDays"])) getAppdataCleanupPlusQuarantineRegistry();
  $defaultDays = (int)$currentSettings["defaultQuarantinePurgeDays"];
  if (isset($_POST["defaultQuarantinePurgeDays"])) {
    $rawDefaultDays = getPostedString("defaultQuarantinePurgeDays");
    if ($rawDefaultDays !== "" && (!preg_match('/^\d+$/D', $rawDefaultDays) || strlen($rawDefaultDays) > 10 || (float)$rawDefaultDays > 3650)) {
      jsonResponse(array("ok" => false, "message" => "Enter a whole number of days from 0 to 3650."), 400);
    }
    $defaultDays = $rawDefaultDays === "" ? 0 : (int)$rawDefaultDays;
  }
  $manualAppdataSources = isset($_POST["manualAppdataSources"])
    ? preg_split('/\r\n|\r|\n/', getPostedString("manualAppdataSources"))
    : (isset($currentSettings["manualAppdataSources"]) ? $currentSettings["manualAppdataSources"] : array());
  $zfsPathMappings = isset($_POST["zfsPathMappings"])
    ? json_decode(getPostedString("zfsPathMappings"), true)
    : (isset($currentSettings["zfsPathMappings"]) ? $currentSettings["zfsPathMappings"] : array());

  if ( isset($_POST["zfsPathMappings"]) && ! is_array($zfsPathMappings) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "ZFS path mappings must be valid JSON."
    ), 400);
  }

  foreach ( $manualAppdataSources as $manualSourcePath ) {
    $validationMessage = appdataCleanupPlusValidateManualAppdataSource($manualSourcePath);

    if ( trim((string)$manualSourcePath) === "" ) {
      continue;
    }

    if ( $validationMessage !== "" ) {
      jsonResponse(array(
        "ok" => false,
        "message" => $validationMessage
      ), 400);
    }
  }

  foreach ( is_array($zfsPathMappings) ? $zfsPathMappings : array() as $zfsPathMapping ) {
    $validationMessage = appdataCleanupPlusValidateZfsPathMapping($zfsPathMapping);

    if ( $validationMessage !== "" ) {
      jsonResponse(array(
        "ok" => false,
        "message" => $validationMessage
      ), 400);
    }
  }

  $validationMessage = appdataCleanupPlusValidateZfsPathMappings($zfsPathMappings);
  if ($validationMessage !== "") jsonResponse(array("ok" => false, "message" => $validationMessage), 400);

  $settings = array(
    "enablePermanentDelete" => isset($_POST["enablePermanentDelete"]) ? getPostedBoolean("enablePermanentDelete") : !empty($currentSettings["enablePermanentDelete"]),
    "enableZfsDatasetDelete" => true,
    "quarantineRoot" => isset($_POST["quarantineRoot"])
      ? getPostedString("quarantineRoot")
      : (isset($currentSettings["quarantineRoot"]) ? $currentSettings["quarantineRoot"] : getDefaultAppdataCleanupPlusQuarantineRoot()),
    "defaultQuarantinePurgeDays" => $defaultDays,
    "manualAppdataSources" => $manualAppdataSources,
    "zfsPathMappings" => is_array($zfsPathMappings) ? $zfsPathMappings : array()
  );

  if ( ! setAppdataCleanupPlusSafetySettings($settings) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "Safety settings could not be saved."
    ), 500);
  }

  $nextSettings = getAppdataCleanupPlusSafetySettings();
  $quarantine = null;
  $warnings = array();

  if ( isset($_POST["defaultQuarantinePurgeDays"]) || (int)$currentSettings["defaultQuarantinePurgeDays"] !== (int)$nextSettings["defaultQuarantinePurgeDays"] ) {
    $synchronized = syncTrackedQuarantineEntriesToDefaultPurgeSchedule($nextSettings, $currentSettings);
    $quarantine = buildQuarantineManagerPayload(true, false);
    if (empty($synchronized["ok"])) {
      jsonResponse(array("ok" => false, "settings" => $nextSettings, "quarantine" => $quarantine,
        "message" => "Safety settings were saved, but quarantine purge schedules could not be synchronized. Existing timers may still be active."), 500);
    }
    $warnings = appdataCleanupPlusScheduledPurgeWarnings();
  }

  jsonResponse(array(
    "ok" => true,
    "warnings" => $warnings,
    "settings" => $nextSettings,
    "quarantine" => $quarantine,
    "appdataSourceInfo" => buildAppdataCleanupPlusSourceInfo($nextSettings)
  ));
}

function handleBrowseAppdataSourcePath() {
  $browseResult = appdataCleanupPlusBuildManualSourceBrowsePayload(getPostedString("path"));

  if ( empty($browseResult["ok"]) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => isset($browseResult["message"]) ? (string)$browseResult["message"] : "The requested folder could not be browsed right now."
    ), isset($browseResult["statusCode"]) ? (int)$browseResult["statusCode"] : 400);
  }

  jsonResponse(array(
    "ok" => true,
    "browser" => isset($browseResult["browser"]) && is_array($browseResult["browser"]) ? $browseResult["browser"] : array()
  ));
}

function handleUpdateCandidateState() {
  $token = getRequestedToken();
  $candidateIds = parseCandidateIds(getPostedString("candidateIds"));
  $intent = getPostedString("intent");
  $resolvedCandidates = resolveSnapshotCandidates($token, $candidateIds);

  if ( ! $resolvedCandidates["ok"] ) {
    jsonResponse(array(
      "ok" => false,
      "message" => $resolvedCandidates["message"]
    ), $resolvedCandidates["statusCode"]);
  }

  if ( ! in_array($intent, array("ignore", "unignore"), true) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "Unsupported candidate state update."
    ), 400);
  }

  foreach ( $resolvedCandidates["candidates"] as $candidate ) {
    if ( $intent === "ignore" ) {
      if ( ! ignoreAppdataCleanupPlusCandidate($candidate["displayPath"], $candidate) ) {
        jsonResponse(array(
          "ok" => false,
          "message" => "The ignore list could not be updated."
        ), 500);
      }
      continue;
    }

    if ( ! unignoreAppdataCleanupPlusCandidate($candidate["displayPath"]) ) {
      jsonResponse(array(
        "ok" => false,
        "message" => "The ignore list could not be updated."
      ), 500);
    }
  }

  jsonResponse(array(
    "ok" => true,
    "scanToken" => $token
  ));
}

function appdataCleanupPlusSignZfsReview($snapshot, $candidateIds, $payload) {
  $key = $snapshot["zfsReviewKey"] ?? "";
  if (!is_string($key) || !preg_match('/^[0-9a-f]{64}$/D', $key)) return "";
  sort($candidateIds, SORT_STRING);
  return hash_hmac("sha256", appdataCleanupPlusJsonEncode(array($snapshot["token"], $candidateIds, $payload)), $key);
}

function appdataCleanupPlusReadZfsReview($snapshot, $candidateIds, $review) {
  if (strlen($review) > 240000) return null;
  $parts = explode(".", $review, 2);
  if (count($parts) !== 2) return null;
  list($payload, $signature) = $parts;
  $expected = appdataCleanupPlusSignZfsReview($snapshot, $candidateIds, $payload);
  if ($expected === "" || !hash_equals($expected, $signature)) return null;
  $decoded = json_decode(base64_decode($payload, true) ?: "", true);
  return is_array($decoded) ? $decoded : null;
}

function handleExecuteCandidateAction() {
  $token = getRequestedToken();
  $candidateIds = parseCandidateIds(getPostedString("candidateIds"));
  $operation = getRequestedOperation();
  $resolvedCandidates = resolveSnapshotCandidates($token, $candidateIds);
  $settings = getAppdataCleanupPlusSafetySettings();
  getAppdataCleanupPlusQuarantineRegistry();
  $progressId = appdataCleanupPlusOperationProgressId(getPostedString("operationProgressId"));
  $baseOperation = getBaseOperation($operation);
  $trackProgress = ! isPreviewOperation($operation);

  if ( ! $resolvedCandidates["ok"] ) {
    jsonResponse(array(
      "ok" => false,
      "message" => $resolvedCandidates["message"]
    ), $resolvedCandidates["statusCode"]);
  }

  if ( ! $operation || ! isSupportedOperation($operation) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "Unsupported cleanup operation."
    ), 400);
  }

  $review = getPostedString("zfsReview");
  $reviewedScopes = array();
  if ( $operation === "delete" && $review !== "" ) {
    $reviewedScopes = appdataCleanupPlusReadZfsReview($resolvedCandidates["snapshot"], $candidateIds, $review);
    if ($reviewedScopes === null) jsonResponse(array(
      "ok" => false, "message" => "The ZFS delete scope changed or the review expired. Review the deletion again."
    ), 409);
  }

  if ( $trackProgress ) {
    if ( $progressId === "" ) $progressId = "op-" . bin2hex(random_bytes(16));
    if ( ! appdataCleanupPlusInitializeOperationProgress($progressId, $baseOperation, count($candidateIds)) ) {
      jsonResponse(array("ok" => false, "message" => "The operation could not be recorded or its ID was already used. Check recent operations before trying again."), 409);
    }
  }

  $execution = executeCandidateOperation($resolvedCandidates["candidates"], $settings, $operation, array(
    "operationProgressId" => $trackProgress ? $progressId : "",
    "zfsReviewScopes" => $reviewedScopes
  ));

  $zfsReview = "";
  if ( $execution["preview"] && $execution["zfsReviewScopes"] ) {
    $payload = base64_encode(appdataCleanupPlusJsonEncode($execution["zfsReviewScopes"]));
    $signature = appdataCleanupPlusSignZfsReview($resolvedCandidates["snapshot"], $candidateIds, $payload);
    if ($signature === "") jsonResponse(array(
      "ok" => false, "message" => "This scan expired or is no longer valid. Rescan and try again."
    ), 409);
    $zfsReview = $payload . "." . $signature;
  }

  if ( ! $execution["preview"] ) {
    appendAppdataCleanupPlusAuditEntry(array(
      "timestamp" => date("c"),
      "operation" => $execution["operation"],
      "requestedCount" => count($candidateIds),
      "requestedIds" => array_values($candidateIds),
      "summary" => $execution["summary"],
      "results" => $execution["results"]
    ));
  }

  if ( $trackProgress ) {
    appdataCleanupPlusFinalizeOperationResults($progressId, $execution["summary"]);
  }

  jsonResponse(array(
    "ok" => $execution["summary"]["errors"] === 0,
    "operationProgressId" => $trackProgress ? $progressId : "",
    "operation" => $execution["operation"],
    "preview" => $execution["preview"],
    "zfsReview" => $zfsReview,
    "results" => $execution["results"],
    "summary" => $execution["summary"],
    "warnings" => $execution["operation"] === "quarantine" && ! $execution["preview"] ? appdataCleanupPlusScheduledPurgeWarnings() : array()
  ));
}

function handleGetQuarantineEntries() {
  jsonResponse(array(
    "ok" => true,
    "quarantine" => buildQuarantineManagerPayload(true)
  ));
}

function handleUpdateQuarantinePurgeSchedule() {
  $entryIds = parseCandidateIds(getPostedString("entryIds"));
  $mode = strtolower(getPostedString("purgeScheduleMode"));
  $purgeAfterDays = (int)getPostedString("purgeAfterDays");
  $purgeAt = getPostedString("purgeAt");
  $normalizedPurgeAt = $purgeAt !== "" ? normalizeAppdataCleanupPlusQuarantinePurgeAt($purgeAt) : "";

  if ( $mode === "" ) {
    $mode = strtolower(getPostedString("mode"));
  }

  if ( empty($entryIds) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "No quarantine entries were selected."
    ), 400);
  }

  if ( ! in_array($mode, array("set", "clear"), true) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "Unsupported purge schedule action."
    ), 400);
  }

  if ( $mode === "set" ) {
    if ( $normalizedPurgeAt !== "" ) {
      if ( strtotime($normalizedPurgeAt) <= time() ) {
        jsonResponse(array(
          "ok" => false,
          "message" => "Purge time must be in the future."
        ), 400);
      }
    } elseif ( $purgeAfterDays < 1 || $purgeAfterDays > 3650 ) {
      jsonResponse(array(
        "ok" => false,
        "message" => "Purge delay must be between 1 and 3650 days."
      ), 400);
    }
  }

  $resolvedEntries = resolveTrackedQuarantineEntries($entryIds);

  if ( ! $resolvedEntries["ok"] ) {
    jsonResponse(array(
      "ok" => false,
      "message" => $resolvedEntries["message"]
    ), $resolvedEntries["statusCode"]);
  }

  $execution = updateTrackedQuarantinePurgeSchedule($resolvedEntries["entries"], $mode, $purgeAfterDays, $normalizedPurgeAt);
  jsonResponse(array(
    "ok" => empty($execution["summary"]["errors"]) && empty($execution["summary"]["missing"]),
    "warnings" => $execution["warnings"],
    "action" => $execution["action"],
    "results" => $execution["results"],
    "summary" => $execution["summary"],
    "quarantine" => buildQuarantineManagerPayload(true)
  ));
}

function handleInspectQuarantineRestore() {
  $entryIds = parseCandidateIds(getPostedString("entryIds"));
  $resolvedEntries = array();

  if ( empty($entryIds) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "No quarantine entries were selected."
    ), 400);
  }

  $resolvedEntries = resolveTrackedQuarantineEntries($entryIds);

  if ( ! $resolvedEntries["ok"] ) {
    jsonResponse(array(
      "ok" => false,
      "message" => $resolvedEntries["message"]
    ), $resolvedEntries["statusCode"]);
  }

  jsonResponse(array(
    "ok" => true,
    "preview" => inspectTrackedQuarantineRestoreConflicts($resolvedEntries["entries"])
  ));
}

function buildUpdatedSnapshotTokenFromRestoredResults($token, $results) {
  $snapshot = getValidatedAppdataCleanupPlusSnapshot($token);
  $restoredRows = array();
  $candidateMap = array();

  if ( ! $snapshot || empty($snapshot["candidates"]) || ! is_array($snapshot["candidates"]) ) {
    return "";
  }

  foreach ( $results as $result ) {
    if ( empty($result["row"]) || ! is_array($result["row"]) ) {
      continue;
    }

    $restoredRows[] = $result["row"];
  }

  if ( empty($restoredRows) ) {
    return (string)$snapshot["token"];
  }

  $candidateMap = $snapshot["candidates"];
  foreach ( buildSnapshotCandidateMap($restoredRows) as $candidateId => $candidate ) {
    $candidateMap[$candidateId] = $candidate;
  }

  $updatedSnapshot = writeAppdataCleanupPlusSnapshot($candidateMap);
  return $updatedSnapshot ? (string)$updatedSnapshot["token"] : "";
}

function handleQuarantineManagerAction() {
  $action = getPostedString("managerAction");
  $entryIds = parseCandidateIds(getPostedString("entryIds"));
  $scanToken = getRequestedToken();
  $updatedScanToken = "";
  $customRestoreNames = json_decode(getPostedString("restoreConflictNames"), true);

  if ( ! is_array($customRestoreNames) ) {
    $customRestoreNames = array();
  }

  $cleanCustomRestoreNames = array();
  foreach ( $customRestoreNames as $entryId => $restoreName ) {
    $entryKey = trim((string)$entryId);
    if ( ! $entryKey ) {
      continue;
    }

    $cleanCustomRestoreNames[$entryKey] = trim((string)$restoreName);
  }

  $options = array(
    "conflictMode" => getPostedString("restoreConflictMode"),
    "customRestoreNames" => $cleanCustomRestoreNames
  );

  if ( ! in_array($action, array("restore", "purge"), true) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "Unsupported quarantine manager action."
    ), 400);
  }

  if ( empty($entryIds) ) {
    jsonResponse(array(
      "ok" => false,
      "message" => "No quarantine entries were selected."
    ), 400);
  }

  $resolvedEntries = resolveTrackedQuarantineEntries($entryIds);

  if ( ! $resolvedEntries["ok"] ) {
    jsonResponse(array(
      "ok" => false,
      "message" => $resolvedEntries["message"]
    ), $resolvedEntries["statusCode"]);
  }

  $progressId = appdataCleanupPlusOperationProgressId(getPostedString("operationProgressId"));
  if ( $progressId === "" ) $progressId = "op-" . bin2hex(random_bytes(16));
  if ( ! appdataCleanupPlusInitializeOperationProgress($progressId, $action, count($entryIds)) ) {
    jsonResponse(array("ok" => false, "message" => "The operation could not be recorded or its ID was already used. Check recent operations before trying again."), 409);
  }
  $options["operationProgressId"] = $progressId;
  $execution = executeQuarantineManagerAction($resolvedEntries["entries"], $action, $options);
  if ( $action === "restore" ) {
    $updatedScanToken = buildUpdatedSnapshotTokenFromRestoredResults($scanToken, $execution["results"]);
  }

  appendAppdataCleanupPlusAuditEntry(array(
    "timestamp" => date("c"),
    "operation" => $action,
    "requestedCount" => count($entryIds),
    "requestedIds" => array_values($entryIds),
    "summary" => $execution["summary"],
    "results" => $execution["results"]
  ));

  appdataCleanupPlusFinalizeOperationResults($progressId, $execution["summary"]);
  jsonResponse(array(
    "ok" => $execution["summary"]["errors"] === 0,
    "action" => $execution["action"],
    "operationProgressId" => $progressId,
    "results" => $execution["results"],
    "summary" => $execution["summary"],
    "quarantine" => buildQuarantineManagerPayload(true),
    "scanToken" => $updatedScanToken
  ));
}
