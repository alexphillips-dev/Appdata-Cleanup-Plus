<?php

if ( PHP_SAPI !== "cli" ) {
  http_response_code(404);
  exit(1);
}

require_once(__DIR__ . "/../include/helpers.php");
require_once(__DIR__ . "/../include/pathUtils.php");
require_once(__DIR__ . "/../include/dashboard.php");
require_once(__DIR__ . "/../include/quarantine.php");

register_shutdown_function("releaseAllAppdataCleanupPlusRuntimeLocks");

if ( in_array("--install-job", isset($argv) && is_array($argv) ? $argv : array(), true) ) {
  exit(syncAppdataCleanupPlusScheduledPurgeJob() ? 0 : 1);
}

$emitJson = in_array("--json", isset($argv) && is_array($argv) ? $argv : array(), true);
$response = array(
  "ok" => true,
  "status" => "complete",
  "summary" => buildQuarantineManagerActionSummary(array())
);

if ( ! acquireAppdataCleanupPlusRuntimeLock("cleanup-operation", array("action" => "scheduled-purge")) ) {
  $response["status"] = "skipped";
  $response["message"] = "Another cleanup operation is already running.";
  if ( $emitJson ) {
    echo appdataCleanupPlusJsonEncode($response) . PHP_EOL;
  }
  exit(0);
}

try {
  $execution = sweepExpiredAppdataCleanupPlusQuarantineEntries();
  $response["summary"] = isset($execution["summary"]) ? $execution["summary"] : $response["summary"];
  if (!empty($response["summary"]["errors"]) || !empty($response["summary"]["blocked"])) {
    $response["ok"] = false;
    $response["status"] = "error";
    $response["message"] = "Scheduled quarantine purge did not complete successfully. Review the quarantine manager before retrying.";
  }
} catch ( AppdataCleanupPlusStateReadException $exception ) {
  $response["ok"] = false;
  $response["status"] = "error";
  $response["summary"]["errors"]++;
  $response["message"] = $exception->getMessage();
  $response["state"] = $exception->state;
  $response["reasonCode"] = $exception->reasonCode;
  error_log("Appdata Cleanup Plus scheduled purge: " . $exception->state . " / " . $exception->reasonCode);
} catch ( Throwable $exception ) {
  $response["ok"] = false;
  $response["status"] = "error";
  $response["message"] = "Scheduled quarantine purge failed.";
  error_log("Appdata Cleanup Plus scheduled purge failed: " . $exception->getMessage());
} finally {
  releaseAppdataCleanupPlusRuntimeLock("cleanup-operation");
}

if ( $emitJson ) {
  echo appdataCleanupPlusJsonEncode($response) . PHP_EOL;
}

exit($response["ok"] ? 0 : 1);
