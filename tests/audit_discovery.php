<?php
// Every write stays in a unique system-temp directory. The fake ZFS CLI records
// arguments only: it never calls ZFS or removes candidate data.
if (($argv[1] ?? '') === '--zfs-fixture') {
  $fixture = $argv[2] ?? '';
  $real = realpath($fixture);
  if (!$real || dirname($real) !== realpath(sys_get_temp_dir()) || strpos(basename($real), 'acp-discovery-') !== 0) exit(2);
  $args = array_slice($argv, 3);
  $state = json_decode(file_get_contents($real . '/zfs.json'), true);
  if ($args === array('list', '-H', '-o', 'name,mounted,mountpoint', '-t', 'filesystem')) {
    if (!empty($state['fail'])) exit(1);
    if (!empty($state['malformed'])) echo "incomplete inventory\n";
    foreach ($state['map'] as $mount => $name) echo $name . "\tyes\t" . $mount . "\n";
    foreach ($state['unmounted'] ?? array() as $mount => $name) echo $name . "\tno\t" . $mount . "\n";
    exit(0);
  }
  if (($args[0] ?? '') === 'list' && in_array('name,type,mountpoint,guid,mounted', $args, true)) {
    if (!empty($state['failScope'])) exit(1);
    $target = end($args);
    foreach ($state['map'] as $mount => $name) {
      if ($name !== $target && strpos($name, $target . '/') !== 0) continue;
      $guid = $state['guids'][$name] ?? sprintf('%u', crc32($name));
      echo "$name\tfilesystem\t$mount\t$guid\tyes\n";
    }
    foreach ($state['snapshots'] ?? array() as $name => $guid) {
      if (strpos($name, $target . '@') !== 0 && strpos($name, $target . '/') !== 0) continue;
      echo "$name\tsnapshot\t-\t$guid\t-\n";
    }
    exit(0);
  }
  if (($args[0] ?? '') !== 'destroy') exit(2);
  if (in_array('-nvp', $args, true)) {
    if (!empty($state['recursive'])) { echo "filesystem has children or snapshots\n"; exit(1); }
    exit(0);
  }
  if (in_array('-nrvp', $args, true)) exit(0);
  if (count($args) !== 2 && $args[1] !== '-r') exit(2);
  file_put_contents($real . '/destroy.log', end($args) . "\n", FILE_APPEND);
  if (!empty($state['afterFirst'])) {
    $state['map'] = $state['afterFirst'];
    unset($state['afterFirst']);
    file_put_contents($real . '/zfs.json', json_encode($state));
  }
  exit(0);
}

if (DIRECTORY_SEPARATOR !== '/') {
  echo "audit_discovery: SKIP (requires POSIX paths; run in an isolated Linux environment)\n";
  exit(0);
}

function discoveryCheck($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
}
function discoveryRemoveFixture($root) {
  $real = realpath($root);
  discoveryCheck($real && dirname($real) === realpath(sys_get_temp_dir()) && strpos(basename($real), 'acp-discovery-') === 0, 'Cleanup must remain inside this temporary fixture.');
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
    if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
    else unlink($entry->getPathname());
  }
  rmdir($real);
}
class DockerClient {
  public static $records = array();
  public function getDockerJSON($path, $method='GET', &$success=null, $callback=null, $unchunk=false) {
    discoveryCheck($method === 'GET', 'Only read-only Docker fixture requests are allowed.');
    $success = true;
    $body = json_encode(self::$records);
    if ($callback) $callback($body);
    return self::$records;
  }
}

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/acp-discovery-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
foreach (array('state', 'shares', 'templates', 'projects/demo', 'source/db', 'source/warm', 'poolA/db', 'poolB/db', 'elsewhere/db', 'backing/vm', 'backing/docker', 'backing/ordinary') as $part) mkdir($root . '/' . $part, 0700, true);
file_put_contents($root . '/source/db/keep.txt', 'untouched');
file_put_contents($root . '/docker.cfg', "DOCKER_APP_CONFIG_PATH=\"/mnt/user/appdata\"\nDOCKER_IMAGE_FILE=\"" . $root . "/backing/docker/docker.img\"\n");
file_put_contents($root . '/vm.cfg', 'DOMAINDIR="' . $root . "/backing/vm\"\n");
file_put_contents($root . '/shares/appdata.cfg', "shareName=\"appdata\"\n");
foreach (array('STATE_ROOT'=>'state', 'RUNTIME_ROOT'=>'runtime', 'DOCKER_RUNTIME_PATH'=>'source', 'DOCKER_CONFIG_PATH'=>'docker.cfg', 'VM_CONFIG_PATH'=>'vm.cfg', 'SHARE_CONFIG_DIR'=>'shares', 'DOCKER_TEMPLATE_DIR'=>'templates', 'COMPOSE_PROJECTS_DIR'=>'projects') as $key=>$value) putenv('APPDATA_CLEANUP_PLUS_' . $key . '=' . $root . '/' . $value);
putenv('APPDATA_CLEANUP_PLUS_ZFS_CLIENT_COMMAND=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --zfs-fixture ' . escapeshellarg($root));
$include = dirname(__DIR__) . '/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/';
foreach (array('helpers.php', 'pathUtils.php', 'dashboard.php', 'quarantine.php', 'api.php') as $file) require_once $include . $file;
require_once __DIR__ . '/fixtures/mountinfo.php';
$GLOBALS['APPDATA_CLEANUP_PLUS_TEST_MOUNT_POINTS'] = array();
try {
  $settings = getDefaultAppdataCleanupPlusSafetySettings();
  $settings['manualAppdataSources'] = array($root . '/source', $root . '/poolA', $root . '/poolB');
  $settings['enablePermanentDelete'] = true;
  $writeMap = function($map, $extra=array()) use ($root) {
    file_put_contents($root . '/zfs.json', json_encode(array_merge(array('map'=>$map), $extra)));
    $GLOBALS['APPDATA_CLEANUP_PLUS_TEST_MOUNTINFO'] = acpFixtureMountInfo($extra['live'] ?? $map);
  };
  // Virtual /mnt spellings exercise Unraid's share-collapsing comparison
  // without ever creating or changing a real /mnt directory.
  $physicalA = '/mnt/audit-pool-a/appdata/db';
  $physicalB = '/mnt/audit-pool-b/appdata/db';
  $writeMap(array(), array('unmounted'=>array($physicalA=>'audit-pool-a/replica')));
  discoveryCheck(appdataCleanupPlusResolveStorageForPath($physicalA, $settings, true)['kind'] === 'filesystem', 'An unmounted replica is never the owner of its configured mountpoint.');
  $writeMap(array($physicalA=>'audit-pool-a/db'), array('live'=>array($physicalB=>'audit-pool-a/db')));
  foreach (array($physicalA, $physicalB, '/mnt/user/appdata/db') as $path) {
    discoveryCheck(appdataCleanupPlusResolveStorageForPath($path, $settings, true)['kind'] === 'zfs_unavailable', 'An inconsistent property and live mount must block the physical paths and their share view.');
  }
  $writeMap(array($physicalB=>'poolB/db'));
  discoveryCheck(appdataCleanupPlusResolveStorageForPath($physicalA, $settings, true)['kind'] === 'filesystem', 'AUD-01: share-relative equality cannot identify a different physical pool.');
  discoveryCheck(!appdataCleanupPlusDestroyZfsDataset('poolB/db', false, $settings, $physicalA, $physicalB)['ok'] && !file_exists($root . '/destroy.log'), 'Wrong physical identity must never reach destructive dispatch.');
  $writeMap(array($physicalA=>'poolA/db', $physicalB=>'poolB/db'));
  discoveryCheck(appdataCleanupPlusResolveStorageForPath($physicalA, $settings, true)['datasetName'] === 'poolA/db' && appdataCleanupPlusResolveStorageForPath($physicalB, $settings, true)['datasetName'] === 'poolB/db', 'Two physical pools retain distinct dataset identities.');
  $writeMap(array($root . '/poolB/db'=>'poolB/db'));
  discoveryCheck(appdataCleanupPlusResolveStorageForPath($root . '/poolA/db', $settings, true)['kind'] === 'filesystem', 'AUD-01: a different physical pool must not supply dataset identity.');
  discoveryCheck(appdataCleanupPlusResolveStorageForPath($root . '/poolB/db', $settings, true)['datasetName'] === 'poolB/db', 'Exact physical identity remains supported.');
  $mapped = $settings;
  $mapped['zfsPathMappings'] = array(array('shareRoot'=>$root . '/source', 'datasetRoot'=>$root . '/poolB'));
  discoveryCheck(appdataCleanupPlusResolveStorageForPath($root . '/source/db', $mapped, true)['datasetName'] === 'poolB/db', 'An explicit disjoint mapping preserves dataset resolution.');
  $writeMap(array('/mnt/audit-pool/appdata/db'=>'audit-pool/appdata/db'));
  $unknown = appdataCleanupPlusResolveStorageForPath('/mnt/user/appdata/db', $settings, true);
  discoveryCheck($unknown['kind'] === 'zfs_unavailable' && $unknown['lockReason'] !== '', 'An unresolved FUSE alias must be locked, never actionable filesystem fallback.');
  $missingMappingReason = 'ZFS backing could not be verified. Review or add a path mapping in Tools > ZFS path mappings, then rescan.';
  foreach (array('/mnt/user/appdata/db', '/mnt/user0/appdata/db') as $unmappedPath) {
    $unmapped = appdataCleanupPlusResolveStorageForPath($unmappedPath, $settings, true);
    discoveryCheck($unmapped['lockReason'] === $missingMappingReason && $unmapped['resolutionDetail'] === $missingMappingReason, 'Fresh unresolved share paths explain the mapping requirement in both row and Details fields.');
    discoveryCheck(appdataCleanupPlusResolveStorageForPath($unmappedPath, $settings)['lockReason'] === $missingMappingReason, 'Cached resolution retains actionable mapping guidance.');
  }
  $shareMapped = $settings;
  $shareMapped['zfsPathMappings'] = array(array('shareRoot'=>'/mnt/user/appdata', 'datasetRoot'=>'/mnt/audit-pool/appdata'));
  $resolvedShare = appdataCleanupPlusResolveStorageForPath('/mnt/user/appdata/db', $shareMapped, true);
  discoveryCheck($resolvedShare['kind'] === 'zfs' && $resolvedShare['datasetName'] === 'audit-pool/appdata/db' && $resolvedShare['lockReason'] === '', 'Saving the matching mapping resolves the same previously blocked share path.');
  $writeMap(array('/mnt/audit-pool/appdata/db/child'=>'audit-pool/appdata/db/child'));
  discoveryCheck(appdataCleanupPlusResolveStorageForPath('/mnt/user/appdata/db', $settings, true)['lockReason'] === $missingMappingReason, 'A FUSE parent cannot bypass an unresolved possible child dataset and receives mapping guidance.');
  discoveryCheck(appdataCleanupPlusResolveStorageForPath('/mnt/user/appdata/db/child/ordinary', $settings, true)['kind'] === 'filesystem', 'Ordinary child folders inside a dataset do not gain dataset identity.');
  $ambiguous = $mapped;
  $ambiguous['zfsPathMappings'][] = array('shareRoot'=>$root . '/source', 'datasetRoot'=>$root . '/poolA');
  $writeMap(array($root . '/poolA/db'=>'poolA/db', $root . '/poolB/db'=>'poolB/db'));
  discoveryCheck(appdataCleanupPlusResolveStorageForPath($root . '/source/db', $ambiguous, true)['lockReason'] !== '', 'Conflicting explicit identities must fail closed.');

  // AUD-02: real batch dispatcher, mutation of fake inventory after row one.
  $map = array($root . '/source/warm'=>'pool/warm', $root . '/source/db'=>'pool/db');
  $writeMap($map, array('afterFirst'=>array($root . '/source/warm'=>'pool/warm', $root . '/elsewhere/db'=>'pool/db', $root . '/source/db'=>'replacement/db')));
  appdataCleanupPlusGetZfsDatasetMountMap(true);
  $batch = array(
    array('id'=>'warm', 'path'=>$root . '/source/warm', 'realPath'=>realpath($root . '/source/warm'), 'datasetName'=>'pool/warm'),
    array('id'=>'db', 'path'=>$root . '/source/db', 'realPath'=>realpath($root . '/source/db'), 'datasetName'=>'pool/db')
  );
  $review = executeCandidateOperation($batch, $settings, 'preview_delete');
  $result = executeCandidateOperation($batch, $settings, 'delete', array('zfsReviewScopes'=>$review['zfsReviewScopes']));
  discoveryCheck(($result['results'][0]['status'] ?? '') === 'deleted', 'Unchanged first batch identity must dispatch: ' . json_encode($result));
  discoveryCheck(($result['results'][1]['status'] ?? '') !== 'deleted', 'AUD-02: stale second identity must not dispatch.');
  discoveryCheck(strpos($result['results'][1]['message'] ?? '', 'ZFS dataset mapping changed since the last scan.') !== false, 'Actual stale deletion targets retain the distinct rescan warning: ' . json_encode($result['results'][1]));
  discoveryCheck(trim(file_get_contents($root . '/destroy.log')) === 'pool/warm', 'Only the freshly authorized dataset may reach the fake CLI.');
  $writeMap($map);
  $dbScope = $review['zfsReviewScopes']['db'];
  discoveryCheck(appdataCleanupPlusDestroyZfsDataset('pool/db', false, $settings, $root . '/source/db', $root . '/source/db', $dbScope)['ok'], 'An unchanged fresh identity must still dispatch.');
  $before = file_get_contents($root . '/destroy.log');
  $writeMap($map, array('live'=>array($root . '/source/warm'=>'pool/warm', $root . '/elsewhere/db'=>'pool/db')));
  discoveryCheck(!appdataCleanupPlusDestroyZfsDataset('pool/db', false, $settings, $root . '/source/db', $root . '/source/db', $dbScope)['ok'] && file_get_contents($root . '/destroy.log') === $before, 'A changed live kernel mount after preview must prevent dispatch even with an unchanged property.');
  $writeMap($map);
  DockerClient::$records = array(array('Id'=>'new-owner', 'Names'=>array('/new-owner'), 'Mounts'=>array(array('Type'=>'bind', 'Source'=>$root . '/source/db', 'Destination'=>'/config'))));
  discoveryCheck(!appdataCleanupPlusDestroyZfsDataset('pool/db', false, $settings, $root . '/source/db', $root . '/source/db', $dbScope)['ok'] && file_get_contents($root . '/destroy.log') === $before, 'A new specific owner blocks the final boundary even with unchanged dataset identity.');
  DockerClient::$records = array();
  discoveryCheck(!appdataCleanupPlusDestroyZfsDataset('pool/db', false, $settings)['ok'], 'A name alone never authorizes destruction.');
  $writeMap($map, array('fail'=>true));
  discoveryCheck(!appdataCleanupPlusDestroyZfsDataset('pool/db', false, $settings, $root . '/source/db', $root . '/source/db', $dbScope)['ok'], 'Failed final inventory must block.');
  foreach (array('fail', 'malformed') as $failure) {
    $writeMap($map, array($failure=>true));
    foreach (array('/mnt/user/appdata/db', '/mnt/user0/appdata/db') as $sharePath) {
      $unknown = appdataCleanupPlusResolveStorageForPath($sharePath, $settings, true);
      discoveryCheck($unknown['kind'] === 'zfs_unavailable' && $unknown['lockReason'] !== '', 'Failed or malformed ZFS inventory must lock unmapped user-share paths.');
    }
    discoveryCheck(appdataCleanupPlusResolveStorageForPath($root . '/source/db', $settings, true)['kind'] === 'filesystem', 'An ordinary physical path retains filesystem classification.');
  }

  mkdir($root . '/source/db/new-child');
  $recursiveMap = $map + array($root . '/source/db/new-child'=>'pool/db/new-child');
  $snapshots = array();
  for ($i = 1; $i <= 5; $i++) $snapshots['pool/db@save-' . $i] = (string)$i;
  $writeMap($recursiveMap, array('recursive'=>true, 'snapshots'=>$snapshots));
  appdataCleanupPlusResolveStorageForPath($root . '/source/db', $settings, true);
  $recursiveReview = executeCandidateOperation(array($batch[1]), $settings, 'preview_delete');
  discoveryCheck($recursiveReview['results'][0]['zfsChildDatasetCount'] === 1 && $recursiveReview['results'][0]['zfsSnapshotCount'] === 5, 'The review must count the full recursive scope.');
  $result = executeCandidateOperation(array($batch[1]), $settings, 'delete', array('zfsReviewScopes'=>$review['zfsReviewScopes']));
  discoveryCheck($result['results'][0]['status'] === 'error' && file_get_contents($root . '/destroy.log') === $before, 'A standard review cannot authorize a newly recursive delete.');
  $snapshots['pool/db@save-5'] = '999';
  $writeMap($recursiveMap, array('recursive'=>true, 'snapshots'=>$snapshots));
  $result = executeCandidateOperation(array($batch[1]), $settings, 'delete', array('zfsReviewScopes'=>$recursiveReview['zfsReviewScopes']));
  discoveryCheck($result['results'][0]['status'] === 'error' && file_get_contents($root . '/destroy.log') === $before, 'A same-name replacement beyond the visible snapshot preview must require a fresh review.');
  $writeMap($recursiveMap, array('recursive'=>true, 'failScope'=>true));
  discoveryCheck(executeCandidateOperation(array($batch[1]), $settings, 'preview_delete')['results'][0]['status'] === 'error', 'An unreadable scope must never publish a successful review.');
  $writeMap($recursiveMap, array('recursive'=>true, 'snapshots'=>$snapshots));
  $freshReview = executeCandidateOperation(array($batch[1]), $settings, 'preview_delete');
  $result = executeCandidateOperation(array($batch[1]), $settings, 'delete', array('zfsReviewScopes'=>$freshReview['zfsReviewScopes']));
  discoveryCheck($result['results'][0]['status'] === 'deleted' && file_get_contents($root . '/destroy.log') === $before . "pool/db\n", 'A freshly reviewed recursive scope may reach the recording CLI.');
  $writeMap(array());

  // AUD-03: omitted valid layouts must block every operation, with a supported
  // block bind and quoted environment literals as separate negative controls.
  foreach (array(
    "services:\n  app: {image: example, volumes: [\"./db:/config\"]}\n",
    "\"services\": {\"app\": {\"volumes\": [\"./db:/config\"]}}\n",
    "services:\n  app:\n    volumes:\n      - type: bind\n        \"source\": \"./db\"\n        target: /config\n",
    "services:\n  app:\n    \"volumes\": [\"./db:/config\"]\n",
    "services:\n  app:\n    volumes: [\"./db:/config\"]\n",
    "'include': other.yml\nservices: {}\n",
    "services:\n  app:\n    'extends': other.yml\n"
  ) as $yaml) {
    file_put_contents($root . '/source/compose.yml', $yaml);
    file_put_contents($root . '/projects/demo/indirect', $root . '/source/compose.yml');
    file_put_contents($root . '/projects/demo/indirect_mode', 'file');
    $meta = array();
    appdataCleanupPlusComposeReferencedPaths($settings, $meta);
    discoveryCheck($meta['uncertain'], 'AUD-03: unsupported ownership structure cannot be verified empty.');
    foreach (array('preview_delete', 'delete', 'quarantine', 'dry-run-delete', 'dry-run-quarantine') as $operation) {
      $result = executeCandidateOperation(array(array('path'=>$root . '/source/db')), $settings, $operation);
      discoveryCheck(($result['results'][0]['status'] ?? '') === 'blocked', 'Uncertain Compose inventory blocks all action paths.');
      discoveryCheck(file_get_contents($root . '/source/db/keep.txt') === 'untouched', 'Blocked actions preserve candidate contents.');
    }
  }
  file_put_contents($root . '/source/compose.yml', "services:\n  app:\n    volumes:\n      - ./db:/config\n");
  $protected = appdataCleanupPlusComposeReferencedPaths($settings, $meta);
  discoveryCheck(!$meta['uncertain'] && in_array($root . '/source/db', $protected, true), 'Supported relative block binds remain verified and protective.');
  file_put_contents($root . '/source/compose.yml', "services:\n  app:\n    volumes:\n      - " . '${DATA_ROOT}/db:/config' . "\n");
  foreach (array($root . '/source # runner comment', '"' . $root . '/source" # quoted comment') as $value) {
    file_put_contents($root . '/source/.env', 'DATA_ROOT=' . $value . "\nLITERAL=value#tag\n");
    $protected = appdataCleanupPlusComposeReferencedPaths($settings, $meta);
    discoveryCheck(!$meta['uncertain'] && in_array($root . '/source/db', $protected, true), 'A valid inline comment must preserve the exact Compose bind.');
    discoveryCheck(appdataCleanupPlusCurrentOwnershipLockReason($root . '/source/db', $settings) !== '', 'The detected Compose bind must block current cleanup.');
    $env = array();
    discoveryCheck(appdataCleanupPlusParseEnvFileIntoMap($root . '/source/.env', $env) && $env['LITERAL'] === 'value#tag', 'An attached hash is literal.');
  }
  file_put_contents($root . '/source/.env', "DATA_ROOT='unclosed\n");
  appdataCleanupPlusComposeReferencedPaths($settings, $meta);
  discoveryCheck($meta['uncertain'], 'An unsupported dotenv value must retain uncertainty.');
  file_put_contents($root . '/source/.env', 'DATA_ROOT="' . $root . '/source # literal"' . "\n");
  appdataCleanupPlusComposeReferencedPaths($settings, $meta);
  discoveryCheck($meta['uncertain'], 'A literal space-prefixed hash introduced by interpolation cannot be mistaken for a YAML comment.');
  unlink($root . '/source/.env');
  file_put_contents($root . '/source/compose.yml', "services:\n  app:\n    volumes:\n      - " . $root . "/elsewhere/db:/config\n");
  discoveryCheck(appdataCleanupPlusCurrentOwnershipLockReason($root . '/elsewhere/db', $settings) !== '', 'A supported bind outside scan roots still protects a template-nominated candidate.');
  $uncertain = false;
  appdataCleanupPlusComposeBindHosts("# volumes: [example]\n# \"source\": ./db\nservices:\n  app:\n    environment:\n      TEXT: 'volumes: [./db:/config] source: *literal example \"source\": ./db'\n", $uncertain, $root . '/source');
  discoveryCheck(!$uncertain, 'Comments and quoted environment strings must not become structural uncertainty.');
  $uncertain = false;
  $hosts = appdataCleanupPlusComposeBindHosts("services:\n  app:\n    volumes: []\nvolumes:\n  db: {}\n", $uncertain, $root . '/source');
  discoveryCheck(!$uncertain && $hosts === array(), 'Actual empty bind lists and empty named-volume definitions are harmless.');
  unlink($root . '/projects/demo/indirect');
  unlink($root . '/projects/demo/indirect_mode');

  // AUD-14: reject entire expanding graphs and bound legacy runtime consumers.
  $a = '/mnt/user/audit'; $b = '/mnt/pool/audit'; $c = '/srv/appdata/audit';
  foreach (array(
    array(array('shareRoot'=>$a, 'datasetRoot'=>$a . '/loop')),
    array(array('shareRoot'=>$a . '/loop', 'datasetRoot'=>$a)),
    array(array('shareRoot'=>$a, 'datasetRoot'=>$b), array('shareRoot'=>$b . '/child', 'datasetRoot'=>$a . '/deeper')),
    array(array('shareRoot'=>$a, 'datasetRoot'=>$b), array('shareRoot'=>$b, 'datasetRoot'=>$c), array('shareRoot'=>$c . '/nested', 'datasetRoot'=>$a))
  ) as $mappings) {
    discoveryCheck(appdataCleanupPlusValidateZfsPathMappings($mappings) !== '', 'Expanding mapping graphs must be rejected before persistence.');
    $rejected = false;
    try { appdataCleanupPlusBuildZfsResolutionPathVariants($a . '/db', array('zfsPathMappings'=>$mappings)); } catch (RuntimeException $exception) { $rejected = true; }
    discoveryCheck($rejected, 'Invalid legacy mappings must fail closed at runtime.');
  }
  $valid = array(array('shareRoot'=>$a, 'datasetRoot'=>$b), array('shareRoot'=>$b, 'datasetRoot'=>$c), array('shareRoot'=>$a, 'datasetRoot'=>$b));
  discoveryCheck(appdataCleanupPlusValidateZfsPathMappings($valid) === '', 'Finite multi-hop and duplicate mappings remain valid.');
  discoveryCheck(count(appdataCleanupPlusBuildZfsResolutionPathVariants($a . '/db', array('zfsPathMappings'=>$valid))) === 3, 'Finite aliases terminate with expected identities.');
  $large = array();
  for ($i=0; $i<65; $i++) $large[] = array('shareRoot'=>'/srv/alias-' . $i, 'datasetRoot'=>'/srv/backing-' . $i);
  discoveryCheck(appdataCleanupPlusValidateZfsPathMappings($large) !== '', 'Oversized stored graphs are rejected deterministically.');
  $chain = array();
  for ($i=0; $i<64; $i++) $chain[] = array('shareRoot'=>'/mnt/audit-pool-' . $i . '/root-' . $i, 'datasetRoot'=>'/mnt/audit-pool-' . ($i+1) . '/root-' . ($i+1));
  discoveryCheck(appdataCleanupPlusValidateZfsPathMappings($chain) === '', 'The traversal-budget control must be a finite valid graph.');
  discoveryCheck(count(appdataCleanupPlusBuildZfsResolutionPathVariants('/mnt/audit-pool-0/root-0/db', array('zfsPathMappings'=>$chain))) === 65, 'Finite exact identity traversal remains bounded.');
  $rejected = false;
  try { appdataCleanupPlusBuildZfsResolutionPathVariants('/mnt/audit-pool-0/root-0/db', array('zfsPathMappings'=>$chain), true); } catch (RuntimeException $exception) { $rejected = true; }
  discoveryCheck($rejected, 'Independent ownership-variant budget fails closed even for a finite valid graph.');
  $legacy = $settings;
  $legacy['zfsPathMappings'] = array(array('shareRoot'=>$a, 'datasetRoot'=>$a . '/loop'));
  discoveryCheck(setAppdataCleanupPlusSafetySettings($legacy), 'Seed only the private fixture with legacy invalid settings.');
  $rejected = false;
  try { appdataCleanupPlusPathComparisonVariants($a . '/db'); } catch (RuntimeException $exception) { $rejected = true; }
  discoveryCheck($rejected, 'Shared ownership comparison also fails closed on invalid stored graphs.');
  discoveryCheck(setAppdataCleanupPlusSafetySettings($settings), 'Restore private valid settings.');

  // R-01: supported source-root links may expose ordinary backing directories,
  // but may never remove managed VM/Docker protection through another spelling.
  if (DIRECTORY_SEPARATOR === '/') {
    discoveryCheck(symlink($root . '/backing', $root . '/linked-source'), 'Create private source-root link.');
    $linked = $settings;
    $linked['manualAppdataSources'][] = $root . '/linked-source';
    discoveryCheck(setAppdataCleanupPlusSafetySettings($linked), 'Persist private source-link settings for the production exemption.');
    foreach (array('vm', 'docker') as $child) {
      $path = $root . '/linked-source/' . $child;
      discoveryCheck(appdataCleanupPlusBuildManagedSystemLockReason($path) !== '', 'R-01: canonical backing storage remains protected.');
      foreach (array('delete', 'quarantine') as $operation) discoveryCheck(!resolveCandidateForAction(array('path'=>$path), $linked, $operation)['ok'], 'Managed source aliases must fail action authorization.');
    }
    discoveryCheck(resolveCandidateForAction(array('path'=>$root . '/linked-source/ordinary'), $linked, 'quarantine')['ok'], 'Ordinary configured source links retain intended support.');
  } else echo "audit_discovery: SKIP POSIX source-link integration\n";
  // The scan should reuse repeated path comparisons without carrying a mount
  // alias forward to a live ownership check or to the next scan.
  $alias = $root . '/owner-alias';
  $candidate = $root . '/source/warm';
  discoveryCheck(symlink($root . '/elsewhere/db', $alias), 'Seed a Docker bind to an unrelated folder.');
  DockerClient::$records = array(array('Id'=>'synthetic-cache-owner', 'Names'=>array('/fixture-owner'), 'Mounts'=>array(array('Type'=>'bind', 'Source'=>$alias, 'Destination'=>'/config'))));
  $writeMap(array());
  $settings['manualAppdataSources'] = array($root . '/source');
  discoveryCheck(setAppdataCleanupPlusSafetySettings($settings), 'Persist the scan fixture source.');
  discoveryCheck(mkdir($root . '/sessions', 0700), 'Create a private session directory.');
  session_save_path($root . '/sessions');
  session_id('synthetic-discovery');
  discoveryCheck(session_start(), 'Open a private scan session.');
  session_write_close();

  $scan = buildDashboardPayload()['payload'];
  $rows = array_column($scan['rows'], null, 'path');
  discoveryCheck(!empty($scan['scanToken']) && !empty($rows[$candidate]['canDelete']), 'An unrelated Docker bind leaves the candidate available in a verified snapshot.');
  $cacheMetrics = $scan['scanMetrics']['pathComparisonCache'];
  $phases = array_column($scan['scanMetrics']['phases'], null, 'name');
  discoveryCheck($cacheMetrics['hitCount'] > 0 && $cacheMetrics['entryCount'] > 0 && !$cacheMetrics['capacityReached'], 'Repeated scan comparisons hit the bounded cache.');
  foreach (array('pathClassificationMs', 'storageResolutionMs', 'pathSafetyMs', 'folderStatsMs', 'mountEvidenceMs') as $field) {
    discoveryCheck(is_int($phases['row_build'][$field] ?? null) && $phases['row_build'][$field] >= 0, 'The scan reports each row-build timing.');
  }
  foreach (array('pruneMs', 'commitMs', 'pruneInspectedCount') as $field) {
    discoveryCheck(is_int($phases['snapshot_write'][$field] ?? null) && $phases['snapshot_write'][$field] >= 0, 'The dashboard reports snapshot prune and commit metrics.');
  }
  $withUnavailable = $settings;
  $withUnavailable['manualAppdataSources'][] = $root . '/missing-source';
  discoveryCheck(setAppdataCleanupPlusSafetySettings($withUnavailable), 'Add one missing source to the fixture.');
  $partial = buildDashboardPayload()['payload'];
  $partialPhases = array_column($partial['scanMetrics']['phases'], null, 'name');
  $partialRows = array_column($partial['rows'], null, 'path');
  discoveryCheck($partialPhases['filesystem_discovery']['unavailableSourceCount'] === $phases['filesystem_discovery']['unavailableSourceCount'] + 1 &&
    $partialPhases['filesystem_discovery']['checkedSourceCount'] === $phases['filesystem_discovery']['checkedSourceCount'] && !empty($partialRows[$candidate]['canDelete']),
    'An unavailable source is reported while verified rows from readable sources remain available.');
  discoveryCheck(strpos($partial['scanWarningMessage'], 'appdata sources could not be read') !== false &&
    in_array('filesystem-discovery-source-unavailable', appdataCleanupPlusDiagnosticsLatestScanSummary()['warningFlags'], true),
    'The dashboard and persisted diagnostics report incomplete discovery.');
  discoveryCheck($partialPhases['snapshot_write']['pruneInspectedCount'] > 0, 'A second scan measures inspection of the existing snapshot.');
  if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    $unreadable = $root . '/missing-source';
    mkdir($unreadable, 0700);
    chmod($unreadable, 0000);
    try {
      $partial = buildDashboardPayload()['payload'];
      $partialPhases = array_column($partial['scanMetrics']['phases'], null, 'name');
      discoveryCheck($partialPhases['filesystem_discovery']['unavailableSourceCount'] === $phases['filesystem_discovery']['unavailableSourceCount'] + 1,
        'A directory that cannot be enumerated is counted as unavailable.');
    } finally {
      chmod($unreadable, 0700);
    }
  }
  discoveryCheck(setAppdataCleanupPlusSafetySettings($settings), 'Restore fixture sources.');
  $store =& appdataCleanupPlusRuntimeStore();
  discoveryCheck(!isset($store['scanPathComparison']), 'The scan comparison cache ends with the scan.');
  $selection = resolveSnapshotCandidates($scan['scanToken'], array($rows[$candidate]['id']));
  discoveryCheck($selection['ok'], 'Resolve the previously actionable candidate from its snapshot.');
  discoveryCheck(unlink($alias) && symlink($candidate, $alias), 'Retarget the Docker alias between discovery and action.');
  foreach (array('delete', 'quarantine') as $operation) {
    $revalidated = resolveCandidateForAction($selection['candidates'][0], $settings, $operation);
    discoveryCheck(!$revalidated['ok'] && strpos($revalidated['message'], 'installed container now mounts') !== false, 'Live action revalidation blocks the new mount target.');
  }
  $scan = buildDashboardPayload()['payload'];
  $rows = array_column($scan['rows'], null, 'path');
  discoveryCheck(!empty($scan['scanToken']) && empty($rows[$candidate]['canDelete']), 'A new scan protects the newly mounted directory.');

  $snapshotDir = appdataCleanupPlusSnapshotStorageDir();
  discoveryCheck(strpos($snapshotDir, $root . '/') === 0, 'Snapshot fault injection stays inside the temporary fixture.');
  discoveryCheck(rename($snapshotDir, $root . '/held-snapshots') && file_put_contents($snapshotDir, 'blocked') !== false, 'Make the fixture snapshot location unwritable.');
  $fallback = buildDashboardPayload()['payload'];
  $phases = array_column($fallback['scanMetrics']['phases'], null, 'name');
  discoveryCheck($fallback['scanToken'] === '' && $phases['snapshot_write']['snapshotWritten'] === false, 'Failed snapshot writes still return a read-only dashboard.');
  discoveryCheck(isset($phases['fallback_heavy_row_build']['folderStatsMs'], $phases['fallback_heavy_row_build']['mountEvidenceMs']), 'The fallback scan reports its own timing breakdown.');
  discoveryCheck(!isset($store['scanPathComparison']), 'The cache also ends after a snapshot-write failure.');

  $store['scanPathComparison'] = array('entries'=>array(), 'hitCount'=>0, 'missCount'=>0, 'estimatedBytes'=>0, 'capacityReached'=>false);
  try {
    for ($i=0; $i<=2048; $i++) {
      $path = $root . '/comparison-missing-' . $i;
      discoveryCheck(appdataCleanupPlusPathComparisonVariants($path) === array($path), 'Comparison results stay correct at cache capacity.');
    }
    discoveryCheck(count($store['scanPathComparison']['entries']) === 2048 && $store['scanPathComparison']['capacityReached'], 'The scan cache stops retaining new entries at its limit.');
  } finally {
    unset($store['scanPathComparison']);
  }
  discoveryCheck(file_get_contents($root . '/source/db/keep.txt') === 'untouched', 'All canaries remain unchanged.');
  echo "audit_discovery: OK (ZFS identity, fresh dispatch, Compose certainty, bounded mappings, managed aliases, scan path reuse and timing)\n";
} finally {
  releaseAllAppdataCleanupPlusRuntimeLocks();
  discoveryRemoveFixture($root);
}
