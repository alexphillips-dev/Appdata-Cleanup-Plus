<?php

function pathIsDescendant($parentPath, $childPath) {
  return appdataCleanupPlusPathMatchesOrIsDescendantByVariants($parentPath, $childPath, false);
}

function pathMatchesOrIsDescendant($parentPath, $childPath) {
  return appdataCleanupPlusPathMatchesOrIsDescendantByVariants($parentPath, $childPath, true);
}

function resolveExistingPath($classification) {
  if ( is_dir($classification["userPath"]) ) {
    return $classification["userPath"];
  }

  if ( $classification["cachePath"] !== $classification["userPath"] && is_dir($classification["cachePath"]) ) {
    return $classification["cachePath"];
  }

  return $classification["path"];
}

function appdataCleanupPlusDecodeMountInfoPath($path) {
  return str_replace(
    array("\\040", "\\011", "\\012", "\\134"),
    array(" ", "\t", "\n", "\\"),
    (string)$path
  );
}

function appdataCleanupPlusReadMountInfoRecords(&$reasonCode=null) {
  $reasonCode = "mount_inventory_unavailable";
  $contents = false;
  $records = array();

  if ( array_key_exists("APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO", $GLOBALS) ) {
    $contents = $GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO"];
  } elseif ( is_readable("/proc/self/mountinfo") ) {
    $contents = @file_get_contents("/proc/self/mountinfo");
  }

  if ( ! is_string($contents) ) return null;
  $reasonCode = "mount_inventory_empty";
  if ( trim($contents) === "" ) return null;
  $reasonCode = "mount_inventory_invalid";

  foreach ( preg_split('/\r\n|\r|\n/', $contents) as $line ) {
    $fields = preg_split('/\s+/', trim((string)$line));
    if ( trim((string)$line) === "" ) continue;
    $separator = array_search("-", $fields, true);
    if ( count($fields) < 10 || !ctype_digit($fields[0]) || $separator === false ||
         $separator < 6 || count($fields) !== $separator + 4 ) return null;
    $mountPath = appdataCleanupPlusDecodeMountInfoPath($fields[4]);
    if ( $mountPath === "" || $mountPath[0] !== "/" ) return null;
    $records[] = array("id" => $fields[0], "path" => $mountPath, "root" => appdataCleanupPlusDecodeMountInfoPath($fields[3]),
      "type" => $fields[$separator+1], "source" => appdataCleanupPlusDecodeMountInfoPath($fields[$separator+2]));
  }
  $reasonCode = "verified";
  return $records;
}

function appdataCleanupPlusReadMountInfoPaths(&$reasonCode=null) {
  $records = appdataCleanupPlusReadMountInfoRecords($reasonCode);
  if ($records === null) return null;
  $mountPaths = array();
  foreach ($records as $record) {
    $mountPath = appdataCleanupPlusCanonicalizePath($record["path"]);
    if ($mountPath === "") {
      $reasonCode = "mount_inventory_invalid";
      return null;
    }
    // A stacked mount cannot be identified from its path alone.
    $mountPaths[$mountPath] = isset($mountPaths[$mountPath]) ? false : $record["id"];
  }

  return $mountPaths;
}

function appdataCleanupPlusMountIdForPath($path, $mountPaths) {
  $mountId = null;
  while (true) {
    if (isset($mountPaths[$path])) {
      if ($mountPaths[$path] === false) return null;
      if ($mountId === null) $mountId = $mountPaths[$path];
    }
    $parent = dirname($path);
    if ($parent === $path) return $mountId;
    $path = $parent;
  }
}

function appdataCleanupPlusPathsShareMount($source, $destinationDirectory) {
  clearstatcache(true);
  $sourcePath = @realpath($source);
  $destinationPath = @realpath($destinationDirectory);
  if (!$sourcePath || !$destinationPath || !is_dir($sourcePath) || !is_dir($destinationPath)) return false;

  $sourceStat = @stat($sourcePath);
  $destinationStat = @stat($destinationPath);
  if (!isset($sourceStat["dev"], $destinationStat["dev"]) || $sourceStat["dev"] !== $destinationStat["dev"]) return false;

  $mountPaths = appdataCleanupPlusReadMountInfoPaths();
  if ($mountPaths === null) return false;
  $sourceMount = appdataCleanupPlusMountIdForPath($sourcePath, $mountPaths);
  return $sourceMount !== null && $sourceMount === appdataCleanupPlusMountIdForPath($destinationPath, $mountPaths);
}

function appdataCleanupPlusSanitizeMountInspection($value) {
  $value = is_array($value) ? $value : array();
  $counts = array();
  foreach (array("directory", "mount", "mount_inventory_unavailable", "mount_inventory_empty", "mount_inventory_invalid", "filesystem_metadata_failed") as $code) {
    $count = $value["reasonCounts"][$code] ?? 0;
    $counts[$code] = is_numeric($count) ? max(0, min(100000000, (int)$count)) : 0;
  }
  $failed = $counts["mount_inventory_unavailable"] + $counts["mount_inventory_empty"] + $counts["mount_inventory_invalid"] + $counts["filesystem_metadata_failed"];
  return array("status" => array_sum($counts) === 0 ? "not_checked" : ($failed ? "incomplete" : "verified"),
    "checkCount" => array_sum($counts), "failedCheckCount" => $failed, "reasonCounts" => $counts);
}

// Unknown is a separate result: even an exact ZFS mapping must not turn a
// failed filesystem/mount inspection into authorization to act.
function appdataCleanupPlusMountStatus($path, &$reasonCode=null) {
  $status = appdataCleanupPlusInspectMountStatus($path, $reasonCode);
  $store =& appdataCleanupPlusRuntimeStore();
  if (isset($store["scanMountInspection"])) {
    $counts =& $store["scanMountInspection"]["reasonCounts"];
    $counts[$reasonCode] = min(100000000, ($counts[$reasonCode] ?? 0) + 1);
  }
  return $status;
}

function appdataCleanupPlusInspectMountStatus($path, &$reasonCode=null, $mountInfoPaths=null) {
  $reasonCode = "filesystem_metadata_failed";
  $path = appdataCleanupPlusCanonicalizePath($path);
  clearstatcache(true, $path);

  if ( ! $path || ! is_dir($path) ) {
    return "unknown";
  }

  if ( isset($GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNT_POINTS"]) && is_array($GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNT_POINTS"]) ) {
    $reasonCode = ! empty($GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNT_POINTS"][$path]) ? "mount" : "directory";
    return $reasonCode;
  }

  if ( $mountInfoPaths === null ) $mountInfoPaths = appdataCleanupPlusReadMountInfoPaths($reasonCode);
  if ( $mountInfoPaths === null ) return "unknown";
  if ( isset($mountInfoPaths[$path]) ) {
    $reasonCode = "mount";
    return "mount";
  }

  $parentPath = dirname($path);
  if ( $parentPath === $path ) {
    $reasonCode = "mount";
    return "mount";
  }

  clearstatcache(true, $parentPath);
  $pathStat = @stat($path);
  $parentStat = @stat($parentPath);

  if ( ! is_array($pathStat) || ! is_array($parentStat) || ! isset($pathStat["dev"], $parentStat["dev"]) ) {
    $reasonCode = "filesystem_metadata_failed";
    return "unknown";
  }

  $reasonCode = $pathStat["dev"] !== $parentStat["dev"] ? "mount" : "directory";
  return $reasonCode;
}

function pathIsMountPoint($path) {
  return appdataCleanupPlusMountStatus($path) !== "directory";
}

function appdataCleanupPlusMountSafetyReason($path, $allowVerifiedMount=false, &$reasonCode=null) {
  $status = appdataCleanupPlusMountStatus($path, $reasonCode);
  if ( $status === "unknown" ) return "Folder contents could not be inspected safely.";
  return $status === "mount" && ! $allowVerifiedMount ? "Mount-point folders are locked for safety." : "";
}

function buildSymlinkLockReason($path, $prefix="Path") {
  $normalizedPath = trim((string)$path);

  if ( ! $normalizedPath ) {
    return "Symlinked paths are locked for safety.";
  }

  $target = @readlink($normalizedPath);
  if ( is_string($target) && $target !== "" ) {
    return acpMessage("{message} '{path}' is a symlink to '{target}' and is locked for safety.", array("message" => $prefix, "path" => $normalizedPath, "target" => $target));
  }
  return acpMessage("{message} '{path}' is a symlink and is locked for safety.", array("message" => $prefix, "path" => $normalizedPath));
}

function appdataCleanupPlusAllowedSymlinkSegmentRoots() {
  static $allowedRoots = null;
  static $resolving = false;
  $roots = array();

  if ( $allowedRoots !== null ) {
    return $allowedRoots;
  }

  // #11: re-entrancy guard. Resolving configured source roots can re-enter
  // this function (helpers.php getDefaultAppdataCleanupPlusSourceRoot() ->
  // pathHasSymlinkSegment() -> appdataCleanupPlusIsAllowedSymlinkSegment()
  // -> here) BEFORE $allowedRoots is populated, recursing until PHP exhausts
  // memory (HTTP 500 on every appdata-root request). While resolving, return
  // the empty set: the outer frame is already building the authoritative
  // list, and no nested call may recurse further.
  if ( $resolving ) {
    return array();
  }

  $resolving = true;
  try {
    foreach ( getAppdataCleanupPlusConfiguredSourceRoots() as $rootPath ) {
      $normalizedRoot = appdataCleanupPlusCanonicalizePath($rootPath);

      if ( ! $normalizedRoot || isset($roots[$normalizedRoot]) ) {
        continue;
      }

      $roots[$normalizedRoot] = true;
    }
  } finally {
    $resolving = false;
  }

  $allowedRoots = array_keys($roots);
  return $allowedRoots;
}

function appdataCleanupPlusIsAllowedSymlinkSegment($segmentPath) {
  $normalizedSegmentPath = normalizeUserPath($segmentPath);

  if ( ! $normalizedSegmentPath ) {
    return false;
  }

  foreach ( appdataCleanupPlusAllowedSymlinkSegmentRoots() as $allowedRoot ) {
    if ( $normalizedSegmentPath === $allowedRoot ) {
      return true;
    }
  }

  return false;
}

function getPathSymlinkSegment($path) {
  $trimmed = trim((string)$path);

  if ( ! $trimmed || $trimmed[0] !== "/" ) {
    return "";
  }

  $segments = array_values(array_filter(explode("/", trim($trimmed, "/")), "strlen"));
  $currentPath = "";

  foreach ( $segments as $segment ) {
    $currentPath .= "/" . $segment;

    if ( @is_link($currentPath) ) {
      if ( appdataCleanupPlusIsAllowedSymlinkSegment($currentPath) ) {
        continue;
      }

      return $currentPath;
    }
  }

  return "";
}

function buildPathSymlinkSegmentLockReason($path) {
  $segmentPath = getPathSymlinkSegment($path);

  if ( ! $segmentPath ) {
    return "";
  }

  return buildSymlinkLockReason($segmentPath, "Path segment");
}

function pathHasSymlinkSegment($path) {
  return getPathSymlinkSegment($path) !== "";
}

function inspectDirectoryTreeForUnsafeEntries($path, $options=array()) {
  $allowSymlinkEntries = ! empty($options["allowSymlinkEntries"]);
  $protectQuarantine = ! empty($options["protectQuarantine"]);
  $allowedMounts = array_fill_keys($options["allowedMounts"] ?? array(), true);

  if ( @is_link($path) ) {
    return buildSymlinkLockReason($path, "Folder");
  }

  if ( ! is_dir($path) ) {
    return "Path no longer exists.";
  }

  $mountInfoPaths = isset($GLOBALS["APPDATA_CLEANUP_PLUS_TEST_MOUNT_POINTS"])
    ? array() : appdataCleanupPlusReadMountInfoPaths();
  if ( $mountInfoPaths === null ) return "Folder contents could not be inspected safely.";
  $rootStatus = appdataCleanupPlusInspectMountStatus($path, $mountReasonCode, $mountInfoPaths);
  if ( $rootStatus === "unknown" ) return "Folder contents could not be inspected safely.";
  if ( $rootStatus === "mount" && empty($options["allowRootMount"]) ) return "Mount-point folders are locked for safety.";

  try {
    $iterator = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
      RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ( $iterator as $item ) {
      $itemPath = $item->getPathname();

      if ( $protectQuarantine ) {
        $name = $item->getFilename();
        $rootMarkerAllowed = !empty($options["allowRootQuarantineMarker"]) && dirname($itemPath) === $path;
        if ($name === ".appdata-cleanup-plus-quarantine" || ($name === ".appdata-cleanup-plus-entry.json" && !$rootMarkerAllowed)) {
          return "Quarantine folders cannot be acted on here.";
        }
      }

      if ( $item->isLink() ) {
        if ( ! $allowSymlinkEntries ) return buildSymlinkLockReason($itemPath, "Folder entry");
        continue;
      }

      if ( $item->isDir() ) {
        $mountStatus = appdataCleanupPlusInspectMountStatus($itemPath, $mountReasonCode, $mountInfoPaths);
        if ( $mountStatus === "unknown" ) return "Folder contents could not be inspected safely.";
        if ( $mountStatus === "mount" && !isset($allowedMounts[$itemPath]) ) return "Folders containing nested mount points are locked for safety.";
      }

      if ( ! $item->isDir() && ! $item->isFile() ) {
        return "Folders containing special filesystem entries are locked for safety.";
      }
    }
  } catch ( Exception $exception ) {
    return "Folder contents could not be inspected safely.";
  }

  return "";
}

function ensureDirectoryExists($path) {
  return ensureAppdataCleanupPlusDirectory($path);
}

