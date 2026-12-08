<?php

require_once(__DIR__ . "/compose.php");

function appdataCleanupPlusDockerClientPath() {
  $override = trim((string)getenv("APPDATA_CLEANUP_PLUS_DOCKER_CLIENT_PATH"));

  if ( $override ) {
    return $override;
  }

  return "/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php";
}

function appdataCleanupPlusDockerRuntimePath() {
  $override = trim((string)getenv("APPDATA_CLEANUP_PLUS_DOCKER_RUNTIME_PATH"));

  if ( $override ) {
    return $override;
  }

  return "/var/lib/docker/tmp";
}

function appdataCleanupPlusLogTrimmedOutput($context, $message, $limit=400) {
  $normalized = trim(preg_replace('/\s+/', ' ', (string)$message));

  if ( $normalized === "" ) {
    return;
  }

  if ( strlen($normalized) > $limit ) {
    $normalized = substr($normalized, 0, $limit) . "...";
  }

  error_log("Appdata Cleanup Plus " . $context . ": " . $normalized);
}

function appdataCleanupPlusRunQuietly($callable, $context) {
  $capturedErrors = array();
  $result = null;

  ob_start();
  set_error_handler(function($severity, $message, $file, $line) use (&$capturedErrors) {
    $capturedErrors[] = trim((string)$message) . " in " . (string)$file . ":" . (int)$line;
    return true;
  });

  try {
    $result = $callable();
  } finally {
    restore_error_handler();
    $strayOutput = ob_get_clean();

    if ( ! empty($capturedErrors) ) {
      appdataCleanupPlusLogTrimmedOutput($context . " warning", implode(" | ", $capturedErrors));
    }

    if ( trim((string)$strayOutput) !== "" ) {
      appdataCleanupPlusLogTrimmedOutput($context . " output", $strayOutput);
    }
  }

  return $result;
}

function ensureAppdataCleanupPlusDockerClientLoaded() {
  static $loadedByPath = array();
  $dockerClientPath = appdataCleanupPlusDockerClientPath();

  if ( isset($loadedByPath[$dockerClientPath]) ) {
    return $loadedByPath[$dockerClientPath];
  }

  if ( class_exists("DockerClient", false) ) {
    $loadedByPath[$dockerClientPath] = true;
    return true;
  }

  if ( ! $dockerClientPath || ! is_file($dockerClientPath) ) {
    $loadedByPath[$dockerClientPath] = false;
    return false;
  }

  try {
    appdataCleanupPlusRunQuietly(function() use ($dockerClientPath) {
      require_once($dockerClientPath);
    }, "DockerClient include");
  } catch ( Throwable $throwable ) {
    error_log("Appdata Cleanup Plus could not load DockerClient from " . $dockerClientPath . ": " . $throwable->getMessage());
    $loadedByPath[$dockerClientPath] = false;
    return false;
  }

  $loadedByPath[$dockerClientPath] = class_exists("DockerClient", false);

  if ( ! $loadedByPath[$dockerClientPath] ) {
    error_log("Appdata Cleanup Plus could not find DockerClient after loading " . $dockerClientPath . ".");
  }

  return $loadedByPath[$dockerClientPath];
}

function appdataCleanupPlusNormalizeDockerRecord($record) {
  if ( is_object($record) ) {
    return get_object_vars($record);
  }

  return is_array($record) ? $record : array();
}

function appdataCleanupPlusExtractDockerVolumeHostPath($volume) {
  $record = appdataCleanupPlusNormalizeDockerRecord($volume);

  if ( is_string($volume) ) {
    $parts = explode(":", trim((string)$volume));
    return isset($parts[0]) ? trim((string)$parts[0]) : "";
  }

  if ( empty($record) ) {
    return "";
  }

  foreach ( array("HostDir", "host_volume", "Source", "source", "HostPath", "hostPath", "Bind", "bind") as $key ) {
    if ( ! empty($record[$key]) && is_string($record[$key]) ) {
      return trim((string)$record[$key]);
    }
  }

  if ( ! empty($record["Volume"]) && is_string($record["Volume"]) ) {
    $parts = explode(":", trim((string)$record["Volume"]));
    return isset($parts[0]) ? trim((string)$parts[0]) : "";
  }

  return "";
}

function appdataCleanupPlusExtractDockerVolumeHostPaths($containers) {
  $paths = array();

  foreach ( $containers as $container ) {
    $containerRecord = appdataCleanupPlusNormalizeDockerRecord($container);
    $volumeSets = array();

    foreach ( array("Volumes", "Mounts", "Binds") as $key ) {
      if ( ! empty($containerRecord[$key]) ) {
        $volumeSets[] = $containerRecord[$key];
      }
    }

    foreach ( $volumeSets as $volumeSet ) {
      foreach ( (array)$volumeSet as $volume ) {
        $hostPath = appdataCleanupPlusExtractDockerVolumeHostPath($volume);

        if ( $hostPath !== "" ) {
          $paths[normalizeUserPath($hostPath)] = true;
          $paths[normalizeCachePath($hostPath)] = true;
        }
      }
    }
  }

  return array_keys($paths);
}

function getDockerContainersSafe() {
  $inventory = appdataCleanupPlusDockerInventory();
  return $inventory["containers"];
}

// Diagnostics contain only fixed codes, flags and aggregate counts. Never add
// names, IDs, paths, exception text or raw Docker responses to this schema.
function appdataCleanupPlusDockerDiagnosticDefaults() {
  return array("verified" => false, "querySucceeded" => false, "reasonCode" => "not_checked",
    "receivedCount" => 0, "acceptedCount" => 0, "rejectedCount" => 0,
    "deadCount" => 0, "unnamedDeadCount" => 0, "nullMountCount" => 0,
    "inspectCount" => 0, "recoveredCount" => 0, "inspectLimit" => 32,
    "responseByteLimit" => 16777216, "durationMs" => 0, "issues" => array());
}

function appdataCleanupPlusDockerDiagnosticCodes() {
  return array("not_checked", "verified", "runtime_missing", "client_unavailable", "method_unavailable",
    "request_failed", "response_too_large", "invalid_json", "invalid_list", "invalid_record",
    "invalid_names", "invalid_mounts", "unsupported_mount", "invalid_mount_source",
    "inspect_failed", "inspect_limit", "exception", "incomplete_inventory");
}

function appdataCleanupPlusSanitizeDockerDiagnostics($value) {
  $out = appdataCleanupPlusDockerDiagnosticDefaults();
  $value = is_array($value) ? $value : array();
  foreach ($out as $key => $default) {
    if (is_bool($default)) $out[$key] = ($value[$key] ?? false) === true;
    elseif (is_int($default)) $out[$key] = isset($value[$key]) && is_numeric($value[$key]) ? max(0, min(100000000, (int)$value[$key])) : $default;
  }
  $codes = appdataCleanupPlusDockerDiagnosticCodes();
  $out["reasonCode"] = in_array($value["reasonCode"] ?? "", $codes, true) ? $value["reasonCode"] : "not_checked";
  foreach ($codes as $code) {
    $count = $value["issues"][$code] ?? 0;
    if (is_numeric($count) && $count > 0) $out["issues"][$code] = min(100000000, (int)$count);
  }
  return $out;
}

function appdataCleanupPlusDockerReadJson($client, $url, &$reason, $expectList=false) {
  $body = "";
  $tooLarge = false;
  $success = null;
  // HTTP/1.0 avoids chunk framing. Validate the complete body ourselves: the
  // Unraid helper otherwise returns [] for both malformed JSON and an empty list.
  $client->getDockerJSON($url, "GET", $success, function($line) use (&$body, &$tooLarge) {
    if (strlen($body) + strlen($line) > 16777216) $tooLarge = true;
    if (!$tooLarge) $body .= $line;
  }, true);
  if ($success !== true) { $reason = "request_failed"; return null; }
  if ($tooLarge) { $reason = "response_too_large"; return null; }
  $decoded = json_decode($body, true);
  if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) { $reason = "invalid_json"; return null; }
  if ($expectList && substr(ltrim($body), 0, 1) !== "[") { $reason = "invalid_list"; return null; }
  $reason = "";
  return $decoded;
}

function appdataCleanupPlusDockerRecordProblem($record, $dead) {
  if (!is_array($record) || !is_string($record["Id"] ?? null) || $record["Id"] === "") return "invalid_record";
  if (!isset($record["Names"]) || !is_array($record["Names"]) || !array_is_list($record["Names"]) || (!$dead && !$record["Names"])) return "invalid_names";
  foreach ($record["Names"] as $name) {
    if (!is_string($name) || ltrim($name, "/") === "" || preg_match('/[\x00-\x1f\x7f]/', $name)) return "invalid_names";
  }
  // An explicit null collection is an empty Go slice; an absent field is not.
  if (!array_key_exists("Mounts", $record) || ($record["Mounts"] !== null && (!is_array($record["Mounts"]) || !array_is_list($record["Mounts"])))) return "invalid_mounts";
  foreach ($record["Mounts"] ?? array() as $mount) {
    if (!is_array($mount)) return "invalid_mounts";
    if (!in_array($mount["Type"] ?? "", array("bind", "volume", "tmpfs", "image", "cluster"), true)) return "unsupported_mount";
    if (in_array($mount["Type"], array("bind", "volume", "cluster"), true) && (!is_string($mount["Source"] ?? null) || substr($mount["Source"], 0, 1) !== "/" || preg_match('/[\x00-\x1f\x7f]/', $mount["Source"]))) return "invalid_mount_source";
  }
  return "";
}

// Include stopped and dead entries, retaining their mounts. A nameless dead
// entry is valid Docker output, not evidence that every other record is invalid.
function appdataCleanupPlusDockerInventory() {
  $started = microtime(true);
  $diagnostics = appdataCleanupPlusDockerDiagnosticDefaults();
  $containers = array();
  $issue = function($code) use (&$diagnostics) { $diagnostics["issues"][$code] = ($diagnostics["issues"][$code] ?? 0) + 1; };
  $reason = "";
  try {
    if (!is_dir(appdataCleanupPlusDockerRuntimePath())) $reason = "runtime_missing";
    elseif (!ensureAppdataCleanupPlusDockerClientLoaded()) $reason = "client_unavailable";
    else appdataCleanupPlusRunQuietly(function() use (&$diagnostics, &$containers, &$reason, $issue) {
      $client = new DockerClient();
      if (!method_exists($client, "getDockerJSON")) { $reason = "method_unavailable"; return; }
      $records = appdataCleanupPlusDockerReadJson($client, "/containers/json?all=1", $reason, true);
      $diagnostics["querySucceeded"] = !in_array($reason, array("request_failed", "exception"), true);
      if ($reason !== "") return;
      if (!array_is_list($records)) { $reason = "invalid_list"; return; }
      $diagnostics["receivedCount"] = count($records);
      foreach ($records as $record) {
        $dead = is_array($record) && ($record["State"] ?? "") === "dead";
        if ($dead) $diagnostics["deadCount"]++;
        if ($dead && array_key_exists("Names", $record) && $record["Names"] === null) $record["Names"] = array();
        $problem = appdataCleanupPlusDockerRecordProblem($record, $dead);
        if ($problem !== "") {
          $issue($problem);
          // Only server-issued, syntactically safe IDs can reach an inspect URL.
          if (is_array($record) && is_string($record["Id"] ?? null) && preg_match('/^[a-f0-9]{12,64}$/D', $record["Id"])) {
            if ($diagnostics["inspectCount"] >= $diagnostics["inspectLimit"]) $issue("inspect_limit");
            else {
              $diagnostics["inspectCount"]++;
              $inspectReason = "";
              $details = appdataCleanupPlusDockerReadJson($client, "/containers/" . $record["Id"] . "/json", $inspectReason);
              if ($inspectReason === "" && ($details["Id"] ?? "") === $record["Id"]) {
                $recovered = array("Id" => $details["Id"], "Names" => empty($details["Name"]) ? array() : array($details["Name"]));
                if (array_key_exists("Mounts", $details)) $recovered["Mounts"] = $details["Mounts"];
                if (appdataCleanupPlusDockerRecordProblem($recovered, $dead) === "") {
                  $record = $recovered;
                  $problem = "";
                  $diagnostics["recoveredCount"]++;
                }
              }
              if ($problem !== "") $issue("inspect_failed");
            }
          }
        }
        if ($problem !== "") { $diagnostics["rejectedCount"]++; continue; }
        if ($record["Mounts"] === null) $diagnostics["nullMountCount"]++;
        if ($dead && !$record["Names"]) $diagnostics["unnamedDeadCount"]++;
        $containers[] = array("Name" => ltrim($record["Names"][0] ?? "", "/"), "Mounts" => $record["Mounts"] ?? array());
      }
      $reason = $diagnostics["rejectedCount"] ? "incomplete_inventory" : "verified";
    }, "Docker inventory query");
  } catch (Throwable $throwable) {
    $reason = "exception";
  }
  $diagnostics["acceptedCount"] = count($containers);
  $diagnostics["verified"] = $reason === "verified";
  $diagnostics["reasonCode"] = $reason;
  $diagnostics["durationMs"] = (int)round((microtime(true) - $started) * 1000);
  if ($reason !== "verified") $issue($reason);
  return array("ok" => $diagnostics["verified"], "containers" => $containers,
    "message" => $diagnostics["verified"] ? "" : appdataCleanupPlusDockerInventoryUnverifiedMessage(),
    "diagnostics" => appdataCleanupPlusSanitizeDockerDiagnostics($diagnostics));
}

function appdataCleanupPlusDockerEngineReachable() {
  $inventory = appdataCleanupPlusDockerInventory();
  return $inventory["ok"];
}

function appdataCleanupPlusPathsOverlap($left, $right) {
  return appdataCleanupPlusPathMatchesOrIsDescendantByVariants($left, $right) || appdataCleanupPlusPathMatchesOrIsDescendantByVariants($right, $left);
}

// A mount strictly above the appdata source grants broad visibility, not
// ownership. Exact mounts and related paths within any containing source still
// protect the candidate, including when configured sources are nested.
function appdataCleanupPlusIsBroadMountAccess($path, $hostPath, $settings=null) {
  $matched = false;
  foreach ( getAppdataCleanupPlusConfiguredSourceRoots($settings) as $sourceRoot ) {
    if ( ! appdataCleanupPlusPathMatchesOrIsDescendantByVariants($sourceRoot, $path) ) continue;
    if ( appdataCleanupPlusPathsEquivalent($sourceRoot, $path) || ! appdataCleanupPlusPathMatchesOrIsDescendantByVariants($hostPath, $sourceRoot, false) ) return false;
    $matched = true;
  }
  return $matched;
}

function appdataCleanupPlusMountEvidence($path, $containers, $settings=null, &$broadEvidence=null) {
  $evidence = array();
  $broadEvidence = array();
  foreach ( $containers as $container ) {
    $record = appdataCleanupPlusNormalizeDockerRecord($container);
    $mounts = array();
    $broadMounts = array();
    foreach ( appdataCleanupPlusExtractDockerVolumeHostPaths(array($record)) as $hostPath ) {
      if ( ! appdataCleanupPlusPathsOverlap($path, $hostPath) ) continue;
      if ( appdataCleanupPlusIsBroadMountAccess($path, $hostPath, $settings) ) $broadMounts[] = $hostPath;
      else $mounts[] = $hostPath;
    }
    if ( $mounts ) $evidence[] = array("name" => (string)($record["Name"] ?? ""), "paths" => array_values(array_unique($mounts)));
    if ( $broadMounts ) $broadEvidence[] = array("name" => (string)($record["Name"] ?? ""), "paths" => array_values(array_unique($broadMounts)));
  }
  return $evidence;
}

function appdataCleanupPlusApplyMountEvidence($rows, $containers, $settings) {
  foreach ( $rows as &$row ) {
    $row["mountEvidence"] = appdataCleanupPlusMountEvidence($row["path"], $containers, $settings, $row["broadMountEvidence"]);
    if ( $row["mountEvidence"] ) {
      $row["securityLockReason"] = "An installed container mounts this folder, a parent folder, or a child folder. Review the container mounts before cleanup.";
      $row = applySafetyPolicyToRow($row, $settings);
    }
  }
  unset($row);
  return $rows;
}

function appdataCleanupPlusCurrentOwnershipLockReason($path, $settings, &$diagnostics=null) {
  $inventory = appdataCleanupPlusDockerInventory();
  $diagnostics = $inventory["diagnostics"];
  if ( ! $inventory["ok"] ) return $inventory["message"];
  if ( appdataCleanupPlusMountEvidence($path, $inventory["containers"], $settings) ) return "An installed container now mounts this folder, a parent folder, or a child folder. Rescan before continuing.";
  $meta = array();
  $paths = appdataCleanupPlusComposeReferencedPaths($settings, $meta);
  if ( ! empty($meta["uncertain"]) ) return appdataCleanupPlusComposeInventoryUncertainMessage();
  foreach ( $paths as $composePath ) {
    if ( appdataCleanupPlusPathsOverlap($path, $composePath) && ! appdataCleanupPlusIsBroadMountAccess($path, $composePath, $settings) ) return "A Docker Compose stack now references this folder. Rescan before continuing.";
  }
  return "";
}

function appdataCleanupPlusParseEnvFileIntoMap($path, &$env) {
  if ( ! file_exists($path) && ! is_link($path) ) return true;
  if ( ! is_file($path) || ! is_readable($path) ) return false;

  $contents = @file_get_contents($path, false, null, 0, 1048577);
  if ( ! is_string($contents) || strlen($contents) > 1048576 ) return false;
  $complete = true;

  foreach ( preg_split('/\r\n|\r|\n/', $contents) as $line ) {
    if ( trim($line) === "" || strpos(ltrim($line), "#") === 0 ) continue;
    if ( ! preg_match('/^[ \t]*(?:export[ \t]+)?([A-Za-z_][A-Za-z0-9_]*)[ \t]*[=:](.*)$/D', $line, $entry) ) {
      $complete = false;
      continue;
    }

    $key = $entry[1];
    $rawValue = ltrim($entry[2], " \t");
    if ( $rawValue !== "" && ($rawValue[0] === '"' || $rawValue[0] === "'") ) {
      if ( ! preg_match('/^(["\x27])(.*?)\1[ \t]*(?:#.*)?$/D', $rawValue, $quoted) ||
           strpos($quoted[2], "\\") !== false ||
           ($quoted[1] === "'" && strpos($quoted[2], '$') !== false) ) {
        // Escaped/multiline values and literal dollars cannot be safely
        // substituted by the line-oriented Compose scanner.
        unset($env[$key]);
        $complete = false;
        continue;
      }
      $value = $quoted[2];
      // Substitution occurs before the line parser. A literal comment marker
      // preceded by space could otherwise turn an interpolated bind into a
      // different path when the parser interprets it as a YAML comment.
      if ( preg_match('/[ \t]#/', $value) ) $complete = false;
    } else {
      // Keep a literal '#' unless horizontal whitespace starts a comment.
      $value = trim(preg_replace('/[ \t]+#.*$/D', "", $entry[2]));
    }

    $env[$key] = $value;
  }

  return $complete;
}

function appdataCleanupPlusExpandComposeEnv($text, $env) {
  for ( $pass = 0; $pass < 2; $pass++ ) {
    $text = preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::?-([^}]*))?\}|\$([A-Za-z_][A-Za-z0-9_]*)/', function($matches) use ($env) {
      $name = isset($matches[1]) && $matches[1] !== "" ? $matches[1] : (isset($matches[3]) ? $matches[3] : "");

      $requiresNonempty = strpos($matches[0], ":-") !== false;
      if ( $name !== "" && isset($env[$name]) && (! $requiresNonempty || $env[$name] !== "") ) {
        return $env[$name];
      }

      if ( strpos($matches[0], "-") !== false && isset($matches[2]) ) {
        return $matches[2];
      }

      return $matches[0];
    }, $text);
  }

  return $text;
}

function appdataCleanupPlusComposeFileListForProject($projectDir) {
  $baseDir = $projectDir;
  $invalid = $projectDir . "/indirect.invalid";
  $uncertain = file_exists($invalid) || is_link($invalid);
  $requiredFile = "";
  $files = array();

  $indirectPath = $projectDir . "/indirect";
  if ( file_exists($indirectPath) || is_link($indirectPath) ) {
    $indirect = is_file($indirectPath) ? trim((string)@file_get_contents($indirectPath, false, null, 0, 4097)) : "";
    if (strlen($indirect) > 4096 || !appdataCleanupPlusComposeAbsolutePath($indirect)) {
      $uncertain = true;
      $indirect = "";
    }
    $modePath = $projectDir . "/indirect_mode";
    $mode = "";
    if ( file_exists($modePath) || is_link($modePath) ) {
      $mode = is_file($modePath) ? strtolower(trim((string)@file_get_contents($modePath, false, null, 0, 64))) : "";
      $uncertain = $uncertain || ! in_array($mode, array("file", "folder"), true);
    }

    // Older projects may have no mode marker. A selected file is mandatory,
    // unlike the optional standard names and overrides probed below.
    if ( $mode === "file" || ($indirect !== "" && is_file($indirect)) ) {
      $requiredFile = $indirect;
      if ( $indirect !== "" ) {
        $baseDir = dirname($indirect);
        $files[] = $indirect;
      }
      $uncertain = $uncertain || $mode === "folder" || $indirect === "" || ! is_file($indirect) || ! is_readable($indirect);
    } else {
      if ( $indirect !== "" ) $baseDir = rtrim($indirect, "/");
      $uncertain = $uncertain || $indirect === "" || ! is_dir($baseDir) || ! is_readable($baseDir);
    }
  }

  // An explicit file replaces default base-file discovery. Keep the existing
  // conservative override probes in both locations.
  if ( $requiredFile === "" ) {
    foreach ( array("compose.yaml", "compose.yml", "docker-compose.yaml", "docker-compose.yml") as $name ) $files[] = $baseDir . "/" . $name;
  }

  $inputs = appdataCleanupPlusComposeProjectInputs($projectDir, $baseDir, $uncertain);
  return array(
    "baseDir" => $baseDir,
    "uncertain" => $uncertain,
    "requiredFile" => $requiredFile,
    "envFile" => $inputs["envFile"],
    "env" => $inputs["env"],
    "envComplete" => $inputs["envComplete"],
    "files" => array_values(array_unique(array_merge($files, array(
      $baseDir . "/compose.override.yaml",
      $baseDir . "/compose.override.yml",
      $baseDir . "/docker-compose.override.yaml",
      $baseDir . "/docker-compose.override.yml",
      $projectDir . "/compose.override.yaml",
      $projectDir . "/compose.override.yml",
      $projectDir . "/docker-compose.override.yaml",
      $projectDir . "/docker-compose.override.yml"
    ), $inputs["files"])))
  );
}

function appdataCleanupPlusBuildComposeRootPattern($sourceRoots) {
  $escapedRoots = array();
  $separator = "/+(?:\\./+)*";

  foreach ( $sourceRoots as $sourceRoot ) {
    foreach ( appdataCleanupPlusPathComparisonVariants($sourceRoot) as $variant ) {
      $variant = rtrim(appdataCleanupPlusCanonicalizePath($variant), "/");
      if ( $variant !== "" ) {
        $escapedRoots[$variant] = $separator . implode($separator, array_map(function($segment) { return preg_quote($segment, "#"); }, explode("/", trim($variant, "/"))));
      }
    }
  }

  if ( empty($escapedRoots) ) {
    return "";
  }

  return "#(" . implode("|", array_values($escapedRoots)) . ")" . $separator . "([^\\s:'\"\\\\]+)#";
}

// Conservatively inspect supported bind syntax before matching source roots.
// This is not a YAML parser: unsupported bind layouts must never silently mean
// that a stopped stack owns no data.
function appdataCleanupPlusComposeBindHosts($contents, &$uncertain, $baseDir="") {
  $hosts = array();
  foreach ( preg_split('/\r?\n/', $contents) as $line ) {
    $value = null;
    // We do not resolve YAML references. An alias can conceal an entire bind
    // source (including the appdata root), so it must not mean "no owner".
    $structure = preg_replace('/"(?:\\\\.|[^"\\\\])*"|\x27[^\x27]*\x27|(?:^|\s+)#.*$/', '', $line);
    if (preg_match('/(?:^|[\s\[{,:-])[&*][^\s\[\]{},]+/', $structure)) $uncertain = true;
    // Flow collections can hide relative binds at any nesting level. Quoted
    // ownership keys and multiline scalars are outside this line parser's
    // supported subset. Preserve uncertainty instead of certifying no owner.
    $flowStructure = preg_replace('/\{\s*\}|\[\s*\]/', '', $structure);
    if (preg_match('/[\[{]/', $flowStructure) || preg_match('/^\s*(?:-\s*)?["\x27](?:volumes|source|include|extends)["\x27]\s*:/', $line) || preg_match('/^\s*(?:source|volumes)\s*:\s*[|>]/', $line)) $uncertain = true;
    if ( preg_match('/^\s*(?:-\s+)?source\s*:\s*(.+)$/', $line, $match) ) {
      $value = trim($match[1]);
      if ( preg_match('/^(["\'])(.*?)\1\s*(?:#.*)?$/', $value, $quoted) ) $value = $quoted[2];
      else $value = preg_replace('/\s+#.*$/', '', $value);
    } elseif ( preg_match('/^\s*-\s*["\']?([\/.$][^\r\n]*?):\//', $line, $match) ) {
      $value = $match[1];
    }
    if ( preg_match('/^\s*(?:include|extends|device|env_file|build|secrets|configs)\s*:|^\s*volumes\s*:\s*[\[{]\s*[^\s\]}]/', $line) ) $uncertain = true;
    if ( $value === null ) continue;
    if ( preg_match('/[\x00-\x1f\x7f$]/', $value) || preg_match('#(^|/)\.\.(/|$)#', $value) ) {
      $uncertain = true;
      continue;
    }
    if ( $value === "." || strpos($value, './') === 0 ) {
      // Overrides also resolve against the first/base Compose file, not their
      // own directory. Never fall back to the PHP process working directory.
      $base = appdataCleanupPlusCanonicalizePath($baseDir);
      if ( $base === "" || ! preg_match('#^(?:/|[A-Za-z]:/)#', $base) || ! is_dir($base) || ! is_readable($base) || preg_match('/[\x00-\x1f\x7f\\\\]/', $value) ) {
        $uncertain = true;
        continue;
      }
      $value = appdataCleanupPlusCanonicalizePath(preg_replace('#/\.(?=/|$)#', '', rtrim($base, '/') . '/' . $value));
      if ( $value === "" || pathHasSymlinkSegment($value) ) {
        $uncertain = true;
        continue;
      }
      $hosts[] = $value;
      continue;
    }
    if ( strpos($value, '/') !== 0 ) continue; // named volumes do not name an appdata bind
    $hosts[] = preg_replace('#/+(?:\./+)*#', '/', rtrim($value, '/'));
  }
  return array_values(array_unique($hosts));
}

function appdataCleanupPlusComposeReferencedPaths($settings=null, &$meta=null) {
  $protected = array();
  $projectsDir = appdataCleanupPlusComposeProjectsDir($projectsRequired);
  $sourceRoots = getAppdataCleanupPlusConfiguredSourceRoots($settings);
  $pattern = appdataCleanupPlusBuildComposeRootPattern($sourceRoots);
  $projectCount = 0;
  $fileCount = 0;
  $uncertain = false;

  $meta = array(
    "projectsDir" => $projectsDir,
    "projectCount" => 0,
    "fileCount" => 0,
    "protectedCount" => 0,
    "uncertain" => false,
    "unverifiedProjects" => array()
  );

  if ($projectsDir === null || !is_dir($projectsDir)) {
    $meta["uncertain"] = $projectsDir === null || $projectsRequired || file_exists($projectsDir) || is_link($projectsDir);
    return array();
  }
  if ( ! is_readable($projectsDir) ) {
    $meta["uncertain"] = true;
    return array();
  }

  $entries = @scandir($projectsDir);
  if ($entries === false) {
    $meta["uncertain"] = true;
    return array();
  }
  $deadline = microtime(true) + 15;
  appdataCleanupPlusComposeProtectProjectPath($projectsDir, $sourceRoots, $protected);
  $jobs = appdataCleanupPlusComposeProjectJobs($entries, $projectsDir, $sourceRoots, $pattern, $protected, $projectCount, $fileCount, $deadline);
  $failedProjects = array();
  foreach (appdataCleanupPlusRunComposeJobs($jobs, $deadline) as $entry => $result) {
    list($resolved, $readFiles, $env, $inputsUncertain, $fallbackUncertain) = $result;
    if (is_array($resolved)) {
      foreach ($resolved as $host) {
        foreach (appdataCleanupPlusPathComparisonVariants($host) as $variant) $protected[$variant] = true;
      }
      $inputsUncertain = !appdataCleanupPlusComposeProtectLocalInputs($readFiles, $env, $sourceRoots, $protected);
    }
    if ($inputsUncertain || $resolved === false || ($resolved === null && $fallbackUncertain)) {
      $uncertain = true;
      $name = substr(preg_replace('/[\x00-\x1f\x7f]/', '?', (string)$entry), 0, 120);
      if (preg_match('//u', $name)) {
        $failedProjects[$entry] = $name;
        ksort($failedProjects, SORT_STRING);
        if (count($failedProjects) > 12) array_pop($failedProjects);
      }
    }
  }

  $paths = array_values(array_filter(array_keys($protected), "strlen"));
  $meta["projectCount"] = $projectCount;
  $meta["fileCount"] = $fileCount;
  $meta["protectedCount"] = count($paths);
  $meta["uncertain"] = $uncertain;
  $meta["unverifiedProjects"] = array_values($failedProjects);

  return $paths;
}

function appdataCleanupPlusComposeProjectJobs($entries, $projectsDir, $sourceRoots, $pattern, &$protected, &$projectCount, &$fileCount, $deadline) {
  foreach ($entries as $entry) {
    if ($entry[0] === ".") continue;
    $projectDir = $projectsDir . "/" . $entry;
    if (!is_dir($projectDir) && !is_link($projectDir)) continue;
    $projectCount++;
    $fileInfo = appdataCleanupPlusComposeFileListForProject($projectDir);
    $inputsUncertain = $fileInfo["uncertain"] || !is_dir($projectDir) || !is_readable($projectDir);
    $baseDir = isset($fileInfo["baseDir"]) ? (string)$fileInfo["baseDir"] : $projectDir;
    $fallbackUncertain = !$fileInfo["envComplete"];
    $readFiles = array();
    $env = array();
    if ($fileInfo["envFile"] !== "") {
      $env = $fileInfo["env"];
      appdataCleanupPlusComposeProtectProjectPath($fileInfo["envFile"], $sourceRoots, $protected);
    } elseif ($projectDir !== $baseDir && !appdataCleanupPlusParseEnvFileIntoMap($projectDir . "/.env", $env)) {
      $fallbackUncertain = true;
    }
    foreach (array($projectDir, $baseDir) as $directory) appdataCleanupPlusComposeProtectProjectPath($directory, $sourceRoots, $protected);

    foreach ( isset($fileInfo["files"]) ? (array)$fileInfo["files"] : array() as $composeFile ) {
      if ( ! is_file($composeFile) ) {
        if ( $composeFile === $fileInfo["requiredFile"] || file_exists($composeFile) || is_link($composeFile) ) $inputsUncertain = true;
        continue;
      }

      $contents = @file_get_contents($composeFile, false, null, 0, 2097153);
      if ( ! is_string($contents) || strlen($contents) > 2097152 ) {
        $inputsUncertain = true;
        continue;
      }

      $fileCount++;
      $readFiles[$composeFile] = $contents;
      appdataCleanupPlusComposeProtectProjectPath($composeFile, $sourceRoots, $protected);
      $contents = appdataCleanupPlusExpandComposeEnv($contents, $env);
      foreach ( appdataCleanupPlusComposeBindHosts($contents, $fallbackUncertain, $baseDir) as $host ) {
        // Stale templates can nominate folders outside discovery roots.
        // Retain the exact supported bind for action-time ownership there too.
        foreach ( appdataCleanupPlusPathComparisonVariants($host) as $variant ) $protected[$variant] = true;
      }

      if (
        preg_match('#^[ \t]*-[ \t]*["\']?[^\n:=]*\$\{?[A-Za-z_][^\n:]*:/#m', $contents) ||
        preg_match('#^[ \t]*source[ \t]*:[ \t]*["\']?[^\n]*\$[A-Za-z_{]#m', $contents)
      ) {
        $fallbackUncertain = true;
      }

      if ( $pattern !== "" && preg_match_all($pattern, $contents, $matches, PREG_SET_ORDER) ) {
        foreach ( $matches as $match ) {
          $firstSegment = strtok($match[2], "/");
          $fullPath = "";

          if ( $firstSegment === false || $firstSegment === "" ) {
            continue;
          }

          if ( preg_match('#(^|/)\.\.(/|$)#', $match[2]) ) {
            $fallbackUncertain = true;
            continue;
          }
          $fullPath = appdataCleanupPlusCanonicalizePath(preg_replace('#/+(?:\./+)*#', '/', $match[1] . "/" . $firstSegment));
          foreach ( appdataCleanupPlusPathComparisonVariants($fullPath) as $variant ) {
            $variant = appdataCleanupPlusCanonicalizePath($variant);
            if ( $variant !== "" ) {
              $protected[$variant] = true;
              $protected[appdataCleanupPlusPathComparisonKey($variant)] = true;
            }
          }
        }
      }

      if ( preg_match_all('#\$(?:\{[A-Za-z_][A-Za-z0-9_]*(?::?-[^}]*)?\}|[A-Za-z_][A-Za-z0-9_]*)/([A-Za-z0-9][A-Za-z0-9._-]*)#', $contents, $unresolvedMatches, PREG_SET_ORDER) ) {
        foreach ( $unresolvedMatches as $unresolvedMatch ) {
          $segment = $unresolvedMatch[1];
          foreach ( $sourceRoots as $sourceRoot ) {
            $candidate = appdataCleanupPlusCanonicalizePath(rtrim($sourceRoot, "/") . "/" . $segment);
            if ( is_dir($candidate) ) {
              $protected[$candidate] = true;
              $protected[appdataCleanupPlusPathComparisonKey($candidate)] = true;
            }
          }
        }
      }
    }
    yield $entry => (function() use ($fileInfo, $readFiles, $env, $inputsUncertain, $fallbackUncertain, $deadline) {
      $resolved = null;
      if (!$inputsUncertain && $readFiles) {
        $resolved = yield from appdataCleanupPlusComposeResolvedPaths($fileInfo, array_keys($readFiles), $deadline);
      }
      return array($resolved, $readFiles, $env, $inputsUncertain, $fallbackUncertain);
    })();
  }
}

function removeComposeReferencedCandidates($availableVolumes, $composeProtectedPaths, $settings=null) {
  $filtered = $availableVolumes;
  $protectedKeys = array();

  foreach ( $composeProtectedPaths as $protectedPath ) {
    $key = appdataCleanupPlusPathComparisonKey($protectedPath);
    if ( $key !== "" ) {
      $protectedKeys[$key] = true;
    }
  }

  if ( empty($protectedKeys) ) {
    return $filtered;
  }

  foreach ( $availableVolumes as $candidateKey => $candidate ) {
    $hostDir = isset($candidate["HostDir"]) ? (string)$candidate["HostDir"] : "";
    if ( $hostDir === "" ) {
      continue;
    }

    foreach ( $composeProtectedPaths as $protectedPath ) {
      if ( appdataCleanupPlusPathsOverlap($hostDir, $protectedPath) && ! appdataCleanupPlusIsBroadMountAccess($hostDir, $protectedPath, $settings) ) {
        unset($filtered[$candidateKey]);
        break;
      }
    }
  }

  return $filtered;
}

function summarizeCandidateValues($values, $limit=2, $localized=false) {
  $values = array_values(array_filter($values, "strlen"));

  if ( empty($values) ) {
    return "";
  }

  natcasesort($values);
  $values = array_values($values);
  $summary = implode(", ", array_slice($values, 0, $limit));

  if ( count($values) > $limit ) {
    $parameters = array("values" => $summary, "count" => count($values) - $limit);
    $summary = $localized ? acpT("{values}; additional entries: {count}", $parameters) : acpMessage("{values}; additional entries: {count}", $parameters);
  }

  return $summary;
}

function formatBytesLabel($bytes) {
  if ( $bytes === null || $bytes < 0 ) {
    return "Unknown";
  }

  if ( (int)$bytes === 0 ) {
    return "Empty";
  }

  $units = array("B", "KB", "MB", "GB", "TB");
  $value = (float)$bytes;
  $unitIndex = 0;

  while ( $value >= 1024 && $unitIndex < count($units) - 1 ) {
    $value = $value / 1024;
    $unitIndex++;
  }

  if ( $unitIndex === 0 ) {
    return (string)((int)$value) . " " . $units[$unitIndex];
  }

  return number_format($value, $value >= 10 ? 0 : 1) . " " . $units[$unitIndex];
}

function formatDateTimeLabel($timestamp) {
  if ( ! $timestamp ) {
    return "";
  }

  return date("M j, Y g:i A", $timestamp);
}

function formatRelativeAgeLabel($timestamp) {
  if ( ! $timestamp ) {
    return "Unknown";
  }

  $delta = max(0, time() - $timestamp);

  if ( $delta < 60 ) {
    return "Just now";
  }

  if ( $delta < 3600 ) {
    $minutes = (int) max(1, floor($delta / 60));
    return $minutes === 1 ? acpMessage("{count} minute ago", array("count" => $minutes)) : acpMessage("{count} minutes ago", array("count" => $minutes));
  }

  if ( $delta < 86400 ) {
    $hours = (int) max(1, floor($delta / 3600));
    return $hours === 1 ? acpMessage("{count} hour ago", array("count" => $hours)) : acpMessage("{count} hours ago", array("count" => $hours));
  }

  if ( $delta < 2592000 ) {
    $days = (int) max(1, floor($delta / 86400));
    return $days === 1 ? acpMessage("{count} day ago", array("count" => $days)) : acpMessage("{count} days ago", array("count" => $days));
  }

  if ( $delta < 31536000 ) {
    $months = (int) max(1, floor($delta / 2592000));
    return $months === 1 ? acpMessage("{count} month ago", array("count" => $months)) : acpMessage("{count} months ago", array("count" => $months));
  }

  $years = (int) max(1, floor($delta / 31536000));
  return $years === 1 ? acpMessage("{count} year ago", array("count" => $years)) : acpMessage("{count} years ago", array("count" => $years));
}

function measureDirectoryBytesWithDu($path) {
  if ( ! is_dir($path) ) {
    return null;
  }

  $output = array();
  $returnCode = 1;
  @exec("du -sb " . escapeshellarg($path) . " 2>/dev/null", $output, $returnCode);

  if ( $returnCode !== 0 || empty($output[0]) ) {
    return null;
  }

  $parts = preg_split('/\s+/', trim($output[0]));
  if ( empty($parts[0]) || ! is_numeric($parts[0]) ) {
    return null;
  }

  return (int)$parts[0];
}

function measureDirectoryBytesWithIterator($path) {
  if ( ! is_dir($path) ) {
    return null;
  }

  $size = 0;

  try {
    $iterator = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
      RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ( $iterator as $item ) {
      if ( $item->isFile() && ! $item->isLink() ) {
        $size += $item->getSize();
      }
    }
  } catch ( Exception $exception ) {
    return null;
  }

  return $size;
}

function measureDirectoryBytes($path) {
  if ( strtoupper(substr(PHP_OS, 0, 3)) === "WIN" ) {
    return measureDirectoryBytesWithIterator($path);
  }

  return measureDirectoryBytesWithDu($path);
}

function collectPathStats($path) {
  $lastModified = @filemtime($path);
  $cached = getCachedAppdataCleanupPlusPathStats($path);
  $sizeBytes = null;
  $normalizedLastModified = $lastModified ? (int)$lastModified : null;

  if ( $cached && isset($cached["sizeBytes"]) ) {
    $cachedLastModified = isset($cached["lastModified"]) ? (int)$cached["lastModified"] : null;

    if ( $cachedLastModified !== null && $cachedLastModified === $normalizedLastModified ) {
      $sizeBytes = (int)$cached["sizeBytes"];
    }
  }

  if ( $sizeBytes === null ) {
    $measuredSize = appdataCleanupPlusDirectoryIsEmpty($path)
      ? 0
      : measureDirectoryBytes($path);

    if ( $measuredSize !== null ) {
      $sizeBytes = (int)$measuredSize;
      setCachedAppdataCleanupPlusPathStats($path, array(
        "sizeBytes" => $sizeBytes,
        "lastModified" => $normalizedLastModified
      ));
    }
  }

  return array(
    "sizeBytes" => $sizeBytes,
    "sizeLabel" => formatBytesLabel($sizeBytes),
    "lastModified" => $normalizedLastModified,
    "lastModifiedIso" => $lastModified ? date("c", $lastModified) : "",
    "lastModifiedLabel" => formatRelativeAgeLabel($lastModified),
    "lastModifiedExact" => formatDateTimeLabel($lastModified)
  );
}

function collectLightweightPathStats($path) {
  $lastModified = @filemtime($path);

  return array(
    "sizeBytes" => null,
    "sizeLabel" => "Unknown",
    "lastModified" => $lastModified ? (int)$lastModified : null,
    "lastModifiedIso" => $lastModified ? date("c", $lastModified) : "",
    "lastModifiedLabel" => formatRelativeAgeLabel($lastModified),
    "lastModifiedExact" => formatDateTimeLabel($lastModified)
  );
}

function candidateSupportsHeavyPathStats($classification, $securityLockReason) {
  return empty($securityLockReason) && ! empty($classification["insideConfiguredSource"]);
}

function buildCandidatePathStats($resolvedPath, $classification, $securityLockReason, $includeHeavyStats=true) {
  $canHydrate = candidateSupportsHeavyPathStats($classification, $securityLockReason);
  $pathStats = ($includeHeavyStats && $canHydrate)
    ? collectPathStats($resolvedPath)
    : collectLightweightPathStats($resolvedPath);

  $pathStats["statsPending"] = ! $includeHeavyStats && $canHydrate;
  return $pathStats;
}

function buildCandidateReason($sourceKind, $sourceNames, $targetPaths, $dockerRunning, $sourceRoot="") {
  if ( $sourceKind === "filesystem" ) {
    if ( ! $dockerRunning ) {
      return $sourceRoot ? acpMessage("Configured appdata source '{path}' found this folder, but Docker is offline, so active container mappings could not be verified.", array("path" => $sourceRoot)) : "The configured appdata source scan found this folder, but Docker is offline, so active container mappings could not be verified.";
    }

    return $sourceRoot ? acpMessage("Configured appdata source '{path}' found this folder, and no saved Docker template or installed container currently references it.", array("path" => $sourceRoot)) : "The configured appdata source scan found this folder, and no saved Docker template or installed container currently references it.";
  }

  $parameters = array("names" => implode(", ", $sourceNames) ?: "—", "paths" => implode(", ", $targetPaths) ?: "—");
  return $dockerRunning
    ? acpMessage("Saved templates: {names}. Container paths: {paths}. Saved Docker templates still reference this folder, but no installed container currently maps this host path.", $parameters)
    : acpMessage("Saved templates: {names}. Container paths: {paths}. Saved Docker templates still reference this folder. Docker is offline, so active container mappings could not be verified.", $parameters);
}

function appdataCleanupPlusTemplateActionLockReason($sourceNames=array(), $targetPaths=array()) {
  $parameters = array("names" => implode(", ", is_array($sourceNames) ? $sourceNames : array()) ?: "—", "paths" => implode(", ", is_array($targetPaths) ? $targetPaths : array()) ?: "—");
  return acpMessage("Saved templates: {names}. Container paths: {paths}. Saved Docker templates still reference this folder. If you clean this path, reinstalling from a saved template may expect or recreate it.", $parameters);
}

function appdataCleanupPlusDockerInventoryUnverified($dockerRunning, $containers, $templateVolumes) {
  return ! empty($dockerRunning) &&
    is_array($containers) &&
    count($containers) === 0 &&
    is_array($templateVolumes) &&
    count($templateVolumes) > 0;
}

function appdataCleanupPlusDockerInventoryUnverifiedMessage() {
  return "Docker ownership verification is incomplete. Results are unverified and cleanup is blocked, even with Safe Mode disabled. Rescan; if the problem persists, export diagnostics from Tools.";
}

function appdataCleanupPlusComposeInventoryUncertainMessage() {
  return "Docker Compose Manager projects include unreadable files, unresolved variables, or unsupported bind paths. Cleanup actions are disabled because compose-owned appdata could not be verified safely.";
}

function appdataCleanupPlusApplyDockerInventorySafetyToRows($rows, $message="") {
  $lockedRows = array();
  $lockMessage = $message !== "" ? $message : appdataCleanupPlusDockerInventoryUnverifiedMessage();

  foreach ( is_array($rows) ? $rows : array() as $row ) {
    $row["scanVerificationLocked"] = true;
    $row["policyLocked"] = true;
    $row["policyReason"] = $lockMessage;
    $row["canDelete"] = false;
    if ( ! empty($row["ignored"]) ) {
      $lockedRows[] = $row;
      continue;
    }

    $row["status"] = "unverified";
    $row["statusLabel"] = "Unverified";
    $row["reason"] = "Ownership verification is incomplete. This folder has not been confirmed as orphaned.";

    if ( ! isset($row["risk"]) || $row["risk"] !== "blocked" ) {
      $row["risk"] = "blocked";
      $row["riskLabel"] = "Locked";
      $row["riskReason"] = $lockMessage;
    }

    $lockedRows[] = $row;
  }

  return $lockedRows;
}

function buildAuditOperationLabel($operation) {
  $normalized = strtolower(trim((string)$operation));

  switch ( $normalized ) {
    case "template_archive":
      return "Template archive";
    case "template_restore":
      return "Template restore";
    case "template_import":
      return "Template backup import";
    case "template_remove_backups":
      return "Template backup removal";
    case "quarantine":
      return "Quarantine";
    case "restore":
      return "Restore";
    case "purge":
      return "Purge";
    case "scheduled-purge":
      return "Scheduled purge";
    case "delete":
    case "cleanup":
      return "Cleanup";
    default:
      return ucfirst($normalized ? $normalized : "cleanup");
  }
}

function normalizeAuditSummary($summary) {
  $defaults = array(
    "imported" => 0,
    "removed" => 0,
    "ready" => 0,
    "quarantined" => 0,
    "deleted" => 0,
    "restored" => 0,
    "purged" => 0,
    "skipped" => 0,
    "conflicts" => 0,
    "missing" => 0,
    "blocked" => 0,
    "errors" => 0
  );

  if ( ! is_array($summary) ) {
    return $defaults;
  }

  foreach ( $defaults as $key => $defaultValue ) {
    $defaults[$key] = isset($summary[$key]) ? (int)$summary[$key] : $defaultValue;
  }

  return $defaults;
}

function buildLatestAuditMessage($entry) {
  $timestamp = isset($entry["timestamp"]) ? strtotime((string)$entry["timestamp"]) : 0;
  $summary = normalizeAuditSummary($entry["summary"] ?? array());
  $operation = (string)($entry["operation"] ?? "cleanup");
  $parts = array(acpMessage("Last action: {operation}. Time: {date}.", array("operation" => buildAuditOperationLabel($operation), "date" => $timestamp ? formatDateTimeLabel($timestamp) : "recently")));
  if ( $operation === "template_import" || $operation === "template_remove_backups" ) {
    if ( $summary["imported"] ) $parts[] = acpCountMessage("{count} template backups were imported.", $summary["imported"]);
    if ( $summary["removed"] ) $parts[] = acpCountMessage("{count} template backups were removed.", $summary["removed"]);
    if ( $summary["errors"] ) $parts[] = acpCountMessage("{count} errors occurred.", $summary["errors"]);
    if ( count($parts) === 1 ) $parts[] = "No changes recorded.";
    return acpJoinMessages($parts);
  }
  if ( $operation === "template_archive" || $operation === "template_restore" ) {
    $parts[] = $operation === "template_archive"
      ? "The saved template was archived. Its backup is available for restore. Appdata, images, and containers were not changed."
      : "The saved template was restored. The backup has been retained.";
    return acpJoinMessages($parts);
  }
  $messages = array(
    "quarantined" => "{count} folders were moved to quarantine.",
    "deleted" => "{count} folders were deleted.",
    "restored" => "{count} folders were restored.",
    "purged" => "{count} folders were permanently purged.",
    "skipped" => "{count} items were skipped.",
    "conflicts" => "{count} conflicts found.",
    "missing" => "{count} items were already missing.",
    "blocked" => "{count} items were blocked.",
    "errors" => "{count} errors occurred."
  );
  foreach ($messages as $status => $template) {
    if (!empty($summary[$status])) $parts[] = acpCountMessage($template, $summary[$status]);
  }
  if (count($parts) === 1) $parts[] = "No changes recorded.";
  if (!empty($entry["requestedCount"])) $parts[] = acpCountMessage("{count} items were submitted.", $entry["requestedCount"]);
  return acpJoinMessages($parts);
}

function buildAuditHistoryRows($limit=0) {
  return buildAuditHistoryRowsFromEntries(getAppdataCleanupPlusAuditHistory($limit));
}

function appdataCleanupPlusAuditResultPath($result) {
  if ( ! is_array($result) ) {
    return "";
  }

  foreach ( array("displayPath", "sourcePath", "path", "destination") as $key ) {
    if ( isset($result[$key]) && trim((string)$result[$key]) !== "" ) {
      return (string)$result[$key];
    }
  }

  return "";
}

function buildAuditHistoryRowsFromEntries($history) {
  $rows = array();

  foreach ( $history as $index => $entry ) {
    $timestamp = isset($entry["timestamp"]) ? strtotime((string)$entry["timestamp"]) : 0;
    $summary = normalizeAuditSummary(isset($entry["summary"]) ? $entry["summary"] : array());
    $results = isset($entry["results"]) && is_array($entry["results"]) ? $entry["results"] : array();
    $completedCount = $summary["quarantined"] + $summary["deleted"] + $summary["restored"] + $summary["purged"] + $summary["imported"] + $summary["removed"];
    $warningCount = $summary["skipped"] + $summary["conflicts"] + $summary["missing"] + $summary["blocked"];
    $errorCount = $summary["errors"];
    $pathsPreview = array();

    foreach ( $results as $result ) {
      $path = appdataCleanupPlusAuditResultPath($result);
      if ( $path === "" ) {
        continue;
      }

      $pathsPreview[] = array(
        "path" => $path,
        "status" => isset($result["status"]) ? (string)$result["status"] : ""
      );

      if ( count($pathsPreview) >= 3 ) {
        break;
      }
    }

    $rows[] = array(
      "id" => isset($entry["timestamp"]) ? sha1((string)$entry["timestamp"] . "|" . $index) : sha1((string)$index),
      "operation" => isset($entry["operation"]) ? (string)$entry["operation"] : "cleanup",
      "operationLabel" => buildAuditOperationLabel(isset($entry["operation"]) ? $entry["operation"] : "cleanup"),
      "timestamp" => isset($entry["timestamp"]) ? (string)$entry["timestamp"] : "",
      "timestampLabel" => $timestamp ? formatDateTimeLabel($timestamp) : "",
      "relativeLabel" => $timestamp ? formatRelativeAgeLabel($timestamp) : "",
      "requestedCount" => isset($entry["requestedCount"]) ? (int)$entry["requestedCount"] : count($results),
      "summary" => $summary,
      "completedCount" => $completedCount,
      "warningCount" => $warningCount,
      "errorCount" => $errorCount,
      "primaryStatus" => $errorCount > 0 ? "error" : ($warningCount > 0 ? "warning" : ($completedCount > 0 ? "completed" : "neutral")),
      "pathsPreview" => $pathsPreview,
      "pathCount" => count($results),
      "message" => buildLatestAuditMessage($entry),
      "results" => array_values($results)
    );
  }

  return $rows;
}

function appdataCleanupPlusCreateCandidateVolume($hostDir, $sourceKind="template", $sourceDisplay="", $sourceRoot="") {
  $normalizedHostDir = appdataCleanupPlusCanonicalizePath($hostDir);

  return array(
    "HostDir" => $normalizedHostDir,
    "HostDirKey" => appdataCleanupPlusPathComparisonKey($normalizedHostDir),
    "Names" => array(),
    "Targets" => array(),
    "TemplateRefs" => array(),
    "SourceKind" => $sourceKind,
    "SourceRoot" => $sourceRoot !== "" ? appdataCleanupPlusCanonicalizePath($sourceRoot) : "",
    "SourceLabel" => $sourceKind === "filesystem" ? "Discovery" : "Template",
    "SourceDisplay" => $sourceDisplay
  );
}

function buildCandidateMap($allFiles, $settings=array()) {
  $availableVolumes = array();

  foreach ( $allFiles as $xmlfile ) {
    try {
      $xml = readAppdataCleanupPlusTemplateFile($xmlfile);
      if ( ! $xml || ! isset($xml["Config"]) || ! is_array($xml["Config"]) ) {
        continue;
      }

      foreach ( $xml["Config"] as $volumeArray ) {
        if ( ! isset($volumeArray["@attributes"]) || ! isset($volumeArray["value"]) ) {
          continue;
        }
        if ( ! isset($volumeArray["@attributes"]["Type"]) || ! isset($volumeArray["@attributes"]["Target"]) ) {
          continue;
        }
        if ( $volumeArray["@attributes"]["Type"] !== "Path" ) {
          continue;
        }

        $hostDir = trim((string)$volumeArray["value"]);
        $targetPath = trim((string)$volumeArray["@attributes"]["Target"]);
        $appName = isset($xml["Name"]) && $xml["Name"] ? trim((string)$xml["Name"]) : basename($hostDir);
        $volumeList = array($hostDir . ":" . $targetPath);

        if ( ! $hostDir || ! $targetPath || ! findAppdata($volumeList, $settings) ) {
          continue;
        }

        $candidatePath = appdataCleanupPlusCanonicalizePath($hostDir);
        $candidateKey = appdataCleanupPlusPathComparisonKey($candidatePath);

        if ( $candidateKey === "" ) {
          continue;
        }

        if ( ! isset($availableVolumes[$candidateKey]) ) {
          $availableVolumes[$candidateKey] = appdataCleanupPlusCreateCandidateVolume($candidatePath, "template");
        }

        $availableVolumes[$candidateKey]["Names"][$appName] = true;
        $availableVolumes[$candidateKey]["Targets"][$targetPath] = true;
        $availableVolumes[$candidateKey]["TemplateRefs"][$appName . "|" . $targetPath] = array(
          "name" => $appName,
          "target" => $targetPath,
          "file" => basename($xmlfile)
        );
      }
    } catch ( Throwable $throwable ) {
      error_log("Appdata Cleanup Plus template scan skipped " . basename((string)$xmlfile) . ": " . $throwable->getMessage());
    }
  }

  return $availableVolumes;
}

function resolveAppdataShareScanRoot() {
  return getDefaultAppdataCleanupPlusSourceRoot();
}

function appdataCleanupPlusShouldExcludeFilesystemDiscoveryEntry($entryName) {
  $normalizedEntryName = trim((string)$entryName);

  if ( $normalizedEntryName === "" ) {
    return false;
  }

  return in_array(strtolower($normalizedEntryName), array(
    ".recycle.bin",
    "lost+found"
  ), true);
}

function appdataCleanupPlusDirectoryIsEmpty($path) {
  if ( ! is_dir($path) ) {
    return false;
  }

  return count(dirContents($path)) === 0;
}

function appdataCleanupPlusResolveExistingNestedReferencePath($candidatePath, $referencePath) {
  foreach ( appdataCleanupPlusPathComparisonVariants($referencePath) as $referenceVariant ) {
    if ( $referenceVariant === "" || ! pathIsDescendant($candidatePath, $referenceVariant) ) {
      continue;
    }

    if ( is_dir($referenceVariant) ) {
      return $referenceVariant;
    }
  }

  return "";
}

function appdataCleanupPlusBuildEmptyParentRemnantReason($sourceRoot) {
  return $sourceRoot !== "" ? acpMessage("Configured appdata source '{path}' found this empty parent folder after nested appdata mount paths under it were removed.", array("path" => $sourceRoot)) : "The configured appdata source scan found this empty parent folder after nested appdata mount paths under it were removed.";
}

function appdataCleanupPlusFilesystemDiscoveryCandidateLimit() {
  $override = (int)getenv("APPDATA_CLEANUP_PLUS_FILESYSTEM_CANDIDATE_LIMIT");
  return $override > 0 ? $override : 1000;
}

function appdataCleanupPlusResolveDirectChildPathForSourceRoot($sourceRoot, $referencePath) {
  $normalizedSourceRoot = appdataCleanupPlusCanonicalizePath($sourceRoot);

  if ( $normalizedSourceRoot === "" ) {
    return "";
  }

  foreach ( appdataCleanupPlusPathComparisonVariants($normalizedSourceRoot) as $sourceVariant ) {
    $sourcePrefix = rtrim($sourceVariant, "/");

    if ( $sourcePrefix === "" ) {
      continue;
    }

    foreach ( appdataCleanupPlusPathComparisonVariants($referencePath) as $referenceVariant ) {
      $relativePath = "";
      $segments = array();

      if ( $referenceVariant === "" ) {
        continue;
      }

      if ( $referenceVariant === $sourcePrefix ) {
        return $normalizedSourceRoot;
      }

      if ( ! startsWith($referenceVariant . "/", $sourcePrefix . "/") ) {
        continue;
      }

      $relativePath = ltrim(substr($referenceVariant, strlen($sourcePrefix)), "/");
      if ( $relativePath === "" ) {
        return $normalizedSourceRoot;
      }

      $segments = array_values(array_filter(explode("/", $relativePath), "strlen"));
      if ( empty($segments) ) {
        return $normalizedSourceRoot;
      }

      return appdataCleanupPlusCanonicalizePath($normalizedSourceRoot . "/" . $segments[0]);
    }
  }

  return "";
}

function appdataCleanupPlusBuildSourceRootReferenceIndex($sourceRoot, $referencePaths) {
  $index = array();
  $normalizedSourceRoot = appdataCleanupPlusCanonicalizePath($sourceRoot);

  if ( $normalizedSourceRoot === "" ) {
    return $index;
  }

  foreach ( $referencePaths as $referencePath ) {
    $candidatePath = appdataCleanupPlusResolveDirectChildPathForSourceRoot($normalizedSourceRoot, $referencePath);
    $candidateKey = "";

    if ( $candidatePath === "" || appdataCleanupPlusPathsEquivalent($candidatePath, $normalizedSourceRoot) ) {
      continue;
    }

    $candidateKey = appdataCleanupPlusPathComparisonKey($candidatePath);
    if ( $candidateKey === "" ) {
      continue;
    }

    if ( ! isset($index[$candidateKey]) ) {
      $index[$candidateKey] = array(
        "skipCandidate" => false,
        "hasStaleNestedReference" => false
      );
    }

    if ( appdataCleanupPlusPathsEquivalent($candidatePath, $referencePath) ) {
      $index[$candidateKey]["skipCandidate"] = true;
      continue;
    }

    if ( appdataCleanupPlusResolveExistingNestedReferencePath($candidatePath, $referencePath) !== "" ) {
      $index[$candidateKey]["skipCandidate"] = true;
      continue;
    }

    $index[$candidateKey]["hasStaleNestedReference"] = true;
  }

  return $index;
}

function buildFilesystemCandidateMap($templateVolumes, $containers, $settings, $dockerRunning, &$discoveryMeta=null, $composeProtectedPaths=array()) {
  $availableVolumes = array();
  $templatePaths = array();
  $installedHostPaths = appdataCleanupPlusExtractDockerVolumeHostPaths($containers);
  $nestedReferencePaths = array();
  $referenceIndexBySourceRoot = array();
  $excludedRoots = array();
  $composeProtectedKeys = array();
  $configuredSourceRoots = getAppdataCleanupPlusConfiguredSourceRoots($settings);
  $candidateLimit = appdataCleanupPlusFilesystemDiscoveryCandidateLimit();
  $directChildDirectoryCount = 0;
  $stopDiscovery = false;

  $discoveryMeta = array(
    "candidateLimit" => $candidateLimit,
    "candidateCount" => 0,
    "directChildDirectoryCount" => 0,
    "checkedSourceCount" => 0,
    "unavailableSourceCount" => 0,
    "truncated" => false,
    "truncatedAtSourceRoot" => "",
    "rootMounted" => false,
    "rootMountedPath" => ""
  );

  if ( ! $dockerRunning ) {
    return $availableVolumes;
  }

  $defaultQuarantineRoot = appdataCleanupPlusCanonicalizePath(getDefaultAppdataCleanupPlusQuarantineRoot());

  if ( $defaultQuarantineRoot ) {
    $excludedRoots[appdataCleanupPlusPathComparisonKey($defaultQuarantineRoot)] = true;
  }

  if ( ! empty($settings["quarantineRoot"]) ) {
    $excludedRoots[appdataCleanupPlusPathComparisonKey($settings["quarantineRoot"])] = true;
  }

  foreach ( $templateVolumes as $volume ) {
    if ( empty($volume["HostDir"]) ) {
      continue;
    }

    $templatePaths[] = (string)$volume["HostDir"];
  }

  foreach ( $composeProtectedPaths as $composeProtectedPath ) {
    $composeKey = appdataCleanupPlusPathComparisonKey($composeProtectedPath);
    if ( $composeKey !== "" ) {
      $composeProtectedKeys[$composeKey] = true;
    }
  }

  $nestedReferencePaths = array_values(array_unique(array_merge($templatePaths, $installedHostPaths, $composeProtectedPaths)));

  foreach ( $configuredSourceRoots as $sourceRoot ) {
    $entries = array();
    $referenceIndexKey = "";
    $sourceRootReferenceIndex = array();

    if ( $stopDiscovery ) {
      break;
    }

    if ( ! $sourceRoot || ! is_dir($sourceRoot) ) {
      $discoveryMeta["unavailableSourceCount"]++;
      continue;
    }

    foreach ( $installedHostPaths as $installedHostPath ) {
      if ( appdataCleanupPlusPathsEquivalent($sourceRoot, $installedHostPath) ) {
        $discoveryMeta["rootMounted"] = true;
        $discoveryMeta["rootMountedPath"] = $sourceRoot;
        return $availableVolumes;
      }
    }

    $entries = @scandir($sourceRoot);
    if ( ! is_array($entries) ) {
      $discoveryMeta["unavailableSourceCount"]++;
      continue;
    }
    $discoveryMeta["checkedSourceCount"]++;

    $excludedRoots[appdataCleanupPlusPathComparisonKey(rtrim($sourceRoot, "/") . "/.appdata-cleanup-plus-quarantine")] = true;
    $referenceIndexKey = appdataCleanupPlusPathComparisonKey($sourceRoot);
    if ( ! isset($referenceIndexBySourceRoot[$referenceIndexKey]) ) {
      $referenceIndexBySourceRoot[$referenceIndexKey] = appdataCleanupPlusBuildSourceRootReferenceIndex($sourceRoot, $nestedReferencePaths);
    }
    $sourceRootReferenceIndex = $referenceIndexBySourceRoot[$referenceIndexKey];

    foreach ( array_diff($entries, array(".", "..")) as $entryName ) {
      $candidatePath = "";
      $candidateKey = "";
      $skipCandidate = false;
      $hasStaleNestedReference = false;

      if ( appdataCleanupPlusShouldExcludeFilesystemDiscoveryEntry($entryName) ) {
        continue;
      }

      $candidatePath = appdataCleanupPlusCanonicalizePath(rtrim($sourceRoot, "/") . "/" . $entryName);

      if ( ! is_dir($candidatePath) ) {
        continue;
      }

      $directChildDirectoryCount++;

      $candidateKey = appdataCleanupPlusPathComparisonKey($candidatePath);

      if ( $candidateKey === "" || isset($excludedRoots[$candidateKey]) ) {
        continue;
      }

      if ( isset($composeProtectedKeys[$candidateKey]) ) {
        continue;
      }

      if ( appdataCleanupPlusBuildManagedSystemLockReason($candidatePath) !== "" ) {
        continue;
      }

      if ( isset($sourceRootReferenceIndex[$candidateKey]) ) {
        $skipCandidate = ! empty($sourceRootReferenceIndex[$candidateKey]["skipCandidate"]);
        $hasStaleNestedReference = ! empty($sourceRootReferenceIndex[$candidateKey]["hasStaleNestedReference"]);
      }

      if ( $skipCandidate || isset($availableVolumes[$candidateKey]) ) {
        continue;
      }

      if ( $hasStaleNestedReference && ! appdataCleanupPlusDirectoryIsEmpty($candidatePath) ) {
        continue;
      }

      if ( count($availableVolumes) >= $candidateLimit ) {
        $discoveryMeta["truncated"] = true;
        $discoveryMeta["truncatedAtSourceRoot"] = $sourceRoot;
        $stopDiscovery = true;
        break;
      }

      $availableVolumes[$candidateKey] = appdataCleanupPlusCreateCandidateVolume($candidatePath, "filesystem", $sourceRoot, $sourceRoot);

      if ( $hasStaleNestedReference ) {
        $availableVolumes[$candidateKey]["ReasonOverride"] = appdataCleanupPlusBuildEmptyParentRemnantReason($sourceRoot);
        $availableVolumes[$candidateKey]["RiskReasonOverride"] = "This empty parent folder sits inside a configured appdata source and no current nested appdata path still exists under it.";
      }
    }
  }

  $discoveryMeta["candidateCount"] = count($availableVolumes);
  $discoveryMeta["directChildDirectoryCount"] = $directChildDirectoryCount;

  return $availableVolumes;
}

function removeVmManagerManagedCandidates($availableVolumes) {
  $filtered = $availableVolumes;

  foreach ( $availableVolumes as $volumeKey => $volume ) {
    if ( empty($volume["HostDir"]) ) {
      continue;
    }

    if ( appdataCleanupPlusBuildManagedSystemLockReason($volume["HostDir"]) !== "" ) {
      unset($filtered[$volumeKey]);
    }
  }

  return $filtered;
}

function removeInstalledVolumeMatches($availableVolumes, $containers) {
  foreach ( appdataCleanupPlusExtractDockerVolumeHostPaths($containers) as $hostPath ) {
    unset($availableVolumes[appdataCleanupPlusPathComparisonKey($hostPath)]);
  }

  return $availableVolumes;
}

function filterToExistingCandidates($availableVolumes) {
  $filtered = $availableVolumes;

  foreach ( $availableVolumes as $volumeKey => $volume ) {
    $classification = classifyAppdataCandidate($volume["HostDir"]);
    $existingPath = resolveExistingPath($classification);

    if ( ! is_dir($existingPath) ) {
      unset($filtered[$volumeKey]);
    }
  }

  return $filtered;
}

function removeParentCandidates($availableVolumes) {
  $filtered = $availableVolumes;
  $variantOwners = array();
  $removeKeys = array();

  foreach ( $availableVolumes as $volumeKey => $volume ) {
    foreach ( appdataCleanupPlusPathComparisonVariants($volume["HostDir"]) as $variant ) {
      $variant = rtrim(appdataCleanupPlusCanonicalizePath($variant), "/");

      if ( $variant === "" ) {
        continue;
      }

      if ( ! isset($variantOwners[$variant]) ) {
        $variantOwners[$variant] = array();
      }

      $variantOwners[$variant][$volumeKey] = true;
    }
  }

  foreach ( $variantOwners as $variant => $owners ) {
    $segments = array_values(array_filter(explode("/", trim($variant, "/")), "strlen"));
    $prefix = "";

    for ( $index = 0; $index < count($segments) - 1; $index++ ) {
      $prefix .= "/" . $segments[$index];

      if ( empty($variantOwners[$prefix]) ) {
        continue;
      }

      foreach ( array_keys($variantOwners[$prefix]) as $parentKey ) {
        foreach ( array_keys($owners) as $childKey ) {
          if ( $parentKey !== $childKey ) {
            $removeKeys[$parentKey] = true;
          }
        }
      }
    }
  }

  foreach ( array_keys($removeKeys) as $removeKey ) {
    unset($filtered[$removeKey]);
  }

  return $filtered;
}

function removeParentsUsedByInstalledContainers($availableVolumes, $containers) {
  $filtered = $availableVolumes;
  $installedHostPaths = appdataCleanupPlusExtractDockerVolumeHostPaths($containers);

  foreach ( $availableVolumes as $candidateKey => $candidate ) {
    foreach ( $installedHostPaths as $hostPath ) {
      if ( pathIsDescendant($candidate["HostDir"], $hostPath) ) {
        unset($filtered[$candidateKey]);
        break;
      }
    }
  }

  return $filtered;
}

function buildPathSecurityLockReason($resolvedPath, $settings=null, $storageMeta=null, &$mountReasonCode=null) {
  $mountReasonCode = "not_checked";
  if ( ! is_dir($resolvedPath) ) {
    return "Path no longer exists.";
  }

  if ( ! is_array($storageMeta) ) {
    $storageMeta = appdataCleanupPlusResolveStorageForPath($resolvedPath, $settings);
  }

  if ( ! empty($storageMeta["lockReason"]) ) {
    return (string)$storageMeta["lockReason"];
  }

  $managedSystemLockReason = appdataCleanupPlusBuildManagedSystemLockReason($resolvedPath);

  if ( $managedSystemLockReason !== "" ) {
    return $managedSystemLockReason;
  }

  if ( @is_link($resolvedPath) ) {
    return buildSymlinkLockReason($resolvedPath, "Folder");
  }

  if ( pathHasSymlinkSegment($resolvedPath) ) {
    return buildPathSymlinkSegmentLockReason($resolvedPath);
  }

  $mountReason = appdataCleanupPlusMountSafetyReason($resolvedPath, ($storageMeta["kind"] ?? "") === "zfs", $mountReasonCode);
  if ( $mountReason !== "" ) return $mountReason;

  if ( ! @realpath($resolvedPath) ) {
    return "Path could not be canonicalized safely.";
  }

  return "";
}

function applySafetyPolicyToRow($row, $settings) {
  $row["policyLocked"] = false;
  $row["policyReason"] = "";

  if ( ! empty($row["securityLockReason"]) ) {
    $row["policyLocked"] = true;
    $row["policyReason"] = $row["securityLockReason"];
    $row["canDelete"] = false;
    $row["risk"] = "blocked";
    $row["riskLabel"] = "Locked";
    $row["riskReason"] = $row["securityLockReason"];
    return $row;
  }

  if ( ! empty($row["ignored"]) ) {
    return $row;
  }

  return $row;
}

function buildCandidateRows($availableVolumes, $dockerRunning, $settings, $includeHeavyStats=true, &$timing=null) {
  $rows = array();
  $ignoredCandidates = getIgnoredAppdataCleanupPlusCandidates();
  $profile = is_array($timing);
  if ($profile) {
    $timing = array("pathClassificationMs" => 0, "storageResolutionMs" => 0, "pathSafetyMs" => 0, "folderStatsMs" => 0);
  }

  foreach ( $availableVolumes as $volume ) {
    try {
      $sourceKind = isset($volume["SourceKind"]) ? trim((string)$volume["SourceKind"]) : "template";
      $sourceLabel = isset($volume["SourceLabel"]) && trim((string)$volume["SourceLabel"]) !== ""
        ? trim((string)$volume["SourceLabel"])
        : ($sourceKind === "filesystem" ? "Discovery" : "Template");
      $sourceNames = array_values(array_keys($volume["Names"]));
      $targetPaths = isset($volume["Targets"]) ? array_values(array_keys($volume["Targets"])) : array();
      $templateRefs = isset($volume["TemplateRefs"]) ? array_values($volume["TemplateRefs"]) : array();
      $sourceRoot = isset($volume["SourceRoot"]) ? trim((string)$volume["SourceRoot"]) : "";
      $reasonOverride = isset($volume["ReasonOverride"]) ? trim((string)$volume["ReasonOverride"]) : "";
      $riskReasonOverride = isset($volume["RiskReasonOverride"]) ? trim((string)$volume["RiskReasonOverride"]) : "";
      natcasesort($sourceNames);
      natcasesort($targetPaths);
      $sourceNames = array_values($sourceNames);
      $targetPaths = array_values($targetPaths);

      if ($profile) $started = microtime(true);
      $classification = classifyAppdataCandidate($volume["HostDir"]);
      $resolvedPath = resolveExistingPath($classification);
      if ($profile) $timing["pathClassificationMs"] += (microtime(true) - $started) * 1000;
      $folderName = basename(rtrim($resolvedPath, "/"));
      $sourceSummary = summarizeCandidateValues($sourceNames);
      $sourceDisplay = isset($volume["SourceDisplay"]) ? trim((string)$volume["SourceDisplay"]) : "";
      $targetSummary = summarizeCandidateValues($targetPaths);
      $candidateKey = appdataCleanupPlusCandidateKey($resolvedPath);
      $ignoredEntry = isset($ignoredCandidates[$candidateKey]) && is_array($ignoredCandidates[$candidateKey]) ? $ignoredCandidates[$candidateKey] : null;
      $ignoredAt = $ignoredEntry && ! empty($ignoredEntry["ignoredAt"]) ? strtotime((string)$ignoredEntry["ignoredAt"]) : 0;
      if ($profile) $started = microtime(true);
      $storageMeta = appdataCleanupPlusResolveStorageForPath($resolvedPath, $settings);
      if ($profile) $timing["storageResolutionMs"] += (microtime(true) - $started) * 1000;
      $zfsMappingMatched = ! empty($storageMeta["mappingMatched"]);
      $zfsResolutionMessage = "";
      $zfsResolutionDetail = isset($storageMeta["resolutionDetail"]) ? trim((string)$storageMeta["resolutionDetail"]) : "";
      $matchedZfsMapping = isset($storageMeta["matchedMapping"]) && is_array($storageMeta["matchedMapping"]) ? $storageMeta["matchedMapping"] : array();
      if ($profile) $started = microtime(true);
      $securityLockReason = buildPathSecurityLockReason($resolvedPath, $settings, $storageMeta, $mountReasonCode);
      if ($profile) {
        $timing["pathSafetyMs"] += (microtime(true) - $started) * 1000;
        $started = microtime(true);
      }
      $pathStats = buildCandidatePathStats($resolvedPath, $classification, $securityLockReason, $includeHeavyStats);
      if ($profile) {
        $timing["folderStatsMs"] += (microtime(true) - $started) * 1000;
        $started = microtime(true);
      }
      $realPath = @realpath($resolvedPath);
      if ($profile) $timing["pathSafetyMs"] += (microtime(true) - $started) * 1000;

      if ( $zfsMappingMatched && (! isset($storageMeta["kind"]) || $storageMeta["kind"] !== "zfs") ) {
        $zfsResolutionMessage = $zfsResolutionDetail !== ""
          ? $zfsResolutionDetail
          : "A configured ZFS mapping matched this path, but it does not resolve to an exact dataset mountpoint. It will be handled as a normal folder until the dataset mount root matches exactly.";
      }

      if ( ! $sourceDisplay ) {
        if ( $sourceSummary ) {
          $sourceDisplay = $sourceSummary;
        } elseif ( $sourceKind === "filesystem" ) {
          $sourceDisplay = $sourceRoot !== "" ? $sourceRoot : "Configured appdata source";
        } else {
          $sourceDisplay = "Saved Docker templates";
        }
      }

      if ( ! $sourceSummary ) {
        $sourceSummary = $sourceDisplay;
      }

      $row = array(
        "id" => md5($candidateKey),
        "name" => $folderName ? $folderName : $resolvedPath,
        "sourceKind" => $sourceKind,
        "sourceLabel" => $sourceLabel,
        "sourceDisplay" => $sourceDisplay,
        "sourceRoot" => $sourceRoot,
        "sourceNames" => $sourceNames,
        "sourceSummary" => $sourceSummary,
        "sourceCount" => count($sourceNames),
        "targetPaths" => $targetPaths,
        "targetSummary" => $targetSummary,
        "targetCount" => count($targetPaths),
        "templateRefs" => $templateRefs,
        "storageKind" => isset($storageMeta["kind"]) ? $storageMeta["kind"] : "filesystem",
        "storageLabel" => isset($storageMeta["label"]) ? $storageMeta["label"] : "Filesystem",
        "storageDetail" => isset($storageMeta["detail"]) ? $storageMeta["detail"] : "",
        "datasetName" => isset($storageMeta["datasetName"]) ? $storageMeta["datasetName"] : "",
        "datasetMountpoint" => isset($storageMeta["datasetMountpoint"]) ? $storageMeta["datasetMountpoint"] : "",
        "zfsMappingMatched" => $zfsMappingMatched,
        "zfsResolutionKind" => isset($storageMeta["resolutionKind"]) ? $storageMeta["resolutionKind"] : "",
        "zfsResolutionMessage" => $zfsResolutionMessage,
        "zfsResolutionDetail" => $zfsResolutionDetail,
        "zfsMatchedShareRoot" => isset($matchedZfsMapping["shareRoot"]) ? $matchedZfsMapping["shareRoot"] : "",
        "zfsMatchedDatasetRoot" => isset($matchedZfsMapping["datasetRoot"]) ? $matchedZfsMapping["datasetRoot"] : "",
        "zfsResolutionVariants" => isset($storageMeta["resolutionVariants"]) && is_array($storageMeta["resolutionVariants"]) ? array_values($storageMeta["resolutionVariants"]) : array(),
        "path" => $resolvedPath,
        "displayPath" => $resolvedPath,
        "realPath" => $realPath ? $realPath : "",
        "risk" => $classification["risk"],
        "riskLabel" => $classification["riskLabel"],
        "riskReason" => $riskReasonOverride !== "" ? $riskReasonOverride : $classification["riskReason"],
        "reason" => $reasonOverride !== "" ? $reasonOverride : buildCandidateReason($sourceKind, $sourceNames, $targetPaths, $dockerRunning, $sourceRoot),
        "status" => $dockerRunning ? "orphaned" : "docker_offline",
        "statusLabel" => $dockerRunning ? "Orphaned" : "Docker offline",
        "canDelete" => $classification["canDelete"],
        "insideDefaultShare" => $classification["insideDefaultShare"],
        "insideConfiguredSource" => ! empty($classification["insideConfiguredSource"]),
        "shareName" => $classification["shareName"],
        "depth" => $classification["depth"],
        "sizeBytes" => $pathStats["sizeBytes"],
        "sizeLabel" => $pathStats["sizeLabel"],
        "lastModified" => $pathStats["lastModified"],
        "lastModifiedIso" => $pathStats["lastModifiedIso"],
        "lastModifiedLabel" => $pathStats["lastModifiedLabel"],
        "lastModifiedExact" => $pathStats["lastModifiedExact"],
        "statsPending" => ! empty($pathStats["statsPending"]),
        "securityLockReason" => $securityLockReason,
        "mountReasonCode" => $mountReasonCode,
        "policyLocked" => false,
        "policyReason" => "",
        "ignored" => false,
        "ignoredAt" => "",
        "ignoredAtLabel" => "",
        "ignoredReason" => ""
      );

      if ( $ignoredEntry ) {
        $row["ignored"] = true;
        $row["ignoredAt"] = ! empty($ignoredEntry["ignoredAt"]) ? (string)$ignoredEntry["ignoredAt"] : "";
        $row["ignoredAtLabel"] = $ignoredAt ? formatDateTimeLabel($ignoredAt) : "";
        $row["ignoredReason"] = $row["ignoredAtLabel"]
          ? acpMessage("Ignored on {date}. Use Stop ignoring to include this folder in scan results again. This does not move or restore files.", array("date" => $row["ignoredAtLabel"]))
          : "Use Stop ignoring to include this folder in scan results again. This does not move or restore files.";
        $row["status"] = "ignored";
        $row["statusLabel"] = "Ignored";
        $row["canDelete"] = false;
      }

      $rows[] = applySafetyPolicyToRow($row, $settings);
    } catch ( Throwable $throwable ) {
      error_log("Appdata Cleanup Plus candidate skipped " . (isset($volume["HostDir"]) ? (string)$volume["HostDir"] : "unknown") . ": " . $throwable->getMessage());
    }
  }

  usort($rows, function($left, $right) {
    return strcasecmp($left["displayPath"], $right["displayPath"]);
  });

  return $rows;
}

function buildSummary($rows) {
  $summary = array(
    "total" => 0,
    "safe" => 0,
    "review" => 0,
    "blocked" => 0,
    "deletable" => 0,
    "ignored" => 0
  );

  foreach ( $rows as $row ) {
    if ( ! empty($row["ignored"]) ) {
      $summary["ignored"]++;
      continue;
    }

    $summary["total"]++;

    if ( isset($summary[$row["risk"]]) ) {
      $summary[$row["risk"]]++;
    }

    if ( ! empty($row["canDelete"]) ) {
      $summary["deletable"]++;
    }
  }

  return $summary;
}

function buildSnapshotCandidateMap($rows) {
  $candidateMap = array();

  foreach ( $rows as $row ) {
    $candidateMap[$row["id"]] = array(
      "id" => $row["id"],
      "name" => $row["name"],
      "path" => $row["path"],
      "displayPath" => $row["displayPath"],
      "realPath" => $row["realPath"],
      "sourceKind" => isset($row["sourceKind"]) ? $row["sourceKind"] : "template",
      "sourceLabel" => isset($row["sourceLabel"]) ? $row["sourceLabel"] : "Template",
      "sourceDisplay" => isset($row["sourceDisplay"]) ? $row["sourceDisplay"] : $row["sourceSummary"],
      "sourceRoot" => isset($row["sourceRoot"]) ? $row["sourceRoot"] : "",
      "sourceNames" => isset($row["sourceNames"]) ? $row["sourceNames"] : array(),
      "sourceSummary" => $row["sourceSummary"],
      "targetPaths" => isset($row["targetPaths"]) ? $row["targetPaths"] : array(),
      "targetSummary" => $row["targetSummary"],
      "templateRefs" => isset($row["templateRefs"]) ? $row["templateRefs"] : array(),
      "mountEvidence" => isset($row["mountEvidence"]) ? $row["mountEvidence"] : array(),
      "broadMountEvidence" => isset($row["broadMountEvidence"]) ? $row["broadMountEvidence"] : array(),
      "scanVerificationLocked" => ! empty($row["scanVerificationLocked"]),
      "storageKind" => isset($row["storageKind"]) ? $row["storageKind"] : "filesystem",
      "storageLabel" => isset($row["storageLabel"]) ? $row["storageLabel"] : "Filesystem",
      "storageDetail" => isset($row["storageDetail"]) ? $row["storageDetail"] : "",
      "datasetName" => isset($row["datasetName"]) ? $row["datasetName"] : "",
      "datasetMountpoint" => isset($row["datasetMountpoint"]) ? $row["datasetMountpoint"] : "",
      "zfsMappingMatched" => ! empty($row["zfsMappingMatched"]),
      "zfsResolutionKind" => isset($row["zfsResolutionKind"]) ? $row["zfsResolutionKind"] : "",
      "zfsResolutionMessage" => isset($row["zfsResolutionMessage"]) ? $row["zfsResolutionMessage"] : "",
      "zfsResolutionDetail" => isset($row["zfsResolutionDetail"]) ? $row["zfsResolutionDetail"] : "",
      "zfsMatchedShareRoot" => isset($row["zfsMatchedShareRoot"]) ? $row["zfsMatchedShareRoot"] : "",
      "zfsMatchedDatasetRoot" => isset($row["zfsMatchedDatasetRoot"]) ? $row["zfsMatchedDatasetRoot"] : "",
      "zfsResolutionVariants" => isset($row["zfsResolutionVariants"]) && is_array($row["zfsResolutionVariants"]) ? $row["zfsResolutionVariants"] : array(),
      "sizeBytes" => $row["sizeBytes"],
      "risk" => isset($row["risk"]) ? $row["risk"] : "safe",
      "reason" => isset($row["reason"]) ? $row["reason"] : "",
      "ignored" => ! empty($row["ignored"])
    );
  }

  return $candidateMap;
}

function buildHydratedCandidateStatRow($candidate) {
  $candidateId = isset($candidate["id"]) ? (string)$candidate["id"] : "";
  $candidatePath = isset($candidate["path"]) ? (string)$candidate["path"] : (isset($candidate["displayPath"]) ? (string)$candidate["displayPath"] : "");
  $classification = classifyAppdataCandidate($candidatePath);
  $resolvedPath = resolveExistingPath($classification);
  $storageMeta = appdataCleanupPlusResolveStorageForPath($resolvedPath);
  $securityLockReason = buildPathSecurityLockReason($resolvedPath, null, $storageMeta);
  $pathStats = buildCandidatePathStats($resolvedPath, $classification, $securityLockReason, true);

  return array(
    "id" => $candidateId ? $candidateId : md5(appdataCleanupPlusCandidateKey($resolvedPath)),
    "displayPath" => $resolvedPath,
    "sizeBytes" => $pathStats["sizeBytes"],
    "sizeLabel" => $pathStats["sizeLabel"],
    "lastModified" => $pathStats["lastModified"],
    "lastModifiedIso" => $pathStats["lastModifiedIso"],
    "lastModifiedLabel" => $pathStats["lastModifiedLabel"],
    "lastModifiedExact" => $pathStats["lastModifiedExact"],
    "statsPending" => false
  );
}

function appdataCleanupPlusBuildCandidateDetailPayload($candidate, $settings=null) {
  $resolvedPath = isset($candidate["path"]) ? (string)$candidate["path"] : (isset($candidate["displayPath"]) ? (string)$candidate["displayPath"] : "");
  $storageMeta = appdataCleanupPlusResolveStorageForPath($resolvedPath, $settings);
  $matchedMapping = isset($storageMeta["matchedMapping"]) && is_array($storageMeta["matchedMapping"]) ? $storageMeta["matchedMapping"] : array();
  $payload = array(
    "id" => isset($candidate["id"]) ? (string)$candidate["id"] : md5(appdataCleanupPlusCandidateKey($resolvedPath)),
    "storageKind" => isset($storageMeta["kind"]) ? $storageMeta["kind"] : (isset($candidate["storageKind"]) ? (string)$candidate["storageKind"] : "filesystem"),
    "storageLabel" => isset($storageMeta["label"]) ? $storageMeta["label"] : (isset($candidate["storageLabel"]) ? (string)$candidate["storageLabel"] : "Filesystem"),
    "storageDetail" => isset($storageMeta["detail"]) ? (string)$storageMeta["detail"] : "",
    "datasetName" => isset($storageMeta["datasetName"]) ? (string)$storageMeta["datasetName"] : "",
    "datasetMountpoint" => isset($storageMeta["datasetMountpoint"]) ? (string)$storageMeta["datasetMountpoint"] : "",
    "zfsMappingMatched" => ! empty($storageMeta["mappingMatched"]),
    "zfsResolutionKind" => isset($storageMeta["resolutionKind"]) ? (string)$storageMeta["resolutionKind"] : "",
    "zfsResolutionDetail" => isset($storageMeta["resolutionDetail"]) ? (string)$storageMeta["resolutionDetail"] : "",
    "zfsMatchedShareRoot" => isset($matchedMapping["shareRoot"]) ? (string)$matchedMapping["shareRoot"] : "",
    "zfsMatchedDatasetRoot" => isset($matchedMapping["datasetRoot"]) ? (string)$matchedMapping["datasetRoot"] : "",
    "zfsResolutionVariants" => isset($storageMeta["resolutionVariants"]) && is_array($storageMeta["resolutionVariants"]) ? array_values($storageMeta["resolutionVariants"]) : array(),
    "zfsPreviewLoaded" => false,
    "zfsPreviewError" => "",
    "zfsRecursiveDestroy" => false,
    "zfsImpactSummary" => "",
    "zfsChildDatasets" => array(),
    "zfsSnapshots" => array(),
    "zfsChildDatasetCount" => 0,
    "zfsSnapshotCount" => 0
  );
  $inventory = appdataCleanupPlusDockerInventory();
  $payload["broadMountEvidence"] = (array)($candidate["broadMountEvidence"] ?? array());
  $payload["mountEvidence"] = $inventory["ok"] ? appdataCleanupPlusMountEvidence($resolvedPath, $inventory["containers"], $settings, $payload["broadMountEvidence"]) : (array)($candidate["mountEvidence"] ?? array());
  if (!$inventory["ok"] || !empty($candidate["scanVerificationLocked"])) {
    $payload = appdataCleanupPlusApplyDockerInventorySafetyToRows(array($payload))[0];
  }
  if ( $payload["mountEvidence"] ) {
    $payload["canDelete"] = false;
    $payload["policyLocked"] = true;
    $payload["securityLockReason"] = "An installed container mounts this folder, a parent folder, or a child folder. Review the container mounts before cleanup.";
  }

  if ( $payload["storageKind"] === "zfs" && $payload["datasetName"] !== "" ) {
    $zfsPreview = appdataCleanupPlusPreviewZfsDatasetDestroy($payload["datasetName"], $settings);

    if ( ! empty($zfsPreview["ok"]) ) {
      $payload["zfsPreviewLoaded"] = true;
      $payload["zfsRecursiveDestroy"] = ! empty($zfsPreview["recursive"]);
      $payload["zfsImpactSummary"] = isset($zfsPreview["impactSummary"]) ? (string)$zfsPreview["impactSummary"] : "";
      $payload["zfsChildDatasets"] = isset($zfsPreview["childDatasets"]) && is_array($zfsPreview["childDatasets"]) ? array_values($zfsPreview["childDatasets"]) : array();
      $payload["zfsSnapshots"] = isset($zfsPreview["snapshots"]) && is_array($zfsPreview["snapshots"]) ? array_values($zfsPreview["snapshots"]) : array();
      $payload["zfsChildDatasetCount"] = isset($zfsPreview["childDatasetCount"]) ? (int)$zfsPreview["childDatasetCount"] : 0;
      $payload["zfsSnapshotCount"] = isset($zfsPreview["snapshotCount"]) ? (int)$zfsPreview["snapshotCount"] : 0;
    } else {
      $payload["zfsPreviewError"] = isset($zfsPreview["message"]) ? (string)$zfsPreview["message"] : "The current ZFS destroy preview could not be loaded right now.";
    }
  }

  return $payload;
}
