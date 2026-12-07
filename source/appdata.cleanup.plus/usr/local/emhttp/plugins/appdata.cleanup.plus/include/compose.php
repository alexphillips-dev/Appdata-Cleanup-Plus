<?php

function appdataCleanupPlusComposeAbsolutePath($path) {
  return preg_match('#^(?:/|[A-Za-z]:/)#', $path) && !preg_match('/[\x00-\x1f\x7f]/', $path) &&
    !appdataCleanupPlusPathContainsUnsafeSegments($path);
}

function appdataCleanupPlusComposeProjectsDir(&$required=null) {
  $override = trim((string)getenv("APPDATA_CLEANUP_PLUS_COMPOSE_PROJECTS_DIR"));
  $required = $override !== "";
  if ($required) return appdataCleanupPlusComposeAbsolutePath($override) && rtrim($override, "/") !== "" ? rtrim($override, "/") : null;

  $directory = "/boot/config/plugins/compose.manager/projects";
  // A fixture can supply the saved settings path without touching the flash.
  $saved = getenv("APPDATA_CLEANUP_PLUS_COMPOSE_CONFIG_PATH") ?: "/boot/config/plugins/compose.manager/compose.manager.cfg";
  foreach (array("/usr/local/emhttp/plugins/compose.manager/default.cfg", $saved) as $config) {
    if (!file_exists($config) && !is_link($config)) continue;
    $text = is_file($config) ? @file_get_contents($config, false, null, 0, 65537) : false;
    if (!is_string($text) || strlen($text) > 65536) return null;
    $settings = @appdataCleanupPlusParseIniString($text);
    if (!is_array($settings)) return null;
    if (!array_key_exists("PROJECTS_FOLDER", $settings)) continue;
    $path = $settings["PROJECTS_FOLDER"];
    if (!is_string($path) || $path !== trim($path) || !appdataCleanupPlusComposeAbsolutePath($path) || rtrim($path, "/") === "") return null;
    $directory = rtrim($path, "/");
  }
  $required = $directory !== "/boot/config/plugins/compose.manager/projects";
  return $directory;
}

function appdataCleanupPlusComposeProjectInputs($project, $base, &$uncertain) {
  $metadata = array();
  foreach (array("envpath", "extra_compose_files") as $key) {
    $file = $project . "/" . $key;
    $text = "";
    if (file_exists($file) || is_link($file)) $text = is_file($file) ? @file_get_contents($file, false, null, 0, 65537) : false;
    if (!is_string($text) || strlen($text) > 65536) {
      $uncertain = true;
      $text = "";
    }
    $metadata[$key] = trim($text);
  }
  $envFile = $metadata["envpath"];
  if ($envFile !== "") {
    if (strpos($envFile, "./") === 0) $envFile = substr($envFile, 2);
    if (!appdataCleanupPlusComposeAbsolutePath($envFile)) $envFile = $project . "/" . $envFile;
    if (!appdataCleanupPlusComposeAbsolutePath($envFile) || !is_file($envFile) || !is_readable($envFile)) $uncertain = true;
  } else {
    $candidate = is_file($project . "/git.json") && is_file($project . "/.env") ? $project . "/.env" : $base . "/.env";
    if (file_exists($candidate) || is_link($candidate)) $envFile = $candidate;
  }

  $env = array();
  $envComplete = $envFile === "" || appdataCleanupPlusParseEnvFileIntoMap($envFile, $env);
  $overrides = array();
  foreach (preg_split('/\R/', $metadata["extra_compose_files"]) as $path) {
    $path = trim($path);
    if ($path !== "" && $path[0] !== "#") $overrides[] = array($base, $path);
  }
  $selected = array();
  if (isset($env["COMPOSE_FILE"])) {
    $separator = $env["COMPOSE_PATH_SEPARATOR"] ?? ":";
    if (strlen($separator) !== 1) $uncertain = true;
    else foreach (explode($separator, $env["COMPOSE_FILE"]) as $path) {
      if (trim($path) !== "") $selected[] = array(dirname($envFile), trim($path));
    }
  }
  $files = array();
  foreach (array_merge($selected, $overrides) as [$directory, $path]) {
    if (strpos($path, '$') !== false || preg_match('#^[A-Za-z][A-Za-z0-9+.-]*://#', $path)) {
      $uncertain = true;
      continue;
    }
    if (strpos($path, "./") === 0) $path = substr($path, 2);
    if (!appdataCleanupPlusComposeAbsolutePath($path)) $path = $directory . "/" . $path;
    if (!appdataCleanupPlusComposeAbsolutePath($path) || !is_file($path) || !is_readable($path)) {
      $uncertain = true;
      continue;
    }
    $files[] = $path;
  }
  return array("envFile" => $envFile, "env" => $env, "envComplete" => $envComplete, "files" => array_values(array_unique($files)));
}

// Run only inside an isolated network namespace, with a clean environment,
// capped output and a process deadline. The JSON and stderr stay in memory.
function appdataCleanupPlusRunCompose($arguments, $directory, $deadline, $variables=array()) {
  if (strtolower(PHP_OS_FAMILY) !== "linux" || !function_exists("proc_open") || microtime(true) >= $deadline) return null;
  $environment = array(
    "PATH" => getenv("PATH") ?: "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin",
    "LC_ALL" => "C", "DOCKER_HOST" => "unix:///dev/null", "COMPOSE_PROFILES" => "*",
    "COMPOSE_EXPERIMENTAL_GIT_REMOTE" => "false", "COMPOSE_EXPERIMENTAL_OCI_REMOTE" => "false",
    "COMPOSE_DISABLE_ENV_FILE" => "true"
  ) + $variables;
  $seconds = max(0.1, min(8, $deadline - microtime(true)));
  $command = array_merge(array("unshare", "-n", "--", "timeout", "-k", "1s", sprintf("%.2Fs", $seconds)), $arguments);
  $process = @proc_open($command, array(0 => array("file", "/dev/null", "r"), 1 => array("pipe", "w"), 2 => array("pipe", "w")), $pipes, $directory, $environment);
  if (!is_resource($process)) return null;
  $output = array(1 => "", 2 => "");
  foreach ($pipes as $pipe) stream_set_blocking($pipe, false);
  $complete = true;
  while ($pipes) {
    if (microtime(true) >= $deadline) {
      $complete = false;
      break;
    }
    $ready = $pipes;
    $write = $except = null;
    $n = @stream_select($ready, $write, $except, 0, 100000);
    if ($n === false) {
      $complete = false;
      break;
    }
    foreach ($ready as $key => $pipe) {
      $bytes = fread($pipe, 65536);
      if ($bytes === false) {
        $complete = false;
        break 2;
      }
      $output[$key] .= $bytes;
      if (strlen($output[$key]) > ($key === 1 ? 4194304 : 65536)) {
        $complete = false;
        break 2;
      }
      if (feof($pipe)) {
        fclose($pipe);
        unset($pipes[$key]);
      }
    }
  }
  // The timeout wrapper also covers commands that hang after closing stdout.
  // Close the pipes before waiting so an over-limit writer cannot block us.
  foreach ($pipes as $pipe) fclose($pipe);
  $status = proc_close($process);
  return $complete ? array("ok" => $status === 0, "stdout" => $output[1], "stderr" => $output[2]) : null;
}

function appdataCleanupPlusComposeCommand($deadline) {
  static $command = null;
  if ($command !== null) return $command;
  $command = array();
  foreach (array(array("docker", "compose"), array("docker-compose")) as $candidate) {
    $result = appdataCleanupPlusRunCompose(array_merge($candidate, array("version", "--short")), "/", $deadline);
    if (!empty($result["ok"]) && preg_match('/^v?([2-9]|[1-9]\d+)\.\d+\.\d+/D', trim($result["stdout"]))) {
      $command = $candidate;
      break;
    }
  }
  return $command;
}

function appdataCleanupPlusComposeMentionedPaths($node, &$paths) {
  foreach ($node as $key => $value) {
    if (is_array($value)) appdataCleanupPlusComposeMentionedPaths($value, $paths);
    elseif ($key !== "target" && is_string($value)) {
      if (strpos($value, "/mnt/") === 0) $paths[] = $value;
      elseif (preg_match_all('#/mnt/[^\s"\x27:;,=]+#', $value, $matches)) $paths = array_merge($paths, $matches[0]);
    }
  }
}

function appdataCleanupPlusComposeConfigPaths($config) {
  if (!is_array($config["services"] ?? null)) return null;
  $paths = array();
  foreach ($config["services"] as $service) {
    if (!is_array($service)) return null;
    foreach ($service["volumes"] ?? array() as $volume) {
      if (is_array($volume) && ($volume["type"] ?? "") === "bind") $paths[] = $volume["source"] ?? "";
    }
    foreach ($service["env_file"] ?? array() as $file) $paths[] = is_array($file) ? ($file["path"] ?? "") : $file;
    $build = $service["build"] ?? array();
    if (is_array($build)) {
      $paths[] = $build["context"] ?? "";
      $paths = array_merge($paths, array_values((array)($build["additional_contexts"] ?? array())));
    }
  }
  foreach ($config["volumes"] ?? array() as $volume) $paths[] = $volume["driver_opts"]["device"] ?? "";
  foreach (array("secrets", "configs") as $section) {
    foreach ($config[$section] ?? array() as $entry) $paths[] = $entry["file"] ?? "";
  }
  appdataCleanupPlusComposeMentionedPaths($config, $paths);
  return array_values(array_unique(array_filter($paths, function($path) { return is_string($path) && $path !== "" && $path[0] === "/"; })));
}

function appdataCleanupPlusComposeResolvedPaths($fileInfo, $files, $deadline) {
  $command = appdataCleanupPlusComposeCommand($deadline);
  if (!$command) return null;
  $arguments = array_merge($command, array("--project-directory", $fileInfo["baseDir"]));
  foreach ($files as $file) array_push($arguments, "-f", $file);
  if ($fileInfo["envFile"] !== "") array_push($arguments, "--env-file", $fileInfo["envFile"]);
  array_push($arguments, "config", "--format", "json", "--no-env-resolution");
  $result = appdataCleanupPlusRunCompose($arguments, $fileInfo["baseDir"], $deadline);
  if (empty($result["ok"]) && preg_match('/unknown\s+flag:\s+--no-env-resolution/i', $result["stderr"] ?? "")) {
    array_pop($arguments);
    $result = appdataCleanupPlusRunCompose($arguments, $fileInfo["baseDir"], $deadline);
  }
  if (empty($result["ok"])) return false;

  $marker = "";
  if (preg_match('/variable\s+is\s+not\s+set/i', $result["stderr"])) {
    if (!preg_match_all('/\\\\?"([A-Za-z_][A-Za-z0-9_]*)\\\\?" variable is not set/', $result["stderr"], $unset) ||
        count($unset[1]) > 64) return false;
    $marker = "acp-unset-" . bin2hex(random_bytes(8));
    $variables = array_fill_keys($unset[1], $marker);
    if (array_intersect_key($variables, array_fill_keys(array("PATH", "DOCKER_HOST", "LC_ALL", "HOME"), true))) return false;
    foreach (array_keys($variables) as $name) if (strpos($name, "COMPOSE_") === 0 || strpos($name, "DOCKER_") === 0) return false;
    $result = appdataCleanupPlusRunCompose($arguments, $fileInfo["baseDir"], $deadline, $variables);
    if (empty($result["ok"]) || preg_match('/variable\s+is\s+not\s+set/i', $result["stderr"])) return false;
  }
  $config = json_decode($result["stdout"], true, 64);
  $paths = is_array($config) ? appdataCleanupPlusComposeConfigPaths($config) : null;
  if ($paths === null) return false;
  foreach ($paths as $path) {
    if (!appdataCleanupPlusComposeAbsolutePath($path) || ($marker !== "" && strpos($path, $marker) !== false)) return false;
  }
  return $paths;
}

function appdataCleanupPlusComposeProtectProjectPath($path, $roots, &$protected) {
  foreach ($roots as $root) {
    if ($path === "" || !appdataCleanupPlusPathMatchesOrIsDescendantByVariants($root, $path, false)) continue;
    foreach (appdataCleanupPlusPathComparisonVariants($path) as $variant) $protected[$variant] = true;
    return;
  }
}

// Compose's merged JSON omits source YAML files. Keep local files referenced
// by include/extends protected too, with bounded traversal of nested files.
function appdataCleanupPlusComposeProtectLocalInputs($files, $env, $roots, &$protected) {
  $seen = array();
  $examined = array();
  while ($files) {
    $file = array_key_first($files);
    $text = $files[$file];
    unset($files[$file]);
    $seen[$file] = true;
    if (count($seen) > 64) return false;
    $text = appdataCleanupPlusExpandComposeEnv($text, $env);
    preg_match_all('~"([^"\r\n]+)"|\x27([^\x27\r\n]+)\x27|([^\s"\x27\[\]{},:=#]+)~', $text, $tokens, PREG_SET_ORDER);
    preg_match_all('/^[ \t]*(?:-[ \t]+)?(?:[\w-]+:[ \t]+)?([^\s"\x27#][^\r\n]*?)[ \t]*(?:[ \t]+#[^\r\n]*)?$/m', $text, $plain);
    $values = array_map(function($token) { return implode("", array_slice($token, 1)); }, $tokens);
    foreach (array_unique(array_merge($values, $plain[1])) as $value) {
      if ($value === "" || strlen($value) > 4096) continue;
      $path = $value[0] === "/" ? $value : dirname($file) . "/" . $value;
      $real = @realpath($path);
      if ($real === false || !is_file($real) || isset($examined[$real]) || isset($seen[$real]) || isset($files[$real])) continue;
      $examined[$real] = true;
      if (count($examined) > 128) return false;
      appdataCleanupPlusComposeProtectProjectPath($real, $roots, $protected);
      $nested = @file_get_contents($real, false, null, 0, 1048577);
      if (!is_string($nested)) return false;
      if (!preg_match('/^\s*(?:services|include|volumes|configs|secrets|networks)\s*:/m', $nested)) continue;
      if (strlen($nested) > 1048576 || count($seen) + count($files) >= 64) return false;
      $files[$real] = $nested;
    }
  }
  return true;
}
