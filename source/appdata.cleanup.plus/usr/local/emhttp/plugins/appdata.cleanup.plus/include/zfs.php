<?php

function appdataCleanupPlusPathContainsUnsafeSegments($path) {
  $rawPath = str_replace("\\", "/", (string)$path);

  if ( strpos($rawPath, "\0") !== false ) {
    return true;
  }

  foreach ( explode("/", $rawPath) as $segment ) {
    if ( $segment === "." || $segment === ".." ) {
      return true;
    }
  }

  return false;
}

function appdataCleanupPlusCanonicalizeZfsPath($path) {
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

function appdataCleanupPlusIsAbsoluteZfsPath($path) {
  $normalized = appdataCleanupPlusCanonicalizeZfsPath($path);
  return $normalized !== "" && isset($normalized[0]) && $normalized[0] === "/";
}

function appdataCleanupPlusPathMatchesZfsRoot($path, $root) {
  $normalizedPath = appdataCleanupPlusCanonicalizeZfsPath($path);
  $normalizedRoot = appdataCleanupPlusCanonicalizeZfsPath($root);

  if ( $normalizedPath === "" || $normalizedRoot === "" ) {
    return false;
  }

  if ( $normalizedPath === $normalizedRoot ) {
    return true;
  }

  return strpos($normalizedPath . "/", rtrim($normalizedRoot, "/") . "/") === 0;
}

function appdataCleanupPlusApplyZfsRootMapping($path, $fromRoot, $toRoot) {
  $normalizedPath = appdataCleanupPlusCanonicalizeZfsPath($path);
  $normalizedFromRoot = appdataCleanupPlusCanonicalizeZfsPath($fromRoot);
  $normalizedToRoot = appdataCleanupPlusCanonicalizeZfsPath($toRoot);

  if (
    $normalizedPath === "" ||
    $normalizedFromRoot === "" ||
    $normalizedToRoot === "" ||
    ! appdataCleanupPlusPathMatchesZfsRoot($normalizedPath, $normalizedFromRoot)
  ) {
    return "";
  }

  if ( $normalizedPath === $normalizedFromRoot ) {
    return $normalizedToRoot;
  }

  return rtrim($normalizedToRoot, "/") . substr($normalizedPath, strlen($normalizedFromRoot));
}

function appdataCleanupPlusNormalizeSingleZfsPathMapping($mapping) {
  $shareRoot = "";
  $datasetRoot = "";

  if ( is_string($mapping) ) {
    $parts = preg_split('/\s*=>\s*|\s*=\s*/', trim((string)$mapping), 2);
    if ( is_array($parts) ) {
      $shareRoot = isset($parts[0]) ? trim((string)$parts[0]) : "";
      $datasetRoot = isset($parts[1]) ? trim((string)$parts[1]) : "";
    }
  } elseif ( is_array($mapping) ) {
    $shareRoot = isset($mapping["shareRoot"]) ? trim((string)$mapping["shareRoot"]) : "";
    $datasetRoot = isset($mapping["datasetRoot"]) ? trim((string)$mapping["datasetRoot"]) : "";
  }

  $shareRoot = appdataCleanupPlusCanonicalizeZfsPath($shareRoot);
  $datasetRoot = appdataCleanupPlusCanonicalizeZfsPath($datasetRoot);

  if (
    ! appdataCleanupPlusIsAbsoluteZfsPath($shareRoot) ||
    ! appdataCleanupPlusIsAbsoluteZfsPath($datasetRoot) ||
    $shareRoot === $datasetRoot
  ) {
    return array();
  }

  return array(
    "shareRoot" => $shareRoot,
    "datasetRoot" => $datasetRoot
  );
}

function appdataCleanupPlusNormalizeZfsPathMappings($mappings) {
  static $cache = array();
  $cacheKey = md5(json_encode($mappings));
  $normalizedMappings = array();
  $seen = array();

  if ( isset($cache[$cacheKey]) ) {
    return $cache[$cacheKey];
  }

  if ( is_string($mappings) ) {
    $decodedMappings = json_decode($mappings, true);
    if ( is_array($decodedMappings) ) {
      $mappings = $decodedMappings;
    } else {
      $mappings = preg_split('/\r\n|\r|\n/', (string)$mappings);
    }
  }

  if ( ! is_array($mappings) ) {
    $cache[$cacheKey] = array();
    return $cache[$cacheKey];
  }

  foreach ( $mappings as $mapping ) {
    $normalizedMapping = appdataCleanupPlusNormalizeSingleZfsPathMapping($mapping);
    $mappingKey = "";

    if ( empty($normalizedMapping) ) {
      continue;
    }

    $mappingKey = $normalizedMapping["shareRoot"] . "=>" . $normalizedMapping["datasetRoot"];
    if ( isset($seen[$mappingKey]) ) {
      continue;
    }

    $seen[$mappingKey] = true;
    $normalizedMappings[] = $normalizedMapping;
  }

  $cache[$cacheKey] = array_values($normalizedMappings);
  return $cache[$cacheKey];
}

function appdataCleanupPlusGetConfiguredZfsPathMappings($settings=null) {
  if ( ! is_array($settings) ) {
    $settings = function_exists("getAppdataCleanupPlusSafetySettings")
      ? getAppdataCleanupPlusSafetySettings()
      : array();
  }

  return appdataCleanupPlusNormalizeZfsPathMappings(isset($settings["zfsPathMappings"]) ? $settings["zfsPathMappings"] : array());
}

function appdataCleanupPlusValidateZfsPathMapping($mapping) {
  $rawShareRoot = is_array($mapping) && isset($mapping["shareRoot"]) ? (string)$mapping["shareRoot"] : "";
  $rawDatasetRoot = is_array($mapping) && isset($mapping["datasetRoot"]) ? (string)$mapping["datasetRoot"] : "";

  if ( is_string($mapping) ) {
    $rawParts = preg_split('/\s*=>\s*|\s*=\s*/', trim($mapping), 2);
    $rawShareRoot = isset($rawParts[0]) ? (string)$rawParts[0] : "";
    $rawDatasetRoot = isset($rawParts[1]) ? (string)$rawParts[1] : "";
  }

  if ( appdataCleanupPlusPathContainsUnsafeSegments($rawShareRoot) || appdataCleanupPlusPathContainsUnsafeSegments($rawDatasetRoot) ) {
    return "ZFS path mappings cannot contain '.' or '..' path segments.";
  }

  $normalizedMapping = appdataCleanupPlusNormalizeSingleZfsPathMapping($mapping);

  if ( empty($normalizedMapping) ) {
    return "Each ZFS path mapping must use two absolute roots in the form '/mnt/user/appdata => /mnt/pool/appdata'.";
  }

  foreach ( array("shareRoot", "datasetRoot") as $field ) {
    if ( in_array($normalizedMapping[$field], array("/", "/mnt", "/mnt/user", "/mnt/cache"), true) ) {
      return "ZFS path mappings must point to dedicated appdata roots, not mount roots.";
    }
  }

  if (appdataCleanupPlusPathMatchesZfsRoot($normalizedMapping["shareRoot"], $normalizedMapping["datasetRoot"]) || appdataCleanupPlusPathMatchesZfsRoot($normalizedMapping["datasetRoot"], $normalizedMapping["shareRoot"])) {
    return "ZFS path mappings cannot use overlapping roots.";
  }

  return "";
}

// Distinct roots must be disjoint. Equal endpoints permit finite multi-hop
// aliases; proper overlaps can create expanding cycles across several rules.
function appdataCleanupPlusValidateZfsPathMappings($mappings) {
  $mappings = appdataCleanupPlusNormalizeZfsPathMappings($mappings);
  if (count($mappings) > 64) return "ZFS path mappings exceed the safe resolution limit.";
  $roots = array();
  foreach ($mappings as $mapping) {
    $reason = appdataCleanupPlusValidateZfsPathMapping($mapping);
    if ($reason !== "") return $reason;
    foreach (array($mapping["shareRoot"], $mapping["datasetRoot"]) as $root) {
      if (strlen($root) > 4096) return "ZFS path mappings exceed the safe resolution limit.";
      foreach ($roots as $other) {
        if ($root !== $other && (appdataCleanupPlusPathMatchesZfsRoot($root, $other) || appdataCleanupPlusPathMatchesZfsRoot($other, $root))) return "ZFS path mappings cannot use overlapping roots.";
      }
      $roots[$root] = $root;
    }
  }
  return "";
}

function appdataCleanupPlusExpandZfsMappedPathVariants($path, $settings=null) {
  $normalizedPath = appdataCleanupPlusCanonicalizeZfsPath($path);
  $variants = array();

  if ( $normalizedPath === "" ) {
    return array();
  }

  foreach ( appdataCleanupPlusGetConfiguredZfsPathMappings($settings) as $mapping ) {
    $mappedToDatasetRoot = appdataCleanupPlusApplyZfsRootMapping($normalizedPath, $mapping["shareRoot"], $mapping["datasetRoot"]);
    $mappedToShareRoot = appdataCleanupPlusApplyZfsRootMapping($normalizedPath, $mapping["datasetRoot"], $mapping["shareRoot"]);

    if ( $mappedToDatasetRoot !== "" ) {
      $variants[$mappedToDatasetRoot] = true;
    }

    if ( $mappedToShareRoot !== "" ) {
      $variants[$mappedToShareRoot] = true;
    }
  }

  return array_values(array_keys($variants));
}

function appdataCleanupPlusBuildZfsResolutionPathVariants($path, $settings=null, $includeProtectionAliases=false) {
  $variants = array();
  $pending = array();
  $normalizedPath = appdataCleanupPlusCanonicalizeZfsPath($path);
  if ($normalizedPath !== "") clearstatcache(true, $normalizedPath);
  $realPath = $normalizedPath !== "" ? @realpath($normalizedPath) : false;

  if ( $normalizedPath === "" ) {
    return array();
  }

  $reason = appdataCleanupPlusValidateZfsPathMappings(appdataCleanupPlusGetConfiguredZfsPathMappings($settings));
  if ($reason !== "") throw new RuntimeException($reason);
  if (strlen($normalizedPath) > 4096) throw new RuntimeException("ZFS path mappings exceed the safe resolution limit.");

  $variants[$normalizedPath] = true;
  if ( $realPath ) {
    $variants[appdataCleanupPlusCanonicalizeZfsPath($realPath)] = true;
  }
  if ($includeProtectionAliases) {
    foreach (array_keys($variants) as $variant) $variants[appdataCleanupPlusShareLikeComparisonPath($variant)] = true;
  }

  $pending = array_keys($variants);
  while ( ! empty($pending) ) {
    $currentPath = array_shift($pending);

    foreach ( appdataCleanupPlusExpandZfsMappedPathVariants($currentPath, $settings) as $variant ) {
      if ( $variant === "" || isset($variants[$variant]) ) {
        continue;
      }

      if (strlen($variant) > 4096 || count($variants) >= 128) throw new RuntimeException("ZFS path mappings exceed the safe resolution limit.");

      $variants[$variant] = true;
      if ($includeProtectionAliases) $variants[appdataCleanupPlusShareLikeComparisonPath($variant)] = true;
      if (count($variants) > 128) throw new RuntimeException("ZFS path mappings exceed the safe resolution limit.");
      $pending[] = $variant;
    }
  }

  return array_values(array_filter(array_keys($variants), "strlen"));
}

function appdataCleanupPlusZfsClientCommandPrefix() {
  $commandOverride = trim((string)getenv("APPDATA_CLEANUP_PLUS_ZFS_CLIENT_COMMAND"));
  $pathOverride = trim((string)getenv("APPDATA_CLEANUP_PLUS_ZFS_CLIENT_PATH"));

  if ( $commandOverride !== "" ) {
    return $commandOverride;
  }

  if ( $pathOverride !== "" ) {
    return escapeshellarg($pathOverride);
  }

  return "zfs";
}

function appdataCleanupPlusRunZfsCommand($arguments) {
  $command = appdataCleanupPlusZfsClientCommandPrefix();
  $output = array();
  $returnCode = 1;

  foreach ( (array)$arguments as $argument ) {
    $command .= " " . escapeshellarg((string)$argument);
  }

  @exec($command . " 2>&1", $output, $returnCode);

  return array(
    "ok" => $returnCode === 0,
    "command" => $command,
    "output" => array_values($output),
    "outputText" => trim(implode("\n", $output)),
    "statusCode" => (int)$returnCode
  );
}

function appdataCleanupPlusGetZfsDatasetMountMap($refresh=false) {
  static $cache = null;
  $commandResult = array();
  $mountMap = array();

  if ( ! $refresh && $cache !== null ) {
    return $cache;
  }

  $commandResult = appdataCleanupPlusRunZfsCommand(array("list", "-H", "-o", "name,mounted,mountpoint", "-t", "filesystem"));
  if ( ! $commandResult["ok"] ) {
    $cache = array(
      "ok" => false,
      "message" => $commandResult["outputText"] !== ""
        ? $commandResult["outputText"]
        : "The zfs CLI could not be queried."
    );
    return $cache;
  }

  $live = appdataCleanupPlusLiveZfsMounts();
  $invalid = array("ok" => false, "message" => "The ZFS dataset could not be destroyed safely.");
  if ($live === null) return $cache = $invalid;

  $unverified = $live["paths"];
  $listed = array();
  $claimedMounts = array();
  foreach ( $commandResult["output"] as $line ) {
    if ( count($commandResult["output"]) === 1 && $line === "no datasets available" ) break;
    $parts = explode("\t", $line);
    if (count($parts) !== 3 || $parts[0] === "" || isset($listed[$parts[0]]) ||
        !in_array($parts[1], array("yes", "no"), true)) return $cache = $invalid;
    list($datasetName, $mounted, $mountpoint) = $parts;
    $listed[$datasetName] = true;
    if ($mounted === "no" && !isset($live["datasets"][$datasetName])) continue;
    if ( in_array($mountpoint, array("none", "legacy", "-"), true) ) continue;
    $canonical = appdataCleanupPlusCanonicalizeZfsPath($mountpoint);
    if (!appdataCleanupPlusIsAbsoluteZfsPath($canonical) || isset($claimedMounts[$canonical])) return $cache = $invalid;
    $claimedMounts[$canonical] = true;
    if ($mounted !== "yes" || $canonical !== $mountpoint || ($live["datasets"][$datasetName] ?? array()) !== array($mountpoint) ||
        ($live["paths"][$mountpoint] ?? null) !== $datasetName) {
      $unverified[$canonical] = false;
      continue;
    }
    $mountMap[$mountpoint] = $datasetName;
    unset($unverified[$mountpoint]);
  }

  $cache = array(
    "ok" => true,
    "mountMap" => $mountMap,
    "unverifiedMounts" => array_keys($unverified)
  );
  return $cache;
}

function appdataCleanupPlusLiveZfsMounts() {
  $records = appdataCleanupPlusReadMountInfoRecords();
  if ($records === null) return null;
  $paths = $datasets = $seen = $mountIds = array();
  foreach ($records as $record) {
    $path = $record["path"];
    $seen[$path] = ($seen[$path] ?? 0) + 1;
    if ($record["type"] !== "zfs") continue;
    $paths[$path] = $record["root"] === "/" ? $record["source"] : false;
    $datasets[$record["source"]][] = $path;
    $mountIds[$path] = $record["id"];
  }
  foreach ($paths as $path => $name) {
    if ($seen[$path] !== 1) $paths[$path] = false;
  }
  return array("paths" => $paths, "datasets" => $datasets, "mountIds" => $mountIds);
}

function appdataCleanupPlusFindMatchingZfsMappingsForVariants($variants, $settings=null) {
  $matchedMappings = array();
  $seen = array();

  foreach ( appdataCleanupPlusGetConfiguredZfsPathMappings($settings) as $mapping ) {
    $shareRoot = isset($mapping["shareRoot"]) ? appdataCleanupPlusCanonicalizeZfsPath($mapping["shareRoot"]) : "";
    $datasetRoot = isset($mapping["datasetRoot"]) ? appdataCleanupPlusCanonicalizeZfsPath($mapping["datasetRoot"]) : "";
    $mappingKey = $shareRoot . "=>" . $datasetRoot;

    if ( $shareRoot === "" || $datasetRoot === "" || isset($seen[$mappingKey]) ) {
      continue;
    }

    foreach ( (array)$variants as $variant ) {
      if (
        appdataCleanupPlusPathMatchesZfsRoot($variant, $shareRoot) ||
        appdataCleanupPlusPathMatchesZfsRoot($variant, $datasetRoot)
      ) {
        $matchedMappings[] = array(
          "shareRoot" => $shareRoot,
          "datasetRoot" => $datasetRoot
        );
        $seen[$mappingKey] = true;
        break;
      }
    }
  }

  return $matchedMappings;
}

function appdataCleanupPlusBuildZfsResolutionDetail($kind, $matchedMapping=array(), $variants=array(), $datasetMap=array()) {
  $normalizedKind = trim((string)$kind);
  $shareRoot = isset($matchedMapping["shareRoot"]) ? trim((string)$matchedMapping["shareRoot"]) : "";
  $datasetRoot = isset($matchedMapping["datasetRoot"]) ? trim((string)$matchedMapping["datasetRoot"]) : "";
  $variantHints = array();

  foreach ( (array)$variants as $variant ) {
    $normalizedVariant = appdataCleanupPlusCanonicalizeZfsPath($variant);
    if ( $normalizedVariant === "" ) {
      continue;
    }

    if ( $datasetRoot !== "" && appdataCleanupPlusPathMatchesZfsRoot($normalizedVariant, $datasetRoot) ) {
      $variantHints[] = $normalizedVariant;
    }
  }

  if ( $normalizedKind === "exact_dataset" ) {
    return "This row resolves to an exact ZFS dataset mountpoint.";
  }

  if ( $normalizedKind === "zfs_unavailable" ) {
    return "A configured ZFS mapping matched this path, but the zfs CLI could not be queried safely.";
  }

  if ( $normalizedKind === "mapped_no_exact_mountpoint" ) {
    if ( $shareRoot !== "" && $datasetRoot !== "" ) {
      if ( ! empty($variantHints) ) {
        return acpMessage("The configured mapping matched ({share} => {dataset}), but none of the resolved dataset-side paths matched an exact ZFS dataset mountpoint. Exact mountpoint matches are required before dataset delete can be used.", array("share" => $shareRoot, "dataset" => $datasetRoot));
      }

      return acpMessage("The configured mapping matched ({share} => {dataset}), but this row does not resolve to an exact ZFS dataset mountpoint. Exact mountpoint matches are required before dataset delete can be used.", array("share" => $shareRoot, "dataset" => $datasetRoot));
    }

    return "A configured ZFS mapping matched this path, but it does not resolve to an exact ZFS dataset mountpoint.";
  }

  return "";
}

function appdataCleanupPlusResolveStorageForPath($path, $settings=null, $refresh=false) {
  static $cache = array();
  $normalizedPath = appdataCleanupPlusCanonicalizeZfsPath($path);
  $cacheKey = md5($normalizedPath . "|" . json_encode(appdataCleanupPlusGetConfiguredZfsPathMappings($settings)));
  $datasetMap = array();
  $variants = array();
  $mappingMatched = false;
  $matchedMappings = array();
  $matchedMapping = array();

  if ( ! $refresh && isset($cache[$cacheKey]) ) {
    return $cache[$cacheKey];
  }

  $cache[$cacheKey] = array(
    "kind" => "filesystem",
    "label" => "Filesystem",
    "detail" => "",
    "datasetName" => "",
    "datasetMountpoint" => "",
    "mappingMatched" => false,
    "matchedMapping" => array(),
    "matchedMappings" => array(),
    "resolutionKind" => "filesystem",
    "resolutionDetail" => "",
    "resolutionVariants" => array(),
    "lockReason" => ""
  );

  if ( $normalizedPath === "" ) {
    return $cache[$cacheKey];
  }

  $variants = appdataCleanupPlusBuildZfsResolutionPathVariants($normalizedPath, $settings);
  $matchedMappings = appdataCleanupPlusFindMatchingZfsMappingsForVariants($variants, $settings);
  $mappingMatched = ! empty($matchedMappings);
  $matchedMapping = $mappingMatched ? $matchedMappings[0] : array();

  $cache[$cacheKey]["mappingMatched"] = $mappingMatched;
  $cache[$cacheKey]["matchedMapping"] = $matchedMapping;
  $cache[$cacheKey]["matchedMappings"] = $matchedMappings;
  $cache[$cacheKey]["resolutionVariants"] = array_values($variants);

  if ( $mappingMatched ) {
    $cache[$cacheKey]["resolutionKind"] = "mapped_no_exact_mountpoint";
    $cache[$cacheKey]["resolutionDetail"] = appdataCleanupPlusBuildZfsResolutionDetail(
      "mapped_no_exact_mountpoint",
      $matchedMapping,
      $variants
    );
  }

  $sharePath = preg_match('#^/mnt/(?:user|user0)(?:/|$)#', $normalizedPath) ||
    preg_match('#^/mnt/(?:user|user0)(?:/|$)#', (string)@realpath($normalizedPath));
  $datasetMap = appdataCleanupPlusGetZfsDatasetMountMap($refresh);
  if ( ! $datasetMap["ok"] ) {
    if ( $mappingMatched ) {
      $cache[$cacheKey] = array(
        "kind" => "zfs_unavailable",
        "label" => "ZFS unavailable",
        "detail" => "",
        "datasetName" => "",
        "datasetMountpoint" => "",
        "mappingMatched" => true,
        "matchedMapping" => $matchedMapping,
        "matchedMappings" => $matchedMappings,
        "resolutionKind" => "zfs_unavailable",
        "resolutionDetail" => appdataCleanupPlusBuildZfsResolutionDetail("zfs_unavailable", $matchedMapping, $variants),
        "resolutionVariants" => array_values($variants),
        "lockReason" => "A configured ZFS path mapping matched this path, but the zfs CLI could not be queried safely."
      );
    } elseif ( $sharePath ) {
      $cache[$cacheKey]["kind"] = "zfs_unavailable";
      $cache[$cacheKey]["label"] = "ZFS unavailable";
      $cache[$cacheKey]["resolutionKind"] = "zfs_unavailable";
      $cache[$cacheKey]["lockReason"] = "ZFS backing could not be verified because the dataset inventory was unavailable.";
      $cache[$cacheKey]["resolutionDetail"] = $cache[$cacheKey]["lockReason"];
    }

    return $cache[$cacheKey];
  }

  foreach ($datasetMap["unverifiedMounts"] as $mountpoint) {
    foreach ($variants as $variant) {
      $match = $sharePath
        ? appdataCleanupPlusPathMatchesZfsRoot(appdataCleanupPlusShareLikeComparisonPath($mountpoint), appdataCleanupPlusShareLikeComparisonPath($variant))
        : appdataCleanupPlusPathMatchesZfsRoot($mountpoint, $variant);
      if (!$match) continue;
      $cache[$cacheKey]["kind"] = $cache[$cacheKey]["resolutionKind"] = "zfs_unavailable";
      $cache[$cacheKey]["label"] = "ZFS unavailable";
      $cache[$cacheKey]["lockReason"] = $cache[$cacheKey]["resolutionDetail"] = "ZFS dataset mapping changed since the last scan. Rescan before continuing.";
      return $cache[$cacheKey];
    }
  }
  $matchedMounts = array_intersect_key($datasetMap["mountMap"], array_fill_keys($variants, true));
  if (count(array_unique(array_values($matchedMounts))) > 1) {
    $cache[$cacheKey]["kind"] = "zfs_unavailable";
    $cache[$cacheKey]["resolutionKind"] = "zfs_unavailable";
    $cache[$cacheKey]["label"] = "ZFS unavailable";
    $cache[$cacheKey]["lockReason"] = "ZFS dataset mapping changed since the last scan. Rescan before continuing.";
    $cache[$cacheKey]["resolutionDetail"] = $cache[$cacheKey]["lockReason"];
    return $cache[$cacheKey];
  }

  foreach ( $variants as $variant ) {
    if ( empty($datasetMap["mountMap"][$variant]) ) {
      continue;
    }

    $cache[$cacheKey] = array(
      "kind" => "zfs",
      "label" => "ZFS dataset",
      "detail" => (string)$datasetMap["mountMap"][$variant],
      "datasetName" => (string)$datasetMap["mountMap"][$variant],
      "datasetMountpoint" => $variant,
      "mappingMatched" => $mappingMatched,
      "matchedMapping" => $matchedMapping,
      "matchedMappings" => $matchedMappings,
      "resolutionKind" => "exact_dataset",
      "resolutionDetail" => appdataCleanupPlusBuildZfsResolutionDetail("exact_dataset", $matchedMapping, $variants),
      "resolutionVariants" => array_values($variants),
      "lockReason" => ""
    );
    return $cache[$cacheKey];
  }

  // A share-relative spelling is protection evidence, never physical identity.
  // Explicit pool paths must not inherit a different pool's dataset. FUSE share
  // paths with a possible dataset backing remain locked until mapped explicitly.
  if ( $sharePath ) {
    foreach ( $datasetMap["mountMap"] as $mountpoint => $datasetName ) {
      if (appdataCleanupPlusPathMatchesZfsRoot(appdataCleanupPlusShareLikeComparisonPath($mountpoint), appdataCleanupPlusShareLikeComparisonPath($normalizedPath))) {
        $cache[$cacheKey]["kind"] = "zfs_unavailable";
        $cache[$cacheKey]["resolutionKind"] = "zfs_unavailable";
        $cache[$cacheKey]["label"] = "ZFS unavailable";
        $cache[$cacheKey]["lockReason"] = "ZFS backing could not be verified. Review or add a path mapping in Tools > ZFS path mappings, then rescan.";
        $cache[$cacheKey]["resolutionDetail"] = $cache[$cacheKey]["lockReason"];
        break;
      }
    }
  }

  return $cache[$cacheKey];
}

// Dataset ancestry is independent of filesystem ancestry. Never use the
// abbreviated UI impact list or the cached mount map to authorize recursion.
function appdataCleanupPlusReadZfsDestroyScope($datasetName, $recursive) {
  $result = appdataCleanupPlusRunZfsCommand(array(
    "list", "-H", "-p", "-o", "name,type,mountpoint,guid,mounted", "-t", "filesystem,volume,snapshot", "-r", $datasetName
  ));
  if (!$result["ok"] || !$result["output"] || count($result["output"]) > 10000) return null;
  $live = appdataCleanupPlusLiveZfsMounts();
  if ($live === null) return null;

  $filesystems = array();
  $snapshots = array();
  $mountpoints = array();
  foreach ($result["output"] as $line) {
    $fields = explode("\t", $line);
    if (count($fields) !== 5) return null;
    list($name, $type, $mountpoint, $guid, $mounted) = $fields;
    if (!preg_match('/^\d{1,20}$/D', $guid) || $guid === "0" || preg_match('/[\x00-\x1f\x7f]/', $name) ||
        isset($filesystems[$name]) || isset($snapshots[$name]) ||
        ($name !== $datasetName && strpos($name, $datasetName . "/") !== 0 && strpos($name, $datasetName . "@") !== 0)) return null;

    if ($type === "snapshot" && strpos($name, "@") !== false) {
      $snapshots[$name] = $guid;
      continue;
    }

    // Unmounted, legacy and volume descendants have no verifiable folder identity.
    if ($type !== "filesystem" || $mounted !== "yes" || strpos($name, "@") !== false ||
        appdataCleanupPlusPathContainsUnsafeSegments($mountpoint) ||
        !appdataCleanupPlusIsAbsoluteZfsPath($mountpoint)) return null;
    if (appdataCleanupPlusCanonicalizeZfsPath($mountpoint) !== $mountpoint ||
        ($live["datasets"][$name] ?? array()) !== array($mountpoint) ||
        ($live["paths"][$mountpoint] ?? null) !== $name) return null;
    if (isset($mountpoints[$mountpoint])) return null;
    $mountpoints[$mountpoint] = true;
    $filesystems[$name] = array("mountpoint" => $mountpoint, "guid" => $guid, "mountId" => $live["mountIds"][$mountpoint]);
  }
  if (!isset($filesystems[$datasetName]) || (!$recursive && (count($filesystems) !== 1 || $snapshots))) return null;
  $rootMount = $filesystems[$datasetName]["mountpoint"];
  foreach ($live["datasets"] as $name => $paths) {
    if (strpos($name, $datasetName . "/") === 0 && !isset($filesystems[$name])) return null;
  }
  foreach ($filesystems as $name => $filesystem) {
    if ($name !== $datasetName && strpos($filesystem["mountpoint"], rtrim($rootMount, "/") . "/") !== 0) return null;
  }
  foreach ($snapshots as $name => $guid) {
    if (!isset($filesystems[explode("@", $name, 2)[0]])) return null;
  }
  ksort($filesystems, SORT_STRING);
  ksort($snapshots, SORT_STRING);
  return array(
    "filesystems" => $filesystems,
    "snapshots" => $snapshots,
    "mountpoint" => $filesystems[$datasetName]["mountpoint"],
    "digest" => hash("sha256", appdataCleanupPlusJsonEncode(array($datasetName, (bool)$recursive, $filesystems, $snapshots)))
  );
}

function appdataCleanupPlusZfsDestroyScopeLockReason($scope, $settings) {
  $paths = array_column($scope["filesystems"], "mountpoint");
  $inventory = appdataCleanupPlusDockerInventory();
  if (!$inventory["ok"]) return $inventory["message"];
  $meta = array();
  $composePaths = appdataCleanupPlusComposeReferencedPaths($settings, $meta);
  if (!empty($meta["uncertain"])) return appdataCleanupPlusComposeInventoryUncertainMessage();

  foreach ($paths as $path) {
    $classification = classifyAppdataCandidate($path, $settings);
    if (empty($classification["canDelete"])) return $classification["riskReason"];
    $reason = buildPathSecurityLockReason($path, $settings, array("kind" => "zfs"));
    if ($reason === "") $reason = appdataCleanupPlusCandidateQuarantineReason($path, $settings);
    if ($reason !== "") return $reason;
    if (appdataCleanupPlusMountEvidence($path, $inventory["containers"], $settings)) return "An installed container now mounts this folder, a parent folder, or a child folder. Rescan before continuing.";
    foreach ($composePaths as $composePath) {
      if (appdataCleanupPlusPathsOverlap($path, $composePath) && !appdataCleanupPlusIsBroadMountAccess($path, $composePath, $settings)) return "A Docker Compose stack now references this folder. Rescan before continuing.";
    }
  }

  // Inspect the verified physical trees once.
  // A nested mount outside the verified destroy scope is never traversed.
  foreach ($paths as $path) {
    foreach ($paths as $otherPath) {
      if ($path !== $otherPath && strpos($path, rtrim($otherPath, "/") . "/") === 0) continue 2;
    }
    $reason = inspectDirectoryTreeForUnsafeEntries($path, array(
      "allowRootMount" => true, "allowedMounts" => $paths,
      "allowSymlinkEntries" => true, "protectQuarantine" => true
    ));
    if ($reason !== "") return $reason;
  }
  return "";
}

function appdataCleanupPlusPreviewZfsDatasetDestroy($datasetName, $settings=null) {
  $datasetName = trim((string)$datasetName);
  if ($datasetName === "") return array("ok" => false, "message" => "The ZFS dataset name was missing.");
  if ($settings === null) $settings = getAppdataCleanupPlusSafetySettings();
  $failure = "The ZFS dataset could not be destroyed safely.";

  $preview = appdataCleanupPlusRunZfsCommand(array("destroy", "-nvp", $datasetName));
  $recursive = false;
  if (!$preview["ok"] && preg_match('/child|snapshot|dependent|clone/i', $preview["outputText"])) {
    $recursive = true;
    $preview = appdataCleanupPlusRunZfsCommand(array("destroy", "-nrvp", $datasetName));
  }
  if (!$preview["ok"]) return array("ok" => false, "message" => $preview["outputText"] ?: $failure);

  $scope = appdataCleanupPlusReadZfsDestroyScope($datasetName, $recursive);
  if ($scope === null) return array("ok" => false, "recursive" => $recursive, "message" => $failure);
  $reason = appdataCleanupPlusZfsDestroyScopeLockReason($scope, $settings);
  if ($reason !== "") return array("ok" => false, "recursive" => $recursive, "message" => $reason);

  $childDatasets = array_values(array_diff(array_keys($scope["filesystems"]), array($datasetName)));
  $snapshots = array_keys($scope["snapshots"]);
  $summary = array();
  if ($childDatasets) $summary[] = acpCountMessage("Recursive destroy will also remove {count} child datasets.", count($childDatasets));
  if ($snapshots) $summary[] = acpCountMessage("Recursive destroy will also remove {count} snapshots.", count($snapshots));
  return array(
    "ok" => true,
    "recursive" => $recursive,
    "message" => acpMessage($recursive ? "Would destroy ZFS dataset '{dataset}' recursively." : "Would destroy ZFS dataset '{dataset}'.", array("dataset" => $datasetName)),
    "impactSummary" => $summary ? acpJoinMessages($summary) : ($recursive ? "Recursive destroy is required for this dataset." : ""),
    "childDatasets" => array_slice($childDatasets, 0, 4),
    "snapshots" => array_slice($snapshots, 0, 4),
    "childDatasetCount" => count($childDatasets),
    "snapshotCount" => count($snapshots),
    "scopeDigest" => $scope["digest"],
    "scopeMountpoint" => $scope["mountpoint"]
  );
}

function appdataCleanupPlusDestroyZfsDataset($datasetName, $recursive=false, $settings=null, $candidatePath="", $expectedMountpoint="", $reviewedScope="") {
  $normalizedDatasetName = trim((string)$datasetName);
  $arguments = array("destroy");
  $result = array();

  if ( $normalizedDatasetName === "" ) {
    return array(
      "ok" => false,
      "message" => "The ZFS dataset name was missing."
    );
  }

  $failure = "ZFS dataset mapping changed since the last scan. Rescan before continuing.";
  if ($candidatePath === "" || $expectedMountpoint === "") return array("ok" => false, "message" => $failure);
  $reviewFailure = "The ZFS delete scope changed or the review expired. Review the deletion again.";
  if ($reviewedScope === "") return array("ok" => false, "message" => $reviewFailure);
  if ($settings === null) $settings = getAppdataCleanupPlusSafetySettings();
  // Discovery caches are useful for display only. Refresh after preview and
  // independently for every batch item immediately before destructive dispatch.
  $storage = appdataCleanupPlusResolveStorageForPath($candidatePath, $settings, true);
  if ($storage["kind"] !== "zfs" || $storage["datasetName"] !== $normalizedDatasetName || $storage["datasetMountpoint"] !== appdataCleanupPlusCanonicalizeZfsPath($expectedMountpoint)) return array("ok" => false, "message" => $failure);
  if ($candidatePath !== $storage["datasetMountpoint"]) {
    $reason = appdataCleanupPlusCurrentOwnershipLockReason($candidatePath, $settings);
    if ($reason === "") $reason = buildPathSecurityLockReason($candidatePath, $settings, $storage);
    if ($reason === "") $reason = appdataCleanupPlusCandidateQuarantineReason($candidatePath, $settings);
    if ($reason !== "") return array("ok" => false, "message" => $reason);
  }

  $scope = appdataCleanupPlusReadZfsDestroyScope($normalizedDatasetName, $recursive);
  if ($scope === null || $scope["mountpoint"] !== $storage["datasetMountpoint"] ||
      !hash_equals($reviewedScope, $scope["digest"])) return array("ok" => false, "message" => $reviewFailure);
  $reason = appdataCleanupPlusZfsDestroyScopeLockReason($scope, $settings);
  if ($reason !== "") return array("ok" => false, "message" => $reason);

  // Recheck after the ownership and filesystem inspection, as close to
  // dispatch as the CLI allows. Never upgrade a reviewed scope in place.
  $current = appdataCleanupPlusReadZfsDestroyScope($normalizedDatasetName, $recursive);
  if ($current === null || !hash_equals($reviewedScope, $current["digest"])) return array("ok" => false, "message" => $reviewFailure);
  if ($recursive) $arguments[] = "-r";
  $arguments[] = $normalizedDatasetName;
  $result = appdataCleanupPlusRunZfsCommand($arguments);

  if ( ! $result["ok"] ) {
    return array(
      "ok" => false,
      "message" => $result["outputText"] !== ""
        ? $result["outputText"]
        : "The ZFS dataset could not be destroyed."
    );
  }

  return array(
    "ok" => true,
    "message" => $recursive
      ? acpMessage("Destroyed ZFS dataset '{dataset}' recursively.", array("dataset" => $normalizedDatasetName))
      : acpMessage("Destroyed ZFS dataset '{dataset}'.", array("dataset" => $normalizedDatasetName))
  );
}
