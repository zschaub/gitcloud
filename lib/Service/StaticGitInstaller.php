<?php

declare(strict_types=1);

namespace OCA\GitCloud\Service;

/**
 * Downloads, sha256-verifies and installs one pinned gitcloud-git-static release
 * binary into bin/<arch>/ - the single implementation of that sequence, shared by
 * the two things that need it: GitStaticBinaryService (the live "Download static
 * git" button in Settings > Administration > GitCloud) and build/fetch-git-static.php
 * (the explicit `composer fetch-git-static` step, which installs every published
 * architecture rather than just this server's).
 *
 * Those two used to carry the sequence separately and had already drifted: the fix
 * for a failed install silently reporting success (#GC-Phase3-Bug-5, 0.2.11) checked
 * copy()/chmod()/file_put_contents() in the service only, leaving the build script
 * with the original unchecked calls. Sharing one implementation is what stops that
 * happening again.
 *
 * Deliberately free of any Nextcloud dependency (no IAppManager, no logger) so the
 * build script - which runs from plain `composer`, with no server bootstrapped - can
 * use it through the app's own autoloader. Reporting is left to the caller: the
 * service logs, the script prints.
 */
final class StaticGitInstaller {
	/**
	 * Reads the pinned release manifest (build/git-static.json) shipped with the app,
	 * or null when it's missing or unreadable.
	 *
	 * @return array{repo?: string, tag?: string, assets?: array<string, array{file: string, sha256: string}>}|null
	 */
	public static function loadPin(string $appPath): ?array {
		$pinPath = $appPath . '/build/git-static.json';
		if (!is_file($pinPath)) {
			return null;
		}

		$contents = file_get_contents($pinPath);
		if ($contents === false) {
			return null;
		}

		$decoded = json_decode($contents, true);

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * Installs the binary for $architecture into bin/<architecture>/ under $appPath.
	 *
	 * A checksum mismatch aborts before anything is written to bin/, and every write
	 * is checked via its return value (each `@`-suppressed rather than left to emit a
	 * PHP warning, the same convention ProcessRunner::run()'s own `@proc_open` uses),
	 * so a read-only app directory reports a clear failure instead of leaving a
	 * half-installed binary behind a success message.
	 *
	 * @param array{repo?: string, tag?: string, assets?: array<string, array{file: string, sha256: string}>} $pin
	 * @return array{success: bool, message: string}
	 */
	public static function install(string $appPath, string $architecture, array $pin): array {
		$asset = $pin['assets'][$architecture] ?? null;
		if (!is_array($asset) || !isset($asset['file'], $asset['sha256'])) {
			return ['success' => false, 'message' => sprintf('No static git build is published for architecture "%s".', $architecture)];
		}

		$url = sprintf('https://github.com/%s/releases/download/%s/%s', $pin['repo'] ?? '', $pin['tag'] ?? '', $asset['file']);
		$workDir = sys_get_temp_dir() . '/gitcloud-git-static-' . bin2hex(random_bytes(8));
		mkdir($workDir, 0755, true);
		$archivePath = $workDir . '/' . $asset['file'];

		try {
			$downloadResult = ProcessRunner::run(['curl', '-fsSL', '-o', $archivePath, $url]);
			if (!$downloadResult['success'] || !is_file($archivePath)) {
				return ['success' => false, 'message' => sprintf('Failed to download the static git binary: %s', $downloadResult['output'])];
			}

			$actualSha256 = hash_file('sha256', $archivePath);
			if ($actualSha256 === false || !hash_equals($asset['sha256'], $actualSha256)) {
				return ['success' => false, 'message' => 'Downloaded file failed checksum verification - aborted for safety.'];
			}

			$extractResult = ProcessRunner::run(['tar', '-xzf', $archivePath, '-C', $workDir]);
			if (!$extractResult['success']) {
				return ['success' => false, 'message' => sprintf('Failed to extract the downloaded archive: %s', $extractResult['output'])];
			}

			// The tarball's top-level directory is named after the archive itself
			// minus its .tar.gz extension (see gitcloud-git-static's own packaging).
			$extractedDir = $workDir . '/' . basename($asset['file'], '.tar.gz');
			if (!is_dir($extractedDir) || !is_file($extractedDir . '/git')) {
				return ['success' => false, 'message' => 'Downloaded archive did not have the expected layout.'];
			}

			$binDir = BundledGitBinary::directoryFor($appPath, $architecture);
			if (!is_dir($binDir) && !mkdir($binDir, 0755, true) && !is_dir($binDir)) {
				return ['success' => false, 'message' => sprintf('Failed to create %s.', $binDir)];
			}

			$binaryPath = $binDir . '/git';
			if (!@copy($extractedDir . '/git', $binaryPath)) {
				return ['success' => false, 'message' => sprintf('Failed to write the static git binary to %s. Check that the web server user can write to this app\'s directory.', $binaryPath)];
			}
			if (!@chmod($binaryPath, 0755)) {
				return ['success' => false, 'message' => sprintf('Failed to make %s executable.', $binaryPath)];
			}
			// Records exactly which pinned tag this install came from, so a later
			// GitStaticBinaryService::getStatus() call can tell "up to date" apart
			// from "installed before GitCloud itself was upgraded to a newer pin".
			if (@file_put_contents($binDir . '/' . BundledGitBinary::VERSION_MARKER_FILENAME, $pin['tag'] ?? '') === false) {
				return ['success' => false, 'message' => sprintf('Installed the static git binary, but failed to write its version marker to %s.', $binDir)];
			}
			// Carried along for GPL-2.0 compliance and build provenance, not read by
			// VcsService at runtime - only bin/<arch>/git itself is ever executed.
			// Best-effort: a missing license file shouldn't fail an otherwise-successful install.
			foreach (['COPYING', 'BUILD.md'] as $extra) {
				if (is_file($extractedDir . '/' . $extra)) {
					@copy($extractedDir . '/' . $extra, $binDir . '/' . $extra);
				}
			}

			return [
				'success' => true,
				'message' => sprintf('Downloaded static git %s for %s.', $pin['tag'] ?? '', $architecture),
			];
		} finally {
			ProcessRunner::run(['rm', '-rf', $workDir]);
		}
	}
}
