<?php

/**
 * Check that the newest phar in dist/ was built from the current composer.lock.
 *
 * Compares the package versions recorded inside the phar with those in
 * lib/civicrm-omnipay/composer.lock. Exits 0 if they match, 1 if they don't
 * (or there is no phar), listing the differences.
 *
 * Usage: php lib/civicrm-omnipay/check-phar.php
 */

$libDir = __DIR__;
$distDir = dirname($libDir, 2) . '/dist';

$phars = glob($distDir . '/civicrm-omnipay@*.phar');
if (!$phars) {
  fwrite(STDERR, "No phar found in $distDir\n");
  exit(1);
}
usort($phars, function ($a, $b) {
  return version_compare(getPharVersion($a), getPharVersion($b));
});
$phar = end($phars);

$expected = getPackageVersions(file_get_contents($libDir . '/composer.lock'));
$actual = getPackageVersions(file_get_contents('phar://' . $phar . '/composer.lock'));

$differences = [];
foreach (array_unique(array_merge(array_keys($expected), array_keys($actual))) as $name) {
  if (($expected[$name] ?? NULL) !== ($actual[$name] ?? NULL)) {
    $differences[] = sprintf('  %s: phar=%s lock=%s', $name, $actual[$name] ?? '(none)', $expected[$name] ?? '(none)');
  }
}

if ($differences) {
  echo basename($phar) . " does not match lib/civicrm-omnipay/composer.lock:\n" . implode("\n", $differences) . "\n";
  exit(1);
}
echo basename($phar) . " matches lib/civicrm-omnipay/composer.lock\n";
exit(0);

/**
 * @param string $path
 *
 * @return string
 */
function getPharVersion(string $path): string {
  preg_match('/@([^@]+)\.phar$/', $path, $matches);
  return $matches[1] ?? '0';
}

/**
 * @param string $lockJson
 *
 * @return array
 *   Package name => version, including the commit reference - packages on a
 *   branch (e.g. dev-master) keep the same version when the commit changes.
 */
function getPackageVersions(string $lockJson): array {
  $lock = json_decode($lockJson, TRUE, 512, JSON_THROW_ON_ERROR);
  $versions = [];
  foreach ($lock['packages'] as $package) {
    $reference = $package['source']['reference'] ?? $package['dist']['reference'] ?? '';
    $versions[$package['name']] = $package['version'] . ($reference ? ' (' . substr($reference, 0, 7) . ')' : '');
  }
  return $versions;
}
