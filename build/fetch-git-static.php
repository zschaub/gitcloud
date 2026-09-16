<?php

declare(strict_types=1);

use OCA\GitCloud\Service\StaticGitInstaller;

/**
 * Downloads the pinned gitcloud-git-static release binaries (see git-static.json in
 * this directory) into bin/<arch>/git at the app root, verifying each download against
 * its pinned sha256 checksum before it's ever placed where VcsService will look for it.
 *
 * Run explicitly via `composer fetch-git-static` - not wired into
 * post-install-cmd/post-update-cmd, since it needs outbound network access that a plain
 * `composer install` shouldn't silently require. Safe to skip entirely: GitCloud falls
 * back to a system-installed git on PATH when bin/<arch>/git isn't present.
 *
 * The actual download/verify/extract/install work is StaticGitInstaller's, shared with
 * the "Download static git" button in Settings > Administration > GitCloud so the two
 * can't drift apart (they already had once - see that class). It shells out to curl/tar
 * rather than using PHP's URL-fopen wrappers or ext-phar, for the same reason VcsService
 * shells out to git directly instead of using a PHP library - see README.md.
 *
 * Unlike the settings-page button, which installs only the running server's own
 * architecture, this installs every architecture the pin publishes - it's the packaging
 * step, not an end-user one.
 */

$rootDir = dirname(__DIR__);

$autoloader = $rootDir . '/vendor/autoload.php';
if (!is_file($autoloader)) {
	fwrite(STDERR, "Run `composer install` first: {$autoloader} is missing.\n");
	exit(1);
}
require_once $autoloader;

$pin = StaticGitInstaller::loadPin($rootDir);
if ($pin === null || !isset($pin['assets']) || !is_array($pin['assets'])) {
	fwrite(STDERR, "Could not read build/git-static.json.\n");
	exit(1);
}

foreach (array_keys($pin['assets']) as $arch) {
	echo "Fetching static git for {$arch}...\n";

	$result = StaticGitInstaller::install($rootDir, (string)$arch, $pin);
	if (!$result['success']) {
		fwrite(STDERR, $result['message'] . "\n");
		exit(1);
	}

	$binaryPath = $rootDir . '/bin/' . $arch . '/git';
	printf("OK: bin/%s/git (%s MB)\n", $arch, number_format(filesize($binaryPath) / 1024 / 1024, 1));
}

echo "Done.\n";
