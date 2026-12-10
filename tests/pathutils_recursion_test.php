<?php
/**
 * Regression test for #11: infinite mutual recursion between
 * appdataCleanupPlusAllowedSymlinkSegmentRoots() and
 * getAppdataCleanupPlusConfiguredSourceRoots() exhausted PHP memory
 * (HTTP 500 on every appdata-root request).
 *
 * Run: php tests/pathutils_recursion_test.php
 * Stubs the two collaborators pathUtils.php expects, then simulates the
 * re-entrant call the production cycle makes. Pre-fix this recurses
 * until memory exhaustion; post-fix the guard returns array() for the
 * nested call and the outer frame completes with the full root list.
 */
declare(strict_types=1);

error_reporting(E_ALL);

// --- Stubs for collaborators used by pathUtils.php at include/call time ---
if (!function_exists('acpMessage')) {
  function acpMessage($tpl, $vars = []) {
    foreach ($vars as $k => $v) { $tpl = str_replace('{'.$k.'}', (string)$v, $tpl); }
    return $tpl;
  }
}
if (!function_exists('normalizeUserPath')) {
  function normalizeUserPath($p) { return is_string($p) && $p !== '' ? $p : ''; }
}

// Recursive producer stub: mimics helpers.php getDefault... -> symlink check
// -> appdataCleanupPlusIsAllowedSymlinkSegment() -> Allowed...Roots() cycle.
$calls = 0;
function getAppdataCleanupPlusConfiguredSourceRoots() {
  global $calls; $calls++;
  if ($calls > 50) { throw new RuntimeException('recursion not guarded'); }
  appdataCleanupPlusIsAllowedSymlinkSegment('/mnt/user/appdata'); // re-enters
  return ['/mnt/user/appdata', '/mnt/user/appdata', '/'];         // dup + root dedupe/canonicalize exercised
}
function appdataCleanupPlusCanonicalizePath($p) { return rtrim((string)$p, '/') ?: '/'; }

require __DIR__ . '/../source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/pathUtils.php';

$roots = appdataCleanupPlusAllowedSymlinkSegmentRoots();
$sorted = $roots; sort($sorted);
$expected = ['/', '/mnt/user/appdata'];
if ($sorted !== $expected) {
  fwrite(STDERR, 'FAIL: expected ' . json_encode($expected) . ' got ' . json_encode($roots) . "\n");
  exit(1);
}
if ($calls < 1) { fwrite(STDERR, "FAIL: producer never called\n"); exit(1); }

// Second call must hit the static cache (no re-resolution).
$callsBefore = $calls;
$again = appdataCleanupPlusAllowedSymlinkSegmentRoots();
if ($again !== $roots || $calls !== $callsBefore) {
  fwrite(STDERR, "FAIL: cache not reused (calls {$callsBefore} -> {$calls})\n"); exit(1);
}
echo "PASS pathutils recursion guard (#11): roots=" . json_encode($roots) . " producerCalls={$calls}\n";
