<?php

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/acp-compose-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$projects = $root . '/moved [stacks]';
$project = $projects . '/stopped';
$source = $root . '/appdata';
mkdir($project, 0700, true);
mkdir($source, 0700);
mkdir($root . '/shares', 0700);
$config = $root . '/compose.manager.cfg';
putenv('APPDATA_CLEANUP_PLUS_COMPOSE_PROJECTS_DIR');
putenv('APPDATA_CLEANUP_PLUS_COMPOSE_CONFIG_PATH=' . $config);
putenv('APPDATA_CLEANUP_PLUS_DOCKER_CONFIG_PATH=' . $root . '/docker.cfg');
putenv('APPDATA_CLEANUP_PLUS_SHARE_CONFIG_DIR=' . $root . '/shares');
putenv('APPDATA_CLEANUP_PLUS_DOCKER_RUNTIME_PATH=' . $root);
$include = dirname(__DIR__) . '/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/';
foreach (array('helpers.php', 'dashboard.php') as $file) require_once $include . $file;
function composeCheck($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
}
class DockerClient {
  public function getDockerJSON($path, $method, &$success, $callback, $unchunk) {
    composeCheck($path === '/containers/json?all=1' && $method === 'GET', 'The synthetic Docker inventory is read-only.');
    $success = true;
    $callback('[]');
    return array();
  }
}
try {
  file_put_contents($root . '/docker.cfg', "DOCKER_APP_CONFIG_PATH=\"/mnt/user/example/nested/appdata\"\n");
  file_put_contents($root . '/shares/example.cfg', "shareName=example\n");
  composeCheck(getAppdataShareName() === 'example' && getAppdataShareUserPath() === '/mnt/user/example/nested/appdata' &&
    getAppdataShareCachePath() === '/mnt/cache/example/nested/appdata', 'The configured root must preserve the nested path and top-level share identity.');
  file_put_contents($root . '/docker.cfg', "DOCKER_APP_CONFIG_PATH=\"/mnt/cache/example/../outside\"\n");
  composeCheck(getAppdataShareUserPath() === '', 'An unsafe Docker setting must not create an automatic source.');

  file_put_contents($config, "PROJECTS_FOLDER=\"$projects\"\n");
  file_put_contents($project . '/envpath', 'stack.env');
  file_put_contents($project . '/stack.env', "BIND=$source/config\n");
  file_put_contents($project . '/extra_compose_files', "overlay.yml\n");
  file_put_contents($project . '/docker-compose.yml', "services:\n  app:\n    image: alpine\n    volumes:\n      - \${BIND}:/config\n");
  file_put_contents($project . '/overlay.yml', "services:\n  app:\n    volumes:\n      - $source/overlay:/extra\n");
  $settings = array('manualAppdataSources' => array($source));
  $paths = appdataCleanupPlusComposeReferencedPaths($settings, $meta);
  composeCheck(!$meta['uncertain'] && $meta['projectCount'] === 1 && in_array($source . '/config', $paths, true) &&
    in_array($source . '/overlay', $paths, true), 'Scan the moved stack and both its external inputs: ' . json_encode($meta));
  composeCheck(removeComposeReferencedCandidates(array('owned' => array('HostDir' => $source . '/overlay')), $paths, $settings) === array(),
    'Ownership must filter the appdata supplied by the overlay.');
  composeCheck(appdataCleanupPlusCurrentOwnershipLockReason($source . '/overlay', $settings) !== '',
    'The action-time ownership check must reject the same moved stack folder.');

  rename($project . '/stack.env', $project . '/offline.env');
  appdataCleanupPlusComposeReferencedPaths($settings, $meta);
  composeCheck($meta['uncertain'] && $meta['unverifiedProjects'] === array('stopped'), 'A missing explicit env file must identify the affected stack.');
  rename($project . '/offline.env', $project . '/stack.env');
  file_put_contents($config, 'PROJECTS_FOLDER="' . $root . '/offline"');
  appdataCleanupPlusComposeReferencedPaths($settings, $meta);
  composeCheck($meta['uncertain'] && $meta['projectCount'] === 0, 'A missing configured projects directory cannot mean verified empty.');
  file_put_contents($config, "PROJECTS_FOLDER=\"$projects\"\n");

  if (!appdataCleanupPlusComposeCommand(microtime(true) + 4)) {
    composeCheck(!in_array('--require-compose', $argv, true), 'A real Compose CLI with network isolation is required for this run.');
    echo "compose_manager: OK (settings, explicit inputs, moved or missing projects; real Compose unavailable)\n";
  } else {
    mkdir($source . '/include', 0700);
    file_put_contents($source . '/include/stack.yml', "services:\n  included:\n    image: alpine\n    volumes:\n      - $source/included:/data\n");
    file_put_contents($project . '/docker-compose.yml', "include:\n  - $source/include/stack.yml\n" .
      "x-mounts: &app-mounts\n  volumes:\n    - $source/anchored:/data\n" .
      "services:\n  app:\n    image: alpine\n    environment:\n      TZ: \${TZ}\n    volumes:\n      - \${BIND}:/config\n" .
      "  profile:\n    image: alpine\n    <<: *app-mounts\n    profiles: [optional]\n" .
      "  named:\n    image: alpine\n    volumes: [data:/data]\n" .
      "volumes:\n  data:\n    driver: local\n    driver_opts:\n      type: none\n      o: bind\n      device: $source/device\n");
    $paths = appdataCleanupPlusComposeReferencedPaths($settings, $meta);
    composeCheck(!$meta['uncertain'], 'Verified Compose configuration must resolve aliases, includes and profiles: ' . json_encode($meta));
    foreach (array('included', 'anchored', 'device') as $folder) {
      composeCheck(in_array($source . '/' . $folder, $paths, true), 'Compose must protect ' . $folder . '.');
    }
    composeCheck(in_array($source . '/include/stack.yml', $paths, true), 'The included configuration file itself must be protected.');
    file_put_contents($project . '/docker-compose.yml', "services:\n  app:\n    image: alpine\n    volumes:\n      - $source/\${MISSING_INPUT}:/config\n");
    appdataCleanupPlusComposeReferencedPaths($settings, $meta);
    composeCheck($meta['uncertain'], 'An unset variable in a host path must block cleanup.');
    echo "compose_manager: OK (settings, real Compose, anchors, profiles, include, device, unset variable refusal)\n";
  }
} finally {
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
    if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
    else unlink($file->getPathname());
  }
  rmdir($root);
}
