<?php

declare(strict_types=1);

namespace OCA\GitCloud\Service;

/**
 * The single place this app starts a subprocess. Always invoked with an argv array
 * rather than a command string, so no shell is involved and no argument ever needs
 * escaping; stdout and stderr are captured together.
 *
 * Static and non-injected, following the existing GitArchitecture::detect() /
 * BundledGitBinary / WorkingTree::contains() convention for shared helpers with no
 * state of their own - which also keeps it out of the constructors of VcsService and
 * GitStaticBinaryService, both of which are directly instantiated across the test
 * suite. Previously both classes carried their own near-verbatim copy of this (the
 * latter's own comment admitted as much), so failure handling, pipe draining and
 * output trimming could drift apart between them.
 */
class ProcessRunner {
	/**
	 * Only *trailing* whitespace is trimmed: `git status --porcelain`'s leading
	 * status-code column can itself be a space (e.g. " M" for "modified, not
	 * staged"), which a full trim() would silently eat from the first line.
	 *
	 * `stdout` is stdout alone, byte for byte, for the few callers that need git's exact
	 * output (a raw commit object, whose message ends in a newline) rather than the
	 * combined, trimmed `output` meant for messages and logs.
	 *
	 * @param list<string> $argv
	 * @param string|null $cwd Working directory, or null to inherit the current one.
	 * @return array{success: bool, output: string, stdout?: string}
	 */
	public static function run(array $argv, ?string $cwd = null): array {
		// Suppressed: a failure here is deliberately captured via error_get_last() in
		// describeFailure() rather than left to leak as PHP's own warning, so the real
		// reason reaches the caller's error message instead of being discarded.
		error_clear_last();
		$process = @proc_open(
			$argv,
			[
				1 => ['pipe', 'w'],
				2 => ['pipe', 'w'],
			],
			$pipes,
			$cwd,
		);

		if (!is_resource($process)) {
			return ['success' => false, 'output' => self::describeFailure($argv[0] ?? 'process')];
		}

		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exitCode = proc_close($process);

		return ['success' => $exitCode === 0, 'output' => rtrim($stdout . "\n" . $stderr), 'stdout' => (string)$stdout];
	}

	/**
	 * Builds a real message for a failed proc_open() (a cwd that vanished mid-request,
	 * a missing binary, a process/resource limit, permissions, ...) out of PHP's own
	 * last-error state, instead of a generic "something went wrong" placeholder.
	 *
	 * $executable is named so a failure to start `tar` doesn't report itself as a git
	 * failure - run() clears the last error immediately before its proc_open(), so this
	 * always reflects that call and never a stale, unrelated warning.
	 */
	private static function describeFailure(string $executable): string {
		$lastError = error_get_last();

		return sprintf('Unable to start the %s process: %s', basename($executable), $lastError['message'] ?? 'unknown error');
	}
}
