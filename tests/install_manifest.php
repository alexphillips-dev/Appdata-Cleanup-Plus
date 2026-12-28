<?php

if (PHP_OS_FAMILY !== 'Linux') {
  echo "install_manifest: SKIP (requires Linux shell)\n";
  exit(0);
}
$plugin = 'appdata.cleanup.plus';
$manifest = simplexml_load_file(dirname(__DIR__) . '/plugins/' . $plugin . '.plg', 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOENT);
$version = (string)$manifest['version'];
$keep = "$plugin-$version-x86_64-1.txz";
$old = "$plugin-older $version-x86_64-1.txz";
$outside = "another-$version-x86_64-1.txz";
$root = sys_get_temp_dir() . '/acp-install-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
  $idx = 0;
  $install = null;
  $prune = null;
  foreach ($manifest->FILE as $file) {
    if ((string)$file['Name'] === "/boot/config/plugins/$plugin/$keep") {
      if ((string)$file['Run'] !== 'upgradepkg --install-new --reinstall') throw new RuntimeException('The installer needs same-version reinstall.');
      $install = $idx;
    }
    $inline = (string)$file->INLINE;
    if (strpos($inline, 'current_package=') !== false) {
      $prune = $idx;
      $prefix = explode("\nrm -rf ", ltrim($inline), 2)[0];
      $script = str_replace("/boot/config/plugins/$plugin", $root, $prefix);
    }
    $idx++;
  }
  if ($install === null || $prune === null || $install >= $prune) throw new RuntimeException('Prune only after installation.');
  $scripts = $manifest->xpath('//FILE/INLINE');
  $all = implode("\n", array_map('strval', $scripts));
  $setup = implode("\n", array_map('strval', $manifest->xpath('//FILE[not(@Method="remove")]/INLINE')));
  if (strpos($setup, 'scheduled-purge.php --install-job') === false) throw new RuntimeException('The installer must restore the daily purge job.');
  preg_match('~^/usr/bin/php (\S+/scheduled-purge\.php --install-job.*)$~m', $setup, $jobLine);
  foreach (array('false' => true, 'true' => false) as $result => $warns) {
    $jobOutput = array();
    exec('bash -eu -c ' . escapeshellarg($result . ' ' . $jobLine[1]), $jobOutput, $status);
    if ($status || (strpos(implode('', $jobOutput), 'WARNING: The daily purge job could not be installed.') === 0) !== $warns) throw new RuntimeException('The installer must warn, and go on, only when the daily purge job is missing.');
  }
  if (!preg_match('~^rm -f /etc/cron\.d/appdata\.cleanup\.plus$~m', $all) || preg_match('~>\s*/etc/cron\.d/~', $all)) throw new RuntimeException('The hourly job of earlier versions must go.');
  if (!preg_match('~^rm -f .*/etc/cron\.daily/appdata\.cleanup\.plus(\s|$)~m', (string)$manifest->xpath('//FILE[@Method="remove"]/INLINE')[0])) throw new RuntimeException('Removal must delete the daily purge job.');
  touch($root . '/' . $old);
  touch($root . '/' . $outside);
  exec('bash -eu -c ' . escapeshellarg($script), $output, $status);
  if ($status || !is_file($root . '/' . $old)) throw new RuntimeException('A missing replacement must retain the previous archive.');
  touch($root . '/' . $keep);
  exec('bash -eu -c ' . escapeshellarg($script), $output, $status);
  clearstatcache();
  if ($status || is_file($root . '/' . $old) || !is_file($root . '/' . $keep) || !is_file($root . '/' . $outside)) {
    throw new RuntimeException('Prune must keep only the exact current package and unrelated files.');
  }
  echo "install_manifest: OK (same-version reinstall flag, exact cache selection, failed-download preservation)\n";
} finally {
  foreach (scandir($root) as $file) if ($file !== '.' && $file !== '..') unlink($root . '/' . $file);
  rmdir($root);
}
