<?php

declare(strict_types=1);

namespace OCA\GitCloud\Service;

/**
 * Where a bundled static git binary lives inside GitCloud's own app directory -
 * kept as a single shared definition, for the same reason GitArchitecture::detect()
 * is: VcsService (which looks for a binary already on disk) and
 * GitStaticBinaryService (which downloads and installs one, and reports on it)
 * must never disagree on the layout.
 */
final class BundledGitBinary {
	/**
	 * Written alongside bin/<arch>/git, holding the exact release tag (e.g.
	 * "v2.55.0-1") that was actually downloaded and installed there - not to be
	 * confused with build/git-static.json's pinned tag, which is whatever the
	 * *currently installed version of the GitCloud app* wants installed. The two
	 * only ever disagree after GitCloud itself is upgraded to a version that bumped
	 * the pin, which is exactly what the settings page's "Check for updates" reports.
	 */
	public const VERSION_MARKER_FILENAME = 'git.version';

	/**
	 * Directory holding the binary for a given architecture, relative to the app
	 * directory: bin/<arch>/.
	 */
	public static function directoryFor(string $appPath, string $architecture): string {
		return $appPath . '/bin/' . $architecture;
	}

	/**
	 * Absolute path of a usable bundled binary, or false when none is installed for
	 * this architecture (missing file, or present but not executable).
	 */
	public static function path(string $appPath, string $architecture): string|false {
		$candidate = self::directoryFor($appPath, $architecture) . '/git';

		return (is_file($candidate) && is_executable($candidate)) ? $candidate : false;
	}
}
