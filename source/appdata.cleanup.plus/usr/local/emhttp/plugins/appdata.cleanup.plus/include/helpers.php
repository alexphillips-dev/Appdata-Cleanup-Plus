<?php

require_once(__DIR__ . "/i18n.php");
require_once(__DIR__ . "/zfs.php");
require_once(__DIR__ . "/pathUtils.php");

if ( ! function_exists("appdataCleanupPlusParseIniFile") ) {
  function appdataCleanupPlusParseIniFile($file,$mode=false,$scanner_mode=INI_SCANNER_NORMAL) {
    $contents = @file_get_contents($file);

    if ( $contents === false || $contents === "" ) {
      return array();
    }

    return parse_ini_string(preg_replace('/^#.*\\n/m', "", (string)$contents),$mode,$scanner_mode);
  }
}

if ( ! function_exists("appdataCleanupPlusParseIniString") ) {
  function appdataCleanupPlusParseIniString($string, $mode=false,$scanner_mode=INI_SCANNER_NORMAL) {
    $string = (string)$string;

    if ( $string === "" ) {
      return array();
    }

    return parse_ini_string(preg_replace('/^#.*\\n/m', "", $string),$mode,$scanner_mode);
  }
}

if ( ! function_exists("startsWith") ) {
  function startsWith($haystack, $needle) {
    $haystack = (string)$haystack;
    $needle = (string)$needle;

    if ( $needle === "" ) {
      return true;
    }

    return strncmp($haystack, $needle, strlen($needle)) === 0;
  }
}

function appdataCleanupPlusDockerConfigPath() {
  $override = trim(str_replace("\\", "/", (string)getenv("APPDATA_CLEANUP_PLUS_DOCKER_CONFIG_PATH")));

  if ( $override ) {
    return $override;
  }

  return "/boot/config/docker.cfg";
}

function appdataCleanupPlusShareConfigDir() {
  $override = trim(str_replace("\\", "/", (string)getenv("APPDATA_CLEANUP_PLUS_SHARE_CONFIG_DIR")));

  if ( $override ) {
    return rtrim($override, "/");
  }

  return "/boot/config/shares";
}

function appdataCleanupPlusDockerTemplateDir() {
  $override = trim(str_replace("\\", "/", (string)getenv("APPDATA_CLEANUP_PLUS_DOCKER_TEMPLATE_DIR")));

  if ( $override ) {
    return rtrim($override, "/");
  }

  return "/boot/config/plugins/dockerMan/templates-user";
}

function appdataCleanupPlusVmConfigPath() {
  $override = trim(str_replace("\\", "/", (string)getenv("APPDATA_CLEANUP_PLUS_VM_CONFIG_PATH")));

  if ( $override ) {
    return $override;
  }

  return "/boot/config/domain.cfg";
}

function getAppdataCleanupPlusVmManagerConfig() {
  static $vmConfig = null;

  if ( $vmConfig !== null ) {
    return $vmConfig;
  }

  $vmConfig = @appdataCleanupPlusParseIniFile(appdataCleanupPlusVmConfigPath());
  return is_array($vmConfig) ? $vmConfig : array();
}

function appdataCleanupPlusNormalizeVmManagerStoragePath($path, $mode="dir") {
  $normalized = appdataCleanupPlusCanonicalizePath($path);

  if ( ! $normalized || $normalized[0] !== "/" ) {
    return "";
  }

  if ( $mode === "file_parent" ) {
    $normalized = appdataCleanupPlusCanonicalizePath(dirname($normalized));
  }

  if ( ! $normalized || $normalized[0] !== "/" ) {
    return "";
  }

  return $normalized;
}

function getAppdataCleanupPlusVmManagerManagedPaths() {
  static $managedPaths = null;
  $vmConfig = array();
  $pathSpecs = array();

  if ( $managedPaths !== null ) {
    return $managedPaths;
  }

  $vmConfig = getAppdataCleanupPlusVmManagerConfig();
  $pathSpecs = array(
    array(
      "key" => "DOMAINDIR",
      "label" => "VM Manager vdisk storage path",
      "mode" => "dir"
    ),
    array(
      "key" => "MEDIADIR",
      "label" => "VM Manager ISO storage path",
      "mode" => "dir"
    ),
    array(
      "key" => "IMAGE_FILE",
      "label" => "VM Manager libvirt storage path",
      "mode" => "file_parent"
    )
  );
  $managedPaths = array();

  foreach ( $pathSpecs as $pathSpec ) {
    $configuredPath = isset($vmConfig[$pathSpec["key"]]) ? trim((string)$vmConfig[$pathSpec["key"]]) : "";
    $normalizedPath = appdataCleanupPlusNormalizeVmManagerStoragePath($configuredPath, $pathSpec["mode"]);

    if ( ! $normalizedPath ) {
      continue;
    }

    $managedPaths[$normalizedPath] = array(
      "key" => $pathSpec["key"],
      "label" => $pathSpec["label"],
      "path" => $normalizedPath
    );
  }

  return array_values($managedPaths);
}

function appdataCleanupPlusNormalizeDockerManagedPath($path) {
  $normalized = appdataCleanupPlusCanonicalizePath($path);
  $baseName = basename($normalized);
  $extension = pathinfo($baseName, PATHINFO_EXTENSION);

  if ( ! $normalized || $normalized[0] !== "/" ) {
    return "";
  }

  if ( $extension !== "" ) {
    $normalized = appdataCleanupPlusCanonicalizePath(dirname($normalized));
  }

  if ( ! $normalized || $normalized[0] !== "/" ) {
    return "";
  }

  return $normalized;
}

function getAppdataCleanupPlusDockerManagedPaths() {
  static $managedPaths = null;
  $dockerConfig = array();
  $pathSpecs = array();

  if ( $managedPaths !== null ) {
    return $managedPaths;
  }

  $dockerConfig = @appdataCleanupPlusParseIniFile(appdataCleanupPlusDockerConfigPath());
  $pathSpecs = array(
    array(
      "key" => "DOCKER_IMAGE_FILE",
      "label" => "Docker image storage path"
    )
  );
  $managedPaths = array();

  foreach ( $pathSpecs as $pathSpec ) {
    $configuredPath = isset($dockerConfig[$pathSpec["key"]]) ? trim((string)$dockerConfig[$pathSpec["key"]]) : "";
    $normalizedPath = appdataCleanupPlusNormalizeDockerManagedPath($configuredPath);

    if ( ! $normalizedPath ) {
      continue;
    }

    $managedPaths[$normalizedPath] = array(
      "key" => $pathSpec["key"],
      "label" => $pathSpec["label"],
      "path" => $normalizedPath
    );
  }

  return array_values($managedPaths);
}

function appdataCleanupPlusFindManagedPathMatch($path, $managedPaths) {
  $normalizedPath = normalizeUserPath($path);
  $pathVariants = array($normalizedPath);
  clearstatcache(true, (string)$path);
  $realPath = @realpath((string)$path);
  if ($realPath !== false) $pathVariants[] = normalizeUserPath($realPath);

  if ( ! $normalizedPath ) {
    return null;
  }

  foreach ( $managedPaths as $managedPath ) {
    $managedRoot = normalizeUserPath(isset($managedPath["path"]) ? (string)$managedPath["path"] : "");

    if ( ! $managedRoot ) {
      continue;
    }

    $managedVariants = array($managedRoot);
    $rawManagedRoot = (string)$managedPath["path"];
    clearstatcache(true, $rawManagedRoot);
    $realManagedRoot = @realpath($rawManagedRoot);
    if ($realManagedRoot !== false) $managedVariants[] = normalizeUserPath($realManagedRoot);
    foreach (array_unique($pathVariants) as $candidateVariant) {
      foreach (array_unique($managedVariants) as $rootVariant) {
        if ($candidateVariant === $rootVariant) $relation = "exact";
        elseif (startsWith($candidateVariant . "/", $rootVariant . "/")) $relation = "inside";
        elseif (startsWith($rootVariant . "/", $candidateVariant . "/")) $relation = "contains";
        else continue;
        $managedPath["relation"] = $relation;
        return $managedPath;
      }
    }
  }

  return null;
}

function appdataCleanupPlusFindVmManagerPathMatch($path) {
  return appdataCleanupPlusFindManagedPathMatch($path, getAppdataCleanupPlusVmManagerManagedPaths());
}

function appdataCleanupPlusBuildVmManagerLockReason($path) {
  $managedMatch = appdataCleanupPlusFindVmManagerPathMatch($path);
  $managedRoot = "";
  $managedLabel = "";

  if ( ! is_array($managedMatch) ) {
    return "";
  }

  $managedRoot = isset($managedMatch["path"]) ? (string)$managedMatch["path"] : "";
  $managedLabel = isset($managedMatch["label"]) ? (string)$managedMatch["label"] : "VM Manager path";

  if ( isset($managedMatch["relation"]) && $managedMatch["relation"] === "contains" ) {
    return acpMessage("{message} '{path}' sits inside this folder and is excluded for safety.", array("message" => $managedLabel, "path" => $managedRoot));
  }

  return acpMessage("{message} '{path}' is excluded for safety.", array("message" => $managedLabel, "path" => $managedRoot));
}

function appdataCleanupPlusFindDockerManagedPathMatch($path) {
  return appdataCleanupPlusFindManagedPathMatch($path, getAppdataCleanupPlusDockerManagedPaths());
}

function appdataCleanupPlusBuildDockerManagedLockReason($path) {
  $managedMatch = appdataCleanupPlusFindDockerManagedPathMatch($path);
  $managedRoot = "";
  $managedLabel = "";

  if ( ! is_array($managedMatch) ) {
    return "";
  }

  $managedRoot = isset($managedMatch["path"]) ? (string)$managedMatch["path"] : "";
  $managedLabel = isset($managedMatch["label"]) ? (string)$managedMatch["label"] : "Docker managed path";

  if ( isset($managedMatch["relation"]) && $managedMatch["relation"] === "contains" ) {
    return acpMessage("{message} '{path}' sits inside this folder and is excluded for safety.", array("message" => $managedLabel, "path" => $managedRoot));
  }

  return acpMessage("{message} '{path}' is excluded for safety.", array("message" => $managedLabel, "path" => $managedRoot));
}

function appdataCleanupPlusBuildManagedSystemLockReason($path) {
  $vmManagerLockReason = appdataCleanupPlusBuildVmManagerLockReason($path);

  if ( $vmManagerLockReason !== "" ) {
    return $vmManagerLockReason;
  }

  return appdataCleanupPlusBuildDockerManagedLockReason($path);
}

function appdataCleanupPlusConfiguredDockerAppdataPath() {
  $dockerOptions = @appdataCleanupPlusParseIniFile(appdataCleanupPlusDockerConfigPath());
  $raw = $dockerOptions['DOCKER_APP_CONFIG_PATH'] ?? "";
  if (!is_string($raw) || preg_match('/[\x00-\x1f\x7f\\\\]/', $raw) || $raw !== trim($raw)) return "";
  $path = appdataCleanupPlusCanonicalizePath($raw);
  if (!preg_match('#^/mnt/([^/]+)/[^/]+(?:/.*)?$#D', $path, $parts) ||
      in_array($parts[1], array("disks", "remotes", "rootsharecache", "addons"), true)) return "";
  return $path;
}

function getAppdataShareName() {
  $segments = explode("/", appdataCleanupPlusConfiguredDockerAppdataPath());
  $share = $segments[3] ?? "";
  return $share !== "" && is_file(appdataCleanupPlusShareConfigDir() . "/$share.cfg") ? $share : "";
}

function getAppdataShareUserPath() {
  $shareName = getAppdataShareName();

  if ( ! $shareName ) {
    return "";
  }

  return preg_replace('#^/mnt/[^/]+/#', '/mnt/user/', appdataCleanupPlusConfiguredDockerAppdataPath());
}

function getAppdataShareCachePath() {
  $shareName = getAppdataShareName();

  if ( ! $shareName ) {
    return "";
  }

  return preg_replace('#^/mnt/[^/]+/#', '/mnt/cache/', appdataCleanupPlusConfiguredDockerAppdataPath());
}

function appdataCleanupPlusCanonicalizePath($path) {
  $normalized = trim(str_replace("\\", "/", (string)$path));

  if ( $normalized === "" || appdataCleanupPlusPathContainsUnsafeSegments($normalized) ) {
    return "";
  }

  $normalized = preg_replace('#/+#', '/', $normalized);

  if ( $normalized !== "/" ) {
    $normalized = rtrim($normalized, "/");
  }

  return $normalized === "" ? "/" : $normalized;
}

function appdataCleanupPlusShareLikeComparisonPath($path) {
  $normalized = appdataCleanupPlusCanonicalizePath($path);
  $segments = array_values(array_filter(explode("/", trim($normalized, "/")), "strlen"));
  $mountRoot = "";

  if ( $normalized === "" ) {
    return "";
  }

  if ( count($segments) < 3 || $segments[0] !== "mnt" ) {
    return $normalized;
  }

  $mountRoot = strtolower((string)$segments[1]);

  if ( in_array($mountRoot, array("disks", "remotes", "rootsharecache"), true) ) {
    return $normalized;
  }

  $segments[1] = "user";
  return "/" . implode("/", $segments);
}

function appdataCleanupPlusPathComparisonVariants($path) {
  $store =& appdataCleanupPlusRuntimeStore();
  $cacheActive = isset($store["scanPathComparison"]);
  if ($cacheActive) {
    $cache =& $store["scanPathComparison"];
    $key = (string)$path;
    if (isset($cache["entries"][$key])) {
      $cache["hitCount"]++;
      return $cache["entries"][$key];
    }
    $cache["missCount"]++;
  }

  $variants = array();
  $normalized = appdataCleanupPlusCanonicalizePath($path);

  if ( $normalized === "" ) {
    return array();
  }

  // Reuse bounded mapping traversal, then add the deliberately conservative
  // share aliases used only to protect ownership and source membership.
  foreach (appdataCleanupPlusBuildZfsResolutionPathVariants($normalized, null, true) as $variant) {
    $variants[$variant] = true;
    $variants[appdataCleanupPlusShareLikeComparisonPath($variant)] = true;
  }

  $variants = array_values(array_filter(array_keys($variants), "strlen"));
  if ($cacheActive) {
    // Include an allowance for PHP array and string overhead in the budget.
    $cost = 256 + strlen($key);
    foreach ($variants as $variant) $cost += 128 + strlen($variant);
    if (count($cache["entries"]) < 2048 && $cache["estimatedBytes"] + $cost <= 2097152) {
      $cache["entries"][$key] = $variants;
      $cache["estimatedBytes"] += $cost;
    } else {
      $cache["capacityReached"] = true;
    }
  }
  return $variants;
}

function appdataCleanupPlusPathComparisonKey($path) {
  $normalized = appdataCleanupPlusCanonicalizePath($path);

  if ( $normalized === "" ) {
    return "";
  }

  return appdataCleanupPlusShareLikeComparisonPath($normalized);
}

function appdataCleanupPlusPathsEquivalent($leftPath, $rightPath) {
  foreach ( appdataCleanupPlusPathComparisonVariants($leftPath) as $leftVariant ) {
    foreach ( appdataCleanupPlusPathComparisonVariants($rightPath) as $rightVariant ) {
      if ( $leftVariant !== "" && $leftVariant === $rightVariant ) {
        return true;
      }
    }
  }

  return false;
}

function appdataCleanupPlusPathMatchesOrIsDescendantByVariants($parentPath, $childPath, $allowEqual=true) {
  foreach ( appdataCleanupPlusPathComparisonVariants($parentPath) as $parentVariant ) {
    foreach ( appdataCleanupPlusPathComparisonVariants($childPath) as $childVariant ) {
      if ( $parentVariant === "" || $childVariant === "" ) {
        continue;
      }

      if ( $allowEqual && $parentVariant === $childVariant ) {
        return true;
      }

      if ( $parentVariant !== $childVariant && startsWith($childVariant . "/", rtrim($parentVariant, "/") . "/") ) {
        return true;
      }
    }
  }

  return false;
}

function getDefaultAppdataCleanupPlusSourceRoot() {
  $configured = appdataCleanupPlusConfiguredDockerAppdataPath();
  // The symlink allowlist depends on this source root, so detect links directly here.
  if ($configured !== "" && is_dir($configured) && getPathSymlinkSegment($configured, false) === "") {
    $segments = explode("/", $configured);
    $mountRoot = "/mnt/" . $segments[2];
    if ((in_array($segments[2], array("user", "user0", "cache"), true) && getAppdataShareName() !== "") ||
        !empty(appdataCleanupPlusReadMountInfoPaths()[$mountRoot])) {
      return $configured;
    }
  }
  $userRoot = getAppdataShareUserPath();

  if ( $userRoot && is_dir($userRoot) ) {
    return $userRoot;
  }

  $cacheRoot = getAppdataShareCachePath();

  if ( $cacheRoot && is_dir($cacheRoot) ) {
    return $cacheRoot;
  }

  if ( $userRoot ) {
    return $userRoot;
  }

  return $cacheRoot;
}

function appdataCleanupPlusNormalizeManualAppdataSources($sources) {
  $normalizedSources = array();
  $seen = array();

  if ( is_string($sources) ) {
    $sources = preg_split('/\r\n|\r|\n/', $sources);
  }

  if ( ! is_array($sources) ) {
    return array();
  }

  foreach ( $sources as $sourcePath ) {
    $normalizedPath = appdataCleanupPlusCanonicalizePath($sourcePath);
    $comparisonKey = "";

    if ( $normalizedPath === "" || $normalizedPath[0] !== "/" ) {
      continue;
    }

    if ( basename($normalizedPath) === ".appdata-cleanup-plus-quarantine" ) {
      continue;
    }

    $comparisonKey = appdataCleanupPlusPathComparisonKey($normalizedPath);
    if ( $comparisonKey === "" || isset($seen[$comparisonKey]) ) {
      continue;
    }

    $seen[$comparisonKey] = true;
    $normalizedSources[] = $normalizedPath;
  }

  return array_values($normalizedSources);
}

function appdataCleanupPlusValidateManualAppdataSource($path) {
  if ( appdataCleanupPlusPathContainsUnsafeSegments($path) ) {
    return "Appdata source paths cannot contain '.' or '..' path segments.";
  }

  $normalizedPath = appdataCleanupPlusCanonicalizePath($path);
  $segments = array();

  if ( $normalizedPath === "" || $normalizedPath[0] !== "/" ) {
    return "Appdata source paths must be absolute paths.";
  }

  if ( basename($normalizedPath) === ".appdata-cleanup-plus-quarantine" ) {
    return "Quarantine folders cannot be added as appdata sources.";
  }

  if ( in_array($normalizedPath, array("/", "/mnt", "/mnt/user", "/mnt/cache"), true) ) {
    return "Mount roots cannot be added as appdata sources.";
  }

  $segments = array_values(array_filter(explode("/", trim($normalizedPath, "/")), "strlen"));
  if ( count($segments) < 3 ) {
    return "Appdata source paths must point to a dedicated folder, not a mount root.";
  }

  if ( appdataCleanupPlusBuildManagedSystemLockReason($normalizedPath) !== "" ) {
    return "Managed system paths cannot be added as appdata sources.";
  }

  return "";
}

function getAppdataCleanupPlusConfiguredSourceRoots($settings=null) {
  $roots = array();
  $seen = array();
  $defaultRoot = getDefaultAppdataCleanupPlusSourceRoot();
  $manualRoots = array();

  if ( $defaultRoot ) {
    $comparisonKey = appdataCleanupPlusPathComparisonKey($defaultRoot);
    if ( $comparisonKey !== "" ) {
      $seen[$comparisonKey] = true;
      $roots[] = appdataCleanupPlusCanonicalizePath($defaultRoot);
    }
  }

  if ( ! is_array($settings) ) {
    $settings = getAppdataCleanupPlusSafetySettings();
  }

  $manualRoots = isset($settings["manualAppdataSources"]) ? appdataCleanupPlusNormalizeManualAppdataSources($settings["manualAppdataSources"]) : array();

  foreach ( $manualRoots as $manualRoot ) {
    $comparisonKey = appdataCleanupPlusPathComparisonKey($manualRoot);

    if ( $comparisonKey === "" || isset($seen[$comparisonKey]) ) {
      continue;
    }

    $seen[$comparisonKey] = true;
    $roots[] = $manualRoot;
  }

  return array_values($roots);
}

function appdataCleanupPlusBuildSuggestedZfsPathMappings($settings=null) {
  $suggestions = array();
  $seen = array();
  $configuredMappings = array();
  $datasetMap = array();
  $effectiveRoots = array();

  if ( ! is_array($settings) ) {
    $settings = getAppdataCleanupPlusSafetySettings();
  }

  $configuredMappings = appdataCleanupPlusGetConfiguredZfsPathMappings($settings);
  $datasetMap = appdataCleanupPlusGetZfsDatasetMountMap();
  $effectiveRoots = getAppdataCleanupPlusConfiguredSourceRoots($settings);

  if ( empty($datasetMap["ok"]) || empty($datasetMap["mountMap"]) || ! is_array($datasetMap["mountMap"]) ) {
    return array();
  }

  foreach ( $configuredMappings as $mapping ) {
    $seen[$mapping["shareRoot"] . "=>" . $mapping["datasetRoot"]] = true;
  }

  foreach ( $effectiveRoots as $shareRoot ) {
    $normalizedShareRoot = appdataCleanupPlusCanonicalizeZfsPath($shareRoot);
    $shareBasename = basename($normalizedShareRoot);

    if (
      $normalizedShareRoot === "" ||
      $shareBasename === "" ||
      strpos($normalizedShareRoot, "/mnt/") !== 0
    ) {
      continue;
    }

    foreach ( $datasetMap["mountMap"] as $mountpoint => $datasetName ) {
      $normalizedMountpoint = appdataCleanupPlusCanonicalizeZfsPath($mountpoint);
      $candidateRoots = array();
      $candidateRoot = $normalizedMountpoint;

      while ( $candidateRoot !== "" && $candidateRoot !== "/" && strpos($candidateRoot, "/mnt") === 0 ) {
        $candidateRoots[] = $candidateRoot;
        $parentRoot = dirname($candidateRoot);

        if ( ! is_string($parentRoot) || $parentRoot === $candidateRoot ) {
          break;
        }

        $candidateRoot = appdataCleanupPlusCanonicalizeZfsPath($parentRoot);
      }

      foreach ( array_values(array_unique($candidateRoots)) as $candidateRoot ) {
        $mappingKey = $normalizedShareRoot . "=>" . $candidateRoot;
        $candidateDatasetName = trim((string)$datasetName);

        if (
          $candidateRoot === "" ||
          $candidateRoot === $normalizedShareRoot ||
          strpos($candidateRoot, "/mnt/") !== 0 ||
          strpos($candidateRoot, "/mnt/user/") === 0 ||
          basename($candidateRoot) !== $shareBasename ||
          isset($seen[$mappingKey])
        ) {
          continue;
        }

        if ( $candidateDatasetName === "" || $candidateRoot !== $normalizedMountpoint ) {
          $candidateDatasetName = trim((string)preg_replace('#^/mnt/#', "", $candidateRoot));
        }

        $seen[$mappingKey] = true;
        $suggestions[] = array(
          "shareRoot" => $normalizedShareRoot,
          "datasetRoot" => $candidateRoot,
          "datasetName" => $candidateDatasetName
        );
      }
    }
  }

  usort($suggestions, function($left, $right) {
    $leftShare = isset($left["shareRoot"]) ? (string)$left["shareRoot"] : "";
    $rightShare = isset($right["shareRoot"]) ? (string)$right["shareRoot"] : "";
    $leftDataset = isset($left["datasetRoot"]) ? (string)$left["datasetRoot"] : "";
    $rightDataset = isset($right["datasetRoot"]) ? (string)$right["datasetRoot"] : "";

    if ( $leftShare === $rightShare ) {
      return strcasecmp($leftDataset, $rightDataset);
    }

    return strcasecmp($leftShare, $rightShare);
  });

  return array_values($suggestions);
}

function buildAppdataCleanupPlusSourceInfo($settings=null) {
  $detectedRoots = array();
  $defaultRoot = getDefaultAppdataCleanupPlusSourceRoot();

  if ( ! is_array($settings) ) {
    $settings = getAppdataCleanupPlusSafetySettings();
  }

  if ( $defaultRoot ) {
    $detectedRoots[] = appdataCleanupPlusCanonicalizePath($defaultRoot);
  }

  return array(
    "detected" => array_values(array_filter($detectedRoots, "strlen")),
    "manual" => isset($settings["manualAppdataSources"]) ? appdataCleanupPlusNormalizeManualAppdataSources($settings["manualAppdataSources"]) : array(),
    "effective" => getAppdataCleanupPlusConfiguredSourceRoots($settings),
    "zfsPathMappings" => appdataCleanupPlusGetConfiguredZfsPathMappings($settings),
    "zfsPathMappingSuggestions" => appdataCleanupPlusBuildSuggestedZfsPathMappings($settings)
  );
}

function appdataCleanupPlusFindConfiguredSourceRootForPath($path, $settings=null) {
  $normalizedPath = appdataCleanupPlusCanonicalizePath($path);
  $matchedRoot = "";
  $matchedLength = -1;

  if ( $normalizedPath === "" ) {
    return "";
  }

  foreach ( getAppdataCleanupPlusConfiguredSourceRoots($settings) as $sourceRoot ) {
    if ( ! appdataCleanupPlusPathMatchesOrIsDescendantByVariants($sourceRoot, $normalizedPath, true) ) {
      continue;
    }

    if ( strlen($sourceRoot) > $matchedLength ) {
      $matchedRoot = $sourceRoot;
      $matchedLength = strlen($sourceRoot);
    }
  }

  return $matchedRoot;
}

function normalizeUserPath($path) {
  return appdataCleanupPlusCanonicalizePath(str_replace("/mnt/cache/","/mnt/user/",$path));
}

function normalizeCachePath($path) {
  return appdataCleanupPlusCanonicalizePath(str_replace("/mnt/user/","/mnt/cache/",$path));
}

function appdataPathSegments($path) {
  return array_values(array_filter(explode("/", trim(appdataCleanupPlusCanonicalizePath($path), "/")), "strlen"));
}

function classifyAppdataCandidate($path, $settings=null) {
  $normalizedPath = appdataCleanupPlusCanonicalizePath($path);
  $userPath = normalizeUserPath($path);
  $cachePath = normalizeCachePath($path);
  $segments = appdataPathSegments($normalizedPath);
  $matchedSourceRoot = appdataCleanupPlusFindConfiguredSourceRootForPath($normalizedPath, $settings);
  $insideConfiguredSource = $matchedSourceRoot !== "";
  $shareName = $insideConfiguredSource
    ? basename($matchedSourceRoot)
    : ((count($segments) >= 3 && $segments[0] === "mnt") ? (string)$segments[2] : "");

  $classification = array(
    "path" => $normalizedPath !== "" ? $normalizedPath : $path,
    "userPath" => $userPath,
    "cachePath" => $cachePath,
    "shareName" => $shareName,
    "depth" => count($segments),
    "insideDefaultShare" => $insideConfiguredSource ? true : false,
    "insideConfiguredSource" => $insideConfiguredSource ? true : false,
    "matchedSourceRoot" => $matchedSourceRoot,
    "risk" => "safe",
    "riskLabel" => "Ready",
    "riskReason" => "Inside a configured appdata source and not used by installed containers.",
    "canDelete" => true
  );

  if ( $normalizedPath === "" || in_array($normalizedPath, array("/", "/mnt", "/mnt/user", "/mnt/cache"), true) ) {
    $classification["risk"] = "blocked";
    $classification["riskLabel"] = "Locked";
    $classification["riskReason"] = "This path looks like a mount root and cannot be deleted here.";
    $classification["canDelete"] = false;
    return $classification;
  }

  if (in_array(".appdata-cleanup-plus-quarantine", $segments, true)) {
    $classification["risk"] = "blocked";
    $classification["riskLabel"] = "Locked";
    $classification["riskReason"] = "Quarantine folders cannot be acted on here.";
    $classification["canDelete"] = false;
    return $classification;
  }

  if ( $insideConfiguredSource ) {
    if ( appdataCleanupPlusPathsEquivalent($matchedSourceRoot, $normalizedPath) ) {
      $classification["risk"] = "blocked";
      $classification["riskLabel"] = "Locked";
      $classification["riskReason"] = "This is a configured appdata source root and cannot be deleted here.";
      $classification["canDelete"] = false;
    }
    return $classification;
  }

  if ( count($segments) <= 2 && isset($segments[0]) && $segments[0] === "mnt" ) {
    $classification["risk"] = "blocked";
    $classification["riskLabel"] = "Locked";
    $classification["riskReason"] = "This path looks like a mount root and cannot be deleted here.";
    $classification["canDelete"] = false;
    return $classification;
  }

  if ( count($segments) <= 3 && isset($segments[0]) && $segments[0] === "mnt" ) {
    $classification["risk"] = "blocked";
    $classification["riskLabel"] = "Locked";
    $classification["riskReason"] = "This path looks like a share root and cannot be deleted here.";
    $classification["canDelete"] = false;
    return $classification;
  }

  $classification["risk"] = "safe";
  $classification["riskLabel"] = "Ready";
  $classification["riskReason"] = "This path is not used by installed containers.";
  return $classification;
}

function appdataCleanupPlusIsConfigTarget($target) {
  $target = (string)$target;
  if ( preg_match('/[\x00-\x1f\x7f]/', $target) || preg_match('#(^|/)\.\.?(/|$)#', $target) ) return false;
  return preg_match('#^/config(?:/|$)#', $target) === 1;
}

function findAppdata($volumes, $settings=null) {
  $path = false;
  $configuredRoots = getAppdataCleanupPlusConfiguredSourceRoots($settings);

  if ( is_array($volumes) ) {
    foreach ($volumes as $volume) {
      $temp = explode(":",$volume, 3);
      $hostPath = isset($temp[0]) ? trim((string)$temp[0]) : "";
      $testPath = isset($temp[1]) ? (string)$temp[1] : "";

      if ( appdataCleanupPlusIsConfigTarget($testPath) ) {
        $path = $hostPath;
        break;
      }

      foreach ( $configuredRoots as $sourceRoot ) {
        if ( appdataCleanupPlusPathMatchesOrIsDescendantByVariants($sourceRoot, $hostPath, true) ) {
          $path = $hostPath;
          break 2;
        }
      }
    }
  }

  return $path;
}

function dirContents($path) {
  $dirContents = @scandir($path);
  if ( ! $dirContents ) {
    $dirContents = array();
  }
  return array_diff($dirContents,array(".",".."));
}

function appdataCleanupPlusManualSourceBrowseRoot() {
  return "/mnt";
}

function appdataCleanupPlusPathIsWithinRoot($rootPath, $path) {
  if ( appdataCleanupPlusPathContainsUnsafeSegments($rootPath) || appdataCleanupPlusPathContainsUnsafeSegments($path) ) {
    return false;
  }

  $normalizedRoot = appdataCleanupPlusCanonicalizePath($rootPath);
  $normalizedPath = appdataCleanupPlusCanonicalizePath($path);

  if ( $normalizedRoot === "" || $normalizedPath === "" ) {
    return false;
  }

  if ( $normalizedPath === $normalizedRoot ) {
    return true;
  }

  return startsWith($normalizedPath . "/", $normalizedRoot . "/");
}

function appdataCleanupPlusBuildBrowseBreadcrumbs($rootPath, $path) {
  $normalizedRoot = appdataCleanupPlusCanonicalizePath($rootPath);
  $normalizedPath = appdataCleanupPlusCanonicalizePath($path);
  $rootSegments = array();
  $pathSegments = array();
  $extraSegments = array();
  $breadcrumbs = array();
  $currentPath = "";

  if ( ! appdataCleanupPlusPathIsWithinRoot($normalizedRoot, $normalizedPath) ) {
    return $breadcrumbs;
  }

  $rootSegments = array_values(array_filter(explode("/", trim($normalizedRoot, "/")), "strlen"));
  $pathSegments = array_values(array_filter(explode("/", trim($normalizedPath, "/")), "strlen"));
  $breadcrumbs[] = array(
    "label" => $normalizedRoot,
    "path" => $normalizedRoot
  );

  if ( $normalizedPath === $normalizedRoot ) {
    return $breadcrumbs;
  }

  $extraSegments = array_slice($pathSegments, count($rootSegments));
  $currentPath = $normalizedRoot;

  foreach ( $extraSegments as $segment ) {
    $currentPath = appdataCleanupPlusCanonicalizePath($currentPath . "/" . $segment);
    $breadcrumbs[] = array(
      "label" => (string)$segment,
      "path" => $currentPath
    );
  }

  return $breadcrumbs;
}

function appdataCleanupPlusBuildManualSourceBrowsePayload($path="") {
  $browseRoot = appdataCleanupPlusManualSourceBrowseRoot();
  $requestedPath = trim((string)$path);
  $normalizedPath = $requestedPath !== "" ? appdataCleanupPlusCanonicalizePath($requestedPath) : $browseRoot;
  $validationMessage = "";
  $entries = array();
  $parentPath = "";

  if ( $requestedPath !== "" && appdataCleanupPlusPathContainsUnsafeSegments($requestedPath) ) {
    return array(
      "ok" => false,
      "message" => "Path traversal is not allowed.",
      "statusCode" => 400
    );
  }

  if ( ! appdataCleanupPlusPathIsWithinRoot($browseRoot, $normalizedPath) ) {
    return array(
      "ok" => false,
      "message" => "Only /mnt paths can be browsed here.",
      "statusCode" => 400
    );
  }

  if ( ! is_dir($normalizedPath) ) {
    return array(
      "ok" => false,
      "message" => "The requested folder is not available right now.",
      "statusCode" => 400
    );
  }

  foreach ( dirContents($normalizedPath) as $entryName ) {
    $entryPath = appdataCleanupPlusCanonicalizePath($normalizedPath . "/" . (string)$entryName);

    if ( $entryPath === "" || ! appdataCleanupPlusPathIsWithinRoot($browseRoot, $entryPath) || ! is_dir($entryPath) ) {
      continue;
    }

    $entries[] = array(
      "name" => (string)$entryName,
      "path" => $entryPath
    );
  }

  usort($entries, function($left, $right) {
    return strnatcasecmp(
      isset($left["name"]) ? (string)$left["name"] : "",
      isset($right["name"]) ? (string)$right["name"] : ""
    );
  });

  $validationMessage = appdataCleanupPlusValidateManualAppdataSource($normalizedPath);

  if ( $normalizedPath !== $browseRoot ) {
    $parentPath = appdataCleanupPlusCanonicalizePath(dirname($normalizedPath));
    if ( ! appdataCleanupPlusPathIsWithinRoot($browseRoot, $parentPath) ) {
      $parentPath = $browseRoot;
    }
  }

  return array(
    "ok" => true,
    "browser" => array(
      "root" => $browseRoot,
      "currentPath" => $normalizedPath,
      "parentPath" => $parentPath,
      "breadcrumbs" => appdataCleanupPlusBuildBrowseBreadcrumbs($browseRoot, $normalizedPath),
      "entries" => $entries,
      "canAdd" => $validationMessage === "",
      "validationMessage" => $validationMessage
    )
  );
}

function appdataCleanupPlusConfiguredStateRoot() {
  $override = "";

  if ( defined("APPDATA_CLEANUP_PLUS_STATE_ROOT") ) {
    $override = trim(str_replace("\\", "/", (string)APPDATA_CLEANUP_PLUS_STATE_ROOT));
  }

  if ( ! $override ) {
    $override = trim(str_replace("\\", "/", (string)getenv("APPDATA_CLEANUP_PLUS_STATE_ROOT")));
  }

  if ( ! $override ) {
    return "";
  }

  return rtrim($override, "/");
}

function appdataCleanupPlusConfigDir() {
  $configuredRoot = appdataCleanupPlusConfiguredStateRoot();

  if ( $configuredRoot ) {
    return $configuredRoot;
  }

  return "/boot/config/plugins/appdata.cleanup.plus";
}

function appdataCleanupPlusStateFile($filename) {
  return appdataCleanupPlusConfigDir() . "/" . ltrim($filename, "/");
}

function appdataCleanupPlusRuntimeDir() {
  $override = trim(str_replace("\\", "/", (string)getenv("APPDATA_CLEANUP_PLUS_RUNTIME_ROOT")));
  $configuredRoot = appdataCleanupPlusConfiguredStateRoot();

  if ( $override !== "" ) {
    return rtrim($override, "/");
  }

  if ( $configuredRoot !== "" ) {
    return $configuredRoot . "/runtime";
  }

  return "/var/tmp/appdata.cleanup.plus";
}

function appdataCleanupPlusRuntimeLockFile($name) {
  return appdataCleanupPlusRuntimeDir() . "/locks/" . appdataCleanupPlusSanitizeStateKey($name) . ".lock";
}

function appdataCleanupPlusRuntimeLockDir() {
  return appdataCleanupPlusRuntimeDir() . "/locks";
}

function appdataCleanupPlusRuntimeLockStaleSeconds() {
  $override = (int)getenv("APPDATA_CLEANUP_PLUS_STALE_LOCK_SECONDS");
  return $override > 0 ? $override : 1800;
}

function appdataCleanupPlusSanitizeStateKey($value) {
  return preg_replace('/[^A-Za-z0-9._-]+/', '', (string)$value);
}

function &appdataCleanupPlusRuntimeStore() {
  static $store = array();
  return $store;
}

function appdataCleanupPlusDirectoryMode() {
  return 0755;
}

function appdataCleanupPlusIsRuntimePath($path) {
  $root = appdataCleanupPlusRuntimeDir();
  $path = rtrim(str_replace("\\", "/", (string)$path), "/");
  return $path === $root || strpos($path, $root . "/") === 0;
}

// Retain the lock namespace across upgrades. A root-owned sticky /var/tmp
// protects a validated private child just as a non-writable parent does.
// Never repair an untrusted entry: chmod does not change its owner.
function appdataCleanupPlusValidateRuntimeDirectory($path, $create=false, &$reasonCode=null) {
  $reasonCode = "unsafe_path";
  $path = rtrim(str_replace("\\", "/", (string)$path), "/");
  $root = appdataCleanupPlusRuntimeDir();
  if ( ! appdataCleanupPlusIsRuntimePath($path) || preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x1f]~', $path) ) return false;
  if ( ! preg_match('~^(?:/|[A-Za-z]:/)~', $path) ) return false;
  $chain = array();
  for ( $part = $path; dirname($part) !== $part; $part = dirname($part) ) array_unshift($chain, $part);
  $uid = function_exists("posix_geteuid") ? posix_geteuid() : 0;
  foreach ( $chain as $part ) {
    $private = $part === $root || strpos($part, $root . "/") === 0;
    clearstatcache(true, $part);
    $stat = @lstat($part);
    if ( $stat === false && $create && $private ) {
      @mkdir($part, 0700);
      clearstatcache(true, $part);
      $stat = @lstat($part);
    }
    $reasonCode = "missing";
    if ( ! is_array($stat) ) { if ( ! is_readable(dirname($part)) ) $reasonCode = "unreadable"; return false; }
    $reasonCode = "unsafe_symlink";
    if ( is_link($part) ) return false;
    $reasonCode = "invalid_type";
    if ( ($stat["mode"] & 0170000) !== 0040000 ) return false;
    // Windows is supported only for development fixtures; production is POSIX.
    if ( PHP_OS_FAMILY !== "Windows" ) {
      $reasonCode = "unsafe_owner";
      if ( $private ? $stat["uid"] !== $uid : ! in_array($stat["uid"], array(0, $uid), true) ) return false;
      $trustedStickyParent = ! $private && $stat["uid"] === 0 && ($stat["mode"] & 01000);
      $reasonCode = "unsafe_permissions";
      if ( ($stat["mode"] & 0022) && ! $trustedStickyParent ) return false;
      if ( $private && $create && ($stat["mode"] & 0777) !== 0700 ) {
        if ( ! @chmod($part, 0700) ) return false;
      }
    }
  }
  $reasonCode = "verified";
  return true;
}

function appdataCleanupPlusRuntimeFileStat($path, &$reasonCode=null) {
  $reasonCode = "unsafe_path";
  if ( ! appdataCleanupPlusIsRuntimePath($path) ||
    preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x1f]~', (string)$path) ) return false;
  if ( ! appdataCleanupPlusValidateRuntimeDirectory(dirname($path), false, $reasonCode) ) return false;
  clearstatcache(true, $path);
  $stat = @lstat($path);
  $reasonCode = is_readable(dirname($path)) ? "missing" : "unreadable";
  if ( ! is_array($stat) ) return false;
  $reasonCode = "unsafe_symlink";
  if ( is_link($path) ) return false;
  $reasonCode = "invalid_type";
  if ( ($stat["mode"] & 0170000) !== 0100000 ) return false;
  $reasonCode = "unsafe_hardlink";
  if ( $stat["nlink"] !== 1 ) return false;
  if ( PHP_OS_FAMILY !== "Windows" ) {
    $reasonCode = "unsafe_owner";
    if ( $stat["uid"] !== (function_exists("posix_geteuid") ? posix_geteuid() : 0) ) return false;
    $reasonCode = "unsafe_permissions";
    if ( $stat["mode"] & 0022 ) return false;
  }
  $reasonCode = "verified";
  return $stat;
}

function appdataCleanupPlusOpenRuntimeFile($path, $write=false, $create=false) {
  if ( ! appdataCleanupPlusValidateRuntimeDirectory(dirname($path), $create) ) return false;
  $stat = appdataCleanupPlusRuntimeFileStat($path);
  if ( ! $stat && (! $create || file_exists($path) || is_link($path)) ) return false;
  $previousUmask = umask(0077);
  try {
    $handle = @fopen($path, $stat ? ($write ? "r+b" : "rb") : "x+b");
  } finally {
    umask($previousUmask);
  }
  if ( ! is_resource($handle) ) return false;
  $opened = @fstat($handle);
  $current = appdataCleanupPlusRuntimeFileStat($path);
  if ( ! $current || ! is_array($opened) || $opened["dev"] !== $current["dev"] || $opened["ino"] !== $current["ino"] ) {
    @fclose($handle);
    return false;
  }
  if ( $write && ! @chmod($path, 0600) ) { @fclose($handle); return false; }
  return $handle;
}

function ensureAppdataCleanupPlusDirectory($path) {
  $path = rtrim((string)$path, "/");

  if ( appdataCleanupPlusIsRuntimePath($path) ) return appdataCleanupPlusValidateRuntimeDirectory($path, true);

  if ( ! $path ) {
    return false;
  }

  if ( is_dir($path) ) {
    @chmod($path, appdataCleanupPlusDirectoryMode());
    return true;
  }

  if ( ! @mkdir($path, appdataCleanupPlusDirectoryMode(), true) && ! is_dir($path) ) {
    return false;
  }

  @chmod($path, appdataCleanupPlusDirectoryMode());
  return true;
}

function ensureAppdataCleanupPlusConfigDir() {
  return ensureAppdataCleanupPlusDirectory(appdataCleanupPlusConfigDir());
}

function acquireAppdataCleanupPlusRuntimeLock($name, $metadata=array()) {
  $lockName = appdataCleanupPlusSanitizeStateKey($name);
  $lockFile = appdataCleanupPlusRuntimeLockFile($lockName);
  $handle = false;
  $store =& appdataCleanupPlusRuntimeStore();

  if ( $lockName === "" || ! ensureAppdataCleanupPlusDirectory(dirname($lockFile)) ) {
    return false;
  }

  if ( ! empty($store["runtimeLocks"][$lockName]) ) {
    return false;
  }

  $handle = appdataCleanupPlusOpenRuntimeFile($lockFile, true, true);
  if ( ! $handle ) {
    return false;
  }

  if ( ! @flock($handle, LOCK_EX | LOCK_NB) ) {
    @fclose($handle);
    return false;
  }

  $contents = appdataCleanupPlusJsonEncode(array(
    "name" => $lockName,
    "pid" => function_exists("getmypid") ? getmypid() : null,
    "startedAt" => date("c"),
    "metadata" => is_array($metadata) ? $metadata : array()
  )) . "\n";
  if ( ! @ftruncate($handle, 0) || ! @rewind($handle) || @fwrite($handle, $contents) !== strlen($contents) || ! @fflush($handle) ) {
    @flock($handle, LOCK_UN);
    @fclose($handle);
    return false;
  }

  if ( ! isset($store["runtimeLocks"]) || ! is_array($store["runtimeLocks"]) ) {
    $store["runtimeLocks"] = array();
  }

  $store["runtimeLocks"][$lockName] = $handle;
  return true;
}

function releaseAppdataCleanupPlusRuntimeLock($name) {
  $lockName = appdataCleanupPlusSanitizeStateKey($name);
  $store =& appdataCleanupPlusRuntimeStore();

  if ( $lockName === "" || empty($store["runtimeLocks"][$lockName]) ) {
    return false;
  }

  @flock($store["runtimeLocks"][$lockName], LOCK_UN);
  @fclose($store["runtimeLocks"][$lockName]);
  unset($store["runtimeLocks"][$lockName]);
  return true;
}

function releaseAllAppdataCleanupPlusRuntimeLocks() {
  $store =& appdataCleanupPlusRuntimeStore();

  if ( empty($store["runtimeLocks"]) || ! is_array($store["runtimeLocks"]) ) {
    return;
  }

  foreach ( array_keys($store["runtimeLocks"]) as $lockName ) {
    releaseAppdataCleanupPlusRuntimeLock($lockName);
  }
}

function appdataCleanupPlusParseRuntimeLockPayload($path) {
  $payload = readAppdataCleanupPlusJsonFile($path, array());

  if ( ! is_array($payload) ) {
    return array();
  }

  return $payload;
}

function appdataCleanupPlusRuntimeLockStartedTimestamp($payload, $fallbackPath="") {
  $startedAt = isset($payload["startedAt"]) ? trim((string)$payload["startedAt"]) : "";
  $timestamp = $startedAt !== "" ? strtotime($startedAt) : false;

  if ( $timestamp !== false ) {
    return (int)$timestamp;
  }

  if ( $fallbackPath !== "" && is_file($fallbackPath) ) {
    $mtime = @filemtime($fallbackPath);
    if ( $mtime !== false ) {
      return (int)$mtime;
    }
  }

  return 0;
}

function appdataCleanupPlusIsPidRunning($pid) {
  $pid = (int)$pid;

  if ( $pid <= 0 ) {
    return null;
  }

  if ( function_exists("posix_kill") ) {
    return @posix_kill($pid, 0);
  }

  return is_dir("/proc/" . $pid);
}

function appdataCleanupPlusInspectRuntimeLockFile($path) {
  $payload = appdataCleanupPlusParseRuntimeLockPayload($path);
  $name = isset($payload["name"]) ? appdataCleanupPlusSanitizeStateKey($payload["name"]) : basename((string)$path, ".lock");
  $startedTimestamp = appdataCleanupPlusRuntimeLockStartedTimestamp($payload, appdataCleanupPlusRuntimeFileStat($path) ? $path : "");
  $ageSeconds = $startedTimestamp > 0 ? max(0, time() - $startedTimestamp) : null;
  $handle = appdataCleanupPlusOpenRuntimeFile($path);
  $held = null;

  if ( $handle ) {
    if ( @flock($handle, LOCK_EX | LOCK_NB) ) {
      $held = false;
      @flock($handle, LOCK_UN);
    } else {
      $held = true;
    }
    @fclose($handle);
  }

  return array(
    "name" => $name,
    "path" => $path,
    "held" => $held,
    "pid" => isset($payload["pid"]) ? (int)$payload["pid"] : null,
    "pidRunning" => isset($payload["pid"]) ? appdataCleanupPlusIsPidRunning($payload["pid"]) : null,
    "startedAt" => isset($payload["startedAt"]) ? (string)$payload["startedAt"] : "",
    "ageSeconds" => $ageSeconds,
    "stale" => $held === false && $ageSeconds !== null && $ageSeconds >= appdataCleanupPlusRuntimeLockStaleSeconds(),
    "metadata" => isset($payload["metadata"]) && is_array($payload["metadata"]) ? $payload["metadata"] : array()
  );
}

function recoverAppdataCleanupPlusStaleRuntimeLockFile($path) {
  if ( ! is_file($path) ) {
    return false;
  }

  $lock = appdataCleanupPlusInspectRuntimeLockFile($path);

  if ( empty($lock["stale"]) ) {
    return false;
  }

  $handle = appdataCleanupPlusOpenRuntimeFile($path, true);
  if ( ! is_resource($handle) || ! @flock($handle, LOCK_EX | LOCK_NB) ) {
    if ( is_resource($handle) ) {
      @fclose($handle);
    }
    return false;
  }

  // Another writer may have refreshed the metadata after the initial probe.
  $payload = json_decode((string)stream_get_contents($handle), true);
  $started = appdataCleanupPlusRuntimeLockStartedTimestamp(is_array($payload) ? $payload : array(), $path);
  $recovered = $started > 0 && time() - $started >= appdataCleanupPlusRuntimeLockStaleSeconds() && @ftruncate($handle, 0);
  @fflush($handle);
  @flock($handle, LOCK_UN);
  @fclose($handle);
  return $recovered;
}

function appdataCleanupPlusListRuntimeLocks() {
  $lockDir = appdataCleanupPlusRuntimeLockDir();
  $lockFiles = appdataCleanupPlusValidateRuntimeDirectory($lockDir) ? glob($lockDir . "/*.lock") : array();
  $locks = array();

  if ( ! is_array($lockFiles) ) {
    $lockFiles = array();
  }

  sort($lockFiles);

  foreach ( $lockFiles as $lockFile ) {
    $locks[] = appdataCleanupPlusInspectRuntimeLockFile($lockFile);
  }

  return $locks;
}

function readAppdataCleanupPlusTemplateFile($path) {
  if ( ! is_file($path) ) {
    return array();
  }

  $xml = @simplexml_load_file($path, "SimpleXMLElement", LIBXML_NOCDATA | LIBXML_NONET);
  if ( ! ($xml instanceof SimpleXMLElement) ) {
    return array();
  }

  $template = array(
    "Name" => isset($xml->Name) ? trim((string)$xml->Name) : "",
    "Config" => array()
  );

  foreach ( $xml->Config as $configNode ) {
    $attributes = array();

    foreach ( $configNode->attributes() as $attributeName => $attributeValue ) {
      $attributes[(string)$attributeName] = trim((string)$attributeValue);
    }

    $template["Config"][] = array(
      "@attributes" => $attributes,
      "value" => trim((string)$configNode)
    );
  }

  return $template;
}

function readAppdataCleanupPlusJsonFile($path, $default=array()) {
  if ( appdataCleanupPlusIsRuntimePath($path) ) {
    $handle = appdataCleanupPlusOpenRuntimeFile($path);
    if ( ! is_resource($handle) ) return $default;
    $contents = stream_get_contents($handle);
    fclose($handle);
    $decoded = is_string($contents) ? json_decode($contents, true) : null;
    return is_array($decoded) ? $decoded : $default;
  }
  if ( ! is_file($path) ) {
    return $default;
  }

  $contents = @file_get_contents($path);
  if ( $contents === false || $contents === "" ) {
    return $default;
  }

  $decoded = json_decode($contents, true);
  return is_array($decoded) ? $decoded : $default;
}

class AppdataCleanupPlusStateReadException extends RuntimeException {
  public $state;
  public $reasonCode;

  public function __construct($state, $reasonCode) {
    $this->state = $state;
    $this->reasonCode = $reasonCode;
    parent::__construct($state === "safety-settings"
      ? "Safety settings are unavailable. Check Diagnostics in Tools."
      : "The quarantine registry is unavailable. Check Diagnostics in Tools.");
  }
}

function appdataCleanupPlusReadRequiredState($path, $state) {
  clearstatcache(true, $path);
  $stat = @lstat($path);
  if (!$stat) {
    for ($parent = dirname($path); $parent !== dirname($parent); $parent = dirname($parent)) {
      if (is_dir($parent)) {
        if (!is_readable($parent) || (DIRECTORY_SEPARATOR === "/" && !is_executable($parent))) {
          throw new AppdataCleanupPlusStateReadException($state, "unreadable");
        }
        break;
      }
      if (file_exists($parent) || is_link($parent)) throw new AppdataCleanupPlusStateReadException($state, "inspection_refused");
    }
    return array();
  }
  if (($stat["mode"] & 0170000) !== 0100000) throw new AppdataCleanupPlusStateReadException($state, "inspection_refused");

  $handle = @fopen($path, "rb");
  if (!is_resource($handle)) throw new AppdataCleanupPlusStateReadException($state, "unreadable");
  try {
    $opened = fstat($handle);
    if (!$opened || ($opened["mode"] & 0170000) !== 0100000 || $opened["dev"] !== $stat["dev"] || $opened["ino"] !== $stat["ino"]) {
      throw new AppdataCleanupPlusStateReadException($state, "inspection_refused");
    }
    $contents = stream_get_contents($handle);
  } finally {
    fclose($handle);
  }
  if ($contents === false || strlen($contents) !== $opened["size"]) throw new AppdataCleanupPlusStateReadException($state, "unreadable");
  $data = json_decode($contents, true);
  if (!is_array($data)) throw new AppdataCleanupPlusStateReadException($state, "invalid_json");
  return $data;
}

function appdataCleanupPlusJsonFlags($flags=0) {
  $flags |= JSON_UNESCAPED_SLASHES;

  if ( defined("JSON_INVALID_UTF8_SUBSTITUTE") ) {
    $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
  }

  return $flags;
}

function appdataCleanupPlusNormalizeUtf8Value($value) {
  if ( is_array($value) ) {
    foreach ( $value as $key => $item ) {
      $value[$key] = appdataCleanupPlusNormalizeUtf8Value($item);
    }

    return $value;
  }

  if ( ! is_string($value) || $value === "" ) {
    return $value;
  }

  if ( @preg_match('//u', $value) ) {
    return $value;
  }

  if ( function_exists("iconv") ) {
    $normalized = @iconv("UTF-8", "UTF-8//IGNORE", $value);

    if ( $normalized !== false ) {
      return $normalized;
    }
  }

  return preg_replace('/[^\x09\x0A\x0D\x20-\x7E]/', '', $value);
}

function appdataCleanupPlusJsonEncode($payload, $flags=0) {
  $encoded = json_encode($payload, appdataCleanupPlusJsonFlags($flags));

  if ( $encoded !== false ) {
    return $encoded;
  }

  return json_encode(appdataCleanupPlusNormalizeUtf8Value($payload), appdataCleanupPlusJsonFlags($flags));
}

function appdataCleanupPlusJsonFileLockPath($path) {
  // One permanent namespace lock serializes snapshot writes and expiry. Do not
  // unlink old per-snapshot locks: a pre-update process may still use an inode.
  if ( $path === appdataCleanupPlusSnapshotStorageDir() || appdataCleanupPlusIsSnapshotFile($path) ) return appdataCleanupPlusStateFile("snapshots.lock");
  return (string)$path . ".lock";
}

function appdataCleanupPlusIsSnapshotFile($path) {
  $path = str_replace("\\", "/", (string)$path);
  return dirname(dirname($path)) === appdataCleanupPlusSnapshotStorageDir() &&
    substr(basename($path), -5) === ".json";
}

function appdataCleanupPlusWriteJsonFileUnlocked($path, $payload) {
  $runtime = appdataCleanupPlusIsRuntimePath($path);
  if ( $runtime && (! appdataCleanupPlusValidateRuntimeDirectory(dirname($path), true) ||
    ((file_exists($path) || is_link($path)) && ! appdataCleanupPlusRuntimeFileStat($path))) ) return false;
  $tmpFile = "";
  $handle = null;
  $encoded = appdataCleanupPlusJsonEncode($payload, JSON_PRETTY_PRINT);

  if ( $encoded === false ) {
    return false;
  }

  $tmpFile = @tempnam(dirname($path), basename($path) . ".tmp.");
  if ( ! is_string($tmpFile) || $tmpFile === "" ) {
    return false;
  }
  if ( $runtime && str_replace("\\", "/", dirname($tmpFile)) !== str_replace("\\", "/", dirname($path)) ) {
    @unlink($tmpFile);
    return false;
  }

  $handle = @fopen($tmpFile, "wb");
  if ( ! is_resource($handle) ) {
    @unlink($tmpFile);
    return false;
  }

  $contents = $encoded . "\n";
  $written = @fwrite($handle, $contents);
  if ( $written !== strlen($contents) || ! @fflush($handle) ) {
    @fclose($handle);
    @unlink($tmpFile);
    return false;
  }

  if ( function_exists("fsync") ) {
    @fsync($handle);
  }
  @fclose($handle);
  $permissionsSet = @chmod($tmpFile, $runtime ? 0600 : 0644);
  if ( $runtime && ! $permissionsSet ) { @unlink($tmpFile); return false; }

  if ( ! @rename($tmpFile, $path) ) {
    @unlink($tmpFile);
    return false;
  }

  return true;
}

function appdataCleanupPlusOpenJsonFileLock($path) {
  $lockPath = appdataCleanupPlusJsonFileLockPath($path);
  $handle = appdataCleanupPlusIsRuntimePath($path) ? appdataCleanupPlusOpenRuntimeFile($lockPath, true, true) : @fopen($lockPath, "c+");

  if ( ! is_resource($handle) || ! @flock($handle, LOCK_EX) ) {
    if ( is_resource($handle) ) {
      @fclose($handle);
    }
    return false;
  }

  return $handle;
}

function appdataCleanupPlusCloseJsonFileLock($handle) {
  if ( ! is_resource($handle) ) {
    return;
  }

  @flock($handle, LOCK_UN);
  @fclose($handle);
}

function writeAppdataCleanupPlusJsonFile($path, $payload) {
  if ( ! appdataCleanupPlusIsRuntimePath($path) && ! ensureAppdataCleanupPlusConfigDir() ) {
    return false;
  }

  $snapshot = appdataCleanupPlusIsSnapshotFile($path);
  if ( ! $snapshot && ! ensureAppdataCleanupPlusDirectory(dirname($path)) ) {
    return false;
  }

  $lock = appdataCleanupPlusOpenJsonFileLock($path);
  if ( ! is_resource($lock) ) {
    return false;
  }

  try {
    if ( $snapshot && ! ensureAppdataCleanupPlusDirectory(dirname($path)) ) return false;
    return appdataCleanupPlusWriteJsonFileUnlocked($path, $payload);
  } finally {
    appdataCleanupPlusCloseJsonFileLock($lock);
  }
}

function mutateAppdataCleanupPlusJsonFile($path, $default, $mutator, $requiredState="") {
  $snapshot = appdataCleanupPlusIsSnapshotFile($path);
  if ( ! is_callable($mutator) || (! appdataCleanupPlusIsRuntimePath($path) && ! ensureAppdataCleanupPlusConfigDir()) || (! $snapshot && ! ensureAppdataCleanupPlusDirectory(dirname($path))) ) {
    return false;
  }

  $lock = appdataCleanupPlusOpenJsonFileLock($path);
  if ( ! is_resource($lock) ) {
    return false;
  }

  try {
    if ( $snapshot && ! ensureAppdataCleanupPlusDirectory(dirname($path)) ) return false;
    $current = $requiredState === "" ? readAppdataCleanupPlusJsonFile($path, $default) : appdataCleanupPlusReadRequiredState($path, $requiredState);
    $next = call_user_func($mutator, $current);
    return appdataCleanupPlusWriteJsonFileUnlocked($path, $next);
  } finally {
    appdataCleanupPlusCloseJsonFileLock($lock);
  }
}

function appdataCleanupPlusIgnoreListFile() {
  return appdataCleanupPlusStateFile("ignored-paths.json");
}

function appdataCleanupPlusAuditLogFile() {
  return appdataCleanupPlusStateFile("cleanup-audit.jsonl");
}

function appdataCleanupPlusSafetySettingsFile() {
  return appdataCleanupPlusStateFile("safety-settings.json");
}

function appdataCleanupPlusSnapshotStorageDir() {
  return appdataCleanupPlusStateFile("snapshots");
}

function appdataCleanupPlusStatsCacheFile() {
  return appdataCleanupPlusRuntimeDir() . "/path-stats-cache.json";
}

function appdataCleanupPlusLatestScanMetricsFile() {
  return appdataCleanupPlusStateFile("latest-scan-metrics.json");
}

function appdataCleanupPlusQuarantineRegistryFile() {
  return appdataCleanupPlusStateFile("quarantine-records.json");
}

function appdataCleanupPlusStatsCacheTtlSeconds() {
  return 900;
}

function appdataCleanupPlusSnapshotScopeKey() {
  static $verifiedSessionId = "";
  $sessionId = session_id();
  // session_id survives session_write_close. Only reuse an identity verified
  // while active in this request, never an unstarted client-provided identity.
  if ( session_status() !== PHP_SESSION_ACTIVE && ($verifiedSessionId === "" || $sessionId !== $verifiedSessionId) && ! ensureAppdataCleanupPlusSession() ) {
    return "";
  }

  $sessionId = session_id();
  if ( ! $sessionId ) {
    return "";
  }

  $verifiedSessionId = $sessionId;
  return hash("sha256", $sessionId);
}

function appdataCleanupPlusSnapshotScopeDir($scopeKey="") {
  $safeScopeKey = appdataCleanupPlusSanitizeStateKey($scopeKey ? $scopeKey : appdataCleanupPlusSnapshotScopeKey());

  if ( ! $safeScopeKey ) {
    return "";
  }

  return appdataCleanupPlusSnapshotStorageDir() . "/" . $safeScopeKey;
}

function appdataCleanupPlusSnapshotFile($token="") {
  $safeToken = appdataCleanupPlusSanitizeStateKey($token);
  $scopeDir = appdataCleanupPlusSnapshotScopeDir();

  if ( ! $safeToken || ! $scopeDir ) {
    return "";
  }

  return $scopeDir . "/" . $safeToken . ".json";
}

function getDefaultAppdataCleanupPlusQuarantineRoot() {
  $shareName = getAppdataShareName();

  if ( $shareName ) {
    return "/mnt/user/" . $shareName . "/.appdata-cleanup-plus-quarantine";
  }

  return "/mnt/user/system/.appdata-cleanup-plus-quarantine";
}

function getDefaultAppdataCleanupPlusSafetySettings() {
  return array(
    "enablePermanentDelete" => false,
    "enableZfsDatasetDelete" => true,
    "quarantineRoot" => getDefaultAppdataCleanupPlusQuarantineRoot(),
    "defaultQuarantinePurgeDays" => 0,
    "manualAppdataSources" => array(),
    "zfsPathMappings" => array()
  );
}

function normalizeAppdataCleanupPlusSafetySettings($settings) {
  $defaults = getDefaultAppdataCleanupPlusSafetySettings();
  $defaultQuarantinePurgeDays = isset($settings["defaultQuarantinePurgeDays"])
    ? (int)$settings["defaultQuarantinePurgeDays"]
    : (int)$defaults["defaultQuarantinePurgeDays"];

  if ( $defaultQuarantinePurgeDays < 0 ) {
    $defaultQuarantinePurgeDays = 0;
  } elseif ( $defaultQuarantinePurgeDays > 3650 ) {
    $defaultQuarantinePurgeDays = 3650;
  }

  $normalized = array(
    "enablePermanentDelete" => array_key_exists("enablePermanentDelete", $settings) ? ! empty($settings["enablePermanentDelete"]) : $defaults["enablePermanentDelete"],
    "enableZfsDatasetDelete" => true,
    "quarantineRoot" => isset($settings["quarantineRoot"]) ? trim((string)$settings["quarantineRoot"]) : $defaults["quarantineRoot"],
    "defaultQuarantinePurgeDays" => $defaultQuarantinePurgeDays,
    "manualAppdataSources" => appdataCleanupPlusNormalizeManualAppdataSources(isset($settings["manualAppdataSources"]) ? $settings["manualAppdataSources"] : $defaults["manualAppdataSources"]),
    "zfsPathMappings" => appdataCleanupPlusNormalizeZfsPathMappings(isset($settings["zfsPathMappings"]) ? $settings["zfsPathMappings"] : $defaults["zfsPathMappings"])
  );

  if ( ! $normalized["quarantineRoot"] ) {
    $normalized["quarantineRoot"] = $defaults["quarantineRoot"];
  }

  $normalized["quarantineRoot"] = rtrim($normalized["quarantineRoot"], "/");
  return $normalized;
}

function getAppdataCleanupPlusSafetySettings() {
  return normalizeAppdataCleanupPlusSafetySettings(appdataCleanupPlusReadRequiredState(appdataCleanupPlusSafetySettingsFile(), "safety-settings"));
}

function setAppdataCleanupPlusSafetySettings($settings) {
  return mutateAppdataCleanupPlusJsonFile(appdataCleanupPlusSafetySettingsFile(), array(), function() use ($settings) {
    return normalizeAppdataCleanupPlusSafetySettings($settings);
  }, "safety-settings");
}

function appdataCleanupPlusRandomToken() {
  if ( function_exists("random_bytes") ) {
    return bin2hex(random_bytes(18));
  }

  if ( function_exists("openssl_random_pseudo_bytes") ) {
    return bin2hex(openssl_random_pseudo_bytes(18));
  }

  return md5(uniqid((string)mt_rand(), true));
}

function ensureAppdataCleanupPlusSession() {
  if ( function_exists("session_status") && session_status() === PHP_SESSION_ACTIVE ) {
    return true;
  }

  if ( headers_sent() ) {
    return false;
  }

  @session_start();
  return function_exists("session_status") && session_status() === PHP_SESSION_ACTIVE;
}

function closeAppdataCleanupPlusSession() {
  if ( ! function_exists("session_status") || session_status() !== PHP_SESSION_ACTIVE ) {
    return true;
  }

  appdataCleanupPlusSnapshotScopeKey();
  @session_write_close();
  return session_status() !== PHP_SESSION_ACTIVE;
}

function getAppdataCleanupPlusCsrfToken() {
  if ( ! ensureAppdataCleanupPlusSession() ) {
    return "";
  }

  if ( empty($_SESSION["appdataCleanupPlusCsrfToken"]) || ! is_string($_SESSION["appdataCleanupPlusCsrfToken"]) ) {
    $_SESSION["appdataCleanupPlusCsrfToken"] = appdataCleanupPlusRandomToken();
  }

  return (string)$_SESSION["appdataCleanupPlusCsrfToken"];
}

function validateAppdataCleanupPlusCsrfToken($token) {
  $providedToken = trim((string)$token);
  $storedToken = getAppdataCleanupPlusCsrfToken();

  if ( ! $providedToken || ! $storedToken ) {
    return false;
  }

  return hash_equals($storedToken, $providedToken);
}

function appdataCleanupPlusCandidateKey($path) {
  return normalizeUserPath($path);
}

function getIgnoredAppdataCleanupPlusCandidates() {
  return readAppdataCleanupPlusJsonFile(appdataCleanupPlusIgnoreListFile(), array());
}

function setIgnoredAppdataCleanupPlusCandidates($ignoredCandidates) {
  return writeAppdataCleanupPlusJsonFile(appdataCleanupPlusIgnoreListFile(), $ignoredCandidates);
}

function ignoreAppdataCleanupPlusCandidate($path, $metadata=array()) {
  $candidateKey = appdataCleanupPlusCandidateKey($path);
  return mutateAppdataCleanupPlusJsonFile(appdataCleanupPlusIgnoreListFile(), array(), function($ignoredCandidates) use ($candidateKey, $metadata) {
    $ignoredCandidates = is_array($ignoredCandidates) ? $ignoredCandidates : array();
    $ignoredCandidates[$candidateKey] = array(
      "path" => $candidateKey,
      "ignoredAt" => date("c"),
      "name" => isset($metadata["name"]) ? (string)$metadata["name"] : basename($candidateKey),
      "sourceSummary" => isset($metadata["sourceSummary"]) ? (string)$metadata["sourceSummary"] : "",
      "targetSummary" => isset($metadata["targetSummary"]) ? (string)$metadata["targetSummary"] : ""
    );
    return $ignoredCandidates;
  });
}

function unignoreAppdataCleanupPlusCandidate($path) {
  $candidateKey = appdataCleanupPlusCandidateKey($path);
  return mutateAppdataCleanupPlusJsonFile(appdataCleanupPlusIgnoreListFile(), array(), function($ignoredCandidates) use ($candidateKey) {
    $ignoredCandidates = is_array($ignoredCandidates) ? $ignoredCandidates : array();
    unset($ignoredCandidates[$candidateKey]);
    return $ignoredCandidates;
  });
}

function appendAppdataCleanupPlusAuditEntry($entry) {
  if ( ! ensureAppdataCleanupPlusConfigDir() ) {
    return false;
  }

  $encoded = appdataCleanupPlusJsonEncode($entry);
  if ( $encoded === false ) {
    return false;
  }

  return @file_put_contents(appdataCleanupPlusAuditLogFile(), $encoded . "\n", FILE_APPEND | LOCK_EX) !== false;
}

function appdataCleanupPlusDefaultAuditHistoryLimit() {
  return 200;
}

function appdataCleanupPlusReadBoundedFileTail($path, $lineLimit, $byteLimit=2097152) {
  $maxLines = max(1, (int)$lineLimit);
  $maxBytes = max(4096, (int)$byteLimit);
  $chunkSize = 32768;
  $handle = null;
  $fileSize = 0;
  $position = 0;
  $bytesRead = 0;
  $newlineCount = 0;
  $buffer = "";
  $lines = array();
  $truncated = false;

  if ( ! is_file($path) || ! is_readable($path) ) {
    return array(
      "ok" => false,
      "lines" => array(),
      "scannedByteCount" => 0,
      "scannedByteLimit" => $maxBytes,
      "truncated" => false
    );
  }

  $handle = @fopen($path, "rb");
  if ( ! is_resource($handle) || @fseek($handle, 0, SEEK_END) !== 0 ) {
    if ( is_resource($handle) ) {
      @fclose($handle);
    }
    return array(
      "ok" => false,
      "lines" => array(),
      "scannedByteCount" => 0,
      "scannedByteLimit" => $maxBytes,
      "truncated" => false
    );
  }

  $fileSize = (int)@ftell($handle);
  $position = $fileSize;

  while ( $position > 0 && $bytesRead < $maxBytes && $newlineCount <= $maxLines ) {
    $readSize = min($chunkSize, $position, $maxBytes - $bytesRead);
    $position -= $readSize;
    if ( @fseek($handle, $position, SEEK_SET) !== 0 ) {
      break;
    }

    $chunk = (string)@fread($handle, $readSize);
    if ( $chunk === "" ) {
      break;
    }

    $buffer = $chunk . $buffer;
    $bytesRead += strlen($chunk);
    $newlineCount += substr_count($chunk, "\n");
  }

  @fclose($handle);
  $truncated = $position > 0;

  if ( $truncated ) {
    $firstNewline = strpos($buffer, "\n");
    $buffer = $firstNewline === false ? "" : substr($buffer, $firstNewline + 1);
  }

  $buffer = rtrim($buffer, "\r\n");
  if ( $buffer !== "" ) {
    $lines = preg_split('/\r\n|\r|\n/', $buffer);
  }

  if ( count($lines) > $maxLines ) {
    $lines = array_slice($lines, -$maxLines);
    $truncated = true;
  }

  return array(
    "ok" => true,
    "lines" => array_values($lines),
    "scannedByteCount" => $bytesRead,
    "scannedByteLimit" => $maxBytes,
    "fileSize" => $fileSize,
    "truncated" => $truncated
  );
}

function readAppdataCleanupPlusAuditLogTailLines($path, $limit) {
  $maxLines = max(1, (int)$limit);
  $lines = array();
  $tail = appdataCleanupPlusReadBoundedFileTail($path, $maxLines, 2097152);

  if ( empty($tail["ok"]) ) {
    return $lines;
  }

  foreach ( array_reverse($tail["lines"]) as $line ) {
    $line = trim((string)$line);
    if ( $line !== "" ) {
      $lines[] = $line;
    }
  }

  return array_slice($lines, 0, $maxLines);
}

function getLatestAppdataCleanupPlusAuditEntry() {
  $lines = readAppdataCleanupPlusAuditLogTailLines(appdataCleanupPlusAuditLogFile(), 1);

  if ( empty($lines) ) {
    return null;
  }

  $decoded = json_decode($lines[0], true);
  return is_array($decoded) ? $decoded : null;
}

function getAppdataCleanupPlusAuditHistory($limit=0) {
  $effectiveLimit = (int)$limit > 0 ? (int)$limit : appdataCleanupPlusDefaultAuditHistoryLimit();
  $lines = readAppdataCleanupPlusAuditLogTailLines(appdataCleanupPlusAuditLogFile(), $effectiveLimit);
  $entries = array();

  foreach ( $lines as $line ) {
    $decoded = json_decode($line, true);

    if ( is_array($decoded) ) {
      $entries[] = $decoded;
    }
  }

  return $entries;
}

function getAppdataCleanupPlusQuarantineRegistry() {
  return appdataCleanupPlusReadRequiredState(appdataCleanupPlusQuarantineRegistryFile(), "quarantine-registry");
}

function setAppdataCleanupPlusQuarantineRegistry($registry) {
  $saved = mutateAppdataCleanupPlusJsonFile(appdataCleanupPlusQuarantineRegistryFile(), array(), function() use ($registry) {
    return is_array($registry) ? $registry : array();
  }, "quarantine-registry");
  if ( $saved ) syncAppdataCleanupPlusScheduledPurgeJob();
  return $saved;
}

function appdataCleanupPlusScheduledPurgeJobFile() {
  $override = trim(str_replace("\\", "/", (string)getenv("APPDATA_CLEANUP_PLUS_PURGE_JOB_FILE")));
  if ( $override !== "" ) return $override;
  // An overridden state root is a test or a tool, never the server's own registry.
  return appdataCleanupPlusConfiguredStateRoot() === "" ? "/etc/cron.daily/appdata.cleanup.plus" : "";
}

function appdataCleanupPlusScheduledPurgeJobNeeded() {
  try {
    foreach ( getAppdataCleanupPlusQuarantineRegistry() as $record ) {
      if ( appdataCleanupPlusQuarantinePurgeTimestamp($record) ) return true;
    }
    return false;
  } catch ( AppdataCleanupPlusStateReadException $exception ) {
    // Unreadable is not empty: keep the job, it reports the damage.
    return true;
  }
}

function appdataCleanupPlusScheduledPurgeJob() {
  return "#!/bin/sh\n/usr/bin/php " . escapeshellarg(dirname(__DIR__) . "/scripts/scheduled-purge.php") . " 2>&1 >/dev/null | /usr/bin/logger -t appdata.cleanup.plus-scheduled-purge\n";
}

function appdataCleanupPlusScheduledPurgeJobInstalled($jobFile) {
  return is_file($jobFile) && is_executable($jobFile) && @file_get_contents($jobFile) === appdataCleanupPlusScheduledPurgeJob();
}

// A saved purge date does nothing without the job, so callers show this to the user.
function appdataCleanupPlusScheduledPurgeWarnings() {
  $jobFile = appdataCleanupPlusScheduledPurgeJobFile();
  clearstatcache();
  if ( $jobFile === "" || ! appdataCleanupPlusScheduledPurgeJobNeeded() || appdataCleanupPlusScheduledPurgeJobInstalled($jobFile) ) return array();
  return array("Purge dates were saved, but the daily purge job could not be installed. Set a purge date again or reinstall the plugin to retry.");
}

// The daily job exists only while an entry has a purge date.
function syncAppdataCleanupPlusScheduledPurgeJob() {
  $jobFile = appdataCleanupPlusScheduledPurgeJobFile();
  if ( $jobFile === "" ) return true;
  if ( ! ensureAppdataCleanupPlusConfigDir() ) return false;
  $lock = appdataCleanupPlusOpenJsonFileLock(appdataCleanupPlusQuarantineRegistryFile());
  if ( ! is_resource($lock) ) return false;

  try {
    if ( ! appdataCleanupPlusScheduledPurgeJobNeeded() ) return ! file_exists($jobFile) || @unlink($jobFile);

    if ( appdataCleanupPlusScheduledPurgeJobInstalled($jobFile) ) return true;
    $job = appdataCleanupPlusScheduledPurgeJob();
    $newFile = $jobFile . ".new"; // run-parts skips .new files
    if ( @file_put_contents($newFile, $job) === strlen($job) && @chmod($newFile, 0755) && @rename($newFile, $jobFile) ) return true;
    @unlink($newFile);
    error_log("appdata.cleanup.plus: daily-purge-job-not-installed " . $jobFile);
    return false;
  } finally {
    appdataCleanupPlusCloseJsonFileLock($lock);
  }
}

function mutateAppdataCleanupPlusQuarantineRegistry($mutator, &$committedRegistry=null) {
  $committedRegistry = null;
  if ( ! is_callable($mutator) || ! ensureAppdataCleanupPlusConfigDir() ) return false;
  $path = appdataCleanupPlusQuarantineRegistryFile();
  $lock = appdataCleanupPlusOpenJsonFileLock($path);
  if ( ! is_resource($lock) ) return false;
  $changed = false;
  try {
    // Missing state can be initialized; unreadable or corrupt existing state
    // must not be replaced by a mutation based on an assumed empty registry.
    $registry = appdataCleanupPlusReadRequiredState($path, "quarantine-registry");
    $next = call_user_func($mutator, $registry);
    if ( ! is_array($next) ) return false;
    $changed = $next !== $registry;
    if ( $changed && ! appdataCleanupPlusWriteJsonFileUnlocked($path, $next) ) return false;
    $committedRegistry = $next;
  } catch (AppdataCleanupPlusStateReadException $exception) {
    return false;
  } finally {
    appdataCleanupPlusCloseJsonFileLock($lock);
  }
  // Also when nothing changed: saving the same date again repairs a missing job.
  syncAppdataCleanupPlusScheduledPurgeJob();
  return true;
}

function appdataCleanupPlusStatsCacheState($nextState=null, $replace=false) {
  $runtime =& appdataCleanupPlusRuntimeStore();

  if ( ! isset($runtime["statsCacheState"]) || ! is_array($runtime["statsCacheState"]) ) {
    $loaded = readAppdataCleanupPlusJsonFile(appdataCleanupPlusStatsCacheFile(), array());

    $runtime["statsCacheState"] = array(
      "entries" => is_array($loaded) ? $loaded : array(),
      "dirty" => false,
      "shutdownRegistered" => false
    );
  }

  if ( $replace && is_array($nextState) ) {
    $runtime["statsCacheState"] = $nextState;
  }

  return $runtime["statsCacheState"];
}

function persistAppdataCleanupPlusStatsCacheIfDirty() {
  $state = appdataCleanupPlusStatsCacheState();

  if ( empty($state["dirty"]) ) {
    return true;
  }

  $entries = isset($state["entries"]) && is_array($state["entries"]) ? $state["entries"] : array();
  uasort($entries, function($left, $right) {
    $leftTime = isset($left["cachedAt"]) ? (int)$left["cachedAt"] : 0;
    $rightTime = isset($right["cachedAt"]) ? (int)$right["cachedAt"] : 0;
    return $rightTime <=> $leftTime;
  });
  $entries = array_slice($entries, 0, 512, true);

  if ( ! writeAppdataCleanupPlusJsonFile(appdataCleanupPlusStatsCacheFile(), $entries) ) {
    return false;
  }

  $state["entries"] = $entries;
  $state["dirty"] = false;
  appdataCleanupPlusStatsCacheState($state, true);
  return true;
}

function registerAppdataCleanupPlusStatsCachePersistence() {
  $state = appdataCleanupPlusStatsCacheState();

  if ( ! empty($state["shutdownRegistered"]) ) {
    return;
  }

  $state["shutdownRegistered"] = true;
  appdataCleanupPlusStatsCacheState($state, true);
  register_shutdown_function("persistAppdataCleanupPlusStatsCacheIfDirty");
}

function appdataCleanupPlusPathStatsCacheKey($path) {
  return sha1(appdataCleanupPlusCandidateKey($path));
}

function getCachedAppdataCleanupPlusPathStats($path) {
  $state = appdataCleanupPlusStatsCacheState();
  $entries = isset($state["entries"]) && is_array($state["entries"]) ? $state["entries"] : array();
  $cacheKey = appdataCleanupPlusPathStatsCacheKey($path);
  $entry = isset($entries[$cacheKey]) && is_array($entries[$cacheKey]) ? $entries[$cacheKey] : null;

  if ( ! $entry ) {
    return null;
  }

  $cachedAt = isset($entry["cachedAt"]) ? (int)$entry["cachedAt"] : 0;
  if ( ! $cachedAt || ($cachedAt + appdataCleanupPlusStatsCacheTtlSeconds()) < time() ) {
    return null;
  }

  return $entry;
}

function setCachedAppdataCleanupPlusPathStats($path, $stats) {
  $state = appdataCleanupPlusStatsCacheState();
  $entries = isset($state["entries"]) && is_array($state["entries"]) ? $state["entries"] : array();
  $cacheKey = appdataCleanupPlusPathStatsCacheKey($path);

  $entries[$cacheKey] = array(
    "path" => appdataCleanupPlusCandidateKey($path),
    "sizeBytes" => isset($stats["sizeBytes"]) ? $stats["sizeBytes"] : null,
    "lastModified" => isset($stats["lastModified"]) ? $stats["lastModified"] : null,
    "cachedAt" => time()
  );

  $state["entries"] = $entries;
  $state["dirty"] = true;
  appdataCleanupPlusStatsCacheState($state, true);
  registerAppdataCleanupPlusStatsCachePersistence();
  return true;
}

function clearCachedAppdataCleanupPlusPathStats($path) {
  $state = appdataCleanupPlusStatsCacheState();
  $entries = isset($state["entries"]) && is_array($state["entries"]) ? $state["entries"] : array();
  $cacheKey = appdataCleanupPlusPathStatsCacheKey($path);

  if ( ! isset($entries[$cacheKey]) ) {
    return true;
  }

  unset($entries[$cacheKey]);
  $state["entries"] = $entries;
  $state["dirty"] = true;
  appdataCleanupPlusStatsCacheState($state, true);
  registerAppdataCleanupPlusStatsCachePersistence();
  return true;
}

function appdataCleanupPlusSnapshotTtlSeconds() {
  return 1800;
}

function cleanupExpiredAppdataCleanupPlusSnapshots() {
  $root = appdataCleanupPlusSnapshotStorageDir();
  if ( ! is_dir($root) ) return 0;
  // Lock outside removable scope directories. New writers create their scope
  // only after taking this same lock, so expiry cannot strand a pending write.
  $lock = appdataCleanupPlusOpenJsonFileLock($root);
  if ( ! is_resource($lock) ) return 0;
  $inspectedCount = 0;
  try {
    foreach ( (array)glob($root . "/*/*.json") as $snapshotFile ) {
      if ( is_link($snapshotFile) || pathHasSymlinkSegment($snapshotFile) ) continue;
      $inspectedCount++;
      $snapshot = readAppdataCleanupPlusJsonFile($snapshotFile, array());
      $expiresAt = isset($snapshot["expiresAt"]) ? strtotime((string)$snapshot["expiresAt"]) : 0;
      if ( ! $expiresAt || $expiresAt < time() ) @unlink($snapshotFile);
    }
    foreach ( (array)glob($root . "/*", GLOB_ONLYDIR) as $scopeDir ) {
      if ( ! is_link($scopeDir) && ! pathHasSymlinkSegment($scopeDir) ) @rmdir($scopeDir);
    }
  } finally {
    appdataCleanupPlusCloseJsonFileLock($lock);
  }
  return $inspectedCount;
}

function writeAppdataCleanupPlusSnapshot($candidateMap, &$timing=null) {
  $started = hrtime(true);
  $inspectedCount = cleanupExpiredAppdataCleanupPlusSnapshots();
  $commitStarted = hrtime(true);

  $snapshot = array(
    "token" => appdataCleanupPlusRandomToken(),
    "scope" => appdataCleanupPlusSnapshotScopeKey(),
    "zfsReviewKey" => bin2hex(random_bytes(32)),
    "issuedAt" => date("c"),
    "expiresAt" => date("c", time() + appdataCleanupPlusSnapshotTtlSeconds()),
    "candidates" => is_array($candidateMap) ? $candidateMap : array()
  );

  $snapshotFile = appdataCleanupPlusSnapshotFile($snapshot["token"]);
  $written = $snapshotFile && writeAppdataCleanupPlusJsonFile($snapshotFile, $snapshot);
  if (is_array($timing)) {
    $timing = array(
      "pruneMs" => (int)round(($commitStarted - $started) / 1000000),
      "commitMs" => (int)round((hrtime(true) - $commitStarted) / 1000000),
      "pruneInspectedCount" => $inspectedCount
    );
  }
  return $written ? $snapshot : null;
}

function getAppdataCleanupPlusSnapshot($token) {
  $snapshotFile = appdataCleanupPlusSnapshotFile($token);

  if ( ! $snapshotFile ) {
    return array();
  }

  return readAppdataCleanupPlusJsonFile($snapshotFile, array());
}

function getValidatedAppdataCleanupPlusSnapshot($token) {
  cleanupExpiredAppdataCleanupPlusSnapshots();
  $snapshot = getAppdataCleanupPlusSnapshot($token);
  $expiresAt = isset($snapshot["expiresAt"]) ? strtotime((string)$snapshot["expiresAt"]) : 0;
  $scope = isset($snapshot["scope"]) ? (string)$snapshot["scope"] : "";

  if ( ! $token || empty($snapshot["token"]) || ! hash_equals((string)$snapshot["token"], (string)$token) ) {
    return null;
  }

  if ( ! $scope || ! hash_equals($scope, (string)appdataCleanupPlusSnapshotScopeKey()) ) {
    return null;
  }

  if ( ! $expiresAt || $expiresAt < time() ) {
    return null;
  }

  if ( empty($snapshot["candidates"]) || ! is_array($snapshot["candidates"]) ) {
    return null;
  }

  return $snapshot;
}

?>
