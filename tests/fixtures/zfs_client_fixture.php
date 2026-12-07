<?php

$args = array_slice($_SERVER["argv"], 1);
$shareRoot = rtrim(str_replace("\\", "/", (string)getenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_SHARE_ROOT")), "/");
$datasetRoot = rtrim(str_replace("\\", "/", (string)getenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_DATASET_ROOT")), "/");
$datasets = array(
  "templated-orphan" => "standard",
  "Sonarr" => "recursive",
  "Busy" => "busy"
);

function zfsFixtureDatasetName($datasetRoot, $childName) {
  $rootSegments = array_values(array_filter(explode("/", trim((string)$datasetRoot, "/")), "strlen"));
  if ( ! empty($rootSegments) && $rootSegments[0] === "mnt" ) {
    array_shift($rootSegments);
  }
  return implode("/", array_merge($rootSegments, array($childName)));
}

function zfsFixtureDeletePath($root, $childName) {
  return rtrim((string)$root, "/") . "/" . $childName;
}

function zfsFixtureRemoveTree($path) {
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

if ( empty($args) ) {
  fwrite(STDERR, "missing zfs fixture command\n");
  exit(1);
}

if ( $args[0] === "list" ) {
  if (in_array("name,type,mountpoint,guid,mounted", $args, true)) {
    $inventoryFile = getenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_INVENTORY_FILE");
    if ($inventoryFile) {
      $inventory = json_decode(file_get_contents($inventoryFile), true);
      if (!is_array($inventory)) exit(1);
      foreach ($inventory as $line) {
        $parts = explode("\t", $line);
        if (count($parts) === 3) $line .= "\t" . sprintf("%u", crc32($parts[0])) . "\t" . (substr($parts[2], 0, 1) === "/" ? "yes" : "no");
        echo $line . PHP_EOL;
      }
      exit(0);
    }
    $name = $args[count($args) - 1];
    $mount = zfsFixtureDeletePath($datasetRoot, basename($name));
    echo $name . "\tfilesystem\t" . $mount . "\t" . sprintf("%u", crc32($name)) . "\tyes\n";
    if (basename($name) === "Sonarr") {
      foreach (array($name . "@keep", $name . "/library@keep") as $snapshot) {
        echo $snapshot . "\tsnapshot\t-\t" . sprintf("%u", crc32($snapshot)) . "\t-\n";
      }
      echo $name . "/library\tfilesystem\t" . $mount . "/library\t" . sprintf("%u", crc32($name . "/library")) . "\tyes\n";
    }
    exit(0);
  }

  foreach ( $datasets as $childName => $mode ) {
    echo zfsFixtureDatasetName($datasetRoot, $childName) . "\tyes\t" . zfsFixtureDeletePath($datasetRoot, $childName) . PHP_EOL;
  }
  $inventoryFile = getenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_INVENTORY_FILE");
  if ($inventoryFile) {
    foreach ((array)json_decode(file_get_contents($inventoryFile), true) as $line) {
      $parts = explode("\t", $line);
      if (count($parts) === 3 && $parts[1] === "filesystem" && substr($parts[2], 0, 1) === "/" &&
          strpos($parts[0], zfsFixtureDatasetName($datasetRoot, "Sonarr") . "/") === 0) {
        echo $parts[0] . "\tyes\t" . $parts[2] . PHP_EOL;
      }
    }
  } else {
    echo zfsFixtureDatasetName($datasetRoot, "Sonarr/library") . "\tyes\t" . zfsFixtureDeletePath($datasetRoot, "Sonarr/library") . PHP_EOL;
  }
  exit(0);
}

if ( $args[0] !== "destroy" ) {
  fwrite(STDERR, "unsupported zfs fixture command\n");
  exit(1);
}

$recursive = in_array("-r", $args, true) || in_array("-nrvp", $args, true);
$preview = in_array("-nvp", $args, true) || in_array("-nrvp", $args, true);
$datasetName = trim((string)$args[count($args) - 1]);
$childName = basename($datasetName);
$mode = isset($datasets[$childName]) ? $datasets[$childName] : "";

if ( $mode === "" ) {
  fwrite(STDERR, "unknown dataset\n");
  exit(1);
}

if ( $preview ) {
  if ( $mode === "busy" ) {
    fwrite(STDERR, "cannot destroy '" . $datasetName . "': dataset is busy\n");
    exit(1);
  }

  if ( $mode === "recursive" && ! $recursive ) {
    fwrite(STDERR, "cannot destroy '" . $datasetName . "': filesystem has children or snapshots\n");
    exit(1);
  }

  exit(0);
}

if ( $mode === "recursive" && ! $recursive ) {
  fwrite(STDERR, "cannot destroy '" . $datasetName . "': filesystem has children or snapshots\n");
  exit(1);
}

if (getenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_DESTROY_LOG")) file_put_contents(getenv("APPDATA_CLEANUP_PLUS_TEST_ZFS_DESTROY_LOG"), $datasetName . PHP_EOL, FILE_APPEND);

if ( $mode === "busy" ) {
  fwrite(STDERR, "cannot destroy '" . $datasetName . "': dataset is busy\n");
  exit(1);
}

zfsFixtureRemoveTree(zfsFixtureDeletePath($shareRoot, $childName));
zfsFixtureRemoveTree(zfsFixtureDeletePath($datasetRoot, $childName));
exit(0);
