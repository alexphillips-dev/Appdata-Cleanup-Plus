<?php

date_default_timezone_set("UTC");

$repoRoot = dirname(__DIR__);
$stateRoot = $repoRoot . DIRECTORY_SEPARATOR . "tests" . DIRECTORY_SEPARATOR . ".tmp" . DIRECTORY_SEPARATOR . "state-" . getmypid();
$stateRoot = str_replace("\\", "/", $stateRoot);
$sessionRoot = $stateRoot . "/sessions";
$dockerConfigFixture = $stateRoot . "/boot/config/docker.cfg";
$vmConfigFixture = $stateRoot . "/boot/config/domain.cfg";
$shareConfigFixtureDir = $stateRoot . "/boot/config/shares";
$templateFixtureDir = $stateRoot . "/boot/config/plugins/dockerMan/templates-user";
$composeProjectsFixtureDir = $stateRoot . "/boot/config/plugins/compose.manager/projects";
$syslogFixture = $stateRoot . "/var/log/syslog";
$zfsClientFixture = $repoRoot . "/tests/fixtures/zfs_client_fixture.php";
$appdataShareName = "acp-smoke-share-" . getmypid();
$appdataShareRoot = "/mnt/user/" . $appdataShareName;
$zfsDatasetRoot = "/mnt/docker_vm_nvme/" . $appdataShareName;
$manualAliasSourceRoot = "/mnt/fcache/" . $appdataShareName;
$manualCustomSourceRoot = "/mnt/fcache/acp-extra-source-" . getmypid();
$outsideShareReviewRoot = "/mnt/fcache/acp-outside-review-" . getmypid();
$outsideShareReviewPath = $outsideShareReviewRoot . "/candidate";
$appdataSharePhysicalRoot = $stateRoot . "/appdata-share-root";
$appdataShareUsesSymlink = false;

putenv("APPDATA_CLEANUP_PLUS_STATE_ROOT=" . $stateRoot);
putenv("APPDATA_CLEANUP_PLUS_DOCKER_CONFIG_PATH=" . $dockerConfigFixture);
putenv("APPDATA_CLEANUP_PLUS_VM_CONFIG_PATH=" . $vmConfigFixture);
putenv("APPDATA_CLEANUP_PLUS_SHARE_CONFIG_DIR=" . $shareConfigFixtureDir);
putenv("APPDATA_CLEANUP_PLUS_DOCKER_TEMPLATE_DIR=" . $templateFixtureDir);
putenv("APPDATA_CLEANUP_PLUS_COMPOSE_PROJECTS_DIR=" . $composeProjectsFixtureDir);
putenv("APPDATA_CLEANUP_PLUS_SYSLOG_PATH=" . $syslogFixture);
putenv("APPDATA_CLEANUP_PLUS_ZFS_CLIENT_COMMAND=php \"" . str_replace("\\", "/", $zfsClientFixture) . "\"");
putenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_SHARE_ROOT=" . $appdataShareRoot);
putenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_DATASET_ROOT=" . $zfsDatasetRoot);

if ( function_exists("session_status") && session_status() === PHP_SESSION_ACTIVE ) {
  session_write_close();
}

require_once($repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/helpers.php");
require_once($repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/dashboard.php");
require_once($repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/quarantine.php");
require_once($repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/fixtures.php");
require_once($repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/pathUtils.php");
require_once($repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/api.php");
require_once($repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/http.php");

function behaviorSmokeFail($message) {
  fwrite(STDERR, "behavior_smoke: FAIL: " . $message . PHP_EOL);
  exit(1);
}

function behaviorSmokeAssertTrue($condition, $message) {
  if ( ! $condition ) {
    behaviorSmokeFail($message);
  }
}

function behaviorSmokeAssertSame($expected, $actual, $message) {
  if ( $expected !== $actual ) {
    behaviorSmokeFail($message . " expected=" . var_export($expected, true) . " actual=" . var_export($actual, true));
  }
}

function behaviorSmokeAssertContains($needle, $haystack, $message) {
  if ( strpos((string)$haystack, (string)$needle) === false ) {
    behaviorSmokeFail($message . " needle=" . var_export($needle, true) . " actual=" . var_export($haystack, true));
  }
}

function behaviorSmokeAssertNotContains($needle, $haystack, $message) {
  if ( strpos((string)$haystack, (string)$needle) !== false ) {
    behaviorSmokeFail($message . " needle=" . var_export($needle, true) . " actual=" . var_export($haystack, true));
  }
}

function behaviorSmokeRemoveTree($path) {
  if ( ! $path || ! file_exists($path) ) {
    return;
  }

  if ( is_file($path) || is_link($path) ) {
    @unlink($path);
    return;
  }

  $iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
  );

  foreach ( $iterator as $entry ) {
    if ( $entry->isDir() && ! $entry->isLink() ) {
      @rmdir($entry->getPathname());
      continue;
    }

    @unlink($entry->getPathname());
  }

  @rmdir($path);
}

function behaviorSmokeWriteTemplateFixture($path, $name, $hostDir, $targetPath) {
  $xml = "<?xml version='1.0'?>\n<Container>\n  <Name>" . htmlspecialchars($name, ENT_QUOTES) . "</Name>\n  <Config Type=\"Path\" Target=\"" . htmlspecialchars($targetPath, ENT_QUOTES) . "\">" . htmlspecialchars($hostDir, ENT_QUOTES) . "</Config>\n</Container>\n";
  file_put_contents($path, $xml);
}

function behaviorSmokeFindRowByPath($rows, $path) {
  foreach ( $rows as $row ) {
    if ( isset($row["displayPath"]) && $row["displayPath"] === $path ) {
      return $row;
    }
  }

  return null;
}

function behaviorSmokeFindEntryById($entries, $entryId) {
  foreach ( $entries as $entry ) {
    if ( isset($entry["id"]) && $entry["id"] === $entryId ) {
      return $entry;
    }
  }

  return null;
}

behaviorSmokeRemoveTree($stateRoot);
$backupAuditSummary = normalizeAuditSummary(array("imported" => 2, "removed" => 1, "privateFutureField" => "private-fixture-content"));
behaviorSmokeAssertSame(2, $backupAuditSummary["imported"], "Backup audit import counts must be preserved.");
behaviorSmokeAssertSame(1, $backupAuditSummary["removed"], "Backup audit removal counts must be preserved.");
behaviorSmokeAssertSame(false, isset($backupAuditSummary["privateFutureField"]), "Backup audit counts must be numeric and discard unknown fields.");
behaviorSmokeRemoveTree($appdataShareRoot);
behaviorSmokeRemoveTree($zfsDatasetRoot);
behaviorSmokeRemoveTree($manualAliasSourceRoot);
behaviorSmokeRemoveTree($manualCustomSourceRoot);
behaviorSmokeRemoveTree($outsideShareReviewRoot);
behaviorSmokeRemoveTree($appdataSharePhysicalRoot);
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($sessionRoot), "Session fixture root should be created.");
session_save_path($sessionRoot);
session_id("acp-behavior-primary");
session_start();
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusConfigDir(), "State root should be created.");
// Purge revalidates current ownership too. Establish a real, verified synthetic
// inventory and final managed-path configuration before its early lifecycle cases.
ensureAppdataCleanupPlusDirectory($stateRoot . "/docker-runtime");
ensureAppdataCleanupPlusDirectory($composeProjectsFixtureDir);
ensureAppdataCleanupPlusDirectory(dirname($dockerConfigFixture));
ensureAppdataCleanupPlusDirectory($shareConfigFixtureDir);
file_put_contents($dockerConfigFixture, "DOCKER_APP_CONFIG_PATH=\"" . $appdataShareRoot . "\"\nDOCKER_IMAGE_FILE=\"" . $appdataShareRoot . "/docker-system/docker.img\"\n");
file_put_contents($vmConfigFixture, "DOMAINDIR=\"" . $appdataShareRoot . "/vm-domains/\"\nMEDIADIR=\"" . $appdataShareRoot . "/vm-isos/\"\nIMAGE_FILE=\"" . $appdataShareRoot . "/system/libvirt/libvirt.img\"\n");
file_put_contents($shareConfigFixtureDir . "/" . $appdataShareName . ".cfg", "shareUseCache=\"yes\"\n");
$GLOBALS["acpTestDockerRecords"] = array();
$earlyDockerClientFixture = $stateRoot . "/DockerClient.php";
file_put_contents($earlyDockerClientFixture, <<<'PHP'
<?php
class DockerClient {
  public function getDockerJSON($path, $method='GET', &$success=null, $callback=null, $unchunk=false) {
    $success = $GLOBALS['acpTestDockerSuccess'] ?? true;
    if ($path !== '/containers/json?all=1') throw new Exception('Unexpected inventory endpoint');
    if ($callback) $callback(json_encode($GLOBALS['acpTestDockerRecords'] ?? array()));
    return $GLOBALS['acpTestDockerRecords'] ?? array();
  }
}
PHP
);
putenv("APPDATA_CLEANUP_PLUS_DOCKER_RUNTIME_PATH=" . $stateRoot . "/docker-runtime");
putenv("APPDATA_CLEANUP_PLUS_DOCKER_CLIENT_PATH=" . $earlyDockerClientFixture);
$defaultSafetySettings = getAppdataCleanupPlusSafetySettings();
behaviorSmokeAssertSame(false, ! empty($defaultSafetySettings["enablePermanentDelete"]), "Fresh safety settings should start in quarantine-first Safe Mode.");
behaviorSmokeAssertSame(0, (int)$defaultSafetySettings["defaultQuarantinePurgeDays"], "Default safety settings should start with no quarantine purge timer.");
behaviorSmokeAssertSame(true, ! empty($defaultSafetySettings["enableZfsDatasetDelete"]), "Default safety settings should start with ZFS dataset delete enabled.");
behaviorSmokeAssertSame(array(), $defaultSafetySettings["zfsPathMappings"], "Default safety settings should start without ZFS path mappings.");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => false,
  "enableZfsDatasetDelete" => true,
  "manualAppdataSources" => array(
    "/mnt/fcache/test-appdata/",
    "",
    "/mnt/fcache/test-appdata",
    "/mnt/fcache/second-appdata"
  ),
  "zfsPathMappings" => array(
    array(
      "shareRoot" => "/mnt/user/test-appdata",
      "datasetRoot" => "/mnt/docker_vm_nvme/test-appdata"
    )
  ),
  "defaultQuarantinePurgeDays" => 21
)), "Safety settings persistence should succeed.");
$persistedSafetySettings = getAppdataCleanupPlusSafetySettings();
behaviorSmokeAssertSame(21, (int)$persistedSafetySettings["defaultQuarantinePurgeDays"], "Safety settings should persist the default quarantine purge days value.");
behaviorSmokeAssertSame(true, ! empty($persistedSafetySettings["enableZfsDatasetDelete"]), "Safety settings should keep ZFS dataset delete enabled.");
behaviorSmokeAssertSame(false, ! empty($persistedSafetySettings["enablePermanentDelete"]), "An explicitly saved Safe Mode setting should remain authoritative.");
behaviorSmokeAssertSame(true, ! empty(normalizeAppdataCleanupPlusSafetySettings(array("enablePermanentDelete" => true))["enablePermanentDelete"]), "Existing explicitly saved permanent-delete settings should be preserved.");
behaviorSmokeAssertSame(array(
  "/mnt/fcache/test-appdata",
  "/mnt/fcache/second-appdata"
), $persistedSafetySettings["manualAppdataSources"], "Safety settings should normalize and persist manual appdata sources.");
behaviorSmokeAssertSame(array(
  array(
    "shareRoot" => "/mnt/user/test-appdata",
    "datasetRoot" => "/mnt/docker_vm_nvme/test-appdata"
  )
), $persistedSafetySettings["zfsPathMappings"], "Safety settings should normalize and persist ZFS path mappings.");
behaviorSmokeAssertContains("cannot contain", appdataCleanupPlusValidateManualAppdataSource("/mnt/user/appdata/../domains"), "Manual appdata sources should reject parent traversal segments.");
behaviorSmokeAssertContains("cannot contain", appdataCleanupPlusValidateManualAppdataSource("/mnt/user/./appdata"), "Manual appdata sources should reject current-directory traversal segments.");
behaviorSmokeAssertSame("", appdataCleanupPlusCanonicalizePath("/mnt/user/appdata/../domains"), "Canonical path handling should fail closed for traversal segments.");
behaviorSmokeAssertSame(array(), appdataCleanupPlusNormalizeManualAppdataSources(array("/mnt/user/appdata/../domains")), "Persisted manual sources containing traversal should be discarded.");
behaviorSmokeAssertContains("cannot contain", appdataCleanupPlusValidateZfsPathMapping(array(
  "shareRoot" => "/mnt/user/appdata/../domains",
  "datasetRoot" => "/mnt/pool/appdata"
)), "ZFS share roots should reject traversal segments.");
behaviorSmokeAssertSame(array(), appdataCleanupPlusNormalizeZfsPathMappings(array(array(
  "shareRoot" => "/mnt/user/appdata",
  "datasetRoot" => "/mnt/pool/appdata/../domains"
))), "Persisted ZFS mappings containing traversal should be discarded.");
$traversalClassification = classifyAppdataCandidate("/mnt/user/appdata/../domains", array(
  "manualAppdataSources" => array("/mnt/user/appdata")
));
behaviorSmokeAssertSame(false, ! empty($traversalClassification["canDelete"]), "Traversal candidates should fail closed before action resolution.");
behaviorSmokeAssertSame(getDefaultAppdataCleanupPlusQuarantineRoot(), $persistedSafetySettings["quarantineRoot"], "Safety settings should keep a quarantine root when one was not explicitly posted.");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => false,
  "enableZfsDatasetDelete" => false,
  "manualAppdataSources" => array(),
  "zfsPathMappings" => array(),
  "defaultQuarantinePurgeDays" => 0
)), "Safety settings reset should succeed.");
behaviorSmokeAssertSame(true, ! empty(getAppdataCleanupPlusSafetySettings()["enableZfsDatasetDelete"]), "ZFS dataset delete should stay enabled even if old settings post it as disabled.");

$concurrencyStateRoot = $stateRoot . "/concurrency-state";
$concurrencyWorker = $repoRoot . "/tests/state_concurrency_worker.php";
$concurrencyProcesses = array();
behaviorSmokeAssertTrue(function_exists("proc_open"), "Concurrent state regression coverage requires proc_open.");
for ( $workerIndex = 0; $workerIndex < 4; $workerIndex++ ) {
  $pipes = array();
  $process = proc_open(array(
    PHP_BINARY,
    $concurrencyWorker,
    $concurrencyStateRoot,
    "worker-" . $workerIndex,
    "25"
  ), array(
    1 => array("pipe", "w"),
    2 => array("pipe", "w")
  ), $pipes, null, null, array("bypass_shell" => true));
  behaviorSmokeAssertTrue(is_resource($process), "Concurrent state worker should start.");
  $concurrencyProcesses[] = array("process" => $process, "pipes" => $pipes);
}
foreach ( $concurrencyProcesses as $concurrencyProcess ) {
  $workerStdout = stream_get_contents($concurrencyProcess["pipes"][1]);
  $workerStderr = stream_get_contents($concurrencyProcess["pipes"][2]);
  fclose($concurrencyProcess["pipes"][1]);
  fclose($concurrencyProcess["pipes"][2]);
  $workerExitCode = proc_close($concurrencyProcess["process"]);
  behaviorSmokeAssertSame(0, $workerExitCode, "Concurrent state worker should finish successfully: " . trim($workerStdout . " " . $workerStderr));
}
$concurrencyIgnored = readAppdataCleanupPlusJsonFile($concurrencyStateRoot . "/ignored-paths.json", array());
behaviorSmokeAssertSame(100, count($concurrencyIgnored), "Transactional ignore updates should preserve every concurrent write.");
$concurrencyTempFiles = glob($concurrencyStateRoot . "/ignored-paths.json.tmp.*");
behaviorSmokeAssertSame(0, is_array($concurrencyTempFiles) ? count($concurrencyTempFiles) : 0, "Atomic state writes should not leave temporary files behind.");

$snapshot = writeAppdataCleanupPlusSnapshot(array(
  "alpha" => array(
    "id" => "alpha",
    "name" => "Alpha",
    "displayPath" => "/mnt/user/appdata/alpha"
  )
));

behaviorSmokeAssertTrue(is_array($snapshot) && ! empty($snapshot["token"]), "Snapshot write should return a token.");
behaviorSmokeAssertTrue(is_file(appdataCleanupPlusSnapshotFile($snapshot["token"])), "Snapshot file should be written.");
$validatedSnapshot = getValidatedAppdataCleanupPlusSnapshot($snapshot["token"]);
behaviorSmokeAssertSame("alpha", $validatedSnapshot["candidates"]["alpha"]["id"], "Snapshot validation should return the stored candidate.");

session_write_close();
session_id("acp-behavior-other");
session_start();
behaviorSmokeAssertSame(null, getValidatedAppdataCleanupPlusSnapshot($snapshot["token"]), "Snapshot validation should fail outside the original session scope.");
session_write_close();
session_id("acp-behavior-primary");
session_start();
behaviorSmokeAssertTrue(closeAppdataCleanupPlusSession(), "Session close helper should release the active PHP session lock.");
behaviorSmokeAssertSame(PHP_SESSION_NONE, session_status(), "Session close helper should leave no active session.");
session_id("acp-behavior-primary");
session_start();

behaviorSmokeAssertTrue(acquireAppdataCleanupPlusRuntimeLock("expensive-operation", array("action" => "smoke")), "Runtime lock should be acquired.");
behaviorSmokeAssertSame(false, acquireAppdataCleanupPlusRuntimeLock("expensive-operation", array("action" => "duplicate")), "Duplicate runtime lock acquisition should fail fast.");
behaviorSmokeAssertTrue(releaseAppdataCleanupPlusRuntimeLock("expensive-operation"), "Runtime lock should release cleanly.");
behaviorSmokeAssertTrue(acquireAppdataCleanupPlusRuntimeLock("expensive-operation", array("action" => "reacquire")), "Runtime lock should be acquirable after release.");
releaseAllAppdataCleanupPlusRuntimeLocks();

$staleLockFile = appdataCleanupPlusRuntimeLockFile("stale-smoke");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory(dirname($staleLockFile)), "Runtime lock directory should be created.");
file_put_contents($staleLockFile, appdataCleanupPlusJsonEncode(array(
  "name" => "stale-smoke",
  "pid" => 999999,
  "startedAt" => "2000-01-01T00:00:00+00:00",
  "metadata" => array("action" => "stale")
)) . "\n");
behaviorSmokeAssertTrue(recoverAppdataCleanupPlusStaleRuntimeLockFile($staleLockFile), "Unheld stale runtime lock metadata should be recoverable.");
clearstatcache(true, $staleLockFile);
behaviorSmokeAssertSame(0, is_file($staleLockFile) ? (int)filesize($staleLockFile) : -1, "Recovered stale runtime lock metadata should be cleared without unlinking a newly acquired lock inode.");

$statsPath = "/mnt/user/appdata/cache-target";
clearCachedAppdataCleanupPlusPathStats($statsPath);
behaviorSmokeAssertSame(null, getCachedAppdataCleanupPlusPathStats($statsPath), "Stats cache should start empty for the test path.");
setCachedAppdataCleanupPlusPathStats($statsPath, array(
  "sizeBytes" => 2048,
  "lastModified" => 123
));
$cachedStats = getCachedAppdataCleanupPlusPathStats($statsPath);
behaviorSmokeAssertSame(2048, $cachedStats["sizeBytes"], "Stats cache should return the stored size.");
behaviorSmokeAssertTrue(persistAppdataCleanupPlusStatsCacheIfDirty(), "Stats cache persistence should succeed.");
$statsCache = readAppdataCleanupPlusJsonFile(appdataCleanupPlusStatsCacheFile(), array());
behaviorSmokeAssertTrue(! empty($statsCache[appdataCleanupPlusPathStatsCacheKey($statsPath)]), "Persisted stats cache should include the cached entry.");

$sizeFixture = $stateRoot . "/size-fixture";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($sizeFixture), "Size fixture directory should be created.");
file_put_contents($sizeFixture . "/payload.bin", str_repeat("A", 2048));
clearCachedAppdataCleanupPlusPathStats($sizeFixture);
$measuredStats = collectPathStats($sizeFixture);
behaviorSmokeAssertTrue(isset($measuredStats["sizeBytes"]) && $measuredStats["sizeBytes"] >= 2048, "collectPathStats should measure a real directory size when no cache entry exists.");
$measuredCache = getCachedAppdataCleanupPlusPathStats($sizeFixture);
behaviorSmokeAssertSame($measuredStats["sizeBytes"], $measuredCache["sizeBytes"], "Measured directory size should be written back to the stats cache.");
behaviorSmokeAssertSame("1 minute ago", formatRelativeAgeLabel(time() - 60), "Relative age labels should spell out singular minutes.");
behaviorSmokeAssertSame("2 hours ago", formatRelativeAgeLabel(time() - 7200), "Relative age labels should spell out plural hours.");
behaviorSmokeAssertSame("1 month ago", formatRelativeAgeLabel(time() - 2592000), "Relative age labels should spell out singular months.");
behaviorSmokeAssertSame("3 months ago", formatRelativeAgeLabel(time() - (3 * 2592000)), "Relative age labels should spell out plural months.");
behaviorSmokeAssertSame("1 year ago", formatRelativeAgeLabel(time() - 31536000), "Relative age labels should spell out singular years.");
behaviorSmokeAssertSame("2 years ago", formatRelativeAgeLabel(time() - (2 * 31536000)), "Relative age labels should spell out plural years.");

$quarantineRoot = $stateRoot . "/quarantine";
$quarantineDestination = $quarantineRoot . "/20260330-120000/mnt/user/appdata/sample";
$entryOneQuarantinedAt = date("c", time() - 7200);
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($quarantineDestination), "Quarantine destination should be created.");
registerAppdataCleanupPlusQuarantineRecord(array(
  "id" => "entry-one",
  "name" => "sample",
  "sourcePath" => "/mnt/user/appdata/sample",
  "destination" => $quarantineDestination,
  "quarantineRoot" => $quarantineRoot,
  "quarantinedAt" => $entryOneQuarantinedAt,
  "sourceSummary" => "sample",
  "targetSummary" => "/config"
));
$activeEntries = getActiveAppdataCleanupPlusQuarantineEntries(false);
behaviorSmokeAssertSame(1, count($activeEntries), "Quarantine registry should return the active entry.");
behaviorSmokeAssertSame("entry-one", $activeEntries[0]["id"], "Quarantine entry id should round-trip.");
$quarantineSummary = buildQuarantineSummary($activeEntries);
behaviorSmokeAssertSame(1, $quarantineSummary["count"], "Quarantine summary should count active entries.");
$quarantineSummaryOnlyRoot = $stateRoot . "/quarantine-summary-only";
$quarantineSummaryOnlyDestination = $quarantineSummaryOnlyRoot . "/20260330-120010/mnt/user/appdata/summary-only";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($quarantineSummaryOnlyDestination), "Summary-only quarantine destination should be created.");
registerAppdataCleanupPlusQuarantineRecord(array(
  "id" => "entry-summary-only",
  "name" => "summary-only",
  "sourcePath" => "/mnt/user/appdata/summary-only",
  "destination" => $quarantineSummaryOnlyDestination,
  "quarantineRoot" => $quarantineSummaryOnlyRoot,
  "quarantinedAt" => date("c", time() - 3600),
  "sourceSummary" => "summary-only",
  "targetSummary" => "/config",
  "sizeBytes" => null
));
$summaryOnlyPayload = buildQuarantineManagerPayload(false);
$dashboardQuarantineSummary = buildDashboardQuarantineSummaryPayload();
$summaryOnlyRegistry = getAppdataCleanupPlusQuarantineRegistry();
behaviorSmokeAssertSame(2, (int)$summaryOnlyPayload["summary"]["count"], "Summary-only quarantine payload should count tracked entries without loading full entries.");
behaviorSmokeAssertSame(0, (int)$summaryOnlyPayload["summary"]["sizeBytes"], "Summary-only quarantine payload should not force uncached size scans.");
behaviorSmokeAssertSame(null, $summaryOnlyRegistry["entry-summary-only"]["sizeBytes"], "Summary-only quarantine payload should leave uncached quarantine sizes untouched.");
behaviorSmokeAssertSame((int)$summaryOnlyPayload["summary"]["count"], (int)$dashboardQuarantineSummary["count"], "Deferred dashboard quarantine summaries should match the summary-only manager count.");
removeAppdataCleanupPlusQuarantineRecord("entry-summary-only");
$scheduleSetResult = updateTrackedQuarantinePurgeSchedule($activeEntries, "set", 0, "2030-01-01T12:00:00+00:00");
behaviorSmokeAssertSame("scheduled", $scheduleSetResult["results"][0]["status"], "Purge scheduling should mark selected quarantine entries as scheduled.");
behaviorSmokeAssertSame("2030-01-01T12:00:00+00:00", $scheduleSetResult["results"][0]["purgeAt"], "Exact purge scheduling should preserve the selected purge timestamp.");
behaviorSmokeAssertSame("Purge timer expires at " . formatDateTimeLabel(strtotime($scheduleSetResult["results"][0]["purgeAt"])) . ".", $scheduleSetResult["results"][0]["message"], "The selected time is the timer expiry, not a guaranteed deletion time.");
behaviorSmokeAssertSame("Timer expires in under one minute", formatAppdataCleanupPlusFutureIntervalLabel(59), "A short countdown must describe the timer.");
behaviorSmokeAssertSame("Timer expires in 1 hour", formatAppdataCleanupPlusFutureIntervalLabel(3600), "The countdown should keep singular units.");
$dueTimer = buildAppdataCleanupPlusScheduledPurgeMeta(date("c", time() - 60));
behaviorSmokeAssertTrue($dueTimer["purgeDue"] && $dueTimer["purgeBadgeLabel"] === "Due for daily purge", "An expired timer is eligible for the daily job.");
$scheduledEntries = getActiveAppdataCleanupPlusQuarantineEntries(false);
$scheduledPrimaryEntry = behaviorSmokeFindEntryById($scheduledEntries, "entry-one");
behaviorSmokeAssertTrue(is_array($scheduledPrimaryEntry), "Scheduled purge entry should still be present in the manager payload.");
behaviorSmokeAssertSame(true, ! empty($scheduledPrimaryEntry["purgeScheduled"]), "Scheduled purge entries should expose their scheduled state in the manager payload.");
behaviorSmokeAssertSame("2030-01-01T12:00:00+00:00", $scheduledPrimaryEntry["purgeAt"], "Scheduled purge entries should expose the exact purge timestamp.");
behaviorSmokeAssertTrue($scheduledPrimaryEntry["purgeBadgeLabel"] !== "", "Scheduled purge entries should expose a purge badge label.");
$scheduleClearResult = updateTrackedQuarantinePurgeSchedule($scheduledEntries, "clear", 0);
behaviorSmokeAssertSame("cleared", $scheduleClearResult["results"][0]["status"], "Clearing a scheduled purge should update the entry status.");
$clearedEntries = getActiveAppdataCleanupPlusQuarantineEntries(false);
$clearedPrimaryEntry = behaviorSmokeFindEntryById($clearedEntries, "entry-one");
behaviorSmokeAssertTrue(is_array($clearedPrimaryEntry), "Cleared purge entry should still be present in the manager payload.");
behaviorSmokeAssertSame(false, ! empty($clearedPrimaryEntry["purgeScheduled"]), "Cleared purge schedules should disappear from the manager payload.");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => false,
  "defaultQuarantinePurgeDays" => 5
)), "Default purge settings should save before syncing tracked quarantine entries.");
$defaultSyncResult = syncTrackedQuarantineEntriesToDefaultPurgeSchedule(getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(0, (int)$defaultSyncResult["updatedCount"], "A cleared per-entry timer must stay disabled when the default changes.");
behaviorSmokeAssertSame("", getAppdataCleanupPlusQuarantineRegistry()["entry-one"]["purgeAt"], "Clearing the timer must persist across settings changes and reload.");
mutateAppdataCleanupPlusQuarantineRegistry(function($registry) {
  $registry["entry-one"]["purgeScheduleSource"] = "default";
  return $registry;
});
$defaultSyncResult = syncTrackedQuarantineEntriesToDefaultPurgeSchedule(getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(1, (int)$defaultSyncResult["updatedCount"], "Changing the default purge timer should update existing tracked quarantine entries.");
$defaultSyncedEntries = getActiveAppdataCleanupPlusQuarantineEntries(false);
$expectedDefaultSyncedPurgeAt = buildAppdataCleanupPlusDefaultPurgeAtForTimestamp(getAppdataCleanupPlusSafetySettings(), strtotime($entryOneQuarantinedAt));
$defaultSyncedPrimaryEntry = behaviorSmokeFindEntryById($defaultSyncedEntries, "entry-one");
behaviorSmokeAssertTrue(is_array($defaultSyncedPrimaryEntry), "Default-synced quarantine entry should still be present.");
behaviorSmokeAssertTrue(! empty($defaultSyncedPrimaryEntry["purgeScheduled"]), "Existing tracked quarantine entries should show a scheduled purge after default-timer sync.");
behaviorSmokeAssertSame($expectedDefaultSyncedPurgeAt, $defaultSyncedPrimaryEntry["purgeAt"], "Default-timer sync should be based on each entry's quarantine time.");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => false,
  "defaultQuarantinePurgeDays" => 0
)), "Default purge settings should save before clearing tracked quarantine entries.");
$defaultSyncClearResult = syncTrackedQuarantineEntriesToDefaultPurgeSchedule(getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(1, (int)$defaultSyncClearResult["updatedCount"], "Clearing the default purge timer should also clear existing tracked quarantine entries.");
$defaultClearedEntries = getActiveAppdataCleanupPlusQuarantineEntries(false);
$defaultClearedPrimaryEntry = behaviorSmokeFindEntryById($defaultClearedEntries, "entry-one");
behaviorSmokeAssertTrue(is_array($defaultClearedPrimaryEntry), "Default-cleared quarantine entry should still be present.");
behaviorSmokeAssertSame(false, ! empty($defaultClearedPrimaryEntry["purgeScheduled"]), "Tracked quarantine entries should clear their purge schedule when the default is cleared.");
$manualOverridePurgeAt = date("c", time() + (9 * 86400));
$manualOverrideResult = updateTrackedQuarantinePurgeSchedule($defaultClearedEntries, "set", 0, $manualOverridePurgeAt);
behaviorSmokeAssertSame("scheduled", $manualOverrideResult["results"][0]["status"], "Manual exact-time scheduling should still work after default-timer sync.");
behaviorSmokeAssertSame($manualOverridePurgeAt, $manualOverrideResult["results"][0]["purgeAt"], "Manual exact-time scheduling should preserve the selected purge time.");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => false,
  "defaultQuarantinePurgeDays" => 7
)), "Default purge settings should save before verifying manual override preservation.");
$manualPreservationResult = syncTrackedQuarantineEntriesToDefaultPurgeSchedule(getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(0, (int)$manualPreservationResult["updatedCount"], "Changing the default purge timer should not overwrite manual per-entry purge overrides.");
$manualPreservedEntries = getActiveAppdataCleanupPlusQuarantineEntries(false);
$manualPreservedPrimaryEntry = behaviorSmokeFindEntryById($manualPreservedEntries, "entry-one");
behaviorSmokeAssertTrue(is_array($manualPreservedPrimaryEntry), "Manual-preserved quarantine entry should still be present.");
behaviorSmokeAssertSame($manualOverridePurgeAt, $manualPreservedPrimaryEntry["purgeAt"], "Manual per-entry purge overrides should remain unchanged when the global default changes.");
$manualClearResult = updateTrackedQuarantinePurgeSchedule($manualPreservedEntries, "clear", 0);
behaviorSmokeAssertSame("cleared", $manualClearResult["results"][0]["status"], "Clearing a manual purge override should still work.");
setAppdataCleanupPlusQuarantineRegistry(array());
$legacyManualDestination = $stateRoot . "/quarantine/legacy-manual";
$legacyManualQuarantinedAt = date("c", time() - 1800);
$legacyManualPurgeAt = date("c", time() + (11 * 86400));
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($legacyManualDestination), "Legacy manual quarantine destination should be created.");
behaviorSmokeAssertTrue(setAppdataCleanupPlusQuarantineRegistry(array(
  "legacy-manual" => array(
    "id" => "legacy-manual",
    "name" => "legacy-manual",
    "sourcePath" => "/mnt/user/appdata/legacy-manual",
    "destination" => $legacyManualDestination,
    "quarantineRoot" => $quarantineRoot,
    "quarantinedAt" => $legacyManualQuarantinedAt,
    "purgeAt" => $legacyManualPurgeAt,
    "sourceSummary" => "legacy-manual",
    "targetSummary" => "/config"
  )
)), "Legacy manual quarantine entry should be written without source metadata.");
$legacyPreviousSettings = array(
  "enablePermanentDelete" => false,
  "defaultQuarantinePurgeDays" => 5,
  "quarantineRoot" => getDefaultAppdataCleanupPlusQuarantineRoot()
);
$legacyNextSettings = array(
  "enablePermanentDelete" => false,
  "defaultQuarantinePurgeDays" => 8,
  "quarantineRoot" => getDefaultAppdataCleanupPlusQuarantineRoot()
);
$legacySyncResult = syncTrackedQuarantineEntriesToDefaultPurgeSchedule($legacyNextSettings, $legacyPreviousSettings);
behaviorSmokeAssertSame(0, (int)$legacySyncResult["updatedCount"], "Legacy scheduled entries that do not match the previous default should be preserved as manual overrides.");
$legacyEntries = getActiveAppdataCleanupPlusQuarantineEntries(false);
behaviorSmokeAssertSame($legacyManualPurgeAt, $legacyEntries[0]["purgeAt"], "Legacy manual overrides should keep their exact scheduled purge time when the default changes.");
setAppdataCleanupPlusQuarantineRegistry(array());

$restoreCollisionSource = $appdataShareRoot . "/restore-collision";
$restoreCollisionQuarantineRoot = $stateRoot . "/restore-collision-quarantine";
$restoreCollisionDestination = $restoreCollisionQuarantineRoot . "/20260331-120500/" . ltrim($restoreCollisionSource, "/");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($restoreCollisionSource), "Restore collision source fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($restoreCollisionDestination), "Restore collision quarantine fixture should be created.");
$restoreCollisionEntry = array(
  "id" => "restore-collision",
  "name" => "restore-collision",
  "sourcePath" => $restoreCollisionSource,
  "destination" => $restoreCollisionDestination,
  "quarantineRoot" => $restoreCollisionQuarantineRoot,
  "quarantinedAt" => "2026-03-30T12:05:00+00:00",
  "sourceSummary" => "restore-collision",
  "targetSummary" => "/config"
);
behaviorSmokeAssertTrue(registerAppdataCleanupPlusQuarantineRecord($restoreCollisionEntry), "The conflict fixture must be tracked before restore.");
$restoreConflictPreview = inspectTrackedQuarantineRestoreConflicts(array($restoreCollisionEntry));
behaviorSmokeAssertSame(1, $restoreConflictPreview["summary"]["conflicts"], "Restore preview should report restore path collisions.");
behaviorSmokeAssertContains("-restored", $restoreConflictPreview["conflicts"][0]["suggestedPath"], "Restore preview should suggest a suffix restore path.");
$restoreConflictResult = restoreTrackedQuarantineEntry($restoreCollisionEntry);
behaviorSmokeAssertSame("conflict", $restoreConflictResult["status"], "Default restore mode should stop on an existing original path.");
$restoreSkippedResult = restoreTrackedQuarantineEntry($restoreCollisionEntry, array(
  "conflictMode" => "skip"
));
behaviorSmokeAssertSame("skipped", $restoreSkippedResult["status"], "Skip restore mode should leave conflicting entries in quarantine.");
behaviorSmokeAssertTrue(is_dir($restoreCollisionDestination), "Skipped restore conflicts should leave the quarantine folder in place.");
$restoreSuffixResult = restoreTrackedQuarantineEntry($restoreCollisionEntry, array(
  "conflictMode" => "suffix"
));
behaviorSmokeAssertSame("restored", $restoreSuffixResult["status"], "Suffix restore mode should restore conflicting entries beside the existing folder: " . ($restoreSuffixResult["message"] ?? ""));
behaviorSmokeAssertContains("-restored", $restoreSuffixResult["destination"], "Suffix restore mode should report the generated restore path.");
behaviorSmokeAssertTrue(is_dir($restoreCollisionSource), "Suffix restore mode should leave the original conflicting folder untouched.");
behaviorSmokeAssertTrue(is_dir($restoreSuffixResult["destination"]), "Suffix restore mode should create the generated restore destination.");
behaviorSmokeAssertTrue(! is_dir($restoreCollisionDestination), "Suffix restore mode should move the quarantined folder out of quarantine.");

$restoreCustomSource = $appdataShareRoot . "/restore-custom";
$restoreCustomQuarantineRoot = $stateRoot . "/restore-custom-quarantine";
$restoreCustomDestination = $restoreCustomQuarantineRoot . "/20260331-120600/" . ltrim($restoreCustomSource, "/");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($restoreCustomSource), "Restore custom source fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($restoreCustomDestination), "Restore custom quarantine fixture should be created.");
$restoreCustomEntry = array(
  "id" => "restore-custom",
  "name" => "restore-custom",
  "sourcePath" => $restoreCustomSource,
  "destination" => $restoreCustomDestination,
  "quarantineRoot" => $restoreCustomQuarantineRoot,
  "quarantinedAt" => "2026-03-30T12:06:00+00:00",
  "sourceSummary" => "restore-custom",
  "targetSummary" => "/config"
);
behaviorSmokeAssertTrue(registerAppdataCleanupPlusQuarantineRecord($restoreCustomEntry), "The custom restore fixture must be tracked.");
$restoreCustomPreview = inspectTrackedQuarantineRestoreConflicts(array($restoreCustomEntry));
behaviorSmokeAssertSame("restore-custom-restored", $restoreCustomPreview["conflicts"][0]["suggestedName"], "Restore preview should expose the editable suggested restore name.");
$restoreCustomResult = restoreTrackedQuarantineEntry($restoreCustomEntry, array(
  "conflictMode" => "custom",
  "customRestoreNames" => array(
    "restore-custom" => "restore-custom-reviewed"
  )
));
behaviorSmokeAssertSame("restored", $restoreCustomResult["status"], "Custom restore mode should restore to the edited destination name.");
behaviorSmokeAssertSame($appdataShareRoot . "/restore-custom-reviewed", $restoreCustomResult["destination"], "Custom restore mode should use the edited restore name inside the original parent.");
behaviorSmokeAssertTrue(is_dir($restoreCustomSource), "Custom restore mode should leave the original conflicting folder untouched.");
behaviorSmokeAssertTrue(is_dir($restoreCustomResult["destination"]), "Custom restore mode should create the edited restore destination.");
behaviorSmokeAssertTrue(! is_dir($restoreCustomDestination), "Custom restore mode should move the quarantined folder out of quarantine.");

$restoreCustomInvalidSource = $appdataShareRoot . "/restore-custom-invalid";
$restoreCustomInvalidQuarantineRoot = $stateRoot . "/restore-custom-invalid-quarantine";
$restoreCustomInvalidDestination = $restoreCustomInvalidQuarantineRoot . "/20260331-120700/" . ltrim($restoreCustomInvalidSource, "/");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($restoreCustomInvalidSource), "Restore custom invalid source fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($restoreCustomInvalidDestination), "Restore custom invalid quarantine fixture should be created.");
$restoreCustomInvalidEntry = array(
  "id" => "restore-custom-invalid",
  "name" => "restore-custom-invalid",
  "sourcePath" => $restoreCustomInvalidSource,
  "destination" => $restoreCustomInvalidDestination,
  "quarantineRoot" => $restoreCustomInvalidQuarantineRoot,
  "quarantinedAt" => "2026-03-30T12:07:00+00:00",
  "sourceSummary" => "restore-custom-invalid",
  "targetSummary" => "/config"
);
behaviorSmokeAssertTrue(registerAppdataCleanupPlusQuarantineRecord($restoreCustomInvalidEntry), "The invalid-name fixture must be tracked.");
$restoreCustomInvalidResult = restoreTrackedQuarantineEntry($restoreCustomInvalidEntry, array(
  "conflictMode" => "custom",
  "customRestoreNames" => array(
    "restore-custom-invalid" => "bad/name"
  )
));
behaviorSmokeAssertSame("error", $restoreCustomInvalidResult["status"], "Custom restore mode should reject invalid edited restore names.");
behaviorSmokeAssertTrue(is_dir($restoreCustomInvalidDestination), "Invalid custom restore names should leave the quarantine folder in place.");
removeAppdataCleanupPlusQuarantineRecord("restore-custom-invalid");

appendAppdataCleanupPlusAuditEntry(array(
  "timestamp" => "2026-03-30T12:00:00+00:00",
  "operation" => "quarantine",
  "requestedCount" => 1,
  "summary" => array(
    "quarantined" => 1
  ),
  "results" => array(
    array(
      "status" => "quarantined",
      "path" => "/mnt/user/appdata/sample"
    )
  )
));
appendAppdataCleanupPlusAuditEntry(array(
  "timestamp" => "2026-03-30T12:05:00+00:00",
  "operation" => "restore",
  "requestedCount" => 1,
  "summary" => array(
    "restored" => 1
  ),
  "results" => array(
    array(
      "status" => "restored",
      "sourcePath" => "/mnt/user/appdata/sample"
    )
  )
));
$auditRows = buildAuditHistoryRows();
$auditPreviewPayload = buildAuditHistoryPayload(1);
behaviorSmokeAssertSame(2, count($auditRows), "Audit history rows should include both entries.");
behaviorSmokeAssertSame("restore", $auditRows[0]["operation"], "Audit history should be newest-first.");
behaviorSmokeAssertSame("quarantine", $auditRows[1]["operation"], "Audit history should preserve older entries.");
behaviorSmokeAssertTrue($auditRows[0]["message"] !== "", "Audit rows should include a summary message.");
behaviorSmokeAssertSame(1, count($auditPreviewPayload["auditHistory"]), "Deferred audit history payloads should honor the requested background limit.");
behaviorSmokeAssertSame(true, ! empty($auditPreviewPayload["hasMore"]), "Deferred audit history payloads should report when more history is available.");

$parentCandidateMap = array(
  "parent" => appdataCleanupPlusCreateCandidateVolume("/mnt/user/appdata/parent"),
  "child" => appdataCleanupPlusCreateCandidateVolume("/mnt/user/appdata/parent/child"),
  "sibling" => appdataCleanupPlusCreateCandidateVolume("/mnt/user/appdata/sibling")
);
$filteredParentCandidateMap = removeParentCandidates($parentCandidateMap);
behaviorSmokeAssertSame(false, isset($filteredParentCandidateMap["parent"]), "Parent candidate pruning should drop less-specific parent paths.");
behaviorSmokeAssertSame(true, isset($filteredParentCandidateMap["child"]), "Parent candidate pruning should keep child paths.");
behaviorSmokeAssertSame(true, isset($filteredParentCandidateMap["sibling"]), "Parent candidate pruning should keep unrelated sibling paths.");

behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory(dirname($syslogFixture)), "Syslog fixture directory should be created.");
file_put_contents(
  $syslogFixture,
  "May  4 10:00:00 PrivateTower php-fpm[123]: server reached max children setting while scanning /mnt/user/SecretShare/private-app token=0123456789abcdef0123456789abcdef from admin@example.com at 192.168.1.22\n" .
  "May  4 10:00:01 PrivateTower nginx: 504 gateway timeout for /Settings/AppdataCleanupPlus?csrf_token=abcdefabcdefabcdefabcdefabcdefabcdef\n" .
  "May  4 10:00:02 PrivateTower flash_backup: adding task: /var/local/emhttp/plugins/unrelated/update\n" .
  "May  4 10:00:03 PrivateTower emhttpd: shcmd (123): zpool import oldpool\n" .
  "May  4 10:00:04 PrivateTower emhttpd: plugin appdata.cleanup.plus update_version complete\n"
);
appendAppdataCleanupPlusAuditEntry(array(
  "timestamp" => date("c"),
  "operation" => "restore",
  "requestedCount" => 1,
  "requestedIds" => array("sensitive-audit-id"),
  "summary" => array("restored" => 1),
  "results" => array(
    array(
      "id" => "sensitive-audit-id",
      "name" => "SensitiveAppName",
      "sourcePath" => "/mnt/user/appdata/SensitiveAppName",
      "destination" => "/mnt/user/appdata/SensitiveAppName",
      "status" => "restored",
      "message" => "Restored SensitiveAppName to /mnt/user/appdata/SensitiveAppName.",
      "row" => array(
        "name" => "SensitiveAppName",
        "displayPath" => "/mnt/user/appdata/SensitiveAppName"
      )
    )
  )
));
$diagnosticsRegistryBefore = getAppdataCleanupPlusQuarantineRegistry();
$diagnosticsIgnoredBefore = getIgnoredAppdataCleanupPlusCandidates();
$diagnosticsRegistryFixture = $diagnosticsRegistryBefore;
$diagnosticsRegistryFixture[] = array(
  "id" => "diagnostics-private-quarantine-id",
  "name" => "DiagnosticsPrivateQuarantineApp",
  "sourcePath" => "/mnt/user/DiagnosticsPrivateShare/DiagnosticsPrivateQuarantineApp",
  "destination" => "/mnt/user/DiagnosticsPrivateQuarantine/DiagnosticsPrivateQuarantineApp",
  "quarantineRoot" => "/mnt/user/DiagnosticsPrivateQuarantine",
  "quarantinedAt" => "2026-08-20T12:00:00+00:00",
  "purgeAt" => "2026-08-27T12:00:00+00:00",
  "purgeScheduleSource" => "manual",
  "sourceKind" => "template",
  "sourceSummary" => "DiagnosticsPrivateTemplate",
  "targetSummary" => "/private-target"
);
setAppdataCleanupPlusQuarantineRegistry($diagnosticsRegistryFixture);
setIgnoredAppdataCleanupPlusCandidates(array(
  "/mnt/user/DiagnosticsIgnoredShare/DiagnosticsIgnoredApp" => array(
    "path" => "/mnt/user/DiagnosticsIgnoredShare/DiagnosticsIgnoredApp",
    "ignoredAt" => "2026-08-20T12:30:00+00:00",
    "name" => "DiagnosticsIgnoredApp",
    "sourceSummary" => "DiagnosticsIgnoredTemplate",
    "targetSummary" => "/private-target"
  )
));
file_put_contents($syslogFixture, "\nAppdata Cleanup Plus: rename(/mnt/user/appdata/My Private App,/mnt/user/appdata/.quarantine/My Private App): Permission denied\nAppdata Cleanup Plus: cannot open '/mnt/user/appdata/Private, Financial Records': Permission denied\n", FILE_APPEND);
$historicalZfs = array(
  array("message" => "Earlier reference to PrivatePool/RetiredApp/Child@saved", "results" => array()),
  array("results" => array(array("datasetName" => "PrivatePool/RetiredApp", "datasetMountpoint" => "/mnt/PrivatePool/RetiredApp",
    "status" => "deleted", "recursive" => true, "zfsChildDatasetCount" => 1, "zfsSnapshotCount" => 1,
    "zfsChildDatasets" => array("PrivatePool/RetiredApp/Child"), "zfsSnapshots" => array("PrivatePool/RetiredApp/Child@saved"),
    "zfsImpactSummary" => "PrivatePool/RetiredApp/Child and PrivatePool/RetiredApp/Child@saved",
    "message" => "Destroyed ZFS dataset 'PrivatePool/RetiredApp'.")))
);
$historicalBefore = json_encode($historicalZfs);
$historicalExport = appdataCleanupPlusDiagnosticsRedactAuditHistory($historicalZfs);
foreach (array("PrivatePool", "RetiredApp", "/Child", "@saved") as $privateFragment) {
  behaviorSmokeAssertNotContains($privateFragment, json_encode($historicalExport), "Historical ZFS identifiers must be redacted without current scan rows.");
}
behaviorSmokeAssertSame($historicalBefore, json_encode($historicalZfs), "Export must not mutate audit history.");
behaviorSmokeAssertSame("deleted", $historicalExport[1]["results"][0]["status"], "ZFS redaction must retain operation status.");
behaviorSmokeAssertSame(1, $historicalExport[1]["results"][0]["zfsSnapshotCount"], "ZFS redaction must retain snapshot counts.");
$aliasCollision = appdataCleanupPlusDiagnosticsRedactAuditHistory(array(array("results" => array(array("name" => "audit", "datasetName" => "pool/audit", "message" => "Destroyed ZFS dataset 'pool/audit'.")))));
behaviorSmokeAssertContains($aliasCollision[0]["results"][0]["datasetName"], $aliasCollision[0]["results"][0]["message"], "Application names must not corrupt generated audit dataset aliases.");
behaviorSmokeAssertContains($historicalExport[1]["results"][0]["zfsSnapshots"][0], $historicalExport[0]["message"], "Earlier messages must use aliases collected from later results.");
$auditFileBefore = file_get_contents(appdataCleanupPlusAuditLogFile());
appendAppdataCleanupPlusAuditEntry($historicalZfs[1]);
$auditFileWithFixture = file_get_contents(appdataCleanupPlusAuditLogFile());
$diagnosticsBundle = buildAppdataCleanupPlusDiagnosticsBundle();
behaviorSmokeAssertNotContains("PrivatePool", json_encode($diagnosticsBundle), "The complete server bundle must redact historical ZFS fields and messages.");
behaviorSmokeAssertSame($auditFileWithFixture, file_get_contents(appdataCleanupPlusAuditLogFile()), "Diagnostics must leave persisted audit identifiers intact.");
file_put_contents(appdataCleanupPlusAuditLogFile(), $auditFileBefore);
foreach (array("Private App", "Financial Records") as $privateFragment) {
  behaviorSmokeAssertNotContains($privateFragment, json_encode($diagnosticsBundle), "The complete server bundle must remove private path fragments containing spaces and punctuation.");
}
$diagnosticsJson = appdataCleanupPlusJsonEncode($diagnosticsBundle);
setAppdataCleanupPlusQuarantineRegistry($diagnosticsRegistryBefore);
setIgnoredAppdataCleanupPlusCandidates($diagnosticsIgnoredBefore);
behaviorSmokeAssertContains("max children", $diagnosticsJson, "Diagnostics bundle should include matching php-fpm log context.");
behaviorSmokeAssertContains("gateway timeout", $diagnosticsJson, "Diagnostics bundle should include matching nginx timeout context.");
behaviorSmokeAssertContains("update_version", $diagnosticsJson, "Diagnostics bundle should include relevant emhttpd plugin context.");
behaviorSmokeAssertNotContains("PrivateTower", $diagnosticsJson, "Diagnostics bundle should redact syslog hostnames.");
behaviorSmokeAssertNotContains("SecretShare", $diagnosticsJson, "Diagnostics bundle should redact share names from paths.");
behaviorSmokeAssertNotContains("private-app", $diagnosticsJson, "Diagnostics bundle should redact app-specific path segments.");
behaviorSmokeAssertNotContains("admin@example.com", $diagnosticsJson, "Diagnostics bundle should redact email addresses.");
behaviorSmokeAssertNotContains("192.168.1.22", $diagnosticsJson, "Diagnostics bundle should redact IP addresses.");
behaviorSmokeAssertNotContains("0123456789abcdef0123456789abcdef", $diagnosticsJson, "Diagnostics bundle should redact token-like hex strings.");
behaviorSmokeAssertNotContains("flash_backup", $diagnosticsJson, "Diagnostics bundle should not include unrelated emhttp path noise.");
behaviorSmokeAssertNotContains("zpool import", $diagnosticsJson, "Diagnostics bundle should not include unrelated emhttpd startup noise.");
behaviorSmokeAssertNotContains("SensitiveAppName", $diagnosticsJson, "Diagnostics bundle should redact nested audit app names.");
behaviorSmokeAssertNotContains("\"row\"", $diagnosticsJson, "Diagnostics bundle should omit nested audit row payloads.");
behaviorSmokeAssertSame(5, isset($diagnosticsBundle["schemaVersion"]) ? (int)$diagnosticsBundle["schemaVersion"] : 0, "Diagnostics bundle should declare the structured troubleshooting schema version.");
behaviorSmokeAssertTrue(isset($diagnosticsBundle["collection"]["sections"]["quarantineRegistry"]["status"]), "Every state collector should declare completeness.");
$failedMetadata = array();
$failedData = appdataCleanupPlusDiagnosticsCollect(function() { throw new RuntimeException("private-name password=secret /mnt/user/Private/path"); }, $failedMetadata);
behaviorSmokeAssertSame(array(), $failedData, "A failed collector should not discard other sections.");
behaviorSmokeAssertSame("failed", $failedMetadata["status"], "Failed collectors must be explicit.");
behaviorSmokeAssertNotContains("private-name", json_encode($failedMetadata), "Collector errors must omit exception messages.");
$partialMetadata = array();
appdataCleanupPlusDiagnosticsCollect(function() { return array("status"=>"partial", "includedCount"=>50,"omittedCount"=>10); }, $partialMetadata);
behaviorSmokeAssertSame(10, $partialMetadata["omittedCount"], "Known omitted counts should be preserved.");
behaviorSmokeAssertSame("unavailable", appdataCleanupPlusDiagnosticsCurrentSnapshot("")["status"], "An absent current scan is explicitly unavailable.");
$diagnosticSnapshot = writeAppdataCleanupPlusSnapshot(array("example"=>array("path"=>"/synthetic/private")));
behaviorSmokeAssertSame("valid", appdataCleanupPlusDiagnosticsCurrentSnapshot($diagnosticSnapshot["token"])["status"], "Current snapshot inspection should recognize a valid scan.");
$diagnosticSnapshot["expiresAt"] = date("c", time()-60);
$diagnosticSnapshotFile = appdataCleanupPlusSnapshotFile($diagnosticSnapshot["token"]);
writeAppdataCleanupPlusJsonFile($diagnosticSnapshotFile, $diagnosticSnapshot);
$snapshotHash = hash_file("sha256", $diagnosticSnapshotFile);
$expiredDiagnostic = appdataCleanupPlusDiagnosticsCurrentSnapshot($diagnosticSnapshot["token"]);
behaviorSmokeAssertSame("expired", $expiredDiagnostic["status"], "Expired snapshots should be reported.");
behaviorSmokeAssertTrue(is_file($diagnosticSnapshotFile), "Diagnostics must not prune expired snapshots.");
behaviorSmokeAssertSame($snapshotHash, hash_file("sha256", $diagnosticSnapshotFile), "Snapshot inspection must not mutate state.");
behaviorSmokeAssertNotContains($diagnosticSnapshot["token"], json_encode($expiredDiagnostic), "Snapshot tokens must never enter diagnostics.");
behaviorSmokeAssertNotContains("private", json_encode($expiredDiagnostic), "Snapshot candidates must not enter freshness metadata.");
behaviorSmokeAssertSame(3, isset($diagnosticsBundle["redaction"]["version"]) ? (int)$diagnosticsBundle["redaction"]["version"] : 0, "Diagnostics bundle should declare the redaction version.");
behaviorSmokeAssertTrue(isset($diagnosticsBundle["troubleshooting"]["overview"]["status"]), "Diagnostics bundle should include an overall troubleshooting status.");
behaviorSmokeAssertTrue(count(isset($diagnosticsBundle["troubleshooting"]["checks"]) ? $diagnosticsBundle["troubleshooting"]["checks"] : array()) >= 6, "Diagnostics bundle should include actionable health checks.");
behaviorSmokeAssertSame("valid", isset($diagnosticsBundle["troubleshooting"]["stateFiles"][0]["validation"]) ? $diagnosticsBundle["troubleshooting"]["stateFiles"][0]["validation"] : "", "Diagnostics bundle should validate readable JSON state files.");
behaviorSmokeAssertTrue(isset($diagnosticsBundle["troubleshooting"]["php"]["memoryLimit"]), "Diagnostics bundle should include PHP runtime limits.");
behaviorSmokeAssertSame(100, isset($diagnosticsBundle["collector"]["logMatchLimitPerSource"]) ? (int)$diagnosticsBundle["collector"]["logMatchLimitPerSource"] : 0, "Diagnostics bundle should publish bounded log collection limits.");
behaviorSmokeAssertTrue(isset($diagnosticsBundle["collector"]["includedLogLineCount"]), "Diagnostics bundle should publish the number of included support-log lines.");
behaviorSmokeAssertSame(2097152, isset($diagnosticsBundle["collector"]["logScanByteLimitPerSource"]) ? (int)$diagnosticsBundle["collector"]["logScanByteLimitPerSource"] : 0, "Diagnostics bundle should publish its per-source byte limit.");
behaviorSmokeAssertSame(0, count(array_filter($diagnosticsBundle["logs"], function($log) {
  return isset($log["matchedLineCount"]) && (int)$log["matchedLineCount"] > 100;
})), "Diagnostics bundle should keep every log excerpt within the per-source cap.");
behaviorSmokeAssertTrue(isset($diagnosticsBundle["logs"][0]["scannedLineCount"]), "Diagnostics log metadata should report the number of scanned lines.");
behaviorSmokeAssertTrue(isset($diagnosticsBundle["troubleshooting"]["latestScan"]["available"]), "Diagnostics bundle should summarize persisted scan timing availability.");
behaviorSmokeAssertNotContains("diagnostics-private-quarantine-id", $diagnosticsJson, "Diagnostics bundle should alias quarantine record identifiers.");
behaviorSmokeAssertNotContains("DiagnosticsPrivateQuarantineApp", $diagnosticsJson, "Diagnostics bundle should omit quarantine app names.");
behaviorSmokeAssertNotContains("DiagnosticsPrivateTemplate", $diagnosticsJson, "Diagnostics bundle should omit quarantine template summaries.");
behaviorSmokeAssertNotContains("DiagnosticsIgnoredShare", $diagnosticsJson, "Diagnostics bundle should sanitize ignored-path object keys and values.");
behaviorSmokeAssertNotContains("DiagnosticsIgnoredApp", $diagnosticsJson, "Diagnostics bundle should omit ignored app names.");
behaviorSmokeAssertNotContains("DiagnosticsIgnoredTemplate", $diagnosticsJson, "Diagnostics bundle should omit ignored template summaries.");
behaviorSmokeAssertContains("<quarantine-", $diagnosticsJson, "Diagnostics bundle should preserve quarantine troubleshooting records with export aliases.");
behaviorSmokeAssertContains("<ignored-1>", $diagnosticsJson, "Diagnostics bundle should preserve ignored-record troubleshooting data with export aliases.");

$diagnosticsPrivacyProbe = appdataCleanupPlusJsonEncode(appdataCleanupPlusDiagnosticsRedactValue(array(
  "/mnt/user/DiagnosticsProbeShare/DiagnosticsProbeApp" => array(
    "authorization" => "Bearer eyJhbGciOiJIUzI1NiJ9.abcde12345.signature12345",
    "password" => "diagnostics-plain-password",
    "ipv6" => "2001:db8::1234",
    "url" => "https://[2001:db8::1234]:8443/private?q=1",
    "hostname" => "diagnostics-private-nas.local",
    "path" => "/mnt/user/DiagnosticsProbeShare/DiagnosticsProbeApp",
    "target" => "/data/DiagnosticsPrivateTarget/customer-a"
  )
)));
foreach (array(
  'creating: /boot/config/plugins/sample/package.txz https://private.example/PrivateRepo/archive.txz?key=secret',
  'creating: /boot/config/plugins/<path>/<path>://private.example/PrivateRepo/archive.txz',
  'request wss://user:secret@[2001:db8::1234]:8443/PrivateRepo'
) as $urlMessage) {
  $urlScrub = json_encode(appdataCleanupPlusDiagnosticsRedactValue(array("logs"=>array(array("lines"=>array($urlMessage))))));
  foreach (array('private.example', 'PrivateRepo', 'secret', '2001:db8') as $fragment) behaviorSmokeAssertNotContains($fragment, $urlScrub, "Installer URLs and previously scrubbed scheme fragments must not survive.");
}
behaviorSmokeAssertNotContains("DiagnosticsProbeShare", $diagnosticsPrivacyProbe, "Diagnostics redaction should sanitize associative path keys.");
behaviorSmokeAssertNotContains("DiagnosticsProbeApp", $diagnosticsPrivacyProbe, "Diagnostics redaction should sanitize path values.");
behaviorSmokeAssertNotContains("eyJhbGciOiJIUzI1NiJ9", $diagnosticsPrivacyProbe, "Diagnostics redaction should remove bearer and JWT values.");
behaviorSmokeAssertNotContains("diagnostics-plain-password", $diagnosticsPrivacyProbe, "Diagnostics redaction should remove credential fields.");
behaviorSmokeAssertNotContains("2001:db8::1234", $diagnosticsPrivacyProbe, "Diagnostics redaction should remove IPv6 addresses.");
behaviorSmokeAssertNotContains("diagnostics-private-nas.local", $diagnosticsPrivacyProbe, "Diagnostics redaction should remove hostnames.");
behaviorSmokeAssertNotContains("DiagnosticsPrivateTarget", $diagnosticsPrivacyProbe, "Diagnostics redaction should sanitize target paths.");

$largeDiagnosticsLog = $stateRoot . "/large-diagnostics.log";
$largeDiagnosticsHandle = fopen($largeDiagnosticsLog, "wb");
behaviorSmokeAssertTrue(is_resource($largeDiagnosticsHandle), "Large diagnostics log fixture should open for writing.");
for ( $largeLogIndex = 0; $largeLogIndex < 100000; $largeLogIndex++ ) {
  fwrite($largeDiagnosticsHandle, "noise-line-" . $largeLogIndex . " " . str_repeat("x", 48) . "\n");
}
fwrite($largeDiagnosticsHandle, "nginx gateway timeout diagnostics-tail-match\n");
fclose($largeDiagnosticsHandle);
$largeDiagnosticsStartedAt = microtime(true);
$largeDiagnosticsTail = appdataCleanupPlusDiagnosticsReadMatchingLogTail($largeDiagnosticsLog, 100, 5000, 131072);
$largeDiagnosticsElapsed = microtime(true) - $largeDiagnosticsStartedAt;
behaviorSmokeAssertTrue($largeDiagnosticsElapsed < 2.0, "Bounded diagnostics log scanning should complete quickly for large logs.");
behaviorSmokeAssertTrue(isset($largeDiagnosticsTail["scannedByteCount"]) && (int)$largeDiagnosticsTail["scannedByteCount"] <= 131072, "Diagnostics log scanning should honor its byte bound.");
behaviorSmokeAssertSame(true, ! empty($largeDiagnosticsTail["truncated"]), "Diagnostics log scanning should report byte-bounded truncation.");
behaviorSmokeAssertContains("gateway timeout", appdataCleanupPlusJsonEncode($largeDiagnosticsTail["lines"]), "Bounded diagnostics scanning should retain relevant tail matches.");
@unlink($largeDiagnosticsLog);

$diagnosticsInvalidJsonFixture = $stateRoot . "/diagnostics-invalid.json";
file_put_contents($diagnosticsInvalidJsonFixture, "{invalid-json");
$diagnosticsInvalidJsonHealth = appdataCleanupPlusDiagnosticsJsonFileHealth("invalid-fixture", $diagnosticsInvalidJsonFixture, false);
behaviorSmokeAssertSame("invalid", $diagnosticsInvalidJsonHealth["validation"], "Diagnostics state-file health should detect malformed JSON.");
behaviorSmokeAssertSame(false, $diagnosticsInvalidJsonHealth["valid"], "Diagnostics state-file health should mark malformed JSON invalid.");
@unlink($diagnosticsInvalidJsonFixture);

$scheduledPurgeSource = $stateRoot . "/scheduled-purge-source";
$scheduledPurgeQuarantineRoot = $stateRoot . "/scheduled-purge-quarantine";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($scheduledPurgeSource), "Scheduled purge source fixture should be created.");
file_put_contents($scheduledPurgeSource . "/config.json", "{}");
$scheduledPurgeSettings = getAppdataCleanupPlusSafetySettings();
$scheduledPurgeSettings["quarantineRoot"] = $scheduledPurgeQuarantineRoot;
$scheduledPurgeMove = quarantineCandidatePath(array(
  "name" => "scheduled-purge",
  "sourceKind" => "filesystem",
  "sourceLabel" => "Discovery",
  "sourceDisplay" => "Scheduled purge lifecycle test",
  "reason" => "Scheduled purge lifecycle fixture."
), $scheduledPurgeSource, $scheduledPurgeSettings);
behaviorSmokeAssertSame(true, ! empty($scheduledPurgeMove["ok"]), "Scheduled purge lifecycle fixture should move into quarantine.");
behaviorSmokeAssertSame(false, is_dir($scheduledPurgeSource), "Quarantining a scheduled purge fixture should remove its original source path.");
$scheduledPurgeDestination = isset($scheduledPurgeMove["destination"]) ? (string)$scheduledPurgeMove["destination"] : "";
$scheduledPurgeEntry = null;
foreach ( getAppdataCleanupPlusQuarantineRegistry() as $record ) {
  if ( isset($record["sourcePath"]) && $record["sourcePath"] === $scheduledPurgeSource ) {
    $scheduledPurgeEntry = normalizeAppdataCleanupPlusQuarantineRecord($record);
    break;
  }
}
behaviorSmokeAssertTrue(is_array($scheduledPurgeEntry), "Scheduled purge lifecycle fixture should be tracked in the registry.");
updateTrackedQuarantinePurgeSchedule(array($scheduledPurgeEntry), "set", 0, "2000-01-01T00:00:00+00:00");
$scheduledPurgeReadOnlyPayload = buildQuarantineManagerPayload(false);
behaviorSmokeAssertSame(1, (int)$scheduledPurgeReadOnlyPayload["summary"]["count"], "Read-only quarantine summaries should count expired scheduled purge entries without purging them.");
behaviorSmokeAssertTrue(is_dir($scheduledPurgeDestination), "Read-only quarantine summaries should not run scheduled purge side effects.");
$scheduledPurgeReadOnlyManager = buildQuarantineManagerPayload(true);
behaviorSmokeAssertSame(1, (int)$scheduledPurgeReadOnlyManager["summary"]["count"], "Quarantine manager loads should show expired scheduled purge entries without purging them.");
behaviorSmokeAssertTrue(is_dir($scheduledPurgeDestination), "Quarantine manager loads should not run scheduled purge side effects.");
$scheduledPurgeExecution = sweepExpiredAppdataCleanupPlusQuarantineEntries();
behaviorSmokeAssertSame("scheduled-purge", $scheduledPurgeExecution["action"], "Scheduled purge sweeps should report their action label.");
behaviorSmokeAssertTrue(! is_dir($scheduledPurgeDestination), "Explicit expired scheduled purge sweeps should purge due entries.");
behaviorSmokeAssertSame(false, is_dir($scheduledPurgeSource), "Scheduled purge must not restore or recreate the original source folder.");
$scheduledPurgeRegistryAfter = recoverMissingAppdataCleanupPlusQuarantineRecords();
behaviorSmokeAssertSame(false, isset($scheduledPurgeRegistryAfter[$scheduledPurgeEntry["id"]]), "Scheduled purge must remove the registry record without recovering it.");
$latestAuditEntry = getLatestAppdataCleanupPlusAuditEntry();
behaviorSmokeAssertSame("scheduled-purge", isset($latestAuditEntry["operation"]) ? $latestAuditEntry["operation"] : "", "Scheduled purge sweeps should append an audit entry.");
behaviorSmokeAssertSame(1, isset($latestAuditEntry["summary"]["purged"]) ? (int)$latestAuditEntry["summary"]["purged"] : 0, "Scheduled purge sweeps should report purged entries in the audit summary.");
behaviorSmokeAssertSame("/mnt/cache/appdata/.appdata-cleanup-plus-quarantine/entry", appdataCleanupPlusFilesystemDeletePath("/mnt/cache/appdata/.appdata-cleanup-plus-quarantine/entry", true), "Quarantine purges should preserve the exact recorded cache path.");
behaviorSmokeAssertSame("/mnt/user/appdata/example", appdataCleanupPlusFilesystemDeletePath("/mnt/cache/appdata/example"), "Normal permanent delete path compatibility should remain unchanged.");

$scheduledPurgeSymlinkRoot = $stateRoot . "/scheduled-purge-symlink-quarantine";
$scheduledPurgeSymlinkDestination = $scheduledPurgeSymlinkRoot . "/20260330-121500/mnt/user/appdata/scheduled-purge-symlink";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($scheduledPurgeSymlinkDestination . "/letsencrypt/live/npm-1"), "Scheduled purge symlink fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($scheduledPurgeSymlinkDestination . "/letsencrypt/archive/npm-1"), "Scheduled purge symlink target fixture should be created.");
file_put_contents($scheduledPurgeSymlinkDestination . "/letsencrypt/archive/npm-1/cert18.pem", "cert");
if ( function_exists("symlink") && @symlink("../../archive/npm-1/cert18.pem", $scheduledPurgeSymlinkDestination . "/letsencrypt/live/npm-1/cert.pem") ) {
  registerAppdataCleanupPlusQuarantineRecord(array(
    "id" => "scheduled-purge-symlink-entry",
    "name" => "scheduled-purge-symlink",
    "sourcePath" => "/mnt/user/appdata/scheduled-purge-symlink",
    "destination" => $scheduledPurgeSymlinkDestination,
    "quarantineRoot" => $scheduledPurgeSymlinkRoot,
    "quarantinedAt" => "2026-03-30T12:15:00+00:00",
    "purgeAt" => "2000-01-01T00:00:00+00:00",
    "sourceSummary" => "scheduled-purge-symlink",
    "targetSummary" => "/config"
  ));
  writeAppdataCleanupPlusQuarantineEntryMarker(getAppdataCleanupPlusQuarantineRegistry()["scheduled-purge-symlink-entry"]);
  $scheduledPurgeSymlinkExecution = sweepExpiredAppdataCleanupPlusQuarantineEntries();
  behaviorSmokeAssertSame(1, isset($scheduledPurgeSymlinkExecution["summary"]["purged"]) ? (int)$scheduledPurgeSymlinkExecution["summary"]["purged"] : 0, "Scheduled purge should unlink symlink entries inside quarantined folders without following them.");
  behaviorSmokeAssertTrue(! is_dir($scheduledPurgeSymlinkDestination), "Scheduled purge should remove quarantined folders that contain symlink entries.");
}

$scheduledPurgeMountRoot = $stateRoot . "/scheduled-purge-mount-quarantine";
$scheduledPurgeMountDestination = $scheduledPurgeMountRoot . "/20260330-122000/mnt/user/appdata/scheduled-purge-failed";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($scheduledPurgeMountDestination), "Scheduled purge failure fixture should be created.");
registerAppdataCleanupPlusQuarantineRecord(array(
  "id" => "scheduled-purge-failed-entry",
  "name" => "scheduled-purge-failed",
  "sourcePath" => "/mnt/user/appdata/scheduled-purge-failed",
  "destination" => $scheduledPurgeMountDestination,
  "quarantineRoot" => $scheduledPurgeMountRoot,
  "quarantinedAt" => "2026-03-30T12:20:00+00:00",
  "purgeAt" => "2000-01-01T00:00:00+00:00",
  "sourceSummary" => "scheduled-purge-failed",
  "targetSummary" => "/config"
));
writeAppdataCleanupPlusQuarantineEntryMarker(getAppdataCleanupPlusQuarantineRegistry()["scheduled-purge-failed-entry"]);
$GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNT_POINTS"] = array($scheduledPurgeMountDestination => true);
$scheduledPurgeFailureExecution = sweepExpiredAppdataCleanupPlusQuarantineEntries();
unset($GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNT_POINTS"]);
behaviorSmokeAssertSame(1, isset($scheduledPurgeFailureExecution["summary"]["errors"]) ? (int)$scheduledPurgeFailureExecution["summary"]["errors"] : 0, "Scheduled purge failures should be reported in the sweep summary.");
$scheduledPurgeFailureRegistry = getAppdataCleanupPlusQuarantineRegistry();
behaviorSmokeAssertSame("", isset($scheduledPurgeFailureRegistry["scheduled-purge-failed-entry"]["purgeAt"]) ? (string)$scheduledPurgeFailureRegistry["scheduled-purge-failed-entry"]["purgeAt"] : "missing", "Failed scheduled purge entries should have their due timer paused.");
behaviorSmokeAssertContains("locked for safety", isset($scheduledPurgeFailureRegistry["scheduled-purge-failed-entry"]["purgeErrorMessage"]) ? (string)$scheduledPurgeFailureRegistry["scheduled-purge-failed-entry"]["purgeErrorMessage"] : "", "Failed scheduled purge entries should preserve the purge error message.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($stateRoot . "/mountinfo-parent/bind-child"), "Synthetic bind-mount fixture should be created.");
$mountInfoFixturePath = str_replace(" ", "\\040", $stateRoot . "/mountinfo-parent/bind-child");
$GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO"] = "36 25 0:32 / " . $mountInfoFixturePath . " rw,relatime - ext4 /dev/root rw\n";
behaviorSmokeAssertSame(true, pathIsMountPoint($stateRoot . "/mountinfo-parent/bind-child"), "Mountinfo parsing should detect same-device bind mount paths.");
$nestedMountDeleteResult = nativeDeleteDirectory($stateRoot . "/mountinfo-parent");
behaviorSmokeAssertSame(false, ! empty($nestedMountDeleteResult["ok"]), "Native deletion should reject folders containing nested mount points.");
behaviorSmokeAssertContains("nested mount", isset($nestedMountDeleteResult["message"]) ? $nestedMountDeleteResult["message"] : "", "Nested mount rejection should explain the safety lock.");
behaviorSmokeAssertSame(true, is_dir($stateRoot . "/mountinfo-parent/bind-child"), "Nested mount rejection should leave the folder tree intact.");
unset($GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO"]);

// The daily job follows the purge dates in the registry.
$purgeJobRegistry = getAppdataCleanupPlusQuarantineRegistry();
$purgeJobRoot = $stateRoot . "/purge-job";
$purgeJobFile = $purgeJobRoot . "/appdata.cleanup.plus";
behaviorSmokeAssertSame("", appdataCleanupPlusScheduledPurgeJobFile(), "An overridden state root must never touch the server's own daily job.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($purgeJobRoot), "Purge job fixture directory should be created.");
putenv("APPDATA_CLEANUP_PLUS_PURGE_JOB_FILE=" . $purgeJobFile);
$purgeJobEntry = array("id" => "purge-job", "name" => "purge-job", "sourcePath" => $stateRoot . "/purge-job-source", "destination" => $stateRoot . "/purge-job-offline", "quarantineRoot" => $stateRoot, "quarantinedAt" => "2026-03-30T12:30:00+00:00", "purgeAt" => "", "purgeScheduleSource" => "disabled");
behaviorSmokeAssertTrue(setAppdataCleanupPlusQuarantineRegistry(array("purge-job" => $purgeJobEntry)) && ! file_exists($purgeJobFile), "Quarantined folders without a purge date need no daily job.");
$purgeJobSetDate = function($date) {
  return mutateAppdataCleanupPlusQuarantineRegistry(function($registry) use ($date) { $registry["purge-job"]["purgeAt"] = $date; $registry["purge-job"]["purgeScheduleSource"] = $date === "" ? "disabled" : "manual"; return $registry; });
};
behaviorSmokeAssertTrue($purgeJobSetDate("2099-01-01T00:00:00+00:00") && is_file($purgeJobFile), "The first purge date should install the daily job.");
@unlink($purgeJobFile);
behaviorSmokeAssertTrue($purgeJobSetDate("2099-01-01T00:00:00+00:00") && is_file($purgeJobFile), "Saving the same date again should repair a missing daily job.");
behaviorSmokeAssertTrue(is_executable($purgeJobFile) && strpos(file_get_contents($purgeJobFile), "/scripts/scheduled-purge.php") !== false && ! file_exists($purgeJobFile . ".new"), "run-parts only runs executable files, and the job should call the worker.");
$purgeJobWorker = $repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/scripts/scheduled-purge.php";
@unlink($purgeJobFile);
exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg($purgeJobWorker) . " --install-job 2>&1", $purgeJobOutput, $purgeJobExitCode);
behaviorSmokeAssertTrue($purgeJobExitCode === 0 && is_file($purgeJobFile), "The installer should put the daily job back after a reboot.");
$purgeJobSaved = file_get_contents(appdataCleanupPlusQuarantineRegistryFile());
file_put_contents(appdataCleanupPlusQuarantineRegistryFile(), "{invalid");
behaviorSmokeAssertTrue(syncAppdataCleanupPlusScheduledPurgeJob() && is_file($purgeJobFile), "An unreadable registry must not remove the daily job.");
file_put_contents(appdataCleanupPlusQuarantineRegistryFile(), $purgeJobSaved);
behaviorSmokeAssertTrue($purgeJobSetDate("") && ! file_exists($purgeJobFile), "Clearing the last purge date should remove the daily job.");
foreach ( array(array("2099-01-01T00:00:00+00:00", "disabled"), array("not a date", "manual"), array("not a date", "")) as $purgeJobStale ) {
  setAppdataCleanupPlusQuarantineRegistry(array("purge-job" => array_merge($purgeJobEntry, array("purgeAt" => $purgeJobStale[0], "purgeScheduleSource" => $purgeJobStale[1]))));
  behaviorSmokeAssertSame(false, file_exists($purgeJobFile), "A date the worker ignores needs no daily job: " . implode(" / ", $purgeJobStale));
}

// Destinations on this wrapper count every look at the disk, and are never there.
class BehaviorSmokeOfflineDisk {
  public static $checked = array();
  public $context;
  public function url_stat($path, $flags) { self::$checked[$path] = true; return false; }
}
stream_wrapper_register("acp-offline", "BehaviorSmokeOfflineDisk");
$purgeJobSchedule = function($id, $date, $source) use ($purgeJobEntry) {
  return array_merge($purgeJobEntry, array("id" => $id, "destination" => "acp-offline://" . $id, "purgeAt" => $date, "purgeScheduleSource" => $source));
};
$purgeJobEntries = array(
  "due" => $purgeJobSchedule("due", "2000-01-01T00:00:00+00:00", "manual"),
  "future" => $purgeJobSchedule("future", "2099-01-01T00:00:00+00:00", "manual"),
  "unscheduled" => $purgeJobSchedule("unscheduled", "", "disabled")
);
setAppdataCleanupPlusQuarantineRegistry($purgeJobEntries);
BehaviorSmokeOfflineDisk::$checked = array();
$purgeJobExecution = sweepExpiredAppdataCleanupPlusQuarantineEntries();
behaviorSmokeAssertSame(array("acp-offline://due"), array_keys(BehaviorSmokeOfflineDisk::$checked), "Only the due destination should be looked up on disk.");
behaviorSmokeAssertTrue(empty($purgeJobExecution["results"]) && getAppdataCleanupPlusQuarantineRegistry() === $purgeJobEntries && is_file($purgeJobFile), "A due entry on offline storage should keep its record and the job for the next night.");
stream_wrapper_unregister("acp-offline");

// Real folders: a failed job write, one timer of two cleared, and the last purge.
$purgeJobEntries = array();
foreach ( array("first", "second") as $purgeJobName ) {
  $purgeJobDestination = $purgeJobRoot . "/quarantine/20260330-123000/mnt/user/appdata/" . $purgeJobName;
  behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($purgeJobDestination), "Purge job quarantine fixture should be created.");
  $purgeJobEntries[$purgeJobName] = array_merge($purgeJobEntry, array("id" => $purgeJobName, "sourcePath" => "/mnt/user/appdata/" . $purgeJobName, "destination" => $purgeJobDestination, "quarantineRoot" => $purgeJobRoot . "/quarantine"));
  writeAppdataCleanupPlusQuarantineEntryMarker($purgeJobEntries[$purgeJobName]);
}
setAppdataCleanupPlusQuarantineRegistry($purgeJobEntries);
$purgeJobBlockedFile = $purgeJobRoot . "/missing/appdata.cleanup.plus";
putenv("APPDATA_CLEANUP_PLUS_PURGE_JOB_FILE=" . $purgeJobBlockedFile);
$purgeJobErrorLog = ini_set("error_log", $purgeJobRoot . "/error.log");
$purgeJobUpdate = updateTrackedQuarantinePurgeSchedule($purgeJobEntries, "set", 0, "2099-01-01T00:00:00+00:00");
$purgeJobOutput = array();
exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg($purgeJobWorker) . " --install-job 2>&1", $purgeJobOutput, $purgeJobExitCode);
ini_set("error_log", (string)$purgeJobErrorLog);
behaviorSmokeAssertSame(1, $purgeJobExitCode, "The installer should see that the daily job could not be written.");
behaviorSmokeAssertSame(array(2, 0), array($purgeJobUpdate["summary"]["scheduled"], $purgeJobUpdate["summary"]["errors"]), "A failed job write should not report the saved dates as lost.");
behaviorSmokeAssertContains("could not be installed", implode(" ", $purgeJobUpdate["warnings"]), "A failed job write should be reported with the saved dates.");
behaviorSmokeAssertTrue(getAppdataCleanupPlusQuarantineRegistry()["first"]["purgeAt"] !== "" && ! file_exists($purgeJobBlockedFile), "The date should be kept without a job.");
mkdir($purgeJobRoot . "/missing");
$purgeJobUpdate = updateTrackedQuarantinePurgeSchedule($purgeJobEntries, "set", 0, "2099-01-01T00:00:00+00:00");
behaviorSmokeAssertTrue($purgeJobUpdate["warnings"] === array() && is_file($purgeJobBlockedFile), "Setting the same date again should install the job and end the warning.");
$purgeJobUpdate = updateTrackedQuarantinePurgeSchedule(array($purgeJobEntries["second"]), "clear");
behaviorSmokeAssertTrue($purgeJobUpdate["summary"]["cleared"] === 1 && is_file($purgeJobBlockedFile), "Clearing one of two timers should keep the job.");
updateTrackedQuarantinePurgeSchedule(array($purgeJobEntries["first"]), "set", 0, "2000-01-01T00:00:00+00:00");
$purgeJobExecution = sweepExpiredAppdataCleanupPlusQuarantineEntries();
behaviorSmokeAssertTrue($purgeJobExecution["summary"]["purged"] === 1 && array_keys(getAppdataCleanupPlusQuarantineRegistry()) === array("second") && ! file_exists($purgeJobBlockedFile), "Purging the last scheduled folder should remove the job and keep the other folder.");
putenv("APPDATA_CLEANUP_PLUS_PURGE_JOB_FILE");
setAppdataCleanupPlusQuarantineRegistry($purgeJobRegistry);

$workerPurgeRoot = $stateRoot . "/worker-purge-quarantine";
$workerPurgeSource = $stateRoot . "/worker-purge-source";
$workerPurgeDestination = $workerPurgeRoot . "/20260330-123000/" . trim($workerPurgeSource, "/");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($workerPurgeDestination), "Scheduled purge worker fixture should be created.");
behaviorSmokeAssertTrue(registerAppdataCleanupPlusQuarantineRecord(array(
  "id" => "worker-purge-entry",
  "name" => "worker-purge",
  "sourcePath" => $workerPurgeSource,
  "destination" => $workerPurgeDestination,
  "quarantineRoot" => $workerPurgeRoot,
  "quarantinedAt" => "2026-03-30T12:30:00+00:00",
  "purgeAt" => "2000-01-01T00:00:00+00:00",
  "sourceSummary" => "worker-purge",
  "targetSummary" => "/config"
)), "Scheduled purge worker record should be registered.");
writeAppdataCleanupPlusQuarantineEntryMarker(getAppdataCleanupPlusQuarantineRegistry()["worker-purge-entry"]);
$scheduledPurgeWorker = $repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/scripts/scheduled-purge.php";
putenv("APPDATA_CLEANUP_PLUS_PURGE_JOB_FILE=" . $purgeJobFile);
$beforeInstall = getAppdataCleanupPlusQuarantineRegistry();
exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg($scheduledPurgeWorker) . " --install-job 2>&1", $installOutput, $installExitCode);
behaviorSmokeAssertTrue($installExitCode === 0 && is_executable($purgeJobFile), "Installation should create the daily job even when a timer is overdue.");
clearstatcache();
behaviorSmokeAssertTrue(is_dir($workerPurgeDestination) && getAppdataCleanupPlusQuarantineRegistry() === $beforeInstall, "Installing the job must never run the overdue purge.");
putenv("APPDATA_CLEANUP_PLUS_PURGE_JOB_FILE");
behaviorSmokeAssertTrue(acquireAppdataCleanupPlusRuntimeLock("cleanup-operation", array("action" => "worker-lock-test")), "Cleanup lock should be held for the worker contention test.");
$workerLockedOutput = array();
$workerLockedExitCode = 0;
exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg($scheduledPurgeWorker) . " --json 2>&1", $workerLockedOutput, $workerLockedExitCode);
releaseAppdataCleanupPlusRuntimeLock("cleanup-operation");
$workerLockedPayload = json_decode(implode("\n", $workerLockedOutput), true);
behaviorSmokeAssertSame(0, $workerLockedExitCode, "Scheduled purge worker should skip lock contention without failing cron.");
behaviorSmokeAssertSame("skipped", isset($workerLockedPayload["status"]) ? $workerLockedPayload["status"] : "", "Scheduled purge worker should report lock contention as skipped.");
behaviorSmokeAssertSame(true, is_dir($workerPurgeDestination), "A skipped scheduled purge should leave the due entry untouched.");
$workerOutput = array();
$workerExitCode = 0;
exec(escapeshellarg(PHP_BINARY) . " " . escapeshellarg($scheduledPurgeWorker) . " --json 2>&1", $workerOutput, $workerExitCode);
$workerPayload = json_decode(implode("\n", $workerOutput), true);
behaviorSmokeAssertSame(0, $workerExitCode, "Scheduled purge worker should complete successfully.");
behaviorSmokeAssertSame("complete", isset($workerPayload["status"]) ? $workerPayload["status"] : "", "Scheduled purge worker should report completion.");
behaviorSmokeAssertSame(1, isset($workerPayload["summary"]["purged"]) ? (int)$workerPayload["summary"]["purged"] : 0, "Scheduled purge worker should purge due records through the production entrypoint.");
clearstatcache(); // The worker changed the filesystem in a separate process.
behaviorSmokeAssertSame(false, is_dir($workerPurgeDestination), "Scheduled purge worker should remove the due quarantine folder.");
behaviorSmokeAssertSame(false, is_dir($workerPurgeSource), "Scheduled purge worker must not restore or recreate the original source folder.");

$fatalFailurePayload = appdataCleanupPlusBuildFatalFailurePayload(array(
  "type" => E_ERROR,
  "message" => "Private fatal detail referencing /boot/config/plugins/private-secret.cfg",
  "file" => "/usr/local/emhttp/plugins/private/internal.php",
  "line" => 42
));
$fatalFailureJson = appdataCleanupPlusJsonEncode($fatalFailurePayload);
behaviorSmokeAssertSame(false, ! empty($fatalFailurePayload["ok"]), "Fatal failure payload should report failure.");
behaviorSmokeAssertTrue(! empty($fatalFailurePayload["errorId"]), "Fatal failure payload should include a support correlation ID.");
behaviorSmokeAssertContains("Reference:", isset($fatalFailurePayload["message"]) ? $fatalFailurePayload["message"] : "", "Fatal failure payload should direct support to the correlation ID.");
behaviorSmokeAssertNotContains("Private fatal detail", $fatalFailureJson, "Fatal failure payload should not expose the PHP error message.");
behaviorSmokeAssertNotContains("private-secret.cfg", $fatalFailureJson, "Fatal failure payload should not expose internal paths.");

$dockerRuntimeFixture = $stateRoot . "/docker-runtime";
$dockerClientFixture = $stateRoot . "/DockerClient.php";
$templatedOrphanPath = $appdataShareRoot . "/templated-orphan";
$zfsCaseSensitivePath = $appdataShareRoot . "/Sonarr";
$zfsBusyPath = $appdataShareRoot . "/Busy";
$filesystemOrphanPath = $appdataShareRoot . "/fs-orphan";
$composeProtectedPath = $appdataShareRoot . "/compose-owned";
$composeUncertainPath = $appdataShareRoot . "/compose-uncertain";
$liveAppPath = $appdataShareRoot . "/live-app";
$nestedAppRoot = $appdataShareRoot . "/nested-app";
$nestedTemplatePath = $nestedAppRoot . "/config";
$slashLiveRoot = $appdataShareRoot . "/adguard";
$slashLivePath = $slashLiveRoot . "/workingdir";
$staleNestedEmptyParentPath = $appdataShareRoot . "/stale-empty-parent";
$staleNestedEmptyTemplatePath = $staleNestedEmptyParentPath . "/config";
$staleNestedNonEmptyParentPath = $appdataShareRoot . "/stale-nonempty-parent";
$staleNestedNonEmptyTemplatePath = $staleNestedNonEmptyParentPath . "/workingdir";
$staleNestedNonEmptyMarkerPath = $staleNestedNonEmptyParentPath . "/leftover.txt";
$slashTemplatePath = $slashLivePath . "/";
$manualAliasTemplatePath = $manualAliasSourceRoot . "/manual-template-only";
$manualAliasLivePath = $manualAliasSourceRoot . "/alias-live";
$manualUserAliasTemplatePath = $appdataShareRoot . "/alias-live";
$manualCustomOrphanPath = $manualCustomSourceRoot . "/manual-root-only";
$vmDomainsPath = $appdataShareRoot . "/vm-domains";
$vmDomainTemplatePath = $vmDomainsPath . "/template-candidate";
$vmIsosPath = $appdataShareRoot . "/vm-isos";
$dockerManagedRoot = $appdataShareRoot . "/docker-system";
$dockerManagedImagePath = $dockerManagedRoot . "/docker.img";
$dockerManagedTemplatePath = $dockerManagedRoot . "/template-candidate";
$libvirtRoot = $appdataShareRoot . "/system/libvirt";
$libvirtImagePath = $libvirtRoot . "/libvirt.img";
$libvirtParentPath = $appdataShareRoot . "/system";
$recycleBinPath = $appdataShareRoot . "/.Recycle.Bin";
$lostFoundPath = $appdataShareRoot . "/lost+found";
$quarantinePath = $appdataShareRoot . "/.appdata-cleanup-plus-quarantine";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($dockerRuntimeFixture), "Docker runtime fixture should remain available.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory(dirname($dockerConfigFixture)), "Docker config fixture directory should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($shareConfigFixtureDir), "Share config fixture directory should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($templateFixtureDir), "Template fixture directory should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory(dirname($appdataShareRoot)), "Appdata share parent fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory(dirname($zfsDatasetRoot)), "ZFS dataset parent fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory(dirname($manualAliasSourceRoot)), "Manual appdata source parent fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($appdataSharePhysicalRoot), "Appdata share physical fixture root should be created.");
if ( function_exists("symlink") && @symlink($appdataSharePhysicalRoot, $appdataShareRoot) ) {
  $appdataShareUsesSymlink = true;
} else {
  behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($appdataShareRoot), "Appdata share fixture root should be created.");
}
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($manualAliasSourceRoot), "Manual alias appdata source fixture root should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($manualCustomSourceRoot), "Manual custom appdata source fixture root should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($zfsDatasetRoot), "ZFS dataset fixture root should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($outsideShareReviewPath), "Outside-share review fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($templatedOrphanPath), "Templated orphan fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($zfsCaseSensitivePath), "Case-sensitive ZFS fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($zfsBusyPath), "Busy ZFS fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($filesystemOrphanPath), "Filesystem orphan fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($composeProtectedPath), "Compose-owned fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($composeUncertainPath), "Compose uncertainty fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($liveAppPath), "Live app fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($nestedTemplatePath), "Nested template fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($slashLivePath), "Trailing-slash live path fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($staleNestedEmptyParentPath), "Empty stale nested parent fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($staleNestedNonEmptyParentPath), "Non-empty stale nested parent fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($manualAliasTemplatePath), "Manual source template fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($manualAliasLivePath), "Alias-mounted live path fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($manualCustomOrphanPath), "Manual source filesystem orphan fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($zfsDatasetRoot . "/templated-orphan"), "ZFS dataset templated orphan fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($zfsDatasetRoot . "/Sonarr"), "ZFS dataset case-sensitive fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($zfsDatasetRoot . "/Sonarr/library"), "Recursive child mountpoint fixture should exist.");
require_once __DIR__ . '/fixtures/mountinfo.php';
$baseZfsMounts = array();
foreach (array("templated-orphan", "Sonarr", "Sonarr/library", "Busy") as $dataset) {
  $baseZfsMounts[$zfsDatasetRoot . "/" . $dataset] = "docker_vm_nvme/" . $appdataShareName . "/" . $dataset;
}
$GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO"] = acpFixtureMountInfo($baseZfsMounts);
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($zfsDatasetRoot . "/Busy"), "Busy ZFS dataset fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($vmDomainTemplatePath), "VM domains fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($vmIsosPath), "VM ISO fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($dockerManagedTemplatePath), "Docker managed path fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($libvirtRoot), "Libvirt fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($recycleBinPath), "Recycle Bin fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($lostFoundPath), "lost+found fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($quarantinePath), "Quarantine fixture should be created.");
file_put_contents($staleNestedNonEmptyMarkerPath, "leftover");
file_put_contents($vmConfigFixture, "DOMAINDIR=\"" . $vmDomainsPath . "/\"\nMEDIADIR=\"" . $vmIsosPath . "/\"\nIMAGE_FILE=\"" . $libvirtImagePath . "\"\n");
file_put_contents($dockerConfigFixture, "DOCKER_APP_CONFIG_PATH=\"" . $appdataShareRoot . "\"\nDOCKER_IMAGE_FILE=\"" . $dockerManagedImagePath . "\"\n");
file_put_contents($shareConfigFixtureDir . "/" . $appdataShareName . ".cfg", "shareUseCache=\"yes\"\n");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => false,
  "enableZfsDatasetDelete" => false,
  "manualAppdataSources" => array(
    $manualAliasSourceRoot,
    $manualCustomSourceRoot
  ),
  "zfsPathMappings" => array(
    array(
      "shareRoot" => $appdataShareRoot,
      "datasetRoot" => $zfsDatasetRoot
    )
  ),
  "defaultQuarantinePurgeDays" => 0
)), "Manual appdata sources should save before dashboard testing.");
$browseRootPayload = appdataCleanupPlusBuildManualSourceBrowsePayload("/mnt");
behaviorSmokeAssertSame(true, ! empty($browseRootPayload["ok"]), "Manual source browser should load the /mnt root.");
behaviorSmokeAssertSame("/mnt", $browseRootPayload["browser"]["currentPath"], "Manual source browser should report the browsed current path.");
behaviorSmokeAssertSame(false, ! empty($browseRootPayload["browser"]["canAdd"]), "The /mnt browse root should not be addable as a manual appdata source.");
behaviorSmokeAssertTrue(count($browseRootPayload["browser"]["entries"]) >= 2, "The /mnt browse root should expose child folders for navigation.");
$browseFcachePayload = appdataCleanupPlusBuildManualSourceBrowsePayload("/mnt/fcache");
behaviorSmokeAssertSame(true, ! empty($browseFcachePayload["ok"]), "Manual source browser should load nested paths under /mnt.");
behaviorSmokeAssertContains("/mnt/fcache", $browseFcachePayload["browser"]["currentPath"], "Manual source browser should preserve the selected nested path.");
behaviorSmokeAssertTrue(count(array_filter($browseFcachePayload["browser"]["entries"], function($entry) use ($manualCustomSourceRoot) {
  return isset($entry["path"]) && $entry["path"] === $manualCustomSourceRoot;
})) === 1, "Manual source browser should list child folders under the selected path.");
$browseManualRootPayload = appdataCleanupPlusBuildManualSourceBrowsePayload($manualCustomSourceRoot);
behaviorSmokeAssertSame(true, ! empty($browseManualRootPayload["ok"]), "Manual source browser should load candidate appdata roots.");
behaviorSmokeAssertSame(true, ! empty($browseManualRootPayload["browser"]["canAdd"]), "Dedicated child folders should become addable manual appdata roots in the browser.");
behaviorSmokeAssertSame("", $browseManualRootPayload["browser"]["validationMessage"], "Addable manual appdata roots should clear the browser validation message.");
$browseInvalidPayload = appdataCleanupPlusBuildManualSourceBrowsePayload("/boot/config");
behaviorSmokeAssertSame(false, ! empty($browseInvalidPayload["ok"]), "Manual source browser should reject paths outside /mnt.");
behaviorSmokeAssertSame(400, (int)$browseInvalidPayload["statusCode"], "Manual source browser should reject outside-root paths with a bad request status.");
$browseTraversalPayload = appdataCleanupPlusBuildManualSourceBrowsePayload("/mnt/user/../etc");
behaviorSmokeAssertSame(false, ! empty($browseTraversalPayload["ok"]), "Manual source browser should reject traversal paths.");
behaviorSmokeAssertSame(400, (int)$browseTraversalPayload["statusCode"], "Manual source browser should report traversal as a bad request.");
$suggestedSourceInfo = buildAppdataCleanupPlusSourceInfo(array(
  "enablePermanentDelete" => false,
  "enableZfsDatasetDelete" => false,
  "manualAppdataSources" => array(
    $manualAliasSourceRoot,
    $manualCustomSourceRoot
  ),
  "zfsPathMappings" => array(),
  "defaultQuarantinePurgeDays" => 0
));
behaviorSmokeAssertTrue(count(array_filter($suggestedSourceInfo["zfsPathMappingSuggestions"], function($mapping) use ($appdataShareRoot, $zfsDatasetRoot) {
  return isset($mapping["shareRoot"], $mapping["datasetRoot"]) &&
    $mapping["shareRoot"] === $appdataShareRoot &&
    $mapping["datasetRoot"] === $zfsDatasetRoot;
})) === 1, "Source info should suggest likely ZFS mappings inferred from detected dataset mountpoints.");
$autoZfsStorage = appdataCleanupPlusResolveStorageForPath($templatedOrphanPath, array(
  "manualAppdataSources" => array(),
  "zfsPathMappings" => array()
));
behaviorSmokeAssertSame("zfs_unavailable", $autoZfsStorage["kind"], "A share-relative spelling alone must not authorize a physical ZFS dataset without a verified mapping.");
behaviorSmokeAssertSame("", $autoZfsStorage["datasetName"], "Unverified share aliases must not retain a destructive dataset identity.");
behaviorSmokeAssertTrue($autoZfsStorage["lockReason"] !== "", "Unresolved potential ZFS backing must remain locked instead of becoming an ordinary-folder candidate.");
$appdataSourceInfo = buildAppdataCleanupPlusSourceInfo(getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(1, count($appdataSourceInfo["detected"]), "Source info should expose the detected Docker appdata root.");
behaviorSmokeAssertSame(2, count($appdataSourceInfo["effective"]), "Source info should include the default root plus distinct manual appdata roots.");
behaviorSmokeAssertSame(1, count($appdataSourceInfo["zfsPathMappings"]), "Source info should expose configured ZFS path mappings.");
behaviorSmokeAssertSame(0, count($appdataSourceInfo["zfsPathMappingSuggestions"]), "Configured ZFS mappings should suppress identical root suggestions.");
$fixtureCreateResult = appdataCleanupPlusCreateTestFixtures(getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(true, ! empty($fixtureCreateResult["ok"]), "Test fixture helper should create namespaced appdata fixtures.");
behaviorSmokeAssertTrue(is_file(appdataCleanupPlusFixtureTemplatePath()), "Test fixture helper should create its saved-template fixture.");
$fixtureStatus = appdataCleanupPlusGetTestFixtureStatus(getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(3, (int)$fixtureStatus["createdCount"], "Test fixture status should report created fixtures.");
$fixtureRemoveResult = appdataCleanupPlusRemoveTestFixtures(getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(true, ! empty($fixtureRemoveResult["ok"]), "Test fixture helper should remove namespaced appdata fixtures.");
behaviorSmokeAssertSame(false, is_file(appdataCleanupPlusFixtureTemplatePath()), "Test fixture helper should remove its saved-template fixture.");
$fixtureSettings = getAppdataCleanupPlusSafetySettings();
behaviorSmokeAssertSame("unsafe_path", appdataCleanupPlusFixtureRootCheck("/mnt/fcache", $fixtureSettings)["reasonCode"], "Fixture roots must reject any pool mount root.");
behaviorSmokeAssertSame("unsafe_path", appdataCleanupPlusFixtureRootCheck($quarantinePath, $fixtureSettings)["reasonCode"], "Fixture roots must reject quarantine storage.");
behaviorSmokeAssertSame("missing", appdataCleanupPlusFixtureRootCheck($manualCustomSourceRoot . "/absent", $fixtureSettings)["reasonCode"], "Missing fixture roots need a specific reason.");
behaviorSmokeAssertSame(false, appdataCleanupPlusFixturePathIsSafe($manualCustomSourceRoot . "/nested/acp-test-folder", $manualCustomSourceRoot), "Fixture actions must only accept direct reserved child folders.");
$unavailableFixtureSettings = array_merge($fixtureSettings, array("manualAppdataSources" => array()));
behaviorSmokeAssertSame(false, appdataCleanupPlusCreateTestFixtures($unavailableFixtureSettings)["ok"], "Fixture creation without an eligible root should fail explicitly.");
behaviorSmokeAssertSame(false, appdataCleanupPlusRemoveTestFixtures($unavailableFixtureSettings)["ok"], "Fixture removal without an eligible root must not claim success.");
behaviorSmokeAssertSame("unsafe_path", appdataCleanupPlusGetTestFixtureStatus($unavailableFixtureSettings)["rootReasonCode"], "Fixture status should explain protected roots instead of reporting a missing scan root.");
$fixtureRootSummary = appdataCleanupPlusDiagnosticsFixtureRootSummary();
behaviorSmokeAssertSame(array("rootAvailable", "reasonCode", "candidateCount", "symlinkCount", "reasonCounts"), array_keys($fixtureRootSummary), "Fixture root diagnostics must contain only fixed codes and counts.");
behaviorSmokeAssertNotContains($appdataShareName, json_encode($fixtureRootSummary), "Fixture root diagnostics must not expose source names or paths.");
behaviorSmokeAssertSame($fixtureRootSummary, buildAppdataCleanupPlusDiagnosticsBundle()["state"]["fixtureRoot"], "The full diagnostics bundle should include read-only fixture root evidence.");

// Real Unraid source links resolve within /mnt. Exercise them on Linux, where
// absolute filesystem paths match the supported runtime (Windows realpath adds a drive).
if (DIRECTORY_SEPARATOR === "/") {
  $fixtureLink = $manualCustomSourceRoot . "-link";
  behaviorSmokeAssertTrue(@symlink($manualCustomSourceRoot, $fixtureLink), "The linked fixture source should be created.");
  $linkedFixtureSettings = array_merge($fixtureSettings, array("manualAppdataSources" => array($fixtureLink)));
  behaviorSmokeAssertSame("ready", appdataCleanupPlusFixtureRootCheck($fixtureLink, $linkedFixtureSettings)["reasonCode"], "A configured source link to a dedicated pool folder should support fixtures.");
  // The default synthetic source also contains protected Docker/VM paths.
  behaviorSmokeAssertSame("unsafe_path", appdataCleanupPlusFixtureRootCheck($appdataShareRoot, $linkedFixtureSettings)["reasonCode"], "Protected appdata roots must remain blocked for fixture actions.");
  behaviorSmokeAssertSame($manualCustomSourceRoot, appdataCleanupPlusResolveFixtureRoot($linkedFixtureSettings), "Fixture actions should use the validated backing folder.");
  $linkedFixtureCreate = appdataCleanupPlusCreateTestFixtures($linkedFixtureSettings);
  behaviorSmokeAssertTrue($linkedFixtureCreate["ok"], "Fixtures should be created through a validated source link.");
  behaviorSmokeAssertSame(3, appdataCleanupPlusGetTestFixtureStatus($linkedFixtureSettings)["createdCount"], "Linked source status should find all fixtures.");
  behaviorSmokeAssertTrue(appdataCleanupPlusRemoveTestFixtures($linkedFixtureSettings)["ok"], "Linked source fixtures should be removable without deleting their source link.");
  behaviorSmokeAssertTrue(is_link($fixtureLink) && is_dir($manualCustomSourceRoot), "Removing fixtures must preserve the source and its link.");
  $fixtureCanary = $stateRoot . "/fixture-link-canary";
  file_put_contents($fixtureCanary, "unchanged");
  $unsafeFixtureChild = $manualCustomSourceRoot . "/acp-test-folder";
  behaviorSmokeAssertTrue(@symlink($stateRoot, $unsafeFixtureChild), "Unsafe fixture child link should be created.");
  behaviorSmokeAssertSame(false, appdataCleanupPlusCreateTestFixtures($linkedFixtureSettings)["ok"], "Fixture creation must reject linked fixture children.");
  behaviorSmokeAssertSame(false, appdataCleanupPlusRemoveTestFixtures($linkedFixtureSettings)["ok"], "Fixture removal must reject linked fixture children.");
  behaviorSmokeAssertSame("unchanged", file_get_contents($fixtureCanary), "Fixture operations must preserve external link targets.");
  unlink($unsafeFixtureChild);
  behaviorSmokeAssertTrue(appdataCleanupPlusCreateTestFixtures($linkedFixtureSettings)["ok"], "Fixtures should recover after removing the unsafe child link.");
  $fixtureReadme = $unsafeFixtureChild . "/README.txt";
  unlink($fixtureReadme);
  symlink($fixtureCanary, $fixtureReadme);
  behaviorSmokeAssertSame(false, appdataCleanupPlusCreateTestFixtures($linkedFixtureSettings)["ok"], "Fixture creation must not overwrite linked marker files.");
  behaviorSmokeAssertSame("unchanged", file_get_contents($fixtureCanary), "Linked marker targets must remain unchanged.");
  behaviorSmokeAssertTrue(appdataCleanupPlusRemoveTestFixtures($linkedFixtureSettings)["ok"], "Fixture removal may unlink bounded internal links without following them.");
  unlink($fixtureLink);
  symlink($stateRoot, $fixtureLink);
  behaviorSmokeAssertSame("unsafe_symlink", appdataCleanupPlusFixtureRootCheck($fixtureLink, $linkedFixtureSettings)["reasonCode"], "Source links outside /mnt must remain blocked.");
  unlink($fixtureLink);
  symlink("/mnt/fcache", $fixtureLink);
  behaviorSmokeAssertSame("unsafe_symlink", appdataCleanupPlusFixtureRootCheck($fixtureLink, $linkedFixtureSettings)["reasonCode"], "Source links to pool roots must stay blocked.");
  unlink($fixtureLink);
}
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/templated-orphan.xml", "templated-orphan", $templatedOrphanPath, "/config");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/sonarr-zfs.xml", "Sonarr", $zfsCaseSensitivePath, "/config");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/nested-app.xml", "nested-app", $nestedTemplatePath, "/config");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/adguard-workingdir.xml", "AdGuard", $slashTemplatePath, "/opt/adguardhome/work");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/stale-empty-parent.xml", "stale-empty-parent", $staleNestedEmptyTemplatePath, "/config");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/stale-nonempty-parent.xml", "stale-nonempty-parent", $staleNestedNonEmptyTemplatePath, "/opt/stale");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/manual-template-only.xml", "manual-template-only", $manualAliasTemplatePath, "/opt/manual");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/alias-live.xml", "alias-live", $manualUserAliasTemplatePath, "/opt/alias");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/outside-share-review.xml", "outside-share-review", $outsideShareReviewPath, "/config");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/vm-template-managed.xml", "vm-template-managed", $vmDomainTemplatePath, "/config");
behaviorSmokeWriteTemplateFixture($templateFixtureDir . "/docker-template-managed.xml", "docker-template-managed", $dockerManagedTemplatePath, "/config");
file_put_contents($libvirtImagePath, "libvirt-image");
file_put_contents($dockerManagedImagePath, "docker-image");
$composeProtectedProjectDir = $composeProjectsFixtureDir . "/compose-protected";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($composeProtectedProjectDir), "Compose protected project fixture should be created.");
file_put_contents($composeProtectedProjectDir . "/.env", "APPDATA_ROOT=" . $appdataShareRoot . "\n");
file_put_contents($composeProtectedProjectDir . "/compose.yaml", "services:\n  protected:\n    volumes:\n      - \${APPDATA_ROOT}/compose-owned:/config\n");
$GLOBALS["acpTestDockerRecords"] = array(array("Id" => "fixture-container", "Names" => array("/fixture-app"), "Mounts" => array(
  array("Type" => "bind", "Source" => $liveAppPath, "Destination" => "/config"),
  array("Type" => "bind", "Source" => $slashLivePath, "Destination" => "/opt/adguardhome/work"),
  array("Type" => "bind", "Source" => $manualAliasLivePath, "Destination" => "/opt/alias")
)));
file_put_contents($dockerClientFixture, <<<'PHP'
<?php
trigger_error('docker client fixture include warning', E_USER_WARNING);
class DockerClient {
  public function getDockerJSON($path, $method='GET', &$success=null, $callback=null, $unchunk=false) {
    trigger_error('docker client fixture query warning', E_USER_WARNING);
    echo "docker-fixture-noise";
    $success = $GLOBALS['acpTestDockerSuccess'] ?? true;
    if ($path !== '/containers/json?all=1') throw new Exception('Unexpected inventory endpoint');
    if ($callback) $callback(json_encode($GLOBALS['acpTestDockerRecords']));
    return $GLOBALS['acpTestDockerRecords'];
  }
}
PHP
);
putenv("APPDATA_CLEANUP_PLUS_DOCKER_RUNTIME_PATH=" . str_replace("\\", "/", $dockerRuntimeFixture));
putenv("APPDATA_CLEANUP_PLUS_DOCKER_CLIENT_PATH=" . str_replace("\\", "/", $dockerClientFixture));
$containers = getDockerContainersSafe();
behaviorSmokeAssertSame(1, count($containers), "Docker container scan should return fixture containers even when the Docker client emits warnings.");
$filteredVolumes = removeInstalledVolumeMatches(array(
  $liveAppPath => array(
    "HostDir" => $liveAppPath
  ),
  $templatedOrphanPath => array(
    "HostDir" => $templatedOrphanPath
  )
), $containers);
behaviorSmokeAssertTrue(! isset($filteredVolumes[$liveAppPath]), "Installed container paths should be removed even when Docker volumes arrive as objects.");
behaviorSmokeAssertTrue(isset($filteredVolumes[$templatedOrphanPath]), "Unmatched candidate paths should remain after Docker volume filtering.");
$dashboard = buildDashboardPayload();
behaviorSmokeAssertTrue(is_array($dashboard) && ! empty($dashboard["ok"]), "Dashboard build should survive DockerClient warnings and output.");
behaviorSmokeAssertSame(false, array_key_exists("auditHistory", $dashboard["payload"]), "Initial dashboard scan payloads should defer audit history until after the main scan returns.");
behaviorSmokeAssertSame(false, array_key_exists("quarantineSummary", $dashboard["payload"]), "Initial dashboard scan payloads should defer quarantine summary loading until after the main scan returns.");
behaviorSmokeAssertTrue(! empty($dashboard["payload"]["scanMetrics"]["phases"]), "Dashboard scan payloads should include per-phase timing metrics.");
behaviorSmokeAssertTrue(isset($dashboard["payload"]["scanMetrics"]["totalMs"]), "Dashboard scan payloads should include total scan time.");
$persistedScanMetrics = readAppdataCleanupPlusJsonFile(appdataCleanupPlusLatestScanMetricsFile(), array());
behaviorSmokeAssertTrue(! empty($persistedScanMetrics["phases"]), "Dashboard scan should persist latest scan metrics for diagnostics export fallback.");
$beforeDeadRows = array_column($dashboard["payload"]["rows"], "id");
$GLOBALS["acpTestDockerRecords"][] = array("Id" => "dead-fixture", "Names" => array(), "State" => "dead", "Mounts" => null);
$withDead = buildDashboardPayload()["payload"];
behaviorSmokeAssertSame($beforeDeadRows, array_column($withDead["rows"], "id"), "A nameless dead entry must not inflate the actual dashboard candidate list.");
behaviorSmokeAssertSame("verified", $withDead["scanVerification"], "Valid dead entries must not disable cleanup globally.");
behaviorSmokeAssertSame(1, $withDead["scanMetrics"]["dockerInventory"]["unnamedDeadCount"], "Scan diagnostics should explain accepted dead entries without their IDs.");
$GLOBALS["acpTestDockerSuccess"] = false;
$failedInventory = buildDashboardPayload()["payload"];
behaviorSmokeAssertSame("incomplete", $failedInventory["scanVerification"], "Failed inventory must be visibly unverified.");
foreach ($failedInventory["rows"] as $unverifiedRow) {
  if (!empty($unverifiedRow["ignored"])) continue;
  behaviorSmokeAssertSame("unverified", $unverifiedRow["status"], "Unverified candidates must not claim to be orphaned.");
  behaviorSmokeAssertSame(false, $unverifiedRow["canDelete"], "Unverified scan must never enable cleanup.");
}
$GLOBALS["acpTestDockerSuccess"] = true;
array_pop($GLOBALS["acpTestDockerRecords"]);
$specificDockerRecords = $GLOBALS["acpTestDockerRecords"];
foreach (array("/mnt/user", "/mnt/user", "/mnt", "/mnt/user") as $index => $broadPath) {
  $GLOBALS["acpTestDockerRecords"][] = array("Id" => "broad-fixture-" . $index, "Names" => array("/broad-viewer-" . $index), "Mounts" => array(array("Type" => "bind", "Source" => $broadPath, "Destination" => "/host")));
}
$broadDashboard = buildDashboardPayload()["payload"];
behaviorSmokeAssertSame($beforeDeadRows, array_column($broadDashboard["rows"], "id"), "Broad viewer mounts must not change the dashboard candidate list.");
$broadRow = behaviorSmokeFindRowByPath($broadDashboard["rows"], $filesystemOrphanPath);
behaviorSmokeAssertSame(array(), $broadRow["mountEvidence"], "Broad mounts are not specific ownership evidence.");
behaviorSmokeAssertSame(4, count($broadRow["broadMountEvidence"]), "All four broad viewers should remain visible as informational evidence.");
behaviorSmokeAssertSame(true, $broadRow["canDelete"], "Broad visibility must not lock an orphan row.");
$broadCandidate = buildSnapshotCandidateMap(array($broadRow))[$broadRow["id"]];
$broadDetail = appdataCleanupPlusBuildCandidateDetailPayload($broadCandidate, getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(4, count($broadDetail["broadMountEvidence"]), "Details must retain broad access without introducing a lock.");
behaviorSmokeAssertSame(false, !empty($broadDetail["policyLocked"]), "Opening Details must not lock a broadly accessible orphan.");
$broadSettings = getAppdataCleanupPlusSafetySettings();
$broadSettings["enablePermanentDelete"] = true;
foreach (array("preview_quarantine", "preview_delete") as $operation) {
  $broadPreview = executeCandidateOperation(array($broadCandidate), $broadSettings, $operation);
  behaviorSmokeAssertSame("ready", $broadPreview["results"][0]["status"], "Both preview paths must accept informational broad mounts.");
  behaviorSmokeAssertTrue(is_dir($filesystemOrphanPath), "Broad-access previews must not mutate the candidate.");
}
$broadDeletePath = $appdataShareRoot . "/broad-delete-fixture";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($broadDeletePath), "Broad delete fixture should exist.");
file_put_contents($broadDeletePath . "/fixture.txt", "synthetic appdata");
appdataCleanupPlusInitializeOperationProgress("tracked-delete", "delete", 1);
$broadDelete = executeCandidateOperation(array(array("path" => $broadDeletePath, "realPath" => (string)realpath($broadDeletePath))), $broadSettings, "delete", array("operationProgressId" => "tracked-delete"));
behaviorSmokeAssertSame("deleted", $broadDelete["results"][0]["status"], "Actual filesystem cleanup must proceed with broad viewers installed.");
behaviorSmokeAssertSame(false, is_dir($broadDeletePath), "Only the disposable broad-delete fixture should be removed.");
behaviorSmokeAssertSame("deleted", appdataCleanupPlusReadOperationProgress("tracked-delete")["results"][0]["status"], "Deletion outcomes must survive a lost HTTP response.");
$recoveryFixturePath = $appdataShareRoot . "/recovery-quarantine-fixture";
ensureAppdataCleanupPlusDirectory($recoveryFixturePath);
file_put_contents($recoveryFixturePath . "/retained.txt", "recoverable fixture");
$recoveryCandidate = array("path" => $recoveryFixturePath, "realPath" => (string)realpath($recoveryFixturePath));
appdataCleanupPlusInitializeOperationProgress("tracked-quarantine", "quarantine", 1);
$trackedQuarantine = executeCandidateOperation(array($recoveryCandidate), $broadSettings, "quarantine", array("operationProgressId" => "tracked-quarantine"));
behaviorSmokeAssertSame("quarantined", $trackedQuarantine["results"][0]["status"], "The disposable recovery fixture must quarantine normally.");
behaviorSmokeAssertSame("quarantined", appdataCleanupPlusReadOperationProgress("tracked-quarantine")["results"][0]["status"], "Quarantine records its outcome for reconnecting pages.");
$trackedEntries = array_values(array_filter(getActiveAppdataCleanupPlusQuarantineEntries(false), function($entry) use ($recoveryFixturePath) { return $entry["sourcePath"] === $recoveryFixturePath; }));
appdataCleanupPlusInitializeOperationProgress("tracked-restore", "restore", 1);
$trackedRestore = executeQuarantineManagerAction($trackedEntries, "restore", array("operationProgressId" => "tracked-restore"));
behaviorSmokeAssertSame(1, $trackedRestore["summary"]["restored"], "Recovery fixture restores through ordinary safety checks.");
behaviorSmokeAssertSame("restored", appdataCleanupPlusReadOperationProgress("tracked-restore")["results"][0]["status"], "Restore records outcomes without retaining raw scan rows.");
behaviorSmokeAssertSame(false, isset(appdataCleanupPlusReadOperationProgress("tracked-restore")["results"][0]["row"]), "Operation recovery retains presentation fields only.");
behaviorSmokeAssertSame("recoverable fixture", file_get_contents($recoveryFixturePath . "/retained.txt"), "Progress tracking must preserve restored file bytes.");
$GLOBALS["acpTestDockerRecords"][] = array("Id" => "new-owner", "Names" => array("/new-owner"), "Mounts" => array(array("Type" => "bind", "Source" => $filesystemOrphanPath, "Destination" => "/config")));
$specificBlock = executeCandidateOperation(array($broadCandidate), $broadSettings, "delete");
behaviorSmokeAssertSame("blocked", $specificBlock["results"][0]["status"], "A specific mapping added after scanning must still block actual deletion.");
behaviorSmokeAssertTrue(is_dir($filesystemOrphanPath), "A newly owned folder must survive the action-time check.");
$GLOBALS["acpTestDockerRecords"] = $specificDockerRecords;
$guardSourceRoot = $stateRoot . "/filesystem-guard-source";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($guardSourceRoot . "/first"), "Filesystem guard fixture should create the first candidate.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($guardSourceRoot . "/second"), "Filesystem guard fixture should create the second candidate.");
putenv("APPDATA_CLEANUP_PLUS_FILESYSTEM_CANDIDATE_LIMIT=1");
$filesystemGuardMeta = array();
$guardedFilesystemMap = buildFilesystemCandidateMap(array(), array(), array(
  "manualAppdataSources" => array($guardSourceRoot)
), true, $filesystemGuardMeta);
putenv("APPDATA_CLEANUP_PLUS_FILESYSTEM_CANDIDATE_LIMIT");
behaviorSmokeAssertSame(1, count($guardedFilesystemMap), "Filesystem discovery guard should return bounded partial results.");
behaviorSmokeAssertSame(true, ! empty($filesystemGuardMeta["truncated"]), "Filesystem discovery guard should report truncation.");
$dashboardRows = isset($dashboard["payload"]["rows"]) && is_array($dashboard["payload"]["rows"]) ? $dashboard["payload"]["rows"] : array();
$templatedRow = behaviorSmokeFindRowByPath($dashboardRows, $templatedOrphanPath);
$zfsCaseRow = behaviorSmokeFindRowByPath($dashboardRows, $zfsCaseSensitivePath);
$filesystemRow = behaviorSmokeFindRowByPath($dashboardRows, $filesystemOrphanPath);
$liveRow = behaviorSmokeFindRowByPath($dashboardRows, $liveAppPath);
$nestedRootRow = behaviorSmokeFindRowByPath($dashboardRows, $nestedAppRoot);
$nestedTemplateRow = behaviorSmokeFindRowByPath($dashboardRows, $nestedTemplatePath);
$slashLiveRootRow = behaviorSmokeFindRowByPath($dashboardRows, $slashLiveRoot);
$slashLiveRow = behaviorSmokeFindRowByPath($dashboardRows, $slashLivePath);
$staleNestedEmptyParentRow = behaviorSmokeFindRowByPath($dashboardRows, $staleNestedEmptyParentPath);
$staleNestedNonEmptyParentRow = behaviorSmokeFindRowByPath($dashboardRows, $staleNestedNonEmptyParentPath);
$manualAliasTemplateRow = behaviorSmokeFindRowByPath($dashboardRows, $manualAliasTemplatePath);
$manualCustomFilesystemRow = behaviorSmokeFindRowByPath($dashboardRows, $manualCustomOrphanPath);
$manualUserAliasTemplateRow = behaviorSmokeFindRowByPath($dashboardRows, $manualUserAliasTemplatePath);
$outsideShareReviewRow = behaviorSmokeFindRowByPath($dashboardRows, $outsideShareReviewPath);
$vmDomainsRow = behaviorSmokeFindRowByPath($dashboardRows, $vmDomainsPath);
$vmTemplateRow = behaviorSmokeFindRowByPath($dashboardRows, $vmDomainTemplatePath);
$vmIsosRow = behaviorSmokeFindRowByPath($dashboardRows, $vmIsosPath);
$dockerManagedRow = behaviorSmokeFindRowByPath($dashboardRows, $dockerManagedRoot);
$dockerManagedTemplateRow = behaviorSmokeFindRowByPath($dashboardRows, $dockerManagedTemplatePath);
$libvirtParentRow = behaviorSmokeFindRowByPath($dashboardRows, $libvirtParentPath);
$recycleBinRow = behaviorSmokeFindRowByPath($dashboardRows, $recycleBinPath);
$lostFoundRow = behaviorSmokeFindRowByPath($dashboardRows, $lostFoundPath);
$quarantineRow = behaviorSmokeFindRowByPath($dashboardRows, $quarantinePath);
$composeProtectedRow = behaviorSmokeFindRowByPath($dashboardRows, $composeProtectedPath);
behaviorSmokeAssertTrue(is_array($templatedRow), "Template-backed orphan should be detected.");
behaviorSmokeAssertTrue(is_array($zfsCaseRow), "Case-sensitive ZFS-backed template orphan should be detected.");
behaviorSmokeAssertTrue(is_array($filesystemRow), "Filesystem-only orphan should be detected.");
behaviorSmokeAssertSame(null, $liveRow, "Installed appdata paths should not be surfaced as orphaned.");
behaviorSmokeAssertSame(null, $nestedRootRow, "Top-level share folders containing a nested tracked path should not be duplicated as filesystem orphans.");
behaviorSmokeAssertTrue(is_array($nestedTemplateRow), "Nested template-backed orphan should still be surfaced.");
behaviorSmokeAssertSame(null, $slashLiveRootRow, "Top-level parents should stay hidden while an active nested appdata mount still exists under them.");
behaviorSmokeAssertSame(null, $slashLiveRow, "A trailing slash difference between a saved template path and a live mount should not create a false orphan.");
behaviorSmokeAssertTrue(is_array($staleNestedEmptyParentRow), "Empty parents left behind after nested appdata paths disappear should be surfaced as discovery candidates.");
behaviorSmokeAssertSame(null, $staleNestedNonEmptyParentRow, "Non-empty parents with stale nested references should stay hidden in the initial safe implementation.");
behaviorSmokeAssertTrue(is_array($manualAliasTemplateRow), "Template-backed paths under manual appdata sources should be detected.");
behaviorSmokeAssertTrue(is_array($manualCustomFilesystemRow), "Manual appdata source roots should be scanned for filesystem orphans.");
behaviorSmokeAssertSame(null, $manualUserAliasTemplateRow, "Share-like alias live mounts should suppress matching template candidates.");
behaviorSmokeAssertTrue(is_array($outsideShareReviewRow), "Outside-share template-backed rows should still be detected for review.");
behaviorSmokeAssertSame(null, $vmDomainsRow, "VM Manager vdisk storage paths should be excluded from orphaned results.");
behaviorSmokeAssertSame(null, $vmTemplateRow, "Template-backed paths inside VM Manager storage should be excluded from orphaned results.");
behaviorSmokeAssertSame(null, $vmIsosRow, "VM Manager ISO storage paths should be excluded from orphaned results.");
behaviorSmokeAssertSame(null, $dockerManagedRow, "Docker managed storage paths should be excluded from orphaned results.");
behaviorSmokeAssertSame(null, $dockerManagedTemplateRow, "Template-backed paths inside Docker managed storage should be excluded from orphaned results.");
behaviorSmokeAssertSame(null, $libvirtParentRow, "Parents containing the configured libvirt path should be excluded from orphaned results.");
behaviorSmokeAssertSame(null, $recycleBinRow, ".Recycle.Bin should be excluded from filesystem orphan discovery.");
behaviorSmokeAssertSame(null, $lostFoundRow, "lost+found should be excluded from filesystem orphan discovery.");
behaviorSmokeAssertSame(null, $quarantineRow, "The plugin quarantine root should not be surfaced as a filesystem orphan.");
behaviorSmokeAssertSame(null, $composeProtectedRow, "Docker Compose Manager referenced appdata should not be surfaced as orphaned.");
behaviorSmokeAssertTrue(count(array_filter($dashboard["payload"]["scanMetrics"]["phases"], function($phase) {
  return isset($phase["name"]) && $phase["name"] === "compose_scan" && isset($phase["protectedPathCount"]) && (int)$phase["protectedPathCount"] > 0;
})) === 1, "Dashboard scan metrics should report Compose-protected appdata paths.");
behaviorSmokeAssertSame("template", $templatedRow["sourceKind"], "Template-backed rows should preserve their source kind.");
behaviorSmokeAssertSame("zfs", $templatedRow["storageKind"], "Mapped template-backed rows should resolve to ZFS dataset storage.");
behaviorSmokeAssertSame("docker_vm_nvme/" . $appdataShareName . "/templated-orphan", $templatedRow["datasetName"], "Mapped template-backed rows should expose the resolved ZFS dataset name.");
behaviorSmokeAssertSame(false, ! empty($templatedRow["policyLocked"]), "ZFS-backed template rows should not be policy-locked by a ZFS option.");
behaviorSmokeAssertSame(true, ! empty($templatedRow["canDelete"]), "ZFS-backed template rows should be actionable when ZFS datasets are enabled.");
behaviorSmokeAssertSame("docker_vm_nvme/" . $appdataShareName . "/Sonarr", $zfsCaseRow["datasetName"], "ZFS dataset resolution should preserve case-sensitive dataset names.");
behaviorSmokeAssertSame("filesystem", $filesystemRow["sourceKind"], "Filesystem-only rows should be marked as discovery candidates.");
behaviorSmokeAssertSame("filesystem", $staleNestedEmptyParentRow["sourceKind"], "Empty stale parent remnants should be surfaced as discovery candidates.");
behaviorSmokeAssertSame($appdataShareRoot, $filesystemRow["sourceDisplay"], "Filesystem-only rows should expose the configured source root.");
behaviorSmokeAssertSame($manualCustomSourceRoot, $manualCustomFilesystemRow["sourceDisplay"], "Manual-source discovery rows should expose the manual source root.");
behaviorSmokeAssertSame("safe", $staleNestedEmptyParentRow["risk"], "Empty stale parent remnants should stay safely actionable inside configured appdata roots.");
behaviorSmokeAssertSame("safe", $manualCustomFilesystemRow["risk"], "Manual appdata source rows should be treated as inside-source candidates.");
behaviorSmokeAssertSame(true, ! empty($manualCustomFilesystemRow["canDelete"]), "Manual appdata source rows should remain actionable.");
behaviorSmokeAssertSame(true, ! empty($staleNestedEmptyParentRow["canDelete"]), "Empty stale parent remnants should remain actionable.");
behaviorSmokeAssertSame("safe", $manualAliasTemplateRow["risk"], "Template-backed rows under configured appdata sources should not be mislabeled as outside-share review.");
behaviorSmokeAssertSame(true, ! empty($manualAliasTemplateRow["canDelete"]), "Template-backed rows under manual appdata sources should be actionable by default.");
behaviorSmokeAssertSame("safe", $outsideShareReviewRow["risk"], "Outside-share template rows should be treated as ready.");
behaviorSmokeAssertSame(false, ! empty($outsideShareReviewRow["policyLocked"]), "Outside-share rows should not start locked by a review gate.");
behaviorSmokeAssertSame(true, ! empty($outsideShareReviewRow["canDelete"]), "Outside-share rows should be actionable by default.");
behaviorSmokeAssertContains("Saved templates", $templatedRow["reason"], "Template-backed rows should explain their saved-template reference.");
behaviorSmokeAssertContains("no saved Docker template or installed container currently references it", $filesystemRow["reason"], "Filesystem-only rows should explain that they are unreferenced.");
behaviorSmokeAssertContains("empty parent folder", $staleNestedEmptyParentRow["reason"], "Empty stale parent remnants should explain why the direct child folder is now actionable.");
behaviorSmokeAssertContains($manualCustomSourceRoot, $manualCustomFilesystemRow["reason"], "Manual-source discovery rows should describe the source root that surfaced them.");
behaviorSmokeAssertSame($slashLivePath, normalizeUserPath($slashTemplatePath), "Path normalization should collapse trailing slashes on saved template paths.");
behaviorSmokeAssertTrue(! empty($templatedRow["statsPending"]), "Initial dashboard rows should mark heavy stats as pending for progressive hydration.");
$composeUncertainProjectDir = $composeProjectsFixtureDir . "/compose-uncertain";
// Issue #9: file-mode projects must filter their owned data without locking
// unrelated rows; missing targets must still lock the entire scan.
$composeFileBase = $appdataShareRoot . "/compose file mode";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($composeFileBase), "File-mode fixture directory should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($composeFileBase . "/db/data"), "Relative bind directory fixture should be created.");
file_put_contents($composeFileBase . "/db/init.sql", "fixture SQL");
$composeSelectedFile = $composeFileBase . "/docker-compose.prod.yml";
file_put_contents($composeFileBase . "/.env", "APPDATA_ROOT=" . $appdataShareRoot . "\n");
file_put_contents($composeSelectedFile, "services:\n  protected:\n    volumes:\n      - \${APPDATA_ROOT}/compose-owned:/config\n      - ./db/data:/var/lib/postgresql/data\n      - ./db/init.sql:/docker-entrypoint-initdb.d/init.sql:ro\n");
file_put_contents($composeFileBase . "/docker-compose.yml", "services:\n  unused:\n    volumes:\n      - \${MISSING}/unused:/config\n");
file_put_contents($composeProtectedProjectDir . "/indirect", $composeSelectedFile);
file_put_contents($composeProtectedProjectDir . "/indirect_mode", "file");
$composeFileDashboard = buildDashboardPayload();
$composeFileRows = $composeFileDashboard["payload"]["rows"];
behaviorSmokeAssertSame(null, behaviorSmokeFindRowByPath($composeFileRows, $composeProtectedPath), "File-mode owned data must not appear as orphaned.");
behaviorSmokeAssertSame(null, behaviorSmokeFindRowByPath($composeFileRows, $composeFileBase), "A project containing relative bind data must not appear as orphaned.");
behaviorSmokeAssertSame(null, behaviorSmokeFindRowByPath($composeFileRows, $composeFileBase . "/db"), "Relative bind parents must not appear as orphaned.");
$composeFileUnrelated = behaviorSmokeFindRowByPath($composeFileRows, $manualAliasTemplatePath);
behaviorSmokeAssertTrue(is_array($composeFileUnrelated) && !empty($composeFileUnrelated["canDelete"]) && empty($composeFileUnrelated["scanVerificationLocked"]), "Valid file-mode projects must leave unrelated candidates actionable.");
behaviorSmokeAssertSame(1, count(array_filter($composeFileDashboard["payload"]["scanMetrics"]["phases"], function($phase) {
  return $phase["name"] === "compose_scan" && $phase["projectCount"] === 1 && $phase["fileCount"] === 1 && !$phase["uncertain"];
})), "File-mode scan metrics must report the selected file without uncertainty.");
// A supported bind introduced after scanning must block the stale candidate.
file_put_contents($composeSelectedFile, "services:\n  protected:\n    volumes:\n      - ./db/data:/config\n      - " . $manualAliasTemplatePath . ":/late-owner\n");
$changedComposeAction = resolveCandidateForAction($composeFileUnrelated, getAppdataCleanupPlusSafetySettings(), "quarantine");
behaviorSmokeAssertSame(false, $changedComposeAction["ok"], "Changed Compose ownership must block a previously actionable candidate.");
behaviorSmokeAssertContains("stack now references", $changedComposeAction["message"], "Relative binds must not obscure a concrete action-time ownership conflict.");
unlink($composeSelectedFile);
clearstatcache();
$missingComposeAction = resolveCandidateForAction($composeFileUnrelated, getAppdataCleanupPlusSafetySettings(), "quarantine");
behaviorSmokeAssertSame(false, $missingComposeAction["ok"], "A selected file removed after scanning must block action-time revalidation.");
$missingComposeDashboard = buildDashboardPayload();
behaviorSmokeAssertTrue(count($missingComposeDashboard["payload"]["rows"]) > 0, "Missing file-mode targets must retain review rows.");
foreach ($missingComposeDashboard["payload"]["rows"] as $lockedComposeRow) {
  behaviorSmokeAssertTrue(!empty($lockedComposeRow["scanVerificationLocked"]) && empty($lockedComposeRow["canDelete"]), "Missing file-mode targets must lock every returned row.");
}
unlink($composeProtectedProjectDir . "/indirect");
unlink($composeProtectedProjectDir . "/indirect_mode");
behaviorSmokeRemoveTree($composeFileBase);
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($composeUncertainProjectDir), "Compose uncertain project fixture should be created.");
file_put_contents($composeUncertainProjectDir . "/compose.yaml", "services:\n  uncertain:\n    volumes:\n      - \${MISSING_APPDATA_ROOT}/compose-uncertain:/config\n");
$composeUncertainDashboard = buildDashboardPayload();
$composeUncertainRows = isset($composeUncertainDashboard["payload"]["rows"]) && is_array($composeUncertainDashboard["payload"]["rows"]) ? $composeUncertainDashboard["payload"]["rows"] : array();
$composeUncertainTemplatedRow = behaviorSmokeFindRowByPath($composeUncertainRows, $templatedOrphanPath);
behaviorSmokeAssertTrue(is_array($composeUncertainTemplatedRow), "Compose uncertainty scan should still return rows for review.");
behaviorSmokeAssertSame(true, ! empty($composeUncertainTemplatedRow["scanVerificationLocked"]), "Unresolved Compose bind mounts should lock cleanup actions for the scan.");
behaviorSmokeAssertContains("Docker Compose Manager", isset($composeUncertainDashboard["payload"]["scanWarningMessage"]) ? $composeUncertainDashboard["payload"]["scanWarningMessage"] : "", "Unresolved Compose bind mounts should explain the scan action lock.");
behaviorSmokeRemoveTree($composeUncertainProjectDir);
$templateActionResolution = resolveCandidateForAction(array(
  "path" => $manualAliasTemplatePath,
  "displayPath" => $manualAliasTemplatePath,
  "realPath" => (string)@realpath($manualAliasTemplatePath),
  "sourceKind" => "template",
  "sourceNames" => array("manual-template-only"),
  "targetPaths" => array("/opt/manual")
), getAppdataCleanupPlusSafetySettings(), "quarantine");
behaviorSmokeAssertSame(true, ! empty($templateActionResolution["ok"]), "Action-time validation should allow template-backed rows by default.");
$unverifiedRows = appdataCleanupPlusApplyDockerInventorySafetyToRows(array($filesystemRow));
behaviorSmokeAssertSame(true, appdataCleanupPlusDockerInventoryUnverified(true, array(), array("template" => array("HostDir" => $templatedOrphanPath))), "Docker inventory should be treated as unverified when Docker is running, no containers are returned, and templates exist.");
behaviorSmokeAssertSame(false, ! empty($unverifiedRows[0]["canDelete"]), "Unverified Docker inventory scans should disable filesystem cleanup actions.");
behaviorSmokeAssertSame(true, ! empty($unverifiedRows[0]["scanVerificationLocked"]), "Unverified Docker inventory scans should mark rows with a scan verification lock.");
behaviorSmokeAssertContains("ownership verification is incomplete", $unverifiedRows[0]["policyReason"], "Unverified Docker inventory locks should explain the inventory problem.");
$indexedStaleParentPath = $manualCustomSourceRoot . "/indexed-stale-parent";
$indexedLiveParentPath = $manualCustomSourceRoot . "/indexed-live-parent";
$indexedExactParentPath = $manualCustomSourceRoot . "/indexed-exact-parent";
$indexedTemplateVolumes = array();
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($indexedStaleParentPath), "Indexed stale-parent fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($indexedLiveParentPath . "/nested-0"), "Indexed live-parent nested fixture should be created.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($indexedExactParentPath), "Indexed exact-parent fixture should be created.");
for ( $index = 0; $index < 120; $index++ ) {
  $indexedTemplateVolumes["indexed-stale-" . $index] = array(
    "HostDir" => $indexedStaleParentPath . "/missing-" . $index
  );
  $indexedTemplateVolumes["indexed-live-" . $index] = array(
    "HostDir" => $indexedLiveParentPath . "/nested-" . $index
  );
}
$indexedTemplateVolumes["indexed-exact"] = array(
  "HostDir" => $indexedExactParentPath
);
$indexedFilesystemVolumes = buildFilesystemCandidateMap($indexedTemplateVolumes, array(), getAppdataCleanupPlusSafetySettings(), true);
behaviorSmokeAssertTrue(isset($indexedFilesystemVolumes[appdataCleanupPlusPathComparisonKey($indexedStaleParentPath)]), "Indexed filesystem discovery should still surface empty stale parents even with many nested references.");
behaviorSmokeAssertSame(false, isset($indexedFilesystemVolumes[appdataCleanupPlusPathComparisonKey($indexedLiveParentPath)]), "Indexed filesystem discovery should still hide parents that contain an existing nested reference.");
behaviorSmokeAssertSame(false, isset($indexedFilesystemVolumes[appdataCleanupPlusPathComparisonKey($indexedExactParentPath)]), "Indexed filesystem discovery should still hide direct-child folders that are referenced exactly.");
behaviorSmokeRemoveTree($indexedStaleParentPath);
behaviorSmokeRemoveTree($indexedLiveParentPath);
behaviorSmokeRemoveTree($indexedExactParentPath);
$outsideShareActionResolution = resolveCandidateForAction(array(
  "path" => $outsideShareReviewPath,
  "displayPath" => $outsideShareReviewPath,
  "realPath" => (string)@realpath($outsideShareReviewPath)
), getAppdataCleanupPlusSafetySettings(), "quarantine");
behaviorSmokeAssertSame(true, ! empty($outsideShareActionResolution["ok"]), "Outside-share rows should be actionable by default.");
$dashboardRescan = buildDashboardPayload();
$rescannedOutsideShareRow = behaviorSmokeFindRowByPath(isset($dashboardRescan["payload"]["rows"]) ? $dashboardRescan["payload"]["rows"] : array(), $outsideShareReviewPath);
behaviorSmokeAssertTrue(is_array($rescannedOutsideShareRow), "Outside-share rows should still be present after a rescan.");
behaviorSmokeAssertSame(false, ! empty($rescannedOutsideShareRow["policyLocked"]), "Rescanning should keep outside-share rows ready.");
$manualSourceActionResolution = resolveCandidateForAction(array(
  "path" => $manualCustomOrphanPath,
  "displayPath" => $manualCustomOrphanPath,
  "realPath" => (string)@realpath($manualCustomOrphanPath)
), getAppdataCleanupPlusSafetySettings(), "quarantine");
behaviorSmokeAssertSame(true, ! empty($manualSourceActionResolution["ok"]), "Paths inside manual appdata sources should stay actionable.");
$zfsPermanentDeleteDisabledResolution = resolveCandidateForAction(array(
  "path" => $templatedOrphanPath,
  "displayPath" => $templatedOrphanPath,
  "realPath" => (string)@realpath($templatedOrphanPath),
  "storageKind" => "zfs",
  "datasetName" => "docker_vm_nvme/" . $appdataShareName . "/templated-orphan"
), getAppdataCleanupPlusSafetySettings(), "delete");
behaviorSmokeAssertSame(false, ! empty($zfsPermanentDeleteDisabledResolution["ok"]), "ZFS-backed delete should stay blocked while permanent delete mode is disabled.");
behaviorSmokeAssertContains("Permanent delete mode is disabled", $zfsPermanentDeleteDisabledResolution["message"], "Delete actions should still respect the global permanent delete toggle before ZFS dataset destroy can run.");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => false,
  "enableZfsDatasetDelete" => true,
  "manualAppdataSources" => array(
    $manualAliasSourceRoot,
    $manualCustomSourceRoot
  ),
  "zfsPathMappings" => array(
    array(
      "shareRoot" => $appdataShareRoot,
      "datasetRoot" => $zfsDatasetRoot
    )
  ),
  "defaultQuarantinePurgeDays" => 0
)), "Permanent delete should stay disabled before action-time checks.");
$zfsQuarantineBlockedResolution = resolveCandidateForAction(array(
  "path" => $templatedOrphanPath,
  "displayPath" => $templatedOrphanPath,
  "realPath" => (string)@realpath($templatedOrphanPath),
  "storageKind" => "zfs",
  "datasetName" => "docker_vm_nvme/" . $appdataShareName . "/templated-orphan"
), getAppdataCleanupPlusSafetySettings(), "quarantine");
behaviorSmokeAssertSame(false, ! empty($zfsQuarantineBlockedResolution["ok"]), "ZFS-backed rows should not support quarantine mode.");
behaviorSmokeAssertContains("cannot be quarantined", $zfsQuarantineBlockedResolution["message"], "ZFS-backed quarantine blocks should explain the delete-only workflow.");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => true,
  "enableZfsDatasetDelete" => true,
  "manualAppdataSources" => array(
    $manualAliasSourceRoot,
    $manualCustomSourceRoot
  ),
  "zfsPathMappings" => array(
    array(
      "shareRoot" => $appdataShareRoot,
      "datasetRoot" => $zfsDatasetRoot
    )
  ),
  "defaultQuarantinePurgeDays" => 0
)), "Permanent delete should be enabled before the ZFS delete workflow.");
$zfsDeleteReadyResolution = resolveCandidateForAction(array(
  "path" => $templatedOrphanPath,
  "displayPath" => $templatedOrphanPath,
  "realPath" => (string)@realpath($templatedOrphanPath),
  "storageKind" => "zfs",
  "datasetName" => "docker_vm_nvme/" . $appdataShareName . "/templated-orphan"
), getAppdataCleanupPlusSafetySettings(), "delete");
behaviorSmokeAssertSame(true, ! empty($zfsDeleteReadyResolution["ok"]), "ZFS-backed rows should become actionable in permanent delete mode.");
$zfsPreviewExecution = executeCandidateOperation(array(array(
  "id" => "templated-zfs",
  "name" => "templated-orphan",
  "path" => $templatedOrphanPath,
  "displayPath" => $templatedOrphanPath,
  "realPath" => (string)@realpath($templatedOrphanPath),
  "storageKind" => "zfs",
  "datasetName" => "docker_vm_nvme/" . $appdataShareName . "/templated-orphan"
)), getAppdataCleanupPlusSafetySettings(), "preview_delete");
behaviorSmokeAssertSame("ready", $zfsPreviewExecution["results"][0]["status"], "ZFS delete previews should report ready when the dataset can be destroyed.");
behaviorSmokeAssertSame(false, ! empty($zfsPreviewExecution["results"][0]["recursive"]), "Standard ZFS dataset previews should avoid recursive destroy when it is not required.");
behaviorSmokeAssertSame("", (string)$zfsPreviewExecution["results"][0]["zfsImpactSummary"], "Standard ZFS previews should not report recursive impact when it is not needed.");
$zfsRecursivePreviewExecution = executeCandidateOperation(array(array(
  "id" => "sonarr-zfs",
  "name" => "Sonarr",
  "path" => $zfsCaseSensitivePath,
  "displayPath" => $zfsCaseSensitivePath,
  "realPath" => (string)@realpath($zfsCaseSensitivePath),
  "storageKind" => "zfs",
  "datasetName" => "docker_vm_nvme/" . $appdataShareName . "/Sonarr"
)), getAppdataCleanupPlusSafetySettings(), "preview_delete");
behaviorSmokeAssertSame(true, ! empty($zfsRecursivePreviewExecution["results"][0]["recursive"]), "Recursive ZFS previews should surface when the dataset requires -r.");
behaviorSmokeAssertContains("Recursive destroy will also remove", $zfsRecursivePreviewExecution["results"][0]["zfsImpactSummary"], "Recursive ZFS previews should summarize descendant impact.");
behaviorSmokeAssertSame(1, (int)$zfsRecursivePreviewExecution["results"][0]["zfsChildDatasetCount"], "Recursive ZFS previews should count child datasets.");
behaviorSmokeAssertSame(2, (int)$zfsRecursivePreviewExecution["results"][0]["zfsSnapshotCount"], "Recursive ZFS previews should count affected snapshots.");
behaviorSmokeAssertContains("library", implode(",", $zfsRecursivePreviewExecution["results"][0]["zfsChildDatasets"]), "Recursive ZFS previews should list child datasets.");
behaviorSmokeAssertContains("@keep", implode(",", $zfsRecursivePreviewExecution["results"][0]["zfsSnapshots"]), "Recursive ZFS previews should list affected snapshots.");
$zfsRecursiveDetailPayload = appdataCleanupPlusBuildCandidateDetailPayload(array(
  "id" => "sonarr-zfs",
  "path" => $zfsCaseSensitivePath,
  "displayPath" => $zfsCaseSensitivePath
), getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(true, ! empty($zfsRecursiveDetailPayload["zfsPreviewLoaded"]), "Row detail payloads should preload the current ZFS destroy preview for dataset-backed rows.");
behaviorSmokeAssertSame(true, ! empty($zfsRecursiveDetailPayload["zfsRecursiveDestroy"]), "Row detail payloads should surface when recursive destroy is required.");
behaviorSmokeAssertSame(1, (int)$zfsRecursiveDetailPayload["zfsChildDatasetCount"], "Row detail payloads should surface child dataset counts.");
behaviorSmokeAssertSame(2, (int)$zfsRecursiveDetailPayload["zfsSnapshotCount"], "Row detail payloads should surface snapshot counts.");
$zfsMappedNonExactDetailPayload = appdataCleanupPlusBuildCandidateDetailPayload(array(
  "id" => "nested-non-zfs",
  "path" => $nestedTemplatePath,
  "displayPath" => $nestedTemplatePath
), getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame("mapped_no_exact_mountpoint", (string)$zfsMappedNonExactDetailPayload["zfsResolutionKind"], "Mapped non-ZFS rows should expose why they did not resolve to an exact dataset.");
behaviorSmokeAssertSame($appdataShareRoot, (string)$zfsMappedNonExactDetailPayload["zfsMatchedShareRoot"], "Mapped non-ZFS row details should expose the matched share root.");
behaviorSmokeAssertSame($zfsDatasetRoot, (string)$zfsMappedNonExactDetailPayload["zfsMatchedDatasetRoot"], "Mapped non-ZFS row details should expose the matched dataset root.");
behaviorSmokeAssertContains($zfsDatasetRoot, implode(",", $zfsMappedNonExactDetailPayload["zfsResolutionVariants"]), "Mapped non-ZFS row details should expose the checked dataset-side paths.");
$zfsBusyPreviewExecution = executeCandidateOperation(array(array(
  "id" => "busy-zfs",
  "name" => "Busy",
  "path" => $zfsBusyPath,
  "displayPath" => $zfsBusyPath,
  "realPath" => (string)@realpath($zfsBusyPath),
  "storageKind" => "zfs",
  "datasetName" => "docker_vm_nvme/" . $appdataShareName . "/Busy"
)), getAppdataCleanupPlusSafetySettings(), "preview_delete");
behaviorSmokeAssertSame("error", $zfsBusyPreviewExecution["results"][0]["status"], "Busy ZFS dataset previews should fail instead of escalating to recursive destroy.");
behaviorSmokeAssertSame(false, ! empty($zfsBusyPreviewExecution["results"][0]["recursive"]), "Busy ZFS dataset previews should not mark recursive destroy as available.");
behaviorSmokeAssertContains("dataset is busy", $zfsBusyPreviewExecution["results"][0]["message"], "Busy ZFS dataset previews should preserve the original dry-run failure.");
$GLOBALS["acpTestDockerRecords"][] = array("Id" => "zfs-broad-viewer", "Names" => array("/zfs-broad-viewer"), "Mounts" => array(array("Type" => "bind", "Source" => "/mnt/user", "Destination" => "/host")));
$zfsDeleteExecution = executeCandidateOperation(array(array(
  "id" => "templated-zfs",
  "name" => "templated-orphan",
  "path" => $templatedOrphanPath,
  "displayPath" => $templatedOrphanPath,
  "realPath" => (string)@realpath($templatedOrphanPath),
  "storageKind" => "zfs",
  "datasetName" => "docker_vm_nvme/" . $appdataShareName . "/templated-orphan"
)), getAppdataCleanupPlusSafetySettings(), "delete", array("zfsReviewScopes" => $zfsPreviewExecution["zfsReviewScopes"]));
behaviorSmokeAssertSame("deleted", $zfsDeleteExecution["results"][0]["status"], "ZFS-backed deletes should report deleted when the dataset destroy succeeds.");
behaviorSmokeAssertSame(false, is_dir($templatedOrphanPath), "Successful ZFS-backed deletes should remove the mapped share path.");
array_pop($GLOBALS["acpTestDockerRecords"]);
// An independently mounted fifth child must not escape the four-row UI preview.
$recursiveDataset = "docker_vm_nvme/" . $appdataShareName . "/Sonarr";
$recursiveCandidate = array("path" => $zfsCaseSensitivePath, "datasetName" => $recursiveDataset);
$inventoryFile = $stateRoot . "/zfs-inventory.json";
$destroyLog = $stateRoot . "/zfs-destroy.log";
$parentInventory = array($recursiveDataset . "\tfilesystem\t" . $zfsDatasetRoot . "/Sonarr");
for ($child = 1; $child <= 4; $child++) {
  $childPath = $zfsDatasetRoot . "/Sonarr/child-" . $child;
  ensureAppdataCleanupPlusDirectory($childPath);
  $parentInventory[] = $recursiveDataset . "/child-" . $child . "\tfilesystem\t" . $childPath;
}
putenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_INVENTORY_FILE=" . $inventoryFile);
putenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_DESTROY_LOG=" . $destroyLog);
$unsafeInventories = array(
  array_merge($parentInventory, array($recursiveDataset . "/external\tfilesystem\t" . $manualAliasLivePath)),
  array_merge($parentInventory, array($recursiveDataset . "/compose\tfilesystem\t" . $appdataShareRoot . "/compose-owned")),
  array_merge($parentInventory, array($recursiveDataset . "/vm\tfilesystem\t" . $vmDomainTemplatePath)),
  array_merge($parentInventory, array($recursiveDataset . "/root\tfilesystem\t" . $appdataShareRoot)),
  array_merge($parentInventory, array($recursiveDataset . "/volume\tvolume\t-")),
  array_merge($parentInventory, array($recursiveDataset . "/unmounted\tfilesystem\tnone")),
  array_merge($parentInventory, array($recursiveDataset . "/legacy\tfilesystem\tlegacy")),
  array_merge($parentInventory, array("malformed")),
  array($recursiveDataset . "/child\tfilesystem\t" . $zfsDatasetRoot . "/Sonarr/library"),
  array(),
  null
);
foreach ($unsafeInventories as $inventory) {
  file_put_contents($inventoryFile, json_encode($inventory));
  foreach (array("preview_delete", "delete") as $operation) {
    $attempt = executeCandidateOperation(array($recursiveCandidate), getAppdataCleanupPlusSafetySettings(), $operation);
    behaviorSmokeAssertTrue(in_array($attempt["results"][0]["status"], array("error", "blocked"), true), "Unsafe or unverifiable recursive children must block preview and deletion.");
  }
  behaviorSmokeAssertSame(false, appdataCleanupPlusDestroyZfsDataset($recursiveDataset, true, getAppdataCleanupPlusSafetySettings(), $zfsCaseSensitivePath, $zfsDatasetRoot . "/Sonarr")["ok"], "The final destroy boundary must independently revalidate descendants.");
  behaviorSmokeAssertSame(false, is_file($destroyLog), "Blocked recursion must never invoke the destructive ZFS command.");
  behaviorSmokeAssertTrue(is_dir($zfsCaseSensitivePath), "Blocked recursion must preserve the selected dataset.");
}
// A previously safe preview must not authorize a child newly owned at confirmation.
file_put_contents($inventoryFile, json_encode($parentInventory));
$scopeMounts = array_diff_key($baseZfsMounts, array($zfsDatasetRoot . "/Sonarr/library" => true));
foreach ($parentInventory as $line) {
  list($name, , $mount) = explode("\t", $line);
  $scopeMounts[$mount] = $name;
}
$GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO"] = acpFixtureMountInfo($scopeMounts);
$verifiedScope = appdataCleanupPlusPreviewZfsDatasetDestroy($recursiveDataset);
behaviorSmokeAssertSame(true, $verifiedScope["ok"], "Verified unowned children remain previewable.");
$GLOBALS["acpTestDockerRecords"][] = array("Id" => "late-owner", "Names" => array("/late-owner"), "Mounts" => array(array("Type" => "bind", "Source" => $zfsDatasetRoot . "/Sonarr/child-4", "Destination" => "/config")));
behaviorSmokeAssertSame(false, appdataCleanupPlusDestroyZfsDataset($recursiveDataset, true, getAppdataCleanupPlusSafetySettings(), $zfsCaseSensitivePath, $zfsDatasetRoot . "/Sonarr", $verifiedScope["scopeDigest"])["ok"], "A new owner after preview must block the actual destroy.");
behaviorSmokeAssertSame(false, is_file($destroyLog), "Late ownership must prevent the destructive command.");
array_pop($GLOBALS["acpTestDockerRecords"]);
putenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_INVENTORY_FILE");
putenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_DESTROY_LOG");
$GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO"] = acpFixtureMountInfo($baseZfsMounts);
$zfsRecursiveDeleteExecution = executeCandidateOperation(array(array(
  "id" => "sonarr-zfs",
  "name" => "Sonarr",
  "path" => $zfsCaseSensitivePath,
  "displayPath" => $zfsCaseSensitivePath,
  "realPath" => (string)@realpath($zfsCaseSensitivePath),
  "storageKind" => "zfs",
  "datasetName" => "docker_vm_nvme/" . $appdataShareName . "/Sonarr"
)), getAppdataCleanupPlusSafetySettings(), "delete", array("zfsReviewScopes" => $zfsRecursivePreviewExecution["zfsReviewScopes"]));
behaviorSmokeAssertSame("deleted", $zfsRecursiveDeleteExecution["results"][0]["status"], "Recursive ZFS-backed deletes should still report deleted when the dataset destroy succeeds.");
behaviorSmokeAssertSame(true, ! empty($zfsRecursiveDeleteExecution["results"][0]["recursive"]), "Recursive ZFS-backed deletes should report that -r was used.");
behaviorSmokeAssertContains("Recursive destroy will also remove", $zfsRecursiveDeleteExecution["results"][0]["zfsImpactSummary"], "Recursive ZFS-backed deletes should preserve recursive impact details in the results.");
behaviorSmokeAssertSame(false, is_dir($zfsCaseSensitivePath), "Recursive ZFS-backed deletes should remove the case-sensitive share path.");
$postDeleteDashboard = buildDashboardPayload();
behaviorSmokeAssertSame(null, behaviorSmokeFindRowByPath(isset($postDeleteDashboard["payload"]["rows"]) ? $postDeleteDashboard["payload"]["rows"] : array(), $templatedOrphanPath), "Deleted ZFS-backed rows should disappear after a rescan.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($templatedOrphanPath), "Templated orphan fixture should be recreated after ZFS delete testing.");
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($zfsCaseSensitivePath), "Case-sensitive ZFS fixture should be recreated after ZFS delete testing.");
$defaultPurgeCandidatePath = $appdataShareRoot . "/default-purge-candidate";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($defaultPurgeCandidatePath), "Default purge candidate fixture should be created.");
file_put_contents($defaultPurgeCandidatePath . "/destructive-purge.txt", "delete me");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => false,
  "defaultQuarantinePurgeDays" => 30
)), "Default purge timer settings should be saved before quarantine.");
$defaultPurgeResult = quarantineCandidatePath(array(
  "name" => "default-purge-candidate",
  "sourceKind" => "filesystem",
  "sourceLabel" => "Discovery",
  "sourceDisplay" => "Appdata share scan",
  "reason" => "Default purge timer fixture."
), $defaultPurgeCandidatePath, getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(true, ! empty($defaultPurgeResult["ok"]), "Quarantine moves should succeed when testing the default purge timer.");
$defaultPurgeRegistry = getAppdataCleanupPlusQuarantineRegistry();
$defaultPurgeRecord = null;
foreach ( $defaultPurgeRegistry as $record ) {
  if ( isset($record["sourcePath"]) && $record["sourcePath"] === $defaultPurgeCandidatePath ) {
    $defaultPurgeRecord = normalizeAppdataCleanupPlusQuarantineRecord($record);
    break;
  }
}
behaviorSmokeAssertTrue(is_array($defaultPurgeRecord), "Newly quarantined entries should be written to the quarantine registry.");
behaviorSmokeAssertTrue($defaultPurgeRecord["purgeAt"] !== "", "Newly quarantined entries should inherit the configured default purge timer.");
behaviorSmokeAssertTrue(strtotime($defaultPurgeRecord["purgeAt"]) > time(), "Default quarantine purge timers should be scheduled in the future.");
behaviorSmokeAssertSame(false, is_dir($defaultPurgeCandidatePath), "Quarantining the manual purge fixture should remove its original source path.");
behaviorSmokeAssertTrue(is_file($defaultPurgeRecord["destination"] . "/destructive-purge.txt"), "The manual purge fixture should retain its contents while quarantined.");
appdataCleanupPlusInitializeOperationProgress("tracked-purge", "purge", 1);
$manualPurgeExecution = executeQuarantineManagerAction(array($defaultPurgeRecord), "purge", array("operationProgressId" => "tracked-purge"));
behaviorSmokeAssertSame("purged", appdataCleanupPlusReadOperationProgress("tracked-purge")["results"][0]["status"], "Manual purge records its terminal item outcome.");
behaviorSmokeAssertSame("purge", $manualPurgeExecution["action"], "Manual manager purge should preserve the purge action through dispatch.");
behaviorSmokeAssertSame(1, (int)$manualPurgeExecution["summary"]["purged"], "Manual manager purge should report one destructively purged folder.");
behaviorSmokeAssertSame(false, is_dir($defaultPurgeRecord["destination"]), "Manual manager purge should delete the exact quarantined folder.");
behaviorSmokeAssertSame(false, is_dir($defaultPurgeCandidatePath), "Manual manager purge must not restore or recreate the original appdata folder.");
$manualPurgeRegistryAfter = recoverMissingAppdataCleanupPlusQuarantineRecords();
behaviorSmokeAssertSame(false, isset($manualPurgeRegistryAfter[$defaultPurgeRecord["id"]]), "Manual manager purge must remove the registry record without recovering it.");
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array(
  "enablePermanentDelete" => false,
  "defaultQuarantinePurgeDays" => 0
)), "Default purge timer settings should reset after quarantine testing.");

$recoveredMarkerSourcePath = $appdataShareRoot . "/recovered marker source";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($recoveredMarkerSourcePath), "Marker-backed recovery source fixture should be created.");
$recoveredMarkerQuarantineResult = quarantineCandidatePath(array(
  "name" => "recovered marker source",
  "sourceKind" => "filesystem",
  "sourceLabel" => "Discovery",
  "sourceDisplay" => "Appdata share scan",
  "reason" => "Marker-backed quarantine recovery fixture."
), $recoveredMarkerSourcePath, getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(true, ! empty($recoveredMarkerQuarantineResult["ok"]), "Marker-backed quarantine recovery fixture should be quarantined.");
$recoveredMarkerDestination = $recoveredMarkerQuarantineResult["destination"];
behaviorSmokeAssertTrue(is_file(appdataCleanupPlusQuarantineEntryMarkerFile($recoveredMarkerDestination)), "New quarantined folders should write an on-disk recovery marker.");
@unlink(appdataCleanupPlusQuarantineRegistryFile());
@unlink(appdataCleanupPlusSafetySettingsFile());
$recoveredMarkerPayload = buildQuarantineManagerPayload(true);
$recoveredMarkerEntry = null;
foreach ( $recoveredMarkerPayload["entries"] as $entry ) {
  if ( isset($entry["destination"]) && $entry["destination"] === $recoveredMarkerDestination ) {
    $recoveredMarkerEntry = $entry;
    break;
  }
}
behaviorSmokeAssertTrue(is_array($recoveredMarkerEntry), "The quarantine manager should recover marker-backed entries from disk when plugin state is reset.");
behaviorSmokeAssertSame("marker", $recoveredMarkerEntry["recoveryOrigin"], "Marker recovery provenance should remain visible.");
behaviorSmokeAssertSame("ready", $recoveredMarkerEntry["restoreStatus"], "An available restore path should be labeled ready.");
ensureAppdataCleanupPlusDirectory($recoveredMarkerSourcePath);
$conflictStatusPayload = buildQuarantineManagerPayload(true);
behaviorSmokeAssertSame("conflict", $conflictStatusPayload["entries"][0]["restoreStatus"], "An existing original location should show a restore conflict.");
rmdir($recoveredMarkerSourcePath);
$missingReviewRecord = $recoveredMarkerEntry;
$missingReviewRecord["id"] = "missing-review-fixture";
$missingReviewRecord["destination"] .= "-unavailable";
registerAppdataCleanupPlusQuarantineRecord($missingReviewRecord);
buildQuarantineManagerPayload(false);
$missingReviewPayload = buildQuarantineManagerPayload(true);
$missingReviewEntries = array_values(array_filter($missingReviewPayload["entries"], function($entry) { return $entry["id"] === "missing-review-fixture"; }));
behaviorSmokeAssertSame("missing", $missingReviewEntries[0]["restoreStatus"], "Missing quarantine storage must remain visible after summary loading.");
behaviorSmokeAssertTrue(isset(getAppdataCleanupPlusQuarantineRegistry()["missing-review-fixture"]), "Reviewing unavailable quarantine storage must retain its tracking record.");
behaviorSmokeAssertSame(false, resolveTrackedQuarantineEntries(array("missing-review-fixture"))["ok"], "Missing review records must not become actionable.");
removeAppdataCleanupPlusQuarantineRecord("missing-review-fixture");
behaviorSmokeAssertSame($recoveredMarkerSourcePath, $recoveredMarkerEntry["sourcePath"], "Marker-backed recovery should preserve the exact original source path.");
behaviorSmokeAssertSame(1, (int)$recoveredMarkerPayload["summary"]["count"], "Recovered marker-backed entries should repopulate the quarantine summary.");
$recoveredMarkerPayloadAgain = buildQuarantineManagerPayload(true);
behaviorSmokeAssertSame(1, (int)$recoveredMarkerPayloadAgain["summary"]["count"], "Recovered marker-backed entries should not be duplicated on repeated manager loads.");
behaviorSmokeAssertSame(1, count(getAppdataCleanupPlusQuarantineRegistry()), "Recovered marker-backed entries should be written back into the quarantine registry.");
$recoveredMarkerRestoreResult = restoreTrackedQuarantineEntry($recoveredMarkerEntry);
behaviorSmokeAssertSame("restored", $recoveredMarkerRestoreResult["status"], "Recovered marker-backed entries should remain restorable.");
behaviorSmokeAssertTrue(is_dir($recoveredMarkerSourcePath), "Recovered marker-backed restores should return the folder to its original path.");
behaviorSmokeAssertSame(false, file_exists(appdataCleanupPlusQuarantineEntryMarkerFile($recoveredMarkerSourcePath)), "Restore should remove the on-disk recovery marker from the restored folder.");

$legacyRecoveredSourcePath = $appdataShareRoot . "/legacy-recovery";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($legacyRecoveredSourcePath), "Legacy recovery source fixture should be created.");
$legacyRecoveredQuarantineResult = quarantineCandidatePath(array(
  "name" => "legacy-recovery",
  "sourceKind" => "filesystem",
  "sourceLabel" => "Discovery",
  "sourceDisplay" => "Appdata share scan",
  "reason" => "Legacy quarantine recovery fixture."
), $legacyRecoveredSourcePath, getAppdataCleanupPlusSafetySettings());
behaviorSmokeAssertSame(true, ! empty($legacyRecoveredQuarantineResult["ok"]), "Legacy recovery fixture should be quarantined.");
$legacyRecoveredDestination = $legacyRecoveredQuarantineResult["destination"];
@unlink(appdataCleanupPlusQuarantineEntryMarkerFile($legacyRecoveredDestination));
@unlink(appdataCleanupPlusQuarantineRegistryFile());
@unlink(appdataCleanupPlusSafetySettingsFile());
$legacyRecoveredPayload = buildQuarantineManagerPayload(true);
$legacyRecoveredEntry = null;
foreach ( $legacyRecoveredPayload["entries"] as $entry ) {
  if ( isset($entry["destination"]) && $entry["destination"] === $legacyRecoveredDestination ) {
    $legacyRecoveredEntry = $entry;
    break;
  }
}
behaviorSmokeAssertTrue(is_array($legacyRecoveredEntry), "The quarantine manager should recover legacy quarantine folders from their on-disk layout when the registry is missing.");
behaviorSmokeAssertSame($legacyRecoveredSourcePath, $legacyRecoveredEntry["sourcePath"], "Legacy recovery should reconstruct the original source path from the quarantine layout.");
behaviorSmokeAssertSame("Recovered", $legacyRecoveredEntry["sourceLabel"], "Legacy recovery should identify entries recovered from quarantine storage.");
behaviorSmokeAssertSame(1, (int)$legacyRecoveredPayload["summary"]["count"], "Legacy recovery should repopulate the quarantine summary.");
$legacyRecoveredPurgeResult = purgeTrackedQuarantineEntry($legacyRecoveredEntry);
behaviorSmokeAssertSame("blocked", $legacyRecoveredPurgeResult["status"], "Unmarked legacy recovery must not invent purge authorization.");
behaviorSmokeAssertTrue(is_dir($legacyRecoveredDestination), "Unverified legacy data must remain available for restore.");
$legacyRecoveredRestoreResult = restoreTrackedQuarantineEntry($legacyRecoveredEntry);
behaviorSmokeAssertSame("restored", $legacyRecoveredRestoreResult["status"], "Unmarked legacy data should remain restorable to its safe original path.");

// The pool and user share are aliases for ownership, but have distinct mount
// IDs for rename even when they have the same device number.
$poolQuarantineSource = $manualAliasSourceRoot . "/pool-quarantine";
$poolQuarantineRoot = $manualAliasSourceRoot . "/.appdata-cleanup-plus-quarantine";
$shareQuarantineRoot = $appdataShareRoot . "/.appdata-cleanup-plus-quarantine";
behaviorSmokeAssertTrue(mkdir($poolQuarantineSource), "Direct-pool quarantine source should exist.");
file_put_contents($poolQuarantineSource . "/keep.txt", "pool-owned data");
$poolCandidate = array("name" => "pool-quarantine", "path" => $poolQuarantineSource, "realPath" => realpath($poolQuarantineSource));
$baseSettings = getAppdataCleanupPlusSafetySettings();
$poolSettings = array_merge($baseSettings, array("manualAppdataSources" => array($manualAliasSourceRoot)));
behaviorSmokeAssertSame(array($appdataShareRoot), getAppdataCleanupPlusConfiguredSourceRoots($poolSettings), "Manual alias remains deduplicated for discovery and ownership.");
$sharePath = str_replace(" ", '\040', appdataCleanupPlusCanonicalizePath(realpath($appdataShareRoot)));
$GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO"] =
  "36 25 0:32 / / rw - ext4 /dev/root rw\n" .
  "37 36 0:32 / " . $sharePath . " rw - ext4 /dev/root rw\n" .
  "38 36 0:32 / /mnt/fcache rw - ext4 /dev/root rw\n";
$shareDirectoriesBefore = scandir($shareQuarantineRoot);
$registryBefore = getAppdataCleanupPlusQuarantineRegistry();
$crossPreview = executeCandidateOperation(array($poolCandidate), $baseSettings, "preview_quarantine")["results"][0];
$crossMove = executeCandidateOperation(array($poolCandidate), $baseSettings, "quarantine")["results"][0];
behaviorSmokeAssertSame("error", $crossPreview["status"], "Cross-mount preview must fail before preparing a destination.");
behaviorSmokeAssertSame("error", $crossMove["status"], "Cross-mount execution must reject the same plan.");
behaviorSmokeAssertSame($crossPreview["message"], $crossMove["message"], "Preview and execution should explain the same-mount requirement.");
behaviorSmokeAssertContains("same mounted filesystem", $crossMove["message"], "A mount mismatch should receive an actionable explanation.");
behaviorSmokeAssertSame($shareDirectoriesBefore, scandir($shareQuarantineRoot), "Cross-mount rejection must create no destination directories.");
behaviorSmokeAssertSame($registryBefore, getAppdataCleanupPlusQuarantineRegistry(), "Cross-mount rejection must leave the registry intact.");
behaviorSmokeAssertSame("pool-owned data", file_get_contents($poolQuarantineSource . "/keep.txt"), "Rejected quarantine must preserve source bytes.");

behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings($poolSettings), "Direct pool root should persist for recovery.");
behaviorSmokeAssertTrue(symlink($stateRoot, $poolQuarantineRoot), "Place a symlink at the planned quarantine root.");
$unsafeMove = executeCandidateOperation(array($poolCandidate), $poolSettings, "quarantine")["results"][0];
behaviorSmokeAssertSame("error", $unsafeMove["status"], "A quarantine-root symlink must block the move.");
behaviorSmokeAssertSame("pool-owned data", file_get_contents($poolQuarantineSource . "/keep.txt"), "A destination symlink must leave the source intact.");
unlink($poolQuarantineRoot);
$poolPreview = executeCandidateOperation(array($poolCandidate), $poolSettings, "preview_quarantine")["results"][0];
behaviorSmokeAssertSame("ready", $poolPreview["status"], "A direct-pool destination can be previewed on its exact mount.");
behaviorSmokeAssertTrue(startsWith($poolPreview["destination"], $poolQuarantineRoot . "/"), "Preview uses the saved pool root omitted from effective sources.");
behaviorSmokeAssertSame(false, is_dir($poolQuarantineRoot), "A successful preview must not create the quarantine root.");
$poolMove = executeCandidateOperation(array($poolCandidate), $poolSettings, "quarantine")["results"][0];
behaviorSmokeAssertSame("quarantined", $poolMove["status"], "Quarantine should rename the directory on the same mount.");
behaviorSmokeAssertTrue($poolMove["metadataSaved"], "Quarantine must write the registry and recovery marker.");
behaviorSmokeAssertSame("pool-owned data", file_get_contents($poolMove["destination"] . "/keep.txt"), "Same-mount rename preserves the file bytes.");
behaviorSmokeAssertSame(false, is_dir($poolQuarantineSource), "Successful quarantine moves the original directory.");
behaviorSmokeAssertSame(false, classifyAppdataCandidate($poolMove["destination"], $poolSettings)["canDelete"], "Quarantine paths remain protected from candidate cleanup.");

// A reload with only the marker must rediscover the physical path.
unlink(appdataCleanupPlusQuarantineRegistryFile());
$poolEntries = buildQuarantineManagerPayload(true)["entries"];
behaviorSmokeAssertSame(1, count($poolEntries), "Marker recovery finds the pool entry exactly once.");
behaviorSmokeAssertSame($poolQuarantineSource, $poolEntries[0]["sourcePath"], "Marker recovery preserves the original pool path.");
behaviorSmokeAssertSame($poolMove["destination"], $poolEntries[0]["destination"], "Marker recovery preserves the exact quarantine location.");
behaviorSmokeAssertSame("marker", $poolEntries[0]["recoveryOrigin"], "Recovered entries retain marker provenance.");
behaviorSmokeAssertSame("", $poolEntries[0]["purgeAt"], "Marker recovery does not rearm a purge.");
behaviorSmokeAssertSame("restored", restoreTrackedQuarantineEntry($poolEntries[0])["status"], "A reloaded pool entry must restore to the original mount.");
behaviorSmokeAssertSame("pool-owned data", file_get_contents($poolQuarantineSource . "/keep.txt"), "Restore preserves the original bytes.");
behaviorSmokeAssertSame($shareDirectoriesBefore, scandir($shareQuarantineRoot), "Pool quarantine and restore never write to the user-share quarantine tree.");
unset($GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO"]);
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings($baseSettings), "Restore the previous test settings.");

if ( $appdataShareUsesSymlink ) {
  behaviorSmokeAssertSame("", buildPathSecurityLockReason($templatedOrphanPath), "Configured appdata share root symlinks should not lock inside-share candidates.");
  behaviorSmokeAssertSame(false, ! empty($filesystemRow["policyLocked"]), "Configured appdata share root symlinks should leave inside-share discovery rows actionable.");
}
// State-reset recovery intentionally removed the saved mapping above. Heavy
// statistics for this ZFS fixture require that explicit identity again.
behaviorSmokeAssertTrue(setAppdataCleanupPlusSafetySettings(array_merge(getAppdataCleanupPlusSafetySettings(), array(
  "zfsPathMappings" => array(array("shareRoot" => $appdataShareRoot, "datasetRoot" => $zfsDatasetRoot))
))), "Restore the explicit synthetic mapping before ZFS hydration checks.");
$hydratedCandidate = resolveSnapshotCandidates($dashboard["payload"]["scanToken"], array($templatedRow["id"]));
behaviorSmokeAssertTrue(! empty($hydratedCandidate["ok"]), "Hydration should be able to resolve the initial snapshot candidate.");
$hydratedStatsRow = buildHydratedCandidateStatRow($hydratedCandidate["candidates"][0]);
behaviorSmokeAssertSame($templatedRow["id"], $hydratedStatsRow["id"], "Hydrated stats should map back to the original row id.");
behaviorSmokeAssertSame(false, ! empty($hydratedStatsRow["statsPending"]), "Hydrated rows should clear the pending-stats marker.");
behaviorSmokeAssertTrue($hydratedStatsRow["sizeLabel"] !== "Unknown", "Hydrated rows should populate a real size label.");
$hydratedEmptyCandidate = resolveSnapshotCandidates($dashboard["payload"]["scanToken"], array($staleNestedEmptyParentRow["id"]));
behaviorSmokeAssertTrue(! empty($hydratedEmptyCandidate["ok"]), "Hydration should resolve the empty parent remnant candidate.");
$hydratedEmptyStatsRow = buildHydratedCandidateStatRow($hydratedEmptyCandidate["candidates"][0]);
behaviorSmokeAssertSame(0, $hydratedEmptyStatsRow["sizeBytes"], "Empty folders should hydrate with zero measured bytes.");
behaviorSmokeAssertSame("Empty", $hydratedEmptyStatsRow["sizeLabel"], "Empty folders should render an explicit Empty size label instead of Unknown.");

$vmManagerPaths = getAppdataCleanupPlusVmManagerManagedPaths();
behaviorSmokeAssertSame(3, count($vmManagerPaths), "VM Manager config should expose the configured vdisk, ISO, and libvirt paths.");
$dockerManagedPaths = getAppdataCleanupPlusDockerManagedPaths();
behaviorSmokeAssertSame(1, count($dockerManagedPaths), "Docker config should expose the configured Docker image storage path.");
behaviorSmokeAssertContains("VM Manager vdisk storage path", buildPathSecurityLockReason($vmDomainsPath), "VM Manager vdisk storage should be safety-locked.");
behaviorSmokeAssertContains("VM Manager libvirt storage path", buildPathSecurityLockReason($libvirtParentPath), "Parents containing the configured libvirt path should be safety-locked.");
behaviorSmokeAssertContains("Docker image storage path", buildPathSecurityLockReason($dockerManagedRoot), "Docker image storage should be safety-locked.");
$vmActionResolution = resolveCandidateForAction(array(
  "path" => $vmDomainsPath,
  "displayPath" => $vmDomainsPath,
  "realPath" => (string)@realpath($vmDomainsPath)
), getAppdataCleanupPlusSafetySettings(), "quarantine");
behaviorSmokeAssertSame(false, $vmActionResolution["ok"], "VM Manager paths should be blocked at action time.");
behaviorSmokeAssertSame("blocked", $vmActionResolution["status"], "VM Manager action blocks should be reported as blocked.");
behaviorSmokeAssertContains("VM Manager vdisk storage path", $vmActionResolution["message"], "VM Manager action blocks should explain why the path is excluded.");
$dockerActionResolution = resolveCandidateForAction(array(
  "path" => $dockerManagedRoot,
  "displayPath" => $dockerManagedRoot,
  "realPath" => (string)@realpath($dockerManagedRoot)
), getAppdataCleanupPlusSafetySettings(), "quarantine");
behaviorSmokeAssertSame(false, $dockerActionResolution["ok"], "Docker managed paths should be blocked at action time.");
behaviorSmokeAssertSame("blocked", $dockerActionResolution["status"], "Docker managed action blocks should be reported as blocked.");
behaviorSmokeAssertContains("Docker image storage path", $dockerActionResolution["message"], "Docker managed action blocks should explain why the path is excluded.");

$symlinkTargetPath = $appdataShareRoot . "/symlink-target";
$symlinkLinkPath = $appdataShareRoot . "/symlink-link";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($symlinkTargetPath . "/child"), "Symlink target fixture should be created.");
if ( function_exists("symlink") && @symlink($symlinkTargetPath, $symlinkLinkPath) ) {
  $symlinkReason = buildPathSecurityLockReason($symlinkLinkPath . "/child");
  behaviorSmokeAssertContains($symlinkLinkPath, $symlinkReason, "Symlink lock reasons should identify the exact offending path segment.");
}

$sourceProbeRoot = $appdataShareRoot . "-source-probe";
$sourceProbeConfig = $stateRoot . "/source-probe-docker.cfg";
$sourceProbeNestedLink = $sourceProbeRoot . "/symlink-link";
behaviorSmokeAssertTrue(is_link($symlinkLinkPath), "The nested symlink fixture should exist.");
file_put_contents($sourceProbeConfig, "DOCKER_APP_CONFIG_PATH=\"" . $sourceProbeRoot . "\"\n");
file_put_contents($shareConfigFixtureDir . "/" . basename($sourceProbeRoot) . ".cfg", "shareUseCache=\"yes\"\n");
behaviorSmokeAssertTrue(symlink($appdataShareRoot, $sourceProbeRoot), "A separate Docker appdata share symlink should be created.");

// Exercise source discovery before the request has populated its symlink allowlist.
$sourceRootProbe = <<<'PHP'
require $argv[1];
putenv("APPDATA_CLEANUP_PLUS_DOCKER_CONFIG_PATH=" . $argv[2]);
echo json_encode(array(
  getAppdataCleanupPlusConfiguredSourceRoots(array()),
  getPathSymlinkSegment($argv[3]),
  getPathSymlinkSegment($argv[4])
));
PHP;
$sourceRootWorker = proc_open(array(
  PHP_BINARY, "-d", "memory_limit=64M", "-r", $sourceRootProbe,
  $repoRoot . "/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/helpers.php",
  $sourceProbeConfig, $sourceProbeRoot . "/symlink-target/child", $sourceProbeNestedLink . "/child"
), array(1 => array("pipe", "w"), 2 => array("redirect", 1)), $sourceRootPipes, null, null, array("bypass_shell" => true));
behaviorSmokeAssertTrue(is_resource($sourceRootWorker), "The source root probe should start in a fresh PHP process.");
$sourceRootOutput = stream_get_contents($sourceRootPipes[1]);
fclose($sourceRootPipes[1]);
$sourceRootExit = proc_close($sourceRootWorker);
unlink($sourceProbeRoot);
behaviorSmokeAssertSame(0, $sourceRootExit, "A symlinked Docker appdata share should resolve without recursion: " . trim($sourceRootOutput));
behaviorSmokeAssertSame(array(array($sourceProbeRoot), "", $sourceProbeNestedLink), json_decode($sourceRootOutput, true),
  "A fresh request should resolve the configured share and allow only the share-root symlink.");

$progressDeletePath = $stateRoot . "/progress-delete";
$progressDeleteId = "smoke-progress-delete";
behaviorSmokeAssertTrue(ensureAppdataCleanupPlusDirectory($progressDeletePath . "/nested"), "Progress delete fixture should be created.");
file_put_contents($progressDeletePath . "/root.txt", "root");
file_put_contents($progressDeletePath . "/nested/child.txt", "child");
appdataCleanupPlusInitializeOperationProgress($progressDeleteId, "delete", 1);
$progressDeleteResult = nativeDeleteDirectory($progressDeletePath, array(
  "operationProgressId" => $progressDeleteId
));
$progressPayload = appdataCleanupPlusReadOperationProgress($progressDeleteId);
behaviorSmokeAssertSame(true, ! empty($progressDeleteResult["ok"]), "Progress-tracked native deletes should succeed.");
behaviorSmokeAssertSame(false, is_dir($progressDeletePath), "Progress-tracked native deletes should remove the target folder.");
behaviorSmokeAssertSame(0, (int)$progressPayload["totalItems"], "Progress tracking should avoid expensive recursive item counts.");
behaviorSmokeAssertSame(0, (int)$progressPayload["processedItems"], "Progress tracking should avoid per-file delete writes.");
behaviorSmokeAssertSame(array(), $progressPayload["recent"], "Progress tracking should not retain per-file delete paths.");
behaviorSmokeAssertContains("progress-delete", $progressPayload["currentPath"], "Progress tracking should keep the current root folder.");

behaviorSmokeRemoveTree($stateRoot);
behaviorSmokeRemoveTree($appdataShareRoot);
behaviorSmokeRemoveTree($zfsDatasetRoot);
behaviorSmokeRemoveTree($manualAliasSourceRoot);
behaviorSmokeRemoveTree($manualCustomSourceRoot);
behaviorSmokeRemoveTree($outsideShareReviewRoot);
behaviorSmokeRemoveTree($appdataSharePhysicalRoot);
echo "behavior_smoke: OK" . PHP_EOL;
