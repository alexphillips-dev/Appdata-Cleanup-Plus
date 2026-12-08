<?php

function parallelCheck($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
}

function parallelEvent($root, $event) {
  file_put_contents($root . '/events', $event . "\n", FILE_APPEND | LOCK_EX);
}

function parallelWait($signal) {
  $deadline = microtime(true) + 4;
  do {
    clearstatcache(true, $signal);
    if (is_file($signal)) return;
    usleep(5000);
  } while (microtime(true) < $deadline);
  throw new RuntimeException('Synthetic Compose barrier timed out.');
}

if (($argv[1] ?? '') === '--worker') {
  $root = $argv[2];
  $args = array_slice($argv, 3);
  if ($args[0] === 'compose') array_shift($args);
  if ($args[0] === 'version') { echo "5.7.0\n"; exit(0); }
  if ($args[0] === 'overflow') {
    fwrite(STDERR, str_repeat('x', 70000));
    exit(0);
  }
  if ($args[0] === 'linger') {
    parallelEvent($root, 'linger:' . getmypid());
    fclose(STDOUT);
    fclose(STDERR);
    sleep(5);
    exit(0);
  }
  parallelCheck($args[0] === '--project-directory' && in_array('config', $args, true), 'Run only the fixture Compose config command.');
  $name = basename($args[1]);
  parallelEvent($root, "start:$name");
  try {
    if (in_array($name, array('a-hold', 'b-retry', 'c-fast', 'd-fast'), true)) {
      touch($root . '/started-' . $name);
      if (count(glob($root . '/started-*')) >= 4) touch($root . '/four-started');
      parallelWait($root . '/four-started');
    }
    if ($name === 'a-hold') parallelWait($root . '/refilled');
    if ($name === 'e-release') touch($root . '/refilled');
    if ($name === 'b-retry' && in_array('--no-env-resolution', $args, true)) {
      fwrite(STDERR, "unknown flag: --no-env-resolution\n");
      $exit = 1;
    } elseif ($name === 'z-broken') {
      fwrite(STDERR, "synthetic config failure\n");
      $exit = 1;
    } else {
      if ($name === 'b-retry' && !getenv('ACP_PARALLEL_UNSET')) {
        fwrite(STDERR, 'The "ACP_PARALLEL_UNSET" variable is not set' . "\n");
      }
      echo json_encode(array('services' => array('demo' => array('volumes' => array(
        array('type' => 'bind', 'source' => $root . '/source/' . $name, 'target' => '/config')
      )))));
    }
  } finally {
    parallelEvent($root, "finish:$name");
  }
  exit($exit ?? 0);
}

if (PHP_OS_FAMILY !== 'Linux') {
  echo "compose_parallel: SKIP (Linux process isolation required)\n";
  exit(0);
}

$root = sys_get_temp_dir() . '/acp-compose-parallel-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
  foreach (array('bin', 'source', 'projects', 'templates', 'shares', 'state', 'sessions') as $dir) mkdir($root . '/' . $dir, 0700);
  $php = array(PHP_BINARY, __FILE__, '--worker', $root);
  $wrapper = "#!/bin/sh\nexec " . implode(' ', array_map('escapeshellarg', $php)) . ' "$@"' . "\n";
  file_put_contents($root . '/bin/docker', $wrapper);
  chmod($root . '/bin/docker', 0700);
  file_put_contents($root . '/bin/zfs', "#!/bin/sh\nprintf 'no datasets available\\n'\n");
  chmod($root . '/bin/zfs', 0700);
  putenv('PATH=' . $root . '/bin:' . getenv('PATH'));
  foreach (array('COMPOSE_PROJECTS_DIR'=>'projects', 'DOCKER_RUNTIME_PATH'=>'source', 'DOCKER_TEMPLATE_DIR'=>'templates',
      'DOCKER_CONFIG_PATH'=>'docker.cfg', 'VM_CONFIG_PATH'=>'vm.cfg', 'SHARE_CONFIG_DIR'=>'shares', 'STATE_ROOT'=>'state',
      'ZFS_CLIENT_PATH'=>'bin/zfs') as $key => $value) putenv('APPDATA_CLEANUP_PLUS_' . $key . '=' . $root . '/' . $value);

  $include = dirname(__DIR__) . '/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/';
  foreach (array('helpers', 'dashboard', 'quarantine', 'api') as $file) require_once $include . $file . '.php';
  parallelCheck(appdataCleanupPlusComposeCommand(microtime(true) + 4) !== array(), 'Run this fixture in a Linux environment with permission to isolate networking.');
  class DockerClient {
    public function getDockerJSON($path, $method, &$success, $callback, $unchunk) {
      parallelCheck($method === 'GET', 'The fixture inventory is read-only.');
      $success = true;
      $callback('[]');
      return array();
    }
  }
  $names = array('a-hold', 'b-retry', 'c-fast', 'd-fast', 'e-release', 'f-fast');
  foreach ($names as $name) {
    mkdir($root . '/projects/' . $name, 0700);
    mkdir($root . '/source/' . $name, 0700);
    file_put_contents($root . '/projects/' . $name . '/compose.yml', "services:\n  demo:\n    image: alpine\n");
  }
  mkdir($root . '/source/unowned', 0700);
  file_put_contents($root . '/source/unowned/fixture.txt', 'fixture');
  $settings = array('manualAppdataSources' => array($root . '/source'));
  $paths = appdataCleanupPlusComposeReferencedPaths($settings, $meta);
  parallelCheck(!$meta['uncertain'] && $meta['projectCount'] === count($names), 'Every project should be verified.');
  foreach ($names as $name) parallelCheck(in_array($root . '/source/' . $name, $paths, true), 'Missing ownership for ' . $name);
  $events = file($root . '/events', FILE_IGNORE_NEW_LINES);
  $running = $peak = 0;
  foreach ($events as $event) {
    $running += strpos($event, 'start:') === 0 ? 1 : -1;
    $peak = max($peak, $running);
  }
  parallelCheck($peak === 4 && $running === 0, 'Compose must use at most four concurrent slots and reap them all.');
  parallelCheck(array_search('start:e-release', $events, true) < array_search('finish:a-hold', $events, true), 'Refill a slot before the slow first project finishes.');
  parallelCheck(count(array_keys($events, 'start:b-retry', true)) === 3, 'Legacy flag and unset-variable retries still complete in the same slot.');

  mkdir($root . '/projects/z-broken', 0700);
  file_put_contents($root . '/projects/z-broken/compose.yml', "services:\n  demo:\n    image: alpine\n");
  session_save_path($root . '/sessions');
  session_id('compose-parallel-fixture');
  session_start();
  session_write_close();
  parallelCheck(setAppdataCleanupPlusSafetySettings($settings), 'Persist synthetic source settings.');
  $dashboard = buildDashboardPayload()['payload'];
  parallelCheck($dashboard['scanVerification'] === 'incomplete' && $dashboard['composeUnverifiedProjects'] === array('z-broken'), 'A failed slot must identify the project and lock the dashboard.');
  parallelCheck(count($dashboard['rows']) === 1 && !$dashboard['rows'][0]['canDelete'] && !empty($dashboard['rows'][0]['scanVerificationLocked']),
    'Keep the unowned row locked and filter verified Compose-owned rows.');
  parallelCheck(appdataCleanupPlusCurrentOwnershipLockReason($root . '/source/unowned', $settings) !== '', 'Action-time checks must also block on incomplete verification.');

  $request = function($mode) use ($php, $root) {
    return yield array(array_merge($php, array($mode)), $root, array());
  };
  $results = iterator_to_array(appdataCleanupPlusRunComposeJobs(array($request('overflow')), microtime(true) + 3));
  parallelCheck($results === array(null), 'Oversized subprocess output must never be accepted.');
  $started = microtime(true);
  $jobs = array();
  for ($i = 0; $i < 6; $i++) $jobs[] = $request('linger');
  $results = iterator_to_array(appdataCleanupPlusRunComposeJobs($jobs, $started + 0.8));
  ksort($results);
  parallelCheck($results === array_fill(0, 6, null) && microtime(true) - $started < 3, 'Deadline must refuse queued and running jobs, including jobs that closed both pipes.');
  $pids = array_filter(file($root . '/events', FILE_IGNORE_NEW_LINES), function($event) { return strpos($event, 'linger:') === 0; });
  parallelCheck(count($pids) === 4, 'The two jobs still in the queue must never start.');
  foreach ($pids as $event) parallelCheck(!posix_kill((int)substr($event, 7), 0), 'Expired subprocess still running.');
  $late = appdataCleanupPlusComposeResolvedPaths(array('baseDir' => $root, 'envFile' => ''), array(), microtime(true) - 1);
  parallelCheck(!$late->valid() && $late->getReturn() === false, 'An expired project must not be treated as a supported parser fallback.');
  echo "compose_parallel: OK (four workers, slot refill, retries, locked partial results, output caps, deadline and process cleanup)\n";
} finally {
  $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($files as $file) {
    if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
    else unlink($file->getPathname());
  }
  rmdir($root);
}
