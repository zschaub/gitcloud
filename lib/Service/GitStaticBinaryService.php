<?php

declare(strict_types=1);

namespace OCA\GitCloud\Service;

use OCA\GitCloud\AppInfo\Application;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use Psr\Log\LoggerInterface;

/**
 * Downloads and verifies the pinned gitcloud-git-static release binary (see
 * build/git-static.json) for the server's own architecture, triggered live from a
 * Settings > Administration > GitCloud request, so an admin can opt into static git
 * without needing shell access to run `composer fetch-git-static` themselves.
 *
 * Shells out to curl/tar rather than a PHP HTTP client or ext-phar, mirroring both
 * build/fetch-git-static.php's own documented rationale and VcsService's own
 * shell-out-to-real-binaries approach elsewhere in this codebase, and uses proc_open
 * with an argv array (as VcsService::runGit() already does) rather than a shell
 * string, so no argument escaping is needed even though every value passed here
 * actually comes from this app's own checked-in git-static.json, not user input.
 */
class GitStaticBinaryService {
	public function __construct(
		private LoggerInterface $logger,
		private IAppManager $appManager,
	) {
	}

	/**
	 * @return array{architecture: string|null, installedVersion: string|null, pinnedVersion: string|null, updateAvailable: bool}
	 */
	public function getStatus(): array {
		$architecture = GitArchitecture::detect();

		try {
			$appPath = $this->appManager->getAppPath(Application::APP_ID);
		} catch (AppPathNotFoundException) {
			return ['architecture' => $architecture, 'installedVersion' => null, 'pinnedVersion' => null, 'updateAvailable' => false];
		}

		$pin = StaticGitInstaller::loadPin($appPath);
		$pinnedVersion = $pin['tag'] ?? null;

		// Only meaningful once a binary is actually installed - a missing binary is
		// "not downloaded" (the existing Download button), not "update available".
		$staticGitPresent = $architecture !== null && BundledGitBinary::path($appPath, $architecture) !== false;
		$installedVersion = $staticGitPresent ? $this->installedVersion($appPath, $architecture) : null;

		return [
			'architecture' => $architecture,
			'installedVersion' => $installedVersion,
			'pinnedVersion' => $pinnedVersion,
			// A binary installed before this version-tracking existed (e.g. via an
			// older GitCloud release, or a manual `composer fetch-git-static` run
			// predating the marker file below) has no recorded installedVersion -
			// treated as "unknown", not "update available", to avoid nagging every
			// existing install to redownload for no functional reason.
			'updateAvailable' => $installedVersion !== null && $pinnedVersion !== null && $installedVersion !== $pinnedVersion,
		];
	}

	/**
	 * Downloads, checksum-verifies, and installs the static git binary for this
	 * server's own architecture into bin/<arch>/git inside the app's install
	 * directory - the same location VcsService::findBundledGitBinary() already knows
	 * to look for, so no further configuration is needed beyond selecting "static" (or
	 * leaving "auto") as the git binary mode.
	 * @return array{success: bool, message: string}
	 */
	public function downloadForCurrentArchitecture(): array {
		$architecture = GitArchitecture::detect();
		if ($architecture === null) {
			return ['success' => false, 'message' => 'A bundled static git binary is only available for Linux amd64/arm64 servers.'];
		}

		try {
			$appPath = $this->appManager->getAppPath(Application::APP_ID);
		} catch (AppPathNotFoundException) {
			return ['success' => false, 'message' => 'Could not resolve the GitCloud app install directory.'];
		}

		$pin = StaticGitInstaller::loadPin($appPath);
		if ($pin === null) {
			return ['success' => false, 'message' => 'Could not read this app\'s bundled build/git-static.json release manifest.'];
		}

		// The download/verify/extract/install sequence itself lives in
		// StaticGitInstaller, shared with build/fetch-git-static.php so the two can't
		// drift apart again; this method only resolves what to install and reports it.
		$result = StaticGitInstaller::install($appPath, $architecture, $pin);
		if (!$result['success']) {
			$this->logger->warning(sprintf('Failed to install the static git binary for %s: %s', $architecture, $result['message']));
			return $result;
		}

		$this->logger->info(sprintf('Downloaded and installed static git binary (%s) for %s.', $pin['tag'] ?? '', $architecture));

		return $result;
	}

	private function installedVersion(string $appPath, string $architecture): ?string {
		$markerPath = BundledGitBinary::directoryFor($appPath, $architecture) . '/' . BundledGitBinary::VERSION_MARKER_FILENAME;
		if (!is_file($markerPath)) {
			return null;
		}

		$contents = file_get_contents($markerPath);
		if ($contents === false || trim($contents) === '') {
			return null;
		}

		return trim($contents);
	}
}
