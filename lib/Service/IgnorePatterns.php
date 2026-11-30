<?php

declare(strict_types=1);

namespace OCA\GitCloud\Service;

use OCA\GitCloud\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;

/**
 * Ignore patterns: a simplified gitignore that filters what GitCloud picks up on its
 * own - the dashboard's Uncommitted list and the contents of a folder being committed.
 * A file the user selects explicitly is always committed, and a file that already has
 * GitCloud history keeps being tracked, so these only ever stop *new* noise (Office
 * and LibreOffice lock files, editor swap files, .DS_Store, ...) from creeping in.
 *
 * Rules:
 * - One pattern per line; blank lines and lines starting with `#` are ignored.
 * - A pattern with no `/` matches a file or folder name at any depth.
 * - A pattern containing a `/` matches the path relative to the repository root,
 *   anchored there (a leading `/` is stripped), with `*` never crossing a `/`.
 * - A trailing `/` makes it a folder-only pattern.
 * - Anything under a matching folder counts as matched too.
 * - `fnmatch()`'s backslash escaping applies, so `\[` matches a literal bracket.
 *
 * Kept as a static helper, following WorkingTree::contains(), so the controller and
 * settings classes share one implementation that test mocks can never hide.
 */
final class IgnorePatterns {
	public const CONFIG_KEY = 'ignore_patterns';

	public const MAX_PATTERNS = 200;

	public const MAX_PATTERN_LENGTH = 255;

	/**
	 * Used while an admin has never saved a list. Saving an empty list turns them off.
	 */
	public const DEFAULT_PATTERNS = [
		'~$*',
		'.~lock.*#',
		'*.tmp',
		'*.part',
		'*.swp',
		'.DS_Store',
		'Thumbs.db',
		'desktop.ini',
	];

	/**
	 * Trims each line, drops blanks and comments, and removes duplicates.
	 *
	 * @param array<array-key, mixed> $lines
	 * @return list<string>
	 */
	public static function normalize(array $lines): array {
		$patterns = [];
		foreach ($lines as $line) {
			if (!is_string($line)) {
				continue;
			}

			$line = trim($line);
			if ($line === '' || str_starts_with($line, '#')) {
				continue;
			}

			$patterns[$line] = true;
		}

		return array_keys($patterns);
	}

	/**
	 * @param list<string> $patterns Already normalized.
	 * @return string|null An error message, or null when the list is acceptable.
	 */
	public static function validate(array $patterns): ?string {
		if (count($patterns) > self::MAX_PATTERNS) {
			return sprintf('Too many ignore patterns (maximum %d).', self::MAX_PATTERNS);
		}

		foreach ($patterns as $pattern) {
			if (mb_strlen($pattern) > self::MAX_PATTERN_LENGTH) {
				return sprintf('An ignore pattern is too long (maximum %d characters): %s', self::MAX_PATTERN_LENGTH, mb_substr($pattern, 0, 40) . '…');
			}
		}

		return null;
	}

	/**
	 * Whether a path, relative to the repository root, is ignored.
	 *
	 * @param list<string> $patterns
	 */
	public static function matches(string $relativePath, bool $isDirectory, array $patterns): bool {
		if ($patterns === []) {
			return false;
		}

		$relativePath = trim($relativePath, '/');
		if ($relativePath === '') {
			return false;
		}

		$segments = explode('/', $relativePath);
		$lastIndex = count($segments) - 1;

		foreach ($patterns as $pattern) {
			$folderOnly = str_ends_with($pattern, '/');
			$pattern = rtrim($pattern, '/');
			$anchored = str_contains($pattern, '/');
			$pattern = ltrim($pattern, '/');
			if ($pattern === '') {
				continue;
			}

			// Every ancestor is a folder; the path itself is a folder only if the
			// caller says so. A folder-only pattern can't match a file.
			for ($i = 0; $i <= $lastIndex; $i++) {
				$candidateIsDirectory = $i < $lastIndex || $isDirectory;
				if ($folderOnly && !$candidateIsDirectory) {
					continue;
				}

				$candidate = $anchored
					? implode('/', array_slice($segments, 0, $i + 1))
					: $segments[$i];

				if (fnmatch($pattern, $candidate, FNM_PATHNAME)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The admin list, falling back to the defaults only when it has never been saved.
	 *
	 * @return list<string>
	 */
	public static function adminPatterns(IAppConfig $appConfig): array {
		return self::normalize($appConfig->getValueArray(Application::APP_ID, self::CONFIG_KEY, self::DEFAULT_PATTERNS));
	}

	/**
	 * @return list<string>
	 */
	public static function userPatterns(IUserConfig $userConfig, string $userId): array {
		return self::normalize($userConfig->getValueArray($userId, Application::APP_ID, self::CONFIG_KEY, []));
	}
}
