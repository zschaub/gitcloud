<?php

declare(strict_types=1);

namespace OCA\GitCloud\Service;

use OCA\GitCloud\Activity\ActivityPublisher;
use OCA\GitCloud\AppInfo\Application;
use OCA\GitCloud\Db\Snapshot;
use OCA\GitCloud\Db\SnapshotMapper;
use OCA\GitCloud\Db\Tag;
use OCA\GitCloud\Db\TagMapper;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\IAppConfig;
use OCP\IDateTimeZone;
use Psr\Log\LoggerInterface;

/**
 * Every Git operation GitCloud performs. Shells out to a real `git` executable (see
 * resolveGitBinary()) against a repository stored beside the user's `files` directory
 * rather than inside it (see resolveGitDirectory()), and records what it did as
 * `gitcloud_snapshots` rows so the dashboard can list and roll back to them.
 */
class VcsService {
	private LoggerInterface $logger;
	private SnapshotMapper $snapshotMapper;
	private ITimeFactory $timeFactory;
	private ?IAppManager $appManager;
	private ?IAppConfig $appConfig;
	private ?IDateTimeZone $dateTimeZone;
	private ?TagMapper $tagMapper;
	private ?ActivityPublisher $activityPublisher;
	private ?bool $gitAvailable = null;
	/** @var Snapshot[] */
	private array $snapshotCache = [];
	private ?string $snapshotCacheUserId = null;
	private string|false|null $resolvedGitBinary = null;

	/**
	 * Name of the per-user directory holding GitCloud's Git repository, resolved by
	 * resolveGitDirectory() as a sibling of the user's "files" directory.
	 */
	public const GIT_DIRECTORY_NAME = 'gitcloud';

	/**
	 * Legacy location of that repository, inside the user's own files directory, used
	 * by every release up to and including 0.2.7. Kept so the one-time repair step can
	 * still find and relocate an existing repository.
	 */
	public const LEGACY_GIT_DIRECTORY_NAME = '.git';

	/**
	 * The kinds of change autoCommitChange() records, named the way the log lines
	 * that embed them read ("... while auto-committing a rename: ...").
	 */
	/**
	 * Git pathspec magic forcing an exact, non-glob path match. See literalPathspec().
	 */
	private const PATHSPEC_LITERAL_PREFIX = ':(literal)';

	public const AUTO_COMMIT_DELETE = 'a delete';
	public const AUTO_COMMIT_RENAME = 'a rename';
	public const AUTO_COMMIT_RESTORE = 'a restore';

	public const GIT_NOT_INSTALLED_MESSAGE = 'git is not installed on this server (the "git" binary could not be found on the PATH). Please install git and ensure it is available to the web server user.';
	public const GIT_STATIC_SELECTED_BUT_MISSING_MESSAGE = 'Static git was selected in Settings > Administration > GitCloud, but no bundled binary has been downloaded for this server yet. Download it from that settings page, or switch back to "Automatic" or "System git".';
	public const REPOSITORY_BUSY_MESSAGE = 'Another GitCloud operation is still running on your files. Please try again in a moment.';

	/**
	 * Suffix appended to the Git directory's own path to name the lock file guarding it
	 * (see withRepositoryLock()), making it a sibling of that directory rather than a
	 * file inside it.
	 */
	private const LOCK_FILE_SUFFIX = '.lock';

	/**
	 * How long a request waits for the repository lock before giving up with
	 * REPOSITORY_BUSY_MESSAGE, and how often it re-checks while waiting. Long enough to
	 * absorb a burst of sync-client uploads, short enough not to hold a PHP worker.
	 */
	private const LOCK_TIMEOUT_SECONDS = 10.0;
	private const LOCK_RETRY_INTERVAL_MICROSECONDS = 50000;

	/**
	 * Caps on how much of git's own output summariseGitOutput() forwards to the user.
	 */
	private const MAX_ERROR_OUTPUT_LINES = 3;
	private const MAX_ERROR_OUTPUT_LENGTH = 400;

	/**
	 * Longest commit message that fits `gitcloud_snapshots`.`message`, which
	 * Version000102Date20260704120000 declares as a 4000-character string column.
	 * Enforced at the API boundary (ApiController::commitChanges) so a user-supplied
	 * message is rejected before any git work happens, and applied as a last-resort
	 * truncation in createSnapshotRecord() so no generated message can ever make the
	 * insert throw after git has already committed.
	 */
	public const MAX_COMMIT_MESSAGE_LENGTH = 4000;

	/** getSnapshotDiff(): what a snapshot changed relative to the file's previous snapshot. */
	public const DIFF_AGAINST_PARENT = 'parent';
	/** getSnapshotDiff(): what rolling the file back to a snapshot would change on disk. */
	public const DIFF_AGAINST_CURRENT = 'current';

	/**
	 * Longest diff, in bytes, returned to the dashboard. Anything longer is cut at a line
	 * boundary and flagged as truncated: the History drawer is a preview, not a full
	 * diff viewer, and an unbounded diff of a large file would otherwise be shipped to
	 * the browser and rendered line by line.
	 */
	public const MAX_DIFF_LENGTH = 200000;

	/** getDirectorySnapshots(): most snapshot rows returned for one folder's rollback timeline. */
	public const MAX_DIRECTORY_TIMELINE_ENTRIES = 500;

	/** The longest label a named snapshot can have, in characters. */
	public const MAX_LABEL_LENGTH = 100;

	/**
	 * exportDirectoryWithHistory(): most commits one export replays. Each costs three git
	 * processes, all run under the repository lock, so this also bounds how long an
	 * export can hold up the user's other GitCloud operations.
	 */
	public const MAX_EXPORT_COMMITS = 5000;

	/**
	 * exportDirectoryWithHistory(): largest export, in bytes, before it is zipped - the
	 * folder's last committed content plus its packed history.
	 */
	public const MAX_EXPORT_SIZE = 1073741824;

	/** exportDirectoryWithHistory(): the branch the exported history is written to. */
	private const EXPORT_BRANCH = 'main';

	/** exportDirectoryWithHistory(): zip and top-level folder name when the root is exported. */
	private const EXPORT_ROOT_NAME = 'gitcloud-export';

	/** getWorkingTreeChanges(): the file differs from its last commit and has a text diff. */
	public const WORKING_TREE_TEXT = 'text';
	/** getWorkingTreeChanges(): the file differs from its last commit, but not as text. */
	public const WORKING_TREE_BINARY = 'binary';
	/** getWorkingTreeChanges(): the file matches its last commit. */
	public const WORKING_TREE_UNCHANGED = 'unchanged';

	/** How much of an untracked file is checked for a NUL byte - the same amount git checks. */
	private const BINARY_SNIFF_LENGTH = 8000;

	/**
	 * $appManager, $appConfig, $dateTimeZone, $tagMapper and $activityPublisher are nullable/optional (rather than required) so every
	 * existing direct `new VcsService(...)` call site - in tests, which don't care about
	 * bundled-binary resolution or the configured git binary mode - keeps working
	 * unchanged. Nextcloud's DI container still injects the real services for
	 * production use regardless of the default, since it resolves constructor
	 * parameters by type hint rather than by whether one is optional.
	 */
	public function __construct(LoggerInterface $logger, SnapshotMapper $snapshotMapper, ITimeFactory $timeFactory, ?IAppManager $appManager = null, ?IAppConfig $appConfig = null, ?IDateTimeZone $dateTimeZone = null, ?TagMapper $tagMapper = null, ?ActivityPublisher $activityPublisher = null) {
		$this->logger = $logger;
		$this->snapshotMapper = $snapshotMapper;
		$this->timeFactory = $timeFactory;
		$this->appManager = $appManager;
		$this->appConfig = $appConfig;
		$this->dateTimeZone = $dateTimeZone;
		$this->tagMapper = $tagMapper;
		$this->activityPublisher = $activityPublisher;
	}

	/**
	 * Checks, without shelling out, whether a "git" executable exists anywhere on the
	 * current PATH. Cached per-instance since VcsService is constructed fresh per request.
	 */
	private function isGitAvailable(): bool {
		if ($this->gitAvailable !== null) {
			return $this->gitAvailable;
		}

		$pathEnv = getenv('PATH');
		if ($pathEnv === false || $pathEnv === '') {
			return $this->gitAvailable = false;
		}

		foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
			if ($dir !== '' && is_executable($dir . '/git')) {
				return $this->gitAvailable = true;
			}
		}

		return $this->gitAvailable = false;
	}

	/**
	 * Resolves which git executable to invoke, according to the admin-configured
	 * "git binary mode" (Settings > Administration > GitCloud, appconfig key
	 * git_binary_mode, default "auto"):
	 *   - "system": always use a system "git" found on PATH, ignoring any bundled binary.
	 *   - "static": always use the bundled static binary, even if a system git also
	 *     exists; false (never falls back) if no bundled binary is present.
	 *   - "auto" (default, and the only behavior prior to this setting's introduction):
	 *     prefer a bundled static binary matching this server's architecture if one was
	 *     fetched into bin/<arch>/git (see the companion gitcloud-git-static project),
	 *     otherwise fall back to a system "git" on PATH.
	 * Cached per-instance like isGitAvailable().
	 */
	private function resolveGitBinary(): string|false {
		if ($this->resolvedGitBinary !== null) {
			return $this->resolvedGitBinary;
		}

		$mode = $this->getGitBinaryMode();

		if ($mode === 'system') {
			return $this->resolvedGitBinary = ($this->isGitAvailable() ? 'git' : false);
		}

		$bundled = $this->findBundledGitBinary();

		if ($mode === 'static') {
			return $this->resolvedGitBinary = $bundled;
		}

		if ($bundled !== false) {
			return $this->resolvedGitBinary = $bundled;
		}

		return $this->resolvedGitBinary = ($this->isGitAvailable() ? 'git' : false);
	}

	/**
	 * The start of every git argv: the binary resolveGitBinary() picked, or false if none.
	 * The bundled static binary also gets `--exec-path` set to its own directory. Some
	 * built-ins start another git process - `repack` runs `pack-objects`, `commit` runs
	 * auto-maintenance - and git finds that one through its exec path, then PATH. The
	 * static build's compiled-in exec path doesn't exist at runtime, and the bundled
	 * binary is never on PATH, so without this those commands fail where there is no
	 * system git (Nextcloud AIO), and quietly run the system git where there is one.
	 * @return list<string>|false
	 */
	private function gitCommand(): array|false {
		$gitBinary = $this->resolveGitBinary();
		if ($gitBinary === false) {
			return false;
		}

		if ($gitBinary === 'git') {
			return ['git'];
		}

		return [$gitBinary, '--exec-path=' . dirname($gitBinary)];
	}

	/**
	 * Reads the admin-configured git binary mode, defaulting to "auto" both when unset
	 * and when no IAppConfig was injected at all (the same nullable-for-tests pattern
	 * as $appManager - see the constructor's docblock).
	 */
	private function getGitBinaryMode(): string {
		return $this->appConfig?->getValueString(Application::APP_ID, 'git_binary_mode', 'auto') ?? 'auto';
	}

	/**
	 * Looks for a bundled static git binary at bin/<arch>/git inside this app's own
	 * install directory. Only linux/amd64 and linux/arm64 builds are published today
	 * (see gitcloud-git-static) - any other OS/architecture, or a missing/non-executable
	 * file, is treated the same as "no bundled binary" and falls back to PATH via
	 * resolveGitBinary() (in "auto" mode; "static" mode has no fallback), never a hard
	 * failure on its own.
	 */
	private function findBundledGitBinary(): string|false {
		if ($this->appManager === null) {
			return false;
		}

		$arch = GitArchitecture::detect();
		if ($arch === null) {
			return false;
		}

		try {
			$appPath = $this->appManager->getAppPath(Application::APP_ID);
		} catch (AppPathNotFoundException) {
			return false;
		}

		return BundledGitBinary::path($appPath, $arch);
	}

	/**
	 * Reports the current git-binary configuration for the admin settings page: which
	 * mode is selected, whether system git is on PATH, whether a bundled static binary
	 * exists for this server's architecture, and which of the two actually resolves
	 * right now given the selected mode ("system", "static", or "none" if unavailable).
	 * @return array{mode: string, systemGitAvailable: bool, staticGitAvailable: bool, resolvedBinary: string}
	 */
	public function getGitBinaryStatus(): array {
		$resolved = $this->resolveGitBinary();

		return [
			'mode' => $this->getGitBinaryMode(),
			'systemGitAvailable' => $this->isGitAvailable(),
			'staticGitAvailable' => $this->findBundledGitBinary() !== false,
			'resolvedBinary' => match (true) {
				$resolved === false => 'none',
				$resolved === 'git' => 'system',
				default => 'static',
			},
		];
	}

	/**
	 * Picks the clearest "git is unavailable" message for the current situation: a
	 * dedicated message when the admin explicitly selected "static" mode but never
	 * downloaded a bundled binary (since the fix is different - download it, rather
	 * than install system git), or the original generic message otherwise.
	 */
	private function gitUnavailableMessage(): string {
		if ($this->getGitBinaryMode() === 'static' && $this->findBundledGitBinary() === false) {
			return self::GIT_STATIC_SELECTED_BUT_MISSING_MESSAGE;
		}

		return self::GIT_NOT_INSTALLED_MESSAGE;
	}

	/**
	 * Stages the given files and commits them in the Git repository rooted at $repositoryPath.
	 * Initializes the repository if it does not already exist.
	 * @param string $repositoryPath Absolute local filesystem path to the repository's working tree.
	 * @param list<array{path: string, fileId: int}> $relativeFiles Files, relative to $repositoryPath, to stage,
	 *                                                              each paired with its Nextcloud fileid.
	 * @param string $message The commit message provided by the user.
	 * @param string $userId The UID of the user performing the commit, used to record snapshot rows.
	 * @return array{success: bool, message: string}
	 */
	public function commitChanges(string $repositoryPath, array $relativeFiles, string $message, string $userId): array {
		if (empty($relativeFiles)) {
			$this->logger->warning('Attempted to commit with no files selected.');
			return ['success' => false, 'message' => 'No files selected for commitment.'];
		}

		if (trim($message) === '') {
			return ['success' => false, 'message' => 'A commit message is required.'];
		}

		if (!is_dir($repositoryPath)) {
			$this->logger->warning(sprintf('Repository path does not exist: %s', $repositoryPath));
			return ['success' => false, 'message' => 'Repository path does not exist.'];
		}

		$activity = null;
		$result = $this->withRepositoryLock($repositoryPath, function () use ($repositoryPath, $relativeFiles, $message, $userId, &$activity): array {
			$initResult = $this->ensureRepository($repositoryPath);
			if (!$initResult['success']) {
				return ['success' => false, 'message' => $initResult['message'] ?? 'Failed to initialize repository.'];
			}

			$relativeFilePaths = array_column($relativeFiles, 'path');

			$addResult = $this->runGit($repositoryPath, array_merge(['add', '--'], $this->literalPathspecs($relativeFilePaths)));
			if (!$addResult['success']) {
				$this->logger->warning(sprintf('git add failed: %s', $addResult['output']));
				return ['success' => false, 'message' => sprintf('Failed to stage files: %s', $this->summariseGitOutput($addResult['output']))];
			}

			$stagedDiffResult = $this->runGit($repositoryPath, ['diff', '--cached', '--quiet']);
			if ($stagedDiffResult['success']) {
				return $this->recordSnapshotsForAlreadyCommittedFiles($repositoryPath, $relativeFiles, $message, $userId, $activity);
			}

			$commitResult = $this->runGit($repositoryPath, ['commit', '-m', $message]);
			if (!$commitResult['success']) {
				$this->logger->info(sprintf('git commit did not succeed: %s', $commitResult['output']));
				return ['success' => false, 'message' => sprintf('Failed to commit changes: %s', $this->summariseGitOutput($commitResult['output']))];
			}

			$commitHash = $this->readHeadCommitHash($repositoryPath, 'after commit');

			foreach ($relativeFiles as $file) {
				// Chained by fileid, not path, so a file deleted and later recreated at
				// the same path (a different fileid) correctly starts a fresh history
				// chain instead of being misattributed as a continuation of the old one.
				$parentSnapshot = $this->snapshotMapper->findLatestForFileId($userId, $file['fileId']);
				$parentSnapshotId = $parentSnapshot?->getId();
				$this->createSnapshotRecord($userId, $file['path'], $commitHash, $message, $parentSnapshotId, 'committed', $file['fileId']);
			}

			$this->logger->info(sprintf('Committed %d file(s) with message: "%s"', count($relativeFiles), $message));
			$activity = static function (ActivityPublisher $publisher) use ($userId, $relativeFiles, $message, $commitHash): void {
				$publisher->commit($userId, $relativeFiles, $message, $commitHash);
			};
			return [
				'success' => true,
				'message' => 'Successfully staged and committed changes.',
			];
		});

		$this->publishActivity($activity);
		return $result;
	}

	/**
	 * Handles the "git has nothing staged" outcome of a commit. Historically this was a
	 * flat error, which stranded any file whose content already sits in git but which has
	 * no `gitcloud_snapshots` row to prove it: "Stop tracking" deliberately deletes a
	 * file's rows while leaving git history alone, so re-committing that file could never
	 * succeed again and it stayed `Uncommitted` on the dashboard forever. The same dead
	 * end is reachable whenever a commit reaches git but its snapshot row does not (a
	 * concurrent commit sweeping the staged content up, or a failed row insert).
	 *
	 * So: a file that git already tracks but GitCloud has no history for is re-linked to
	 * the current HEAD instead of being rejected. A file GitCloud *does* still have
	 * history for genuinely has nothing to commit, and keeps the original message.
	 *
	 * @param list<array{path: string, fileId: int}> $relativeFiles
	 * @param (callable(ActivityPublisher): void)|null $activity Set to the activity to publish once the lock is released.
	 * @return array{success: bool, message: string}
	 */
	private function recordSnapshotsForAlreadyCommittedFiles(string $repositoryPath, array $relativeFiles, string $message, string $userId, ?callable &$activity): array {
		$noChanges = ['success' => false, 'message' => 'No changes to commit for the selected file(s).'];

		$withoutHistory = array_values(array_filter(
			$relativeFiles,
			// The path lookup covers legacy rows predating the file_id migration, which
			// findLatestForFileId() can't see, exactly as untrackFile() already does.
			fn (array $file): bool => $this->snapshotMapper->findLatestForFileId($userId, $file['fileId']) === null
				&& $this->getSnapshotsForFile($userId, $file['path']) === [],
		));
		if ($withoutHistory === []) {
			return $noChanges;
		}

		$trackedByGit = $this->listPathsTrackedByGit($repositoryPath, array_column($withoutHistory, 'path'));
		if ($trackedByGit === []) {
			return $noChanges;
		}

		$commitHash = $this->readHeadCommitHash($repositoryPath, 'while re-linking already-committed files');
		if ($commitHash === '') {
			return $noChanges;
		}

		$recorded = [];
		foreach ($withoutHistory as $file) {
			if (!isset($trackedByGit[$file['path']])) {
				continue;
			}

			// No parent: by definition these files have no GitCloud history to chain to.
			$this->createSnapshotRecord($userId, $file['path'], $commitHash, $message, null, 'committed', $file['fileId']);
			$recorded[] = $file;
		}

		if ($recorded === []) {
			return $noChanges;
		}

		$activity = static function (ActivityPublisher $publisher) use ($userId, $recorded, $message, $commitHash): void {
			$publisher->commit($userId, $recorded, $message, $commitHash);
		};

		$this->logger->info(sprintf('Re-linked %d already-committed file(s) to GitCloud history for user %s', count($recorded), $userId));
		return [
			'success' => true,
			'message' => sprintf(
				'No file content had changed, so nothing new was committed. GitCloud is tracking %d file(s) again from their most recent commit.',
				count($recorded),
			),
		];
	}

	/**
	 * Which of $relativeFilePaths git already has in its index, as a lookup keyed by path.
	 * @param list<string> $relativeFilePaths
	 * @return array<string, true>
	 */
	private function listPathsTrackedByGit(string $repositoryPath, array $relativeFilePaths): array {
		if ($relativeFilePaths === []) {
			return [];
		}

		// -z for the same reason getFileStatuses() uses it: git otherwise quotes any
		// path containing a space, which would never match a plain relative path.
		$result = $this->runGit($repositoryPath, array_merge(['ls-files', '-z', '--'], $this->literalPathspecs($relativeFilePaths)));
		if (!$result['success']) {
			return [];
		}

		$tracked = [];
		foreach (explode("\0", $result['output']) as $path) {
			if ($path !== '') {
				$tracked[$path] = true;
			}
		}

		return $tracked;
	}

	/**
	 * Reads back the hash of the commit that was just created. A failure here is
	 * logged but not fatal: the commit itself already succeeded, and a snapshot row
	 * with an empty hash is better than losing the row entirely (rollback to such a
	 * snapshot is rejected later with a clear "no associated commit" message).
	 *
	 * @param string $context Phrase describing when this ran, e.g. "after commit".
	 */
	private function readHeadCommitHash(string $repositoryPath, string $context): string {
		$headResult = $this->runGit($repositoryPath, ['rev-parse', 'HEAD']);
		if (!$headResult['success']) {
			$this->logger->warning(sprintf('git rev-parse HEAD failed %s: %s', $context, $headResult['output']));
			return '';
		}

		return trim($headResult['output']);
	}

	/**
	 * Reacts to a GitCloud-tracked file being deleted outside GitCloud (Files app,
	 * WebDAV, sync clients, etc.) by staging its removal and auto-committing it
	 * immediately, so the repository and dashboard stay in sync with reality
	 * instead of waiting for the user's next manual commit.
	 * @return array{success: bool, message: string}
	 */
	public function autoCommitDelete(string $repositoryPath, string $relativeFilePath, int $fileId, string $userId): array {
		// The path is already missing from the working tree (Nextcloud already
		// deleted it), so `git add` on it stages the deletion exactly like `git rm`
		// would - the same staging idiom used everywhere else in this class.
		return $this->autoCommitChange(
			$repositoryPath,
			self::AUTO_COMMIT_DELETE,
			[$relativeFilePath],
			sprintf('Auto-commit: deleted %s', $relativeFilePath),
			$relativeFilePath,
			'deleted',
			$fileId,
			$userId,
			sprintf('Auto-committed deletion of %s', $relativeFilePath),
		);
	}

	/**
	 * Reacts to a GitCloud-tracked file being renamed or moved outside GitCloud by
	 * staging both the now-missing old path and the new path and auto-committing
	 * immediately. Nextcloud's rename/move has already completed on disk by the time
	 * this runs, so a literal `git mv` can't operate on the old location anymore;
	 * staging both paths together lets git's own similarity-based rename detection
	 * record it as a rename in the commit, which is the correct git-native equivalent.
	 * @return array{success: bool, message: string}
	 */
	public function autoCommitRename(string $repositoryPath, string $oldRelativePath, string $newRelativePath, int $fileId, string $userId): array {
		return $this->autoCommitChange(
			$repositoryPath,
			self::AUTO_COMMIT_RENAME,
			[$oldRelativePath, $newRelativePath],
			sprintf('Auto-commit: renamed %s to %s', $oldRelativePath, $newRelativePath),
			$newRelativePath,
			'committed',
			$fileId,
			$userId,
			sprintf('Auto-committed rename of %s to %s', $oldRelativePath, $newRelativePath),
		);
	}

	/**
	 * Reacts to a GitCloud-tracked, GitCloud-deleted file being restored from
	 * Nextcloud's trash by re-staging it and auto-committing it immediately, so
	 * the repository's index and the dashboard's Deleted status stay in sync
	 * with the file actually being back on disk. Without this, the file stays
	 * missing from git's index indefinitely (GitCloud only ever finds out about
	 * a delete or restore via these listeners, never by polling), which breaks
	 * the next auto-tracked change on it - e.g. a subsequent rename fails
	 * because `autoCommitRename` stages the old path together with the new one,
	 * and git has nothing at the old path to find.
	 * @return array{success: bool, message: string}
	 */
	public function autoCommitRestore(string $repositoryPath, string $relativeFilePath, int $fileId, string $userId): array {
		return $this->autoCommitChange(
			$repositoryPath,
			self::AUTO_COMMIT_RESTORE,
			[$relativeFilePath],
			sprintf('Auto-commit: restored %s', $relativeFilePath),
			$relativeFilePath,
			// Status 'committed', not 'deleted' - this is what clears the file's prior
			// Deleted dashboard state, the same convention rollbackToSnapshot already
			// uses to clear it when a user explicitly rolls back a deleted file.
			'committed',
			$fileId,
			$userId,
			sprintf('Auto-committed restore of %s', $relativeFilePath),
		);
	}

	/**
	 * The shared body of the three autoCommit* methods above, which only ever differed
	 * in which path(s) they stage, what they call the change, and which status they
	 * record - never in the sequence itself (stage -> bail out if nothing was actually
	 * staged -> commit -> read back the hash -> record a snapshot chained by file id).
	 * Keeping that sequence in one place is what stops the three from drifting apart.
	 *
	 * @param self::AUTO_COMMIT_* $changeKind Used only to phrase messages and log lines.
	 * @param list<string> $stagePaths Paths to `git add`, relative to $repositoryPath.
	 * @param string $snapshotFilePath Path the resulting snapshot row is recorded under.
	 * @param string $successMessage Human-readable summary, without trailing punctuation.
	 * @return array{success: bool, message: string}
	 */
	private function autoCommitChange(
		string $repositoryPath,
		string $changeKind,
		array $stagePaths,
		string $commitMessage,
		string $snapshotFilePath,
		string $snapshotStatus,
		int $fileId,
		string $userId,
		string $successMessage,
	): array {
		if (!is_dir($repositoryPath) || !$this->hasRepository($repositoryPath)) {
			return ['success' => false, 'message' => 'Repository has not been initialized yet.'];
		}

		$activity = null;
		$result = $this->withRepositoryLock($repositoryPath, function () use ($repositoryPath, $changeKind, $stagePaths, $commitMessage, $snapshotFilePath, $snapshotStatus, $fileId, $userId, $successMessage, &$activity): array {
			[$stageFailure, $nothingStaged, $commitFailure] = match ($changeKind) {
				self::AUTO_COMMIT_DELETE => ['Failed to stage deletion', 'Nothing to auto-commit for the deleted file.', 'Failed to auto-commit deletion'],
				self::AUTO_COMMIT_RENAME => ['Failed to stage rename', 'Nothing to auto-commit for the renamed file.', 'Failed to auto-commit rename'],
				self::AUTO_COMMIT_RESTORE => ['Failed to stage restored file', 'Nothing to auto-commit for the restored file.', 'Failed to auto-commit restore'],
			};

			$addResult = $this->runGit($repositoryPath, array_merge(['add', '--'], $this->literalPathspecs($stagePaths)));
			if (!$addResult['success']) {
				$this->logger->warning(sprintf('git add failed while auto-committing %s: %s', $changeKind, $addResult['output']));
				return ['success' => false, 'message' => sprintf('%s: %s', $stageFailure, $this->summariseGitOutput($addResult['output']))];
			}

			$stagedDiffResult = $this->runGit($repositoryPath, ['diff', '--cached', '--quiet']);
			if ($stagedDiffResult['success']) {
				return ['success' => false, 'message' => $nothingStaged];
			}

			$commitResult = $this->runGit($repositoryPath, ['commit', '-m', $commitMessage]);
			if (!$commitResult['success']) {
				$this->logger->info(sprintf('git commit did not succeed while auto-committing %s: %s', $changeKind, $commitResult['output']));
				return ['success' => false, 'message' => sprintf('%s: %s', $commitFailure, $this->summariseGitOutput($commitResult['output']))];
			}

			$commitHash = $this->readHeadCommitHash($repositoryPath, sprintf('after auto-committing %s', $changeKind));

			$parentSnapshot = $this->snapshotMapper->findLatestForFileId($userId, $fileId);
			$this->createSnapshotRecord($userId, $snapshotFilePath, $commitHash, $commitMessage, $parentSnapshot?->getId(), $snapshotStatus, $fileId);

			$this->logger->info($successMessage);
			// A rename stages the old path first and the new one second.
			$oldPath = $changeKind === self::AUTO_COMMIT_RENAME ? $stagePaths[0] : null;
			$activity = static function (ActivityPublisher $publisher) use ($userId, $changeKind, $fileId, $snapshotFilePath, $oldPath): void {
				$publisher->autoCommit($userId, $changeKind, $fileId, $snapshotFilePath, $oldPath);
			};
			return ['success' => true, 'message' => $successMessage . '.'];
		});

		$this->publishActivity($activity);
		return $result;
	}

	/**
	 * Resolves the local filesystem path backing $userFolder, or false if it isn't on
	 * local storage or the path can't be resolved. Shared by ApiController (which wraps
	 * the false case in an error DataResponse) and the Node-event listeners (which have
	 * no request/response cycle to return one).
	 */
	public function resolveRepositoryPath(Folder $userFolder): string|false {
		$storage = $userFolder->getStorage();
		if (!$storage->isLocal()) {
			return false;
		}

		return $storage->getLocalFile($userFolder->getInternalPath());
	}

	/**
	 * Resolves the directory holding GitCloud's Git repository for the working tree at
	 * $repositoryPath. It deliberately sits *next to* the user's "files" directory rather
	 * than inside it as a `.git` folder, so it is not part of the user's Nextcloud storage
	 * at all: invisible to the Files app, WebDAV, mobile apps and sync clients, and so
	 * impossible to browse into, delete, rename or overwrite through any of them. This
	 * mirrors core's own per-user siblings of `files` (`files_trashbin`, `files_versions`,
	 * `uploads`, ...). Git is pointed at it explicitly via `--git-dir`/`--work-tree`.
	 */
	public function resolveGitDirectory(string $repositoryPath): string {
		return rtrim(dirname($repositoryPath), '/') . '/' . self::GIT_DIRECTORY_NAME;
	}

	/**
	 * Whether a GitCloud repository has been initialized for the working tree at
	 * $repositoryPath. Replaces the older `is_dir($repositoryPath . '/.git')` check
	 * from when the repository still lived inside the user's files directory.
	 */
	private function hasRepository(string $repositoryPath): bool {
		return is_dir($this->resolveGitDirectory($repositoryPath));
	}

	/**
	 * Global git flags locating the out-of-working-tree repository for $cwd. Returns an
	 * empty list when $cwd has no GitCloud repository beside it - notably for the '/' used
	 * to read system-wide identity config - so those invocations keep behaving exactly as
	 * they did when the repository lived in the working tree.
	 * @return list<string>
	 */
	private function gitLocationArgs(string $cwd): array {
		$gitDirectory = $this->resolveGitDirectory($cwd);
		if (!is_dir($gitDirectory)) {
			return [];
		}

		return ['--git-dir=' . $gitDirectory, '--work-tree=' . $cwd];
	}

	/**
	 * Wraps a working-tree-relative path in git's `:(literal)` pathspec magic, so git
	 * matches it as an exact path rather than as a glob pattern. A bare path after
	 * `--` is still a *pathspec*: `--` only stops option parsing, it does not stop
	 * wildcard matching, so a real file named `report-*.txt` (`*`, `?`, `[` and `]`
	 * are all legal Nextcloud filenames) would otherwise make git act on every
	 * sibling it happens to match. Prefixing is also safe for a path that itself
	 * begins with `:`, since git strips exactly one magic prefix.
	 */
	private function literalPathspec(string $relativeFilePath): string {
		return self::PATHSPEC_LITERAL_PREFIX . $relativeFilePath;
	}

	/**
	 * @param list<string> $relativeFilePaths
	 * @return list<string>
	 */
	private function literalPathspecs(array $relativeFilePaths): array {
		return array_values(array_map($this->literalPathspec(...), $relativeFilePaths));
	}

	/**
	 * Runs $operation while holding an exclusive lock on the user's repository, so two
	 * requests can never drive git against the same repository at once. Without this,
	 * concurrent stage->commit sequences collide on git's own `index.lock` and most of
	 * them simply fail - a routine occurrence, since a sync client uploading several
	 * files fires several auto-commit listeners at once, and those race the dashboard's
	 * own commits. The lock is held across the whole stage->commit->record sequence,
	 * not per git invocation, since it is the sequence that has to be atomic.
	 *
	 * The lock file is a sibling of the Git directory rather than a file inside it, so
	 * it survives deleteHistory() removing that directory underneath a waiter. No
	 * locked operation calls another, so there is nothing here that can self-deadlock.
	 *
	 * @template T of array{success: bool, ...}
	 * @param callable(): T $operation
	 * @return T|array{success: false, message: string}
	 */
	private function withRepositoryLock(string $repositoryPath, callable $operation): array {
		$lockPath = $this->resolveGitDirectory($repositoryPath) . self::LOCK_FILE_SUFFIX;

		// Suppressed and checked via the return value, the same convention
		// ProcessRunner::run()'s own `@proc_open` uses. Failing to open the lock file is not worth failing an
		// otherwise valid commit over, so this degrades to the previous unserialized
		// behavior rather than blocking the user outright.
		$handle = @fopen($lockPath, 'c');
		if ($handle === false) {
			$this->logger->warning(sprintf('Could not open the GitCloud lock file at %s; proceeding without a repository lock.', $lockPath));
			return $operation();
		}

		try {
			if (!$this->acquireLock($handle)) {
				$this->logger->warning(sprintf('Timed out waiting for the GitCloud repository lock at %s.', $lockPath));
				return ['success' => false, 'message' => self::REPOSITORY_BUSY_MESSAGE];
			}

			try {
				return $operation();
			} finally {
				flock($handle, LOCK_UN);
			}
		} finally {
			fclose($handle);
		}
	}

	/**
	 * Waits up to LOCK_TIMEOUT_SECONDS for an exclusive lock on $handle. Deliberately
	 * polls a non-blocking flock() rather than blocking indefinitely, so a stuck holder
	 * turns into a clear "try again" message instead of a hung request.
	 *
	 * @param resource $handle
	 */
	private function acquireLock($handle): bool {
		$deadline = microtime(true) + self::LOCK_TIMEOUT_SECONDS;
		do {
			if (flock($handle, LOCK_EX | LOCK_NB)) {
				return true;
			}

			usleep(self::LOCK_RETRY_INTERVAL_MICROSECONDS);
		} while (microtime(true) < $deadline);

		return false;
	}

	/**
	 * Condenses git's own output down to something fit for an API response. Git can be
	 * extremely verbose on failure - a failed commit prints the entire porcelain status,
	 * i.e. a listing of every untracked file the user has - and every caller forwards
	 * this straight to the dashboard. The full output is still logged untouched.
	 */
	private function summariseGitOutput(string $output): string {
		$lines = array_values(array_filter(
			array_map('trim', preg_split('/\R/', trim($output)) ?: []),
			static fn (string $line): bool => $line !== '',
		));
		if ($lines === []) {
			return 'no output';
		}

		$summary = implode(' ', array_slice($lines, 0, self::MAX_ERROR_OUTPUT_LINES));
		if (count($lines) > self::MAX_ERROR_OUTPUT_LINES || mb_strlen($summary) > self::MAX_ERROR_OUTPUT_LENGTH) {
			$summary = rtrim(mb_substr($summary, 0, self::MAX_ERROR_OUTPUT_LENGTH)) . '...';
		}

		return $summary;
	}

	/**
	 * @return array{success: bool, message?: string}
	 */
	private function ensureRepository(string $repositoryPath): array {
		if ($this->hasRepository($repositoryPath)) {
			return ['success' => true];
		}

		// `--git-dir` is passed explicitly here rather than via gitLocationArgs(), which
		// only applies once the directory exists. `--work-tree` is deliberately *not*
		// passed: combining it with `init` produces an incomplete repository (no HEAD,
		// no objects/) - verified against git 2.55.0. Every later invocation supplies
		// both flags, which is what actually binds the repository to its working tree.
		$gitDirectory = $this->resolveGitDirectory($repositoryPath);
		$initResult = $this->runGit($repositoryPath, ['--git-dir=' . $gitDirectory, 'init']);
		if (!$initResult['success']) {
			$this->logger->warning(sprintf('git init failed: %s', $initResult['output']));
			return ['success' => false, 'message' => sprintf('Failed to initialize repository: %s', $this->summariseGitOutput($initResult['output']))];
		}

		// Initializing with only `--git-dir` leaves core.bare = true. Every command
		// GitCloud runs passes an explicit `--work-tree` and works regardless, but
		// clearing it keeps a freshly initialized repository identical to one relocated
		// out of a user's files directory by the repair step.
		$this->runGitConfigSet('core.bare', 'false', $repositoryPath);

		return ['success' => true];
	}

	/**
	 * Runs a git command in $cwd without invoking a shell, avoiding any need for argument escaping.
	 * @param string[] $args
	 * @return array{success: bool, output: string, stdout?: string}
	 */
	public function runGit(string $cwd, array $args): array {
		$git = $this->gitCommand();
		if ($git === false) {
			$message = $this->gitUnavailableMessage();
			$this->logger->error('Cannot run git command: ' . $message);
			return ['success' => false, 'output' => $message];
		}

		// Git requires user identity (name/email) to be set before creating a commit.
		// If not configured, try to configure it using system git config defaults.
		// Only commands that author a commit or an annotated tag need this, so
		// read-only commands (status, diff, rev-parse, ...) skip it entirely.
		if ($args !== [] && in_array($args[0], ['commit', 'tag'], true)) {
			$configResult = $this->runGitConfigGet('user.email', $cwd);
			$configNameResult = $this->runGitConfigGet('user.name', $cwd);

			// If identity is not set locally, check for system-wide config
			if (!$configResult['success'] || trim($configResult['output']) === '') {
				$systemEmailResult = $this->runGitConfigGet('user.email', '/');
				if ($systemEmailResult['success'] && trim($systemEmailResult['output']) !== '') {
					$this->runGitConfigSet('user.email', trim($systemEmailResult['output']), $cwd);
					$configResult = ['success' => true, 'output' => trim($systemEmailResult['output'])];
				}
			}

			if (!$configNameResult['success'] || trim($configNameResult['output']) === '') {
				$systemNameResult = $this->runGitConfigGet('user.name', '/');
				if ($systemNameResult['success'] && trim($systemNameResult['output']) !== '') {
					$this->runGitConfigSet('user.name', trim($systemNameResult['output']), $cwd);
					$configNameResult = ['success' => true, 'output' => trim($systemNameResult['output'])];
				}
			}

			// If no identity is found anywhere, use defaults for Nextcloud's php-fpm user
			if ((!$configResult['success'] || trim($configResult['output']) === '')
				|| (!$configNameResult['success'] || trim($configNameResult['output']) === '')) {
				$defaultEmail = 'www-data@nextcloud.local';
				$defaultName = 'Nextcloud';

				$this->runGitConfigSet('user.email', $defaultEmail, $cwd);
				$this->runGitConfigSet('user.name', $defaultName, $cwd);
			}
		}

		// Only trailing whitespace is trimmed by ProcessRunner::run(): `git status --porcelain`'s
		// leading status-code column can itself be a space (e.g. " M" for "modified,
		// not staged"), which a full trim() would silently eat from the very first
		// line of output.
		return ProcessRunner::run(array_merge($git, $this->gitLocationArgs($cwd), $args), $cwd);
	}

	/**
	 * Runs a git config get command directly via proc_open (used during identity setup).
	 */
	public function runGitConfigGet(string $key, string $cwd): array {
		$git = $this->gitCommand();
		if ($git === false) {
			return ['success' => false, 'output' => $this->gitUnavailableMessage()];
		}

		return ProcessRunner::run(array_merge($git, $this->gitLocationArgs($cwd), ['config', '--get', $key]), $cwd);
	}

	/**
	 * Runs a git config set command directly via proc_open (used during identity setup).
	 */
	public function runGitConfigSet(string $key, string $value, string $cwd): array {
		$git = $this->gitCommand();
		if ($git === false) {
			return ['success' => false, 'output' => $this->gitUnavailableMessage()];
		}

		return ProcessRunner::run(array_merge($git, $this->gitLocationArgs($cwd), ['config', $key, $value]), $cwd);
	}

	/**
	 * Computes total size and Git status scoped to a specific set of files within
	 * the repository rooted at $repositoryPath, for the dashboard's Directory Detail view.
	 * @param string[] $relativeFilePaths
	 * @return array{success: bool, message?: string, totalSizeBytes?: int, gitStatus?: string}
	 */
	public function getDirectoryStatus(string $repositoryPath, array $relativeFilePaths): array {
		if (!is_dir($repositoryPath)) {
			$this->logger->warning(sprintf('Repository path does not exist: %s', $repositoryPath));
			return ['success' => false, 'message' => 'Repository path does not exist.'];
		}

		$totalSizeBytes = 0;
		foreach ($relativeFilePaths as $filePath) {
			// The one place in this class that builds a filesystem path by
			// concatenation. Every caller passes paths already resolved through a
			// Nextcloud Node, so nothing hostile reaches here today - the guard is so
			// that stays true if a future caller isn't as careful.
			if ($this->escapesRepository($filePath)) {
				continue;
			}

			$absolutePath = $repositoryPath . '/' . $filePath;
			if (is_file($absolutePath)) {
				$totalSizeBytes += filesize($absolutePath);
			}
		}

		$gitStatus = 'Uninitialized';
		if ($this->hasRepository($repositoryPath)) {
			if (empty($relativeFilePaths)) {
				$gitStatus = 'Clean';
			} else {
				$statusResult = $this->runGit($repositoryPath, array_merge(['status', '--porcelain', '--'], $this->literalPathspecs($relativeFilePaths)));
				$gitStatus = ($statusResult['success'] && trim($statusResult['output']) === '') ? 'Clean' : 'Modified';
			}
		}

		return [
			'success' => true,
			'totalSizeBytes' => $totalSizeBytes,
			'gitStatus' => $gitStatus,
		];
	}

	/**
	 * Whether a working-tree-relative path would resolve outside the repository -
	 * i.e. it is absolute, or contains a `..` segment.
	 */
	private function escapesRepository(string $relativeFilePath): bool {
		if (str_starts_with($relativeFilePath, '/')) {
			return true;
		}

		return in_array('..', explode('/', $relativeFilePath), true);
	}

	/**
	 * Computes each file's Modified/Unchanged status relative to HEAD, for display
	 * per-file in the dashboard's Directory Detail file list.
	 * @param string[] $relativeFilePaths
	 * @return array<string, string> Map of file path to 'Modified' or 'Unchanged'.
	 */
	public function getFileStatuses(string $repositoryPath, array $relativeFilePaths): array {
		$statuses = array_fill_keys($relativeFilePaths, 'Unchanged');

		if (empty($relativeFilePaths) || !$this->hasRepository($repositoryPath)) {
			return $statuses;
		}

		// -z gives NUL-delimited, unquoted paths; without it git quotes any path
		// containing a space or other special character (e.g. `"folder/a.txt"`),
		// which would never match a plain relative path in $statuses below.
		$statusResult = $this->runGit($repositoryPath, array_merge(['status', '--porcelain', '-z', '--'], $this->literalPathspecs($relativeFilePaths)));
		if (!$statusResult['success']) {
			return $statuses;
		}

		$entries = explode("\0", $statusResult['output']);
		for ($i = 0, $count = count($entries); $i < $count; $i++) {
			$entry = $entries[$i];
			if ($entry === '') {
				continue;
			}

			$filePath = substr($entry, 3);
			if (isset($statuses[$filePath])) {
				$statuses[$filePath] = 'Modified';
			}

			// A rename/copy ("R"/"C" in the index-status column) is followed by an
			// extra NUL-terminated field holding the old path, which has no "XY "
			// status prefix of its own — skip it so it isn't mis-parsed as a path.
			if ($entry[0] === 'R' || $entry[0] === 'C') {
				$i++;
			}
		}

		return $statuses;
	}

	/**
	 * Restores a single file to the content it had at a previously recorded snapshot,
	 * then commits the restoration and records a new snapshot row for it.
	 * @param string $repositoryPath Absolute local filesystem path to the repository's working tree.
	 * @param string $relativeFilePath Path of the file to roll back, relative to $repositoryPath.
	 * @param int $snapshotId ID of the `gitcloud_snapshots` row to restore the file to.
	 * @param string $userId The UID of the user performing the rollback.
	 * @return array{success: bool, message: string}
	 */
	public function rollbackToSnapshot(string $repositoryPath, string $relativeFilePath, int $snapshotId, string $userId): array {
		if (trim($relativeFilePath) === '') {
			$this->logger->warning('Attempted to roll back with no file selected.');
			return ['success' => false, 'message' => 'No file selected for rollback.'];
		}

		if (!is_dir($repositoryPath)) {
			$this->logger->warning(sprintf('Repository path does not exist: %s', $repositoryPath));
			return ['success' => false, 'message' => 'Repository path does not exist.'];
		}

		if (!$this->hasRepository($repositoryPath)) {
			return ['success' => false, 'message' => 'Repository has not been initialized yet.'];
		}

		try {
			$snapshot = $this->snapshotMapper->find($snapshotId, $userId);
		} catch (DoesNotExistException) {
			return ['success' => false, 'message' => 'Snapshot not found.'];
		}

		if ($snapshot->getUserId() !== $userId || $snapshot->getFilePath() !== $relativeFilePath) {
			return ['success' => false, 'message' => 'Snapshot does not match the requested file.'];
		}

		$commitHash = $snapshot->getCommitHash();
		if (trim($commitHash) === '') {
			return ['success' => false, 'message' => 'Snapshot has no associated commit to restore.'];
		}

		$activity = null;
		$result = $this->withRepositoryLock($repositoryPath, function () use ($repositoryPath, $relativeFilePath, $snapshotId, $userId, $snapshot, $commitHash, &$activity): array {
			$checkoutResult = $this->runGit($repositoryPath, ['checkout', $commitHash, '--', $this->literalPathspec($relativeFilePath)]);
			if (!$checkoutResult['success']) {
				$this->logger->warning(sprintf('git checkout failed during rollback: %s', $checkoutResult['output']));
				return ['success' => false, 'message' => sprintf('Failed to restore file: %s', $this->summariseGitOutput($checkoutResult['output']))];
			}

			$addResult = $this->runGit($repositoryPath, ['add', '--', $this->literalPathspec($relativeFilePath)]);
			if (!$addResult['success']) {
				$this->logger->warning(sprintf('git add failed during rollback: %s', $addResult['output']));
				return ['success' => false, 'message' => sprintf('Failed to stage restored file: %s', $this->summariseGitOutput($addResult['output']))];
			}

			$stagedDiffResult = $this->runGit($repositoryPath, ['diff', '--cached', '--quiet']);
			if ($stagedDiffResult['success']) {
				return ['success' => false, 'message' => 'File is already at the selected snapshot.'];
			}

			$targetLabel = $this->labelFor($userId, $commitHash);
			$message = sprintf('Roll back %s to snapshot #%d', $relativeFilePath, $snapshotId) . $this->labelSuffix($targetLabel);
			$commitResult = $this->runGit($repositoryPath, ['commit', '-m', $message]);
			if (!$commitResult['success']) {
				$this->logger->info(sprintf('git commit did not succeed during rollback: %s', $commitResult['output']));
				return ['success' => false, 'message' => sprintf('Failed to commit restored file: %s', $this->summariseGitOutput($commitResult['output']))];
			}

			$newCommitHash = $this->readHeadCommitHash($repositoryPath, 'after rollback');

			// Chained by file id, like commitChanges() and autoCommitChange(), so the new
			// row hangs off the file's real latest snapshot even if that was recorded
			// under a different path (i.e. the file has since been renamed). Falls back to
			// a path lookup only for legacy rows predating the file_id migration.
			$fileId = $snapshot->getFileId();
			$parentSnapshot = $fileId !== null
				? $this->snapshotMapper->findLatestForFileId($userId, $fileId)
				: ($this->getSnapshotsForFile($userId, $relativeFilePath)[0] ?? null);
			// Carries the fileid of the snapshot being restored forward onto the new
			// row. This also correctly handles rolling back an already-deleted file
			// (no live Node to source a fileid from), and its non-'deleted' status
			// is what clears a prior 'Deleted' dashboard state, with no special-casing.
			$this->createSnapshotRecord($userId, $relativeFilePath, $newCommitHash, $message, $parentSnapshot?->getId(), 'rolled_back', $fileId);

			$this->logger->info(sprintf('Rolled back %s to snapshot #%d', $relativeFilePath, $snapshotId));
			$activity = static function (ActivityPublisher $publisher) use ($userId, $fileId, $relativeFilePath, $snapshotId, $targetLabel): void {
				$publisher->fileRollback($userId, $fileId, $relativeFilePath, $snapshotId, $targetLabel);
			};
			return [
				'success' => true,
				'message' => sprintf('Successfully rolled back %s to the selected snapshot.', $relativeFilePath),
			];
		});

		$this->publishActivity($activity);
		return $result;
	}

	/**
	 * Names the commit behind snapshot $snapshotId, or renames it if it already has a
	 * label. A label names the whole commit, so it shows on every file's snapshot recorded
	 * with that commit, and is backed by an annotated git tag: its ref name is
	 * labelTagName($label) and its message is the label itself. Labels are unique per
	 * user by that ref name.
	 *
	 * The new tag is written before the row and the old one removed only after it, so a
	 * failure at any step leaves the previous label in place in both git and the database.
	 *
	 * @return array{success: bool, message: string, label?: string, tagName?: string}
	 */
	public function setSnapshotLabel(string $repositoryPath, int $snapshotId, string $label, string $userId): array {
		$tagMapper = $this->tagMapper;
		if ($tagMapper === null) {
			return ['success' => false, 'message' => 'Named snapshots are not available.'];
		}

		$label = trim((string)preg_replace('/\s+/u', ' ', $label));
		if ($label === '') {
			return ['success' => false, 'message' => 'A label is required.'];
		}
		if (mb_strlen($label) > self::MAX_LABEL_LENGTH) {
			return ['success' => false, 'message' => sprintf('A label can be at most %d characters long.', self::MAX_LABEL_LENGTH)];
		}

		$commitHash = $this->labelTargetCommit($repositoryPath, $snapshotId, $userId);
		if (is_array($commitHash)) {
			return $commitHash;
		}

		$activity = null;
		$result = $this->withRepositoryLock($repositoryPath, function () use ($tagMapper, $repositoryPath, $label, $commitHash, $userId, &$activity): array {
			$tagName = $this->labelTagName($repositoryPath, $label);
			if ($tagName === null) {
				return ['success' => false, 'message' => 'A label needs at least one letter or number.'];
			}

			$clash = $tagMapper->findByTagName($userId, $tagName);
			if ($clash !== null && $clash->getCommitHash() !== $commitHash) {
				return ['success' => false, 'message' => sprintf('You already have a snapshot named "%s".', $clash->getLabel())];
			}

			$existing = $tagMapper->findForCommit($userId, $commitHash);
			if ($existing !== null && $existing->getLabel() === $label && $existing->getTagName() === $tagName) {
				return ['success' => true, 'message' => sprintf('This snapshot is already named "%s".', $label), 'label' => $label, 'tagName' => $tagName];
			}

			// -f: no row uses $tagName for another commit (checked above), so a ref of that
			// name is either this commit's own tag being relabelled or a stray left behind
			// by an earlier failure, and is safe to replace.
			$tagResult = $this->runGit($repositoryPath, ['tag', '-a', '-f', '-m', $label, $tagName, $commitHash]);
			if (!$tagResult['success']) {
				$this->logger->warning(sprintf('git tag failed while naming a snapshot: %s', $tagResult['output']));
				return ['success' => false, 'message' => sprintf('Failed to name the snapshot: %s', $this->summariseGitOutput($tagResult['output']))];
			}

			$previousTagName = $existing?->getTagName();
			$previousLabel = $existing?->getLabel();
			try {
				if ($existing !== null) {
					$existing->setLabel($label);
					$existing->setTagName($tagName);
					$tagMapper->update($existing);
				} else {
					$tag = new Tag();
					$tag->setUserId($userId);
					$tag->setCommitHash($commitHash);
					$tag->setLabel($label);
					$tag->setTagName($tagName);
					$tag->setCreatedAt($this->timeFactory->getTime());
					$tagMapper->insert($tag);
				}
			} catch (\Throwable $e) {
				$this->logger->error(sprintf('Failed to save the label of commit %s: %s', $commitHash, $e->getMessage()), ['exception' => $e]);
				if ($previousTagName !== $tagName) {
					$this->deleteGitTag($repositoryPath, $tagName);
				}
				return ['success' => false, 'message' => 'Failed to save the label.'];
			}

			if ($previousTagName !== null && $previousTagName !== $tagName) {
				$this->deleteGitTag($repositoryPath, $previousTagName);
			}

			$this->logger->info(sprintf('Named commit %s "%s" (tag %s)', $commitHash, $label, $tagName));
			$activity = static function (ActivityPublisher $publisher) use ($userId, $label, $previousLabel, $commitHash): void {
				$publisher->labelSet($userId, $label, $previousLabel, $commitHash);
			};
			return [
				'success' => true,
				'message' => sprintf('Named this snapshot "%s".', $label),
				'label' => $label,
				'tagName' => $tagName,
			];
		});

		$this->publishActivity($activity);
		return $result;
	}

	/**
	 * Removes the label from the commit behind snapshot $snapshotId: its git tag, then its
	 * row. A tag already missing from git doesn't stop the row from going.
	 * @return array{success: bool, message: string}
	 */
	public function removeSnapshotLabel(string $repositoryPath, int $snapshotId, string $userId): array {
		$tagMapper = $this->tagMapper;
		if ($tagMapper === null) {
			return ['success' => false, 'message' => 'Named snapshots are not available.'];
		}

		$commitHash = $this->labelTargetCommit($repositoryPath, $snapshotId, $userId);
		if (is_array($commitHash)) {
			return $commitHash;
		}

		$activity = null;
		$result = $this->withRepositoryLock($repositoryPath, function () use ($tagMapper, $repositoryPath, $commitHash, $userId, &$activity): array {
			$existing = $tagMapper->findForCommit($userId, $commitHash);
			if ($existing === null) {
				return ['success' => false, 'message' => 'This snapshot has no label.'];
			}

			if (!$this->deleteGitTag($repositoryPath, $existing->getTagName())) {
				return ['success' => false, 'message' => 'Failed to remove the label.'];
			}

			$tagMapper->delete($existing);

			$this->logger->info(sprintf('Removed the label "%s" from commit %s', $existing->getLabel(), $commitHash));
			$removedLabel = $existing->getLabel();
			$activity = static function (ActivityPublisher $publisher) use ($userId, $removedLabel, $commitHash): void {
				$publisher->labelRemoved($userId, $removedLabel, $commitHash);
			};
			return ['success' => true, 'message' => sprintf('Removed the label "%s".', $removedLabel)];
		});

		$this->publishActivity($activity);
		return $result;
	}

	/**
	 * Each labelled commit of the user mapped to its label, for annotating snapshot lists.
	 * @return array<string, string>
	 */
	public function getLabelsByCommit(string $userId): array {
		if ($this->tagMapper === null) {
			return [];
		}

		return array_map(static fn (Tag $tag): string => $tag->getLabel(), $this->tagMapper->findAllForUser($userId));
	}

	/**
	 * The commit a label for snapshot $snapshotId would name, or an error result. The
	 * snapshot is looked up scoped to $userId, which is also the ownership check.
	 * @return string|array{success: false, message: string}
	 */
	private function labelTargetCommit(string $repositoryPath, int $snapshotId, string $userId): string|array {
		if (!is_dir($repositoryPath) || !$this->hasRepository($repositoryPath)) {
			return ['success' => false, 'message' => 'Repository has not been initialized yet.'];
		}

		try {
			$snapshot = $this->snapshotMapper->find($snapshotId, $userId);
		} catch (DoesNotExistException) {
			return ['success' => false, 'message' => 'Snapshot not found.'];
		}

		$commitHash = trim($snapshot->getCommitHash());
		if (!$this->isCommitHash($commitHash)) {
			return ['success' => false, 'message' => 'Snapshot has no associated commit to name.'];
		}

		return $commitHash;
	}

	/**
	 * The git tag name for $label, or null if it has none. Lower-cased, so two labels that
	 * differ only in case can't become refs that collide on a case-insensitive filesystem
	 * (an extracted export on macOS or Windows). Whitespace and every character git
	 * forbids in a ref become "-"; a leading "-" or ".", a trailing "." or ".lock", "..",
	 * "@{" and a bare "@" are removed. git check-ref-format has the final say.
	 */
	public function labelTagName(string $repositoryPath, string $label): ?string {
		$slug = mb_strtolower($label);
		$slug = (string)preg_replace('/[\s\x00-\x1f\x7f~^:?*\[\\\\\/]+/u', '-', $slug);
		$slug = str_replace('@{', '-', $slug);
		$slug = (string)preg_replace('/\.{2,}/', '.', $slug);
		$slug = (string)preg_replace('/-{2,}/', '-', $slug);
		do {
			$before = $slug;
			$slug = trim($slug, '-.');
			if (str_ends_with($slug, '.lock')) {
				$slug = substr($slug, 0, -strlen('.lock'));
			}
		} while ($slug !== $before);

		if ($slug === '' || preg_match('/[\p{L}\p{N}]/u', $slug) !== 1) {
			return null;
		}

		$check = $this->runGit($repositoryPath, ['check-ref-format', 'refs/tags/' . $slug]);

		return $check['success'] ? $slug : null;
	}

	/**
	 * Deletes the tag $tagName, if it exists. Returns false only if it exists and could
	 * not be deleted.
	 */
	private function deleteGitTag(string $repositoryPath, string $tagName): bool {
		$exists = $this->runGit($repositoryPath, ['rev-parse', '--verify', '--quiet', 'refs/tags/' . $tagName]);
		if (!$exists['success']) {
			return true;
		}

		$result = $this->runGit($repositoryPath, ['tag', '-d', $tagName]);
		if (!$result['success']) {
			$this->logger->warning(sprintf('git tag -d %s failed: %s', $tagName, $result['output']));
			return false;
		}

		return true;
	}

	/**
	 * The label of $commitHash, or null if it has none.
	 */
	private function labelFor(string $userId, string $commitHash): ?string {
		if ($this->tagMapper === null || !$this->isCommitHash(trim($commitHash))) {
			return null;
		}

		return $this->tagMapper->findForCommit($userId, trim($commitHash))?->getLabel();
	}

	/**
	 * ' ("<label>")' for a labelled commit, for rollback commit messages.
	 */
	private function labelSuffix(?string $label): string {
		return $label === null ? '' : sprintf(' ("%s")', $label);
	}

	/**
	 * Publishes the activity an operation set, if it set one. Called after the repository
	 * lock is released, so the lock isn't held while the Activity app writes its rows.
	 * @param (callable(ActivityPublisher): void)|null $activity
	 */
	private function publishActivity(?callable $activity): void {
		if ($activity !== null && $this->activityPublisher !== null) {
			$activity($this->activityPublisher);
		}
	}

	/**
	 * The snapshots of every file inside $directory, newest first, for the folder rollback
	 * timeline. Subfolders are included, except at the repository root, where only
	 * top-level files are, the same rule untrackDirectory() applies. Capped at
	 * MAX_DIRECTORY_TIMELINE_ENTRIES so a busy folder can't ship an unbounded list.
	 * @return list<Snapshot>
	 */
	public function getDirectorySnapshots(string $userId, string $directory): array {
		$snapshots = [];
		foreach ($this->allSnapshotsForUser($userId) as $snapshot) {
			if ($this->isUnderDirectory(ltrim($snapshot->getFilePath(), '/'), $directory)) {
				$snapshots[] = $snapshot;
				if (count($snapshots) >= self::MAX_DIRECTORY_TIMELINE_ENTRIES) {
					break;
				}
			}
		}

		return $snapshots;
	}

	/**
	 * Previews a folder rollback, read-only: the diff from the folder as it is on disk
	 * now to how it looked right after snapshot $snapshotId, i.e. exactly what
	 * rollbackDirectory() would change. Unlike getSnapshotDiff() the diff spans several
	 * files, so binary files stay in it as git's own "Binary files differ" lines rather
	 * than blanking the whole preview.
	 * @return array{success: bool, message: string, diff?: string, binary?: bool, truncated?: bool, fileCount?: int, skippedRenamed?: list<string>}
	 */
	public function getDirectoryRollbackDiff(string $repositoryPath, string $directory, int $snapshotId, string $userId): array {
		$precheck = $this->checkDirectoryRollbackTarget($repositoryPath, $directory);
		if ($precheck !== null) {
			return $precheck;
		}

		$plan = $this->planDirectoryRollback($directory, $snapshotId, $userId);
		if (!$plan['success']) {
			return ['success' => false, 'message' => $plan['message']];
		}

		$diffs = [];
		foreach ($plan['groups'] as $commitHash => $paths) {
			$result = $this->runGit($repositoryPath, array_merge(
				['diff', '--no-color', '--no-ext-diff', '--no-textconv', '-R', (string)$commitHash, '--'],
				$this->literalPathspecs($paths),
			));
			if (!$result['success']) {
				$this->logger->warning(sprintf('git diff failed previewing a folder rollback to snapshot #%d: %s', $snapshotId, $result['output']));
				return ['success' => false, 'message' => sprintf('Failed to compare the folder: %s', $this->summariseGitOutput($result['output']))];
			}
			if ($result['output'] !== '') {
				$diffs[] = $result['output'];
			}
		}

		return array_merge($this->buildDiffResult(implode("\n", $diffs), false, true), [
			'fileCount' => count($plan['targets']),
			'skippedRenamed' => $plan['skippedRenamed'],
		]);
	}

	/**
	 * Restores every tracked file inside $directory (subfolders included, except at the
	 * repository root) to how it looked right after snapshot $snapshotId, as one commit.
	 * Files first committed after that point, and files that didn't exist at it, are left
	 * alone, so a folder rollback never deletes anything. A file that has been renamed
	 * since is skipped and reported, the same limitation per-file rollback has. A file
	 * that is deleted now but existed at that point is recreated.
	 *
	 * Runs as a single locked sequence rather than calling rollbackToSnapshot() per file,
	 * since withRepositoryLock() does not nest.
	 * @return array{success: bool, message: string, restoredPaths?: list<string>, skippedRenamed?: list<string>}
	 */
	public function rollbackDirectory(string $repositoryPath, string $directory, int $snapshotId, string $userId): array {
		$precheck = $this->checkDirectoryRollbackTarget($repositoryPath, $directory);
		if ($precheck !== null) {
			return $precheck;
		}

		$plan = $this->planDirectoryRollback($directory, $snapshotId, $userId);
		if (!$plan['success']) {
			return ['success' => false, 'message' => $plan['message']];
		}

		$label = $this->directoryLabel($directory);
		$anchorLabel = $this->labelFor($userId, $plan['anchorCommitHash']);
		$labelSuffix = $this->labelSuffix($anchorLabel);

		$activity = null;
		$result = $this->withRepositoryLock($repositoryPath, function () use ($repositoryPath, $directory, $plan, $label, $anchorLabel, $labelSuffix, $snapshotId, $userId, &$activity): array {
			foreach ($plan['groups'] as $commitHash => $paths) {
				$checkoutResult = $this->runGit($repositoryPath, array_merge(['checkout', (string)$commitHash, '--'], $this->literalPathspecs($paths)));
				if (!$checkoutResult['success']) {
					$this->logger->warning(sprintf('git checkout failed during folder rollback: %s', $checkoutResult['output']));
					return ['success' => false, 'message' => sprintf('Failed to restore files: %s', $this->summariseGitOutput($checkoutResult['output']))];
				}
			}

			$allPaths = array_keys($plan['targets']);
			$addResult = $this->runGit($repositoryPath, array_merge(['add', '--'], $this->literalPathspecs($allPaths)));
			if (!$addResult['success']) {
				$this->logger->warning(sprintf('git add failed during folder rollback: %s', $addResult['output']));
				return ['success' => false, 'message' => sprintf('Failed to stage restored files: %s', $this->summariseGitOutput($addResult['output']))];
			}

			$stagedDiffResult = $this->runGit($repositoryPath, ['diff', '--cached', '--quiet']);
			if ($stagedDiffResult['success']) {
				return ['success' => false, 'message' => 'This folder is already at the selected point in time.'];
			}

			$changedResult = $this->runGit($repositoryPath, ['diff', '--cached', '--name-only', '-z']);
			$changedPaths = $changedResult['success']
				? array_values(array_filter(explode("\0", $changedResult['output']), static fn (string $path): bool => $path !== ''))
				: $allPaths;

			$message = sprintf('Roll back %s to snapshot #%d', $label, $snapshotId) . $labelSuffix;
			$commitResult = $this->runGit($repositoryPath, ['commit', '-m', $message]);
			if (!$commitResult['success']) {
				$this->logger->info(sprintf('git commit did not succeed during folder rollback: %s', $commitResult['output']));
				return ['success' => false, 'message' => sprintf('Failed to commit restored files: %s', $this->summariseGitOutput($commitResult['output']))];
			}

			$newCommitHash = $this->readHeadCommitHash($repositoryPath, 'after folder rollback');

			$restoredPaths = [];
			foreach ($changedPaths as $path) {
				$target = $plan['targets'][$path] ?? null;
				if ($target === null) {
					continue;
				}
				// Chained exactly as rollbackToSnapshot() chains a single file.
				$fileId = $target->getFileId();
				$parentSnapshot = $fileId !== null
					? $this->snapshotMapper->findLatestForFileId($userId, $fileId)
					: ($this->getSnapshotsForFile($userId, $target->getFilePath())[0] ?? null);
				$this->createSnapshotRecord($userId, $path, $newCommitHash, $message, $parentSnapshot?->getId(), 'rolled_back', $fileId);
				$restoredPaths[] = $path;
			}

			$this->logger->info(sprintf('Rolled back %d file(s) in %s to snapshot #%d', count($restoredPaths), $label, $snapshotId));
			$restoredCount = count($restoredPaths);
			$activity = static function (ActivityPublisher $publisher) use ($userId, $directory, $restoredCount, $snapshotId, $anchorLabel): void {
				$publisher->folderRollback($userId, $directory, $restoredCount, $snapshotId, $anchorLabel);
			};

			$resultMessage = sprintf('Rolled back %d file(s) in %s to the selected point in time.', count($restoredPaths), $label);
			if ($plan['skippedRenamed'] !== []) {
				$resultMessage .= sprintf(' %d renamed file(s) were skipped; roll those back individually from their History.', count($plan['skippedRenamed']));
			}

			return [
				'success' => true,
				'message' => $resultMessage,
				'restoredPaths' => $restoredPaths,
				'skippedRenamed' => $plan['skippedRenamed'],
			];
		});

		$this->publishActivity($activity);
		return $result;
	}

	/**
	 * Checks shared by getDirectoryRollbackDiff() and rollbackDirectory() before any
	 * snapshot lookup. Returns an error result, or null when the target is usable.
	 * @return array{success: false, message: string}|null
	 */
	private function checkDirectoryRollbackTarget(string $repositoryPath, string $directory): ?array {
		$trimmed = trim($directory, '/');
		if (trim($directory) === '' || ($trimmed !== '' && $this->escapesRepository($trimmed))) {
			return ['success' => false, 'message' => 'No valid folder selected.'];
		}

		if (!is_dir($repositoryPath)) {
			$this->logger->warning(sprintf('Repository path does not exist: %s', $repositoryPath));
			return ['success' => false, 'message' => 'Repository path does not exist.'];
		}

		if (!$this->hasRepository($repositoryPath)) {
			return ['success' => false, 'message' => 'Repository has not been initialized yet.'];
		}

		return null;
	}

	/**
	 * Works out what a folder rollback to snapshot $snapshotId would restore. The anchor
	 * is located by its position in the user's newest-first snapshot list rather than by
	 * its timestamp, so two snapshots recorded in the same second still have a defined
	 * order (`created_at DESC, id DESC`). Each file - identified by file id, or by path
	 * for legacy rows without one - is restored to its first snapshot at or after that
	 * position, i.e. its newest one at or before the chosen moment.
	 * @return array{success: bool, message: string, groups: array<string, list<string>>, targets: array<string, Snapshot>, skippedRenamed: list<string>, anchorCommitHash: string}
	 */
	private function planDirectoryRollback(string $directory, int $snapshotId, string $userId): array {
		$empty = ['groups' => [], 'targets' => [], 'skippedRenamed' => [], 'anchorCommitHash' => ''];
		$snapshots = array_values($this->allSnapshotsForUser($userId));

		$anchorIndex = null;
		foreach ($snapshots as $index => $snapshot) {
			if ($snapshot->getId() === $snapshotId) {
				$anchorIndex = $index;
				break;
			}
		}

		// The list is already scoped to $userId, so finding the anchor in it is also the
		// ownership check.
		if ($anchorIndex === null) {
			return ['success' => false, 'message' => 'Snapshot not found.'] + $empty;
		}

		if (!$this->isUnderDirectory(ltrim($snapshots[$anchorIndex]->getFilePath(), '/'), $directory)) {
			return ['success' => false, 'message' => 'Snapshot does not belong to this folder.'] + $empty;
		}

		$latest = [];
		$target = [];
		$targetIndex = [];
		foreach ($snapshots as $index => $snapshot) {
			$fileId = $snapshot->getFileId();
			$key = $fileId !== null ? 'id:' . $fileId : 'path:' . ltrim($snapshot->getFilePath(), '/');
			$latest[$key] ??= $snapshot;
			if ($index >= $anchorIndex && !isset($target[$key])) {
				$target[$key] = $snapshot;
				$targetIndex[$key] = $index;
			}
		}

		$targets = [];
		$chosenIndex = [];
		$skippedRenamed = [];
		foreach ($latest as $key => $current) {
			$currentPath = ltrim($current->getFilePath(), '/');
			if ($currentPath === '' || $this->escapesRepository($currentPath) || !$this->isUnderDirectory($currentPath, $directory)) {
				continue;
			}

			$snapshot = $target[$key] ?? null;
			// No snapshot at or before the chosen moment: the file is newer, leave it alone.
			// One that recorded a deletion: the file didn't exist then, and a folder
			// rollback never deletes.
			if ($snapshot === null || $snapshot->getStatus() === 'deleted') {
				continue;
			}

			if (ltrim($snapshot->getFilePath(), '/') !== $currentPath) {
				$skippedRenamed[] = $currentPath;
				continue;
			}

			if (!$this->isCommitHash(trim($snapshot->getCommitHash()))) {
				continue;
			}

			// A legacy path-keyed history and a file-id-keyed one can both land on the same
			// path; the one whose target is newer wins, so a path is never checked out twice.
			if (isset($chosenIndex[$currentPath]) && $chosenIndex[$currentPath] <= $targetIndex[$key]) {
				continue;
			}
			$targets[$currentPath] = $snapshot;
			$chosenIndex[$currentPath] = $targetIndex[$key];
		}

		if ($targets === []) {
			return [
				'success' => false,
				'message' => $skippedRenamed !== []
					? 'Every file in this folder at that point has been renamed since; roll them back individually from their History.'
					: 'No file in this folder can be restored to that point.',
			] + $empty;
		}

		ksort($targets);
		$groups = [];
		foreach ($targets as $path => $snapshot) {
			$groups[trim($snapshot->getCommitHash())][] = (string)$path;
		}
		sort($skippedRenamed);

		return [
			'success' => true,
			'message' => '',
			'groups' => $groups,
			'targets' => $targets,
			'skippedRenamed' => $skippedRenamed,
			'anchorCommitHash' => trim($snapshots[$anchorIndex]->getCommitHash()),
		];
	}

	/**
	 * Whether a repository-relative file path lies inside $directory. Subfolders count,
	 * except at the repository root ("/"), where only top-level files do - so a single
	 * folder action can never sweep up the user's entire GitCloud history at once.
	 */
	private function isUnderDirectory(string $filePath, string $directory): bool {
		$filePath = ltrim($filePath, '/');
		$trimmed = trim($directory, '/');
		if ($trimmed === '') {
			return !str_contains($filePath, '/');
		}

		return str_starts_with($filePath, $trimmed . '/');
	}

	private function directoryLabel(string $directory): string {
		$trimmed = trim($directory, '/');

		return $trimmed === '' ? '/' : $trimmed . '/';
	}

	/**
	 * Builds a unified diff for one of a file's snapshots, read-only.
	 *
	 * With DIFF_AGAINST_PARENT it shows what that snapshot changed: the file's content at
	 * its parent snapshot against its content at this one. Both sides are addressed as
	 * `<commit>:<path>` blobs rather than one pathspec, so a snapshot recorded after a
	 * rename still diffs against the content it was renamed *from* rather than showing
	 * the whole file as new, and `<commit>:<path>` is always a literal path - git never
	 * globs it. A side with no content (no parent, or a snapshot that recorded the file's
	 * deletion) diffs against git's empty tree, so a first commit reads as "everything added".
	 *
	 * With DIFF_AGAINST_CURRENT it shows what rolling back to the snapshot would do: the
	 * file as it is on disk now against its content at the snapshot, i.e. exactly the
	 * change rollbackToSnapshot() would make, with the same ownership and path checks.
	 *
	 * @param string $relativeFilePath Path of the file, relative to $repositoryPath.
	 * @param string $against One of the DIFF_AGAINST_* constants.
	 * @return array{success: bool, message: string, diff?: string, binary?: bool, truncated?: bool}
	 */
	public function getSnapshotDiff(string $repositoryPath, string $relativeFilePath, int $snapshotId, string $against, string $userId): array {
		if (!in_array($against, [self::DIFF_AGAINST_PARENT, self::DIFF_AGAINST_CURRENT], true)) {
			return ['success' => false, 'message' => 'Unknown comparison.'];
		}

		if (trim($relativeFilePath) === '' || $this->escapesRepository($relativeFilePath)) {
			return ['success' => false, 'message' => 'No valid file selected.'];
		}

		if (!$this->hasRepository($repositoryPath)) {
			return ['success' => false, 'message' => 'Repository has not been initialized yet.'];
		}

		try {
			$snapshot = $this->snapshotMapper->find($snapshotId, $userId);
		} catch (DoesNotExistException) {
			return ['success' => false, 'message' => 'Snapshot not found.'];
		}

		if ($snapshot->getUserId() !== $userId || $snapshot->getFilePath() !== $relativeFilePath) {
			return ['success' => false, 'message' => 'Snapshot does not match the requested file.'];
		}

		$commitHash = trim($snapshot->getCommitHash());
		if (!$this->isCommitHash($commitHash)) {
			return ['success' => false, 'message' => 'Snapshot has no associated commit to compare.'];
		}

		$diffArgs = ['diff', '--no-color', '--no-ext-diff', '--no-textconv'];

		if ($against === self::DIFF_AGAINST_CURRENT) {
			if ($snapshot->getStatus() === 'deleted') {
				return ['success' => false, 'message' => 'This snapshot recorded the file being deleted, so it has no content to compare against.'];
			}

			// `-R` flips git's commit->working-tree direction into working-tree->commit,
			// i.e. "what the rollback would change", which is how the confirm dialog
			// presents it.
			$result = $this->runGit($repositoryPath, array_merge($diffArgs, ['-R', $commitHash, '--', $this->literalPathspec($relativeFilePath)]));
		} else {
			$toBlob = $snapshot->getStatus() === 'deleted' ? null : $this->resolveBlob($repositoryPath, $commitHash, $relativeFilePath);
			$parent = $this->findDiffableParent($snapshot, $userId);
			$fromBlob = $parent !== null ? $this->resolveBlob($repositoryPath, trim($parent->getCommitHash()), $parent->getFilePath()) : null;

			if ($fromBlob !== null && $toBlob !== null) {
				$result = $fromBlob === $toBlob
					? ['success' => true, 'output' => '']
					: $this->runGit($repositoryPath, array_merge($diffArgs, [$fromBlob, $toBlob]));
			} elseif ($fromBlob === null && $toBlob === null) {
				$result = ['success' => true, 'output' => ''];
			} else {
				// One side has no content. Git has no virtual empty *blob* to diff a blob
				// against, but it does have a virtual empty *tree*, so this falls back to a
				// tree diff scoped to the one path that exists: everything added for a
				// first snapshot, everything removed for one that recorded a deletion.
				$emptyTree = $this->emptyTreeId($repositoryPath);
				if ($emptyTree === null) {
					return ['success' => false, 'message' => 'Failed to read the snapshot content from history.'];
				}
				$treeArgs = $toBlob !== null
					? [$emptyTree, $commitHash, '--', $this->literalPathspec($relativeFilePath)]
					: [trim($parent->getCommitHash()), $emptyTree, '--', $this->literalPathspec(ltrim($parent->getFilePath(), '/'))];
				$result = $this->runGit($repositoryPath, array_merge($diffArgs, $treeArgs));
			}
		}

		if (!$result['success']) {
			$this->logger->warning(sprintf('git diff failed for snapshot #%d: %s', $snapshotId, $result['output']));
			return ['success' => false, 'message' => sprintf('Failed to compare snapshot: %s', $this->summariseGitOutput($result['output']))];
		}

		return $this->buildDiffResult($result['output']);
	}

	/**
	 * Shared post-processing for every diff handed to the dashboard, so the History drawer
	 * and the commit dialog can't drift apart: binary detection from git's own "Binary
	 * files differ" line, and the MAX_DIFF_LENGTH cap, cut at a line boundary.
	 *
	 * @param bool $alreadyTruncated Whether the caller already had to cut its input short.
	 * @param bool $multiFile Whether $diff spans several files. A binary file then stays in
	 *                        it as git's own "Binary files differ" line instead of blanking
	 *                        the whole diff, which would hide every text file's changes too.
	 * @return array{success: bool, message: string, diff: string, binary: bool, truncated: bool}
	 */
	private function buildDiffResult(string $diff, bool $alreadyTruncated = false, bool $multiFile = false): array {
		$binary = !$multiFile && preg_match('/^Binary files .* differ$/m', $diff) === 1;
		$truncated = $alreadyTruncated;
		if (strlen($diff) > self::MAX_DIFF_LENGTH) {
			$cut = substr($diff, 0, self::MAX_DIFF_LENGTH);
			$lastNewline = strrpos($cut, "\n");
			$diff = $lastNewline !== false ? substr($cut, 0, $lastNewline) : $cut;
			$truncated = true;
		}

		return [
			'success' => true,
			'message' => $diff === '' ? 'No changes.' : '',
			'diff' => $binary ? '' : $diff,
			'binary' => $binary,
			'truncated' => $truncated,
		];
	}

	/**
	 * Classifies each file for the commit dialog's "Show changes" preview, comparing the
	 * file on disk with the last commit: `text` (has a text diff to show), `binary` (has
	 * changes, but none git would show as text) or `unchanged` (nothing to show). A file
	 * that can't be read or whose path is invalid is left out entirely.
	 *
	 * Files git already tracks are answered by one batched `git diff --numstat`, which
	 * reports `-` instead of line counts exactly when git would print "Binary files
	 * differ" - the same rule isBinaryFile() uses. Files git doesn't track yet (new
	 * files, or every file before the first commit) are `binary` if a NUL byte appears in
	 * their first 8000 bytes, which is git's own heuristic, and `text` otherwise.
	 *
	 * Read-only, so it takes no repository lock.
	 *
	 * @param list<string> $relativeFilePaths Paths relative to $repositoryPath.
	 * @return array<string, string> Path => one of the WORKING_TREE_* constants.
	 */
	public function getWorkingTreeChanges(string $repositoryPath, array $relativeFilePaths): array {
		$paths = [];
		foreach ($relativeFilePaths as $path) {
			if (trim($path) !== '' && !$this->escapesRepository($path)) {
				$paths[$path] = true;
			}
		}
		$paths = array_keys($paths);
		if ($paths === []) {
			return [];
		}

		$tracked = $this->hasHeadCommit($repositoryPath) ? $this->listPathsTrackedByGit($repositoryPath, $paths) : [];

		$kinds = [];
		$trackedPaths = array_values(array_filter($paths, static fn (string $path): bool => isset($tracked[$path])));
		if ($trackedPaths !== []) {
			// -z so a path containing a space isn't quoted; --no-renames because diff.renames
			// is on by default and a rename record has a different -z shape.
			$result = $this->runGit($repositoryPath, array_merge(
				['diff', '--numstat', '-z', '--no-renames', '--no-ext-diff', '--no-textconv', 'HEAD', '--'],
				$this->literalPathspecs($trackedPaths),
			));
			if ($result['success']) {
				foreach ($trackedPaths as $path) {
					$kinds[$path] = self::WORKING_TREE_UNCHANGED;
				}
				foreach (explode("\0", $result['output']) as $record) {
					$fields = explode("\t", $record, 3);
					if (count($fields) === 3 && isset($kinds[$fields[2]])) {
						$kinds[$fields[2]] = $fields[0] === '-' && $fields[1] === '-' ? self::WORKING_TREE_BINARY : self::WORKING_TREE_TEXT;
					}
				}
			} else {
				$this->logger->warning(sprintf('git diff --numstat failed while classifying working-tree changes: %s', $result['output']));
			}
		}

		foreach ($paths as $path) {
			if (isset($tracked[$path])) {
				continue;
			}
			$head = $this->readFileHead($repositoryPath . '/' . $path, self::BINARY_SNIFF_LENGTH);
			if ($head !== null) {
				$kinds[$path] = str_contains($head['content'], "\0") ? self::WORKING_TREE_BINARY : self::WORKING_TREE_TEXT;
			}
		}

		return $kinds;
	}

	/**
	 * A unified diff of a file on disk against its last committed content, for the commit
	 * dialog's "Show changes" preview. Same result shape as getSnapshotDiff().
	 *
	 * A file git already tracks is diffed with `git diff HEAD`. A file git doesn't track
	 * yet gets an "everything added" hunk built from its content here rather than with
	 * `git diff --no-index`, which exits 1 whenever there are differences and so can't be
	 * told apart from a real failure. Only the first MAX_DIFF_LENGTH bytes of such a file
	 * are read - commit candidates can be as large as the admin size limit allows.
	 *
	 * Read-only, so it takes no repository lock.
	 *
	 * @param string $relativeFilePath Path of the file, relative to $repositoryPath.
	 * @return array{success: bool, message: string, diff?: string, binary?: bool, truncated?: bool}
	 */
	public function getWorkingTreeDiff(string $repositoryPath, string $relativeFilePath): array {
		if (trim($relativeFilePath) === '' || $this->escapesRepository($relativeFilePath)) {
			return ['success' => false, 'message' => 'No valid file selected.'];
		}

		if ($this->hasHeadCommit($repositoryPath) && $this->listPathsTrackedByGit($repositoryPath, [$relativeFilePath]) !== []) {
			$result = $this->runGit($repositoryPath, ['diff', '--no-color', '--no-ext-diff', '--no-textconv', 'HEAD', '--', $this->literalPathspec($relativeFilePath)]);
			if (!$result['success']) {
				$this->logger->warning(sprintf('git diff failed for working-tree file %s: %s', $relativeFilePath, $result['output']));
				return ['success' => false, 'message' => sprintf('Failed to compare the file with its last commit: %s', $this->summariseGitOutput($result['output']))];
			}

			return $this->buildDiffResult($result['output']);
		}

		// One byte past the cap, so a file of exactly MAX_DIFF_LENGTH bytes isn't flagged.
		$head = $this->readFileHead($repositoryPath . '/' . $relativeFilePath, self::MAX_DIFF_LENGTH + 1);
		if ($head === null) {
			return ['success' => false, 'message' => 'The file could not be read.'];
		}

		$content = $head['content'];
		$truncated = $head['truncated'] || strlen($content) > self::MAX_DIFF_LENGTH;
		if ($truncated) {
			$content = substr($content, 0, self::MAX_DIFF_LENGTH);
		}

		if (str_contains(substr($content, 0, self::BINARY_SNIFF_LENGTH), "\0")) {
			return ['success' => true, 'message' => '', 'diff' => '', 'binary' => true, 'truncated' => false];
		}

		return $this->buildDiffResult($this->buildAddedFileHunk($content, $truncated), $truncated);
	}

	/**
	 * An "everything added" unified-diff hunk for a new file's content. When the content
	 * was cut short, its unfinished last line is dropped so the hunk ends on a whole line.
	 */
	private function buildAddedFileHunk(string $content, bool $truncated): string {
		if ($content === '') {
			return '';
		}

		$endsWithNewline = str_ends_with($content, "\n");
		if ($truncated && !$endsWithNewline) {
			// A single line longer than the cap is kept, cut short, rather than dropped.
			$lastNewline = strrpos($content, "\n");
			if ($lastNewline !== false) {
				$content = substr($content, 0, $lastNewline + 1);
				$endsWithNewline = true;
			}
		}

		$lines = explode("\n", $endsWithNewline ? substr($content, 0, -1) : $content);
		$hunk = sprintf("@@ -0,0 +1,%d @@\n", count($lines));
		foreach ($lines as $line) {
			$hunk .= '+' . $line . "\n";
		}
		if (!$endsWithNewline && !$truncated) {
			$hunk .= "\\ No newline at end of file\n";
		}

		return rtrim($hunk, "\n");
	}

	/**
	 * Whether the repository exists and has at least one commit. Checked before any git
	 * call on behalf of the commit dialog: without a repository beside the working tree,
	 * runGit() passes no --git-dir, and git would go looking for an enclosing repository.
	 */
	private function hasHeadCommit(string $repositoryPath): bool {
		if (!$this->hasRepository($repositoryPath)) {
			return false;
		}

		return $this->runGit($repositoryPath, ['rev-parse', '--verify', '--quiet', 'HEAD'])['success'];
	}

	/**
	 * Up to $length bytes from the start of a regular file, and whether there was more.
	 * Null if it isn't a readable regular file.
	 * @return array{content: string, truncated: bool}|null
	 */
	private function readFileHead(string $path, int $length): ?array {
		if (!is_file($path) || !is_readable($path)) {
			return null;
		}

		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			return null;
		}

		$content = '';
		while (!feof($handle) && strlen($content) < $length) {
			$chunk = fread($handle, $length - strlen($content));
			if ($chunk === false) {
				fclose($handle);
				return null;
			}
			$content .= $chunk;
		}
		$truncated = !feof($handle) && fread($handle, 1) !== '';
		fclose($handle);

		return ['content' => $content, 'truncated' => $truncated];
	}

	/**
	 * Whether a file's content is binary, judged by git itself at the file's most
	 * recent snapshot that still has content (a deletion snapshot has none, so it is
	 * skipped). `git diff --numstat` reports `-` instead of line counts exactly when git
	 * would print "Binary files differ", so this agrees with what getSnapshotDiff()
	 * would return - the History drawer uses it to not offer a diff in the first place.
	 * @param Snapshot[] $snapshots The file's snapshots, newest first.
	 */
	public function isBinaryFile(string $repositoryPath, array $snapshots): bool {
		if (!$this->hasRepository($repositoryPath)) {
			return false;
		}

		foreach ($snapshots as $snapshot) {
			$commitHash = trim($snapshot->getCommitHash());
			$path = ltrim($snapshot->getFilePath(), '/');
			if ($snapshot->getStatus() === 'deleted' || !$this->isCommitHash($commitHash) || $path === '' || $this->escapesRepository($path)) {
				continue;
			}

			$emptyTree = $this->emptyTreeId($repositoryPath);
			if ($emptyTree === null) {
				return false;
			}

			$result = $this->runGit($repositoryPath, ['diff', '--numstat', '--no-ext-diff', '--no-textconv', $emptyTree, $commitHash, '--', $this->literalPathspec($path)]);

			return $result['success'] && str_starts_with($result['output'], "-\t-\t");
		}

		return false;
	}

	/**
	 * The snapshot's parent, or null when there is none to diff against: no parent, a
	 * parent that recorded a deletion, or one with no usable commit hash.
	 */
	private function findDiffableParent(Snapshot $snapshot, string $userId): ?Snapshot {
		$parentId = $snapshot->getParentSnapshotId();
		if ($parentId === null) {
			return null;
		}

		try {
			$parent = $this->snapshotMapper->find($parentId, $userId);
		} catch (DoesNotExistException) {
			return null;
		}

		if ($parent->getStatus() === 'deleted' || !$this->isCommitHash(trim($parent->getCommitHash()))) {
			return null;
		}

		return $parent;
	}

	/**
	 * The blob id of $relativeFilePath at $commitHash, or null if that commit doesn't
	 * contain the path. `<commit>:<path>` takes the path literally, with no pathspec
	 * globbing, so this needs no `:(literal)` prefix.
	 */
	private function resolveBlob(string $repositoryPath, string $commitHash, string $relativeFilePath): ?string {
		$result = $this->runGit($repositoryPath, ['rev-parse', '--verify', '--quiet', $commitHash . ':' . ltrim($relativeFilePath, '/')]);
		$blob = trim($result['output']);

		return $result['success'] && $this->isCommitHash($blob) ? $blob : null;
	}

	/**
	 * The empty tree's id in this repository's hash format. Git treats the empty tree as
	 * always present, so this writes nothing to the object store.
	 */
	private function emptyTreeId(string $repositoryPath): ?string {
		$result = $this->runGit($repositoryPath, ['hash-object', '-t', 'tree', '/dev/null']);
		$tree = trim($result['output']);

		return $result['success'] && $this->isCommitHash($tree) ? $tree : null;
	}

	/**
	 * Whether $value is a full or abbreviated hex object id. Checked before any hash read
	 * back from the database is handed to git, so it can never be parsed as an option.
	 */
	private function isCommitHash(string $value): bool {
		return preg_match('/^[0-9a-f]{7,64}$/', $value) === 1;
	}

	/**
	 * Records a new snapshot row for a committed, rolled-back, or deleted file state.
	 */
	public function createSnapshotRecord(
		string $userId,
		string $filePath,
		string $commitHash,
		string $message,
		?int $parentSnapshotId,
		string $status,
		?int $fileId = null,
	): Snapshot {
		$snapshot = new Snapshot();
		$snapshot->setUserId($userId);
		$snapshot->setFilePath($filePath);
		$snapshot->setCommitHash($commitHash);
		// Last-resort guard, not the primary validation: a user-supplied message is
		// already rejected with a clear 400 at the API boundary. This covers the
		// messages GitCloud generates itself (which embed file paths, so they have no
		// fixed length either), so an over-long message can never make this insert
		// throw *after* git has already committed - which would leave the file in git
		// with no snapshot row to prove it, i.e. stranded as permanently Uncommitted.
		$snapshot->setMessage(mb_substr($message, 0, self::MAX_COMMIT_MESSAGE_LENGTH));
		$snapshot->setParentSnapshotId($parentSnapshotId);
		$snapshot->setStatus($status);
		$snapshot->setFileId($fileId);
		$snapshot->setCreatedAt($this->timeFactory->getTime());

		$this->invalidateSnapshotCache();

		return $this->snapshotMapper->insert($snapshot);
	}

	/**
	 * @return Snapshot[]
	 */
	public function getSnapshotsForFile(string $userId, string $filePath): array {
		return $this->snapshotMapper->findAllForFile($userId, $filePath);
	}

	/**
	 * Stops GitCloud from tracking a single file: deletes every snapshot row
	 * recorded for it, chained by file_id when available so a renamed file's full
	 * history is cleared regardless of which path each row was recorded under
	 * (falls back to an exact path match for legacy rows predating the file_id
	 * migration). The file itself, and any Git history already committed for it,
	 * is left untouched on disk - this only stops GitCloud's own dashboard and
	 * auto-tracking listeners (which gate on SnapshotMapper history existing via
	 * findLatestForFileId) from reacting to it further.
	 * @return array{success: bool, message: string}
	 */
	public function untrackFile(string $userId, string $relativeFilePath): array {
		$relativeFilePath = ltrim($relativeFilePath, '/');

		$snapshots = $this->snapshotMapper->findAllForFile($userId, $relativeFilePath);
		if (empty($snapshots)) {
			return ['success' => false, 'message' => sprintf('%s is not tracked by GitCloud.', $relativeFilePath)];
		}

		$fileId = $snapshots[0]->getFileId();
		if ($fileId !== null) {
			$this->snapshotMapper->deleteAllForFileId($userId, $fileId);
		} else {
			$this->snapshotMapper->deleteAllForFile($userId, $relativeFilePath);
		}

		$this->invalidateSnapshotCache();

		$this->logger->info(sprintf('Stopped tracking %s in GitCloud.', $relativeFilePath));
		return ['success' => true, 'message' => sprintf('Stopped tracking %s.', $relativeFilePath)];
	}

	/**
	 * Stops GitCloud from tracking every currently-tracked file under a directory,
	 * including nested subdirectories (mirroring how a folder delete already
	 * cascades to its tracked descendants - see GitTrackedNodeDeletedListener), by
	 * calling untrackFile() for each. The repository root ("/") is deliberately
	 * not treated the same recursive way - only files directly grouped under it
	 * are affected - so a single click can't untrack the user's entire GitCloud
	 * history at once; that's what the Personal Settings "delete all history"
	 * action is already for.
	 * @return array{success: bool, message: string}
	 */
	public function untrackDirectory(string $userId, string $directoryPath): array {
		$filesToUntrack = [];
		foreach ($this->getCommittedDirectories($userId) as $directory) {
			foreach ($directory['files'] as $filePath) {
				if ($this->isUnderDirectory($filePath, $directoryPath)) {
					$filesToUntrack[] = $filePath;
				}
			}
		}

		if (empty($filesToUntrack)) {
			return ['success' => false, 'message' => sprintf('%s is not tracked by GitCloud.', $directoryPath)];
		}

		foreach ($filesToUntrack as $filePath) {
			$this->untrackFile($userId, $filePath);
		}

		$this->logger->info(sprintf('Stopped tracking %d file(s) under %s in GitCloud.', count($filesToUntrack), $directoryPath));
		return ['success' => true, 'message' => sprintf('Stopped tracking %d file(s) in %s.', count($filesToUntrack), $directoryPath)];
	}

	/**
	 * Every snapshot row for a user, newest first, fetched at most once per user per
	 * request. A dashboard load reads the same rows from several angles (directory
	 * grouping, per-file latest status), and VcsService is constructed fresh per
	 * request, so memoizing here turns those into one query instead of one each.
	 * Invalidated by createSnapshotRecord()/untrackFile()/deleteHistory(), the only
	 * things in this class that change the rows.
	 * @return Snapshot[]
	 */
	private function allSnapshotsForUser(string $userId): array {
		if ($this->snapshotCacheUserId !== $userId) {
			$this->snapshotCache = $this->snapshotMapper->findAllForUser($userId);
			$this->snapshotCacheUserId = $userId;
		}

		return $this->snapshotCache;
	}

	private function invalidateSnapshotCache(): void {
		$this->snapshotCache = [];
		$this->snapshotCacheUserId = null;
	}

	/**
	 * Each committed path mapped to the status of its most recent snapshot, so a
	 * caller can tell "deleted outside GitCloud" from "still tracked" for every file
	 * at once instead of querying per path.
	 * @return array<string, string>
	 */
	public function getLatestStatusByFilePath(string $userId): array {
		$statuses = [];
		foreach ($this->allSnapshotsForUser($userId) as $snapshot) {
			// Newest first, so the first row seen for a path is already its latest.
			$statuses[ltrim($snapshot->getFilePath(), '/')] ??= $snapshot->getStatus();
		}

		return $statuses;
	}

	/**
	 * Groups the user's ever-committed files by directory, for the dashboard's
	 * committed-directories list. A file with no directory component (i.e. at
	 * the repository root) is grouped under "/".
	 * @return list<array{path: string, files: list<string>}>
	 */
	public function getCommittedDirectories(string $userId): array {
		$filesByDirectory = [];
		foreach ($this->allSnapshotsForUser($userId) as $snapshot) {
			$filePath = ltrim($snapshot->getFilePath(), '/');
			$filesByDirectory[$this->directoryOf($filePath)][$filePath] = true;
		}

		ksort($filesByDirectory);

		$directories = [];
		foreach ($filesByDirectory as $directory => $files) {
			$fileList = array_keys($files);
			sort($fileList);
			$directories[] = ['path' => $directory, 'files' => $fileList];
		}

		return $directories;
	}

	/**
	 * Returns the directory portion of a repository-relative file path, or "/"
	 * if the file is at the repository root.
	 */
	private function directoryOf(string $filePath): string {
		$normalized = ltrim($filePath, '/');
		$slashPos = strrpos($normalized, '/');

		return $slashPos === false ? '/' : substr($normalized, 0, $slashPos);
	}

	/**
	 * Irreversibly wipes all Git history for the repository rooted at $repositoryPath
	 * by deleting its Git directory (see resolveGitDirectory()) and reinitializing an
	 * empty repository. Working-tree files are left untouched, since $repositoryPath is
	 * the user's own Nextcloud home directory and the Git directory holds only history,
	 * not the live file content. Also removes every
	 * gitcloud_snapshots row for $userId, since their commit hashes become invalid
	 * once history is wiped.
	 *
	 * Runs under the same per-repository lock as every other git operation (see
	 * withRepositoryLock()), so a commit or rollback can no longer race a history wipe.
	 *
	 * @return array{success: bool, message: string}
	 */
	public function deleteHistory(string $repositoryPath, string $userId): array {
		if (!is_dir($repositoryPath)) {
			$this->logger->warning(sprintf('Repository path does not exist: %s', $repositoryPath));
			return ['success' => false, 'message' => 'Repository path does not exist.'];
		}

		$activity = null;
		$result = $this->withRepositoryLock($repositoryPath, function () use ($repositoryPath, $userId, &$activity): array {
			if ($this->hasRepository($repositoryPath)) {
				$gitDirectory = $this->resolveGitDirectory($repositoryPath);

				// Checked up front, before a single file is unlinked: deleting an entry needs
				// write permission on the directory containing it, so a read-only directory
				// anywhere in the tree would otherwise be discovered only part-way through a
				// CHILD_FIRST walk that had already emptied everything it could reach.
				if (!$this->canRemoveDirectoryRecursive($gitDirectory)) {
					$this->logger->error(sprintf('Cannot delete the Git directory for user %s: it is not fully writable.', $userId));
					return [
						'success' => false,
						'message' => 'Could not delete the commit history: GitCloud\'s repository directory is not writable. Your history has been left as it was.',
					];
				}

				// A partial wipe must not be reported as a success: hasRepository() is a bare
				// is_dir(), so a Git directory whose final rmdir() failed still looks present
				// and ensureRepository() below would short-circuit without reinitializing it,
				// leaving a half-deleted, unusable repository behind. Bail out *before* the
				// snapshot rows are deleted, so nothing is lost that the surviving repository
				// can no longer account for.
				if (!$this->removeDirectoryRecursive($gitDirectory)) {
					$this->logger->error(sprintf('Failed to fully delete the Git directory for user %s; history was left untouched.', $userId));
					return [
						'success' => false,
						'message' => 'Could not delete the commit history: part of GitCloud\'s repository could not be removed. Your history has been left as it was.',
					];
				}
			}

			$initResult = $this->ensureRepository($repositoryPath);
			if (!$initResult['success']) {
				return ['success' => false, 'message' => $initResult['message'] ?? 'Failed to reinitialize repository.'];
			}

			$this->snapshotMapper->deleteAllForUser($userId);
			// The git tags went with the Git directory; their rows go with them.
			$this->tagMapper?->deleteAllForUser($userId);
			$this->invalidateSnapshotCache();

			$this->logger->info(sprintf('Deleted all Git history for user %s', $userId));
			$activity = static function (ActivityPublisher $publisher) use ($userId): void {
				$publisher->historyDeleted($userId);
			};
			return ['success' => true, 'message' => 'All commit history has been permanently deleted.'];
		});

		$this->publishActivity($activity);
		return $result;
	}

	/**
	 * Creates a downloadable backup of the repository's Git history (the Git
	 * directory only - not the working tree, since the live files are already
	 * backed up by whatever backs the user's Nextcloud storage) as a gzipped
	 * tarball at a temporary path. The caller is responsible for streaming and
	 * then deleting the returned path once it's no longer needed.
	 * @return array{success: bool, path?: string, message?: string}
	 */
	public function createHistoryBackup(string $repositoryPath, string $userId): array {
		if (!is_dir($repositoryPath)) {
			$this->logger->warning(sprintf('Repository path does not exist: %s', $repositoryPath));
			return ['success' => false, 'message' => 'Repository path does not exist.'];
		}

		if (!$this->hasRepository($repositoryPath)) {
			return ['success' => false, 'message' => 'No commit history has been created yet.'];
		}

		$gitDirectory = $this->resolveGitDirectory($repositoryPath);
		$backupPath = sys_get_temp_dir() . '/gitcloud-backup-' . bin2hex(random_bytes(8)) . '.tar.gz';

		$tarResult = ProcessRunner::run(['tar', '-czf', $backupPath, '-C', dirname($gitDirectory), basename($gitDirectory)]);
		if (!$tarResult['success']) {
			@unlink($backupPath);
			$this->logger->warning(sprintf('tar failed while creating a history backup: %s', $tarResult['output']));
			return ['success' => false, 'message' => sprintf('Failed to create backup archive: %s', $this->summariseGitOutput($tarResult['output']))];
		}

		$this->logger->info(sprintf('Created a Git history backup archive for user %s', $userId));
		return ['success' => true, 'path' => $backupPath];
	}

	/**
	 * Builds a zip of one folder as an ordinary Git project: its last committed content,
	 * plus a `.git` holding only that folder's history, with the folder as the
	 * repository root. The working tree is the last *committed* content rather than the
	 * files on disk, so `git status` in the extracted folder is clean.
	 *
	 * Copying the user's repository would hand out the history of every other folder
	 * too, so a new repository is built instead (see splitDirectoryHistory()). Only git
	 * built-ins are used, because the bundled static git has no `subtree` or
	 * `filter-branch`. The caller streams and then deletes the returned zip.
	 *
	 * @param string $directory Repository-relative folder, or "/" for the whole repository.
	 * @return array{success: bool, message: string, path?: string, filename?: string}
	 */
	public function exportDirectoryWithHistory(string $repositoryPath, string $directory, string $userId): array {
		$relativeDirectory = trim($directory, '/');
		if ($relativeDirectory !== '' && $this->escapesRepository($relativeDirectory)) {
			return ['success' => false, 'message' => sprintf('Invalid folder path: %s', $directory)];
		}

		if (!$this->hasHeadCommit($repositoryPath)) {
			return ['success' => false, 'message' => 'No commit history has been created yet.'];
		}

		$workDirectory = sys_get_temp_dir() . '/gitcloud-export-' . bin2hex(random_bytes(8));
		$exportRepository = $workDirectory . '/repo';
		if (!@mkdir($exportRepository, 0700, true)) {
			$this->logger->warning(sprintf('Could not create the temporary export directory %s.', $exportRepository));
			return ['success' => false, 'message' => 'Failed to prepare the export.'];
		}

		try {
			$split = $this->withRepositoryLock(
				$repositoryPath,
				fn (): array => $this->splitDirectoryHistory($repositoryPath, $relativeDirectory, $workDirectory, $exportRepository, $userId),
			);
			if (!$split['success']) {
				return $split;
			}

			// Checked out outside the lock: from here on only the temporary repository is
			// read, and it no longer borrows anything from the user's.
			$exportGitDirectory = $exportRepository . '/.git';
			foreach ([['config', 'core.bare', 'false'], ['config', 'core.symlinks', 'false'], ['read-tree', '-u', '--reset', 'HEAD']] as $args) {
				$result = $this->runGitIn($exportGitDirectory, $exportRepository, $args);
				if (!$result['success']) {
					$this->logger->warning(sprintf('git %s failed while exporting %s: %s', $args[0], $this->directoryLabel($directory), $result['output']));
					return ['success' => false, 'message' => sprintf('Failed to export the folder: %s', $this->summariseGitOutput($result['output']))];
				}
			}

			if ($this->directorySize($exportRepository) > self::MAX_EXPORT_SIZE) {
				return ['success' => false, 'message' => $this->exportTooLargeMessage()];
			}

			$rootName = $relativeDirectory === '' ? self::EXPORT_ROOT_NAME : basename($relativeDirectory);
			$zipPath = sys_get_temp_dir() . '/gitcloud-export-' . bin2hex(random_bytes(8)) . '.zip';
			if (!$this->zipDirectory($exportRepository, $rootName, $zipPath, $this->zipEntryTime($userId))) {
				@unlink($zipPath);
				return ['success' => false, 'message' => 'Failed to create the zip archive.'];
			}
		} finally {
			$this->removeDirectoryRecursive($workDirectory);
		}

		$this->logger->info(sprintf('Exported %s with its history for user %s', $this->directoryLabel($directory), $userId));
		return ['success' => true, 'message' => 'Export created.', 'path' => $zipPath, 'filename' => $rootName . '.zip'];
	}

	/**
	 * Writes the history of $relativeDirectory ('' for the whole repository) into a new
	 * repository at $exportRepository, with that folder as its root. Runs under the
	 * repository lock, since it reads the user's object store throughout.
	 *
	 * The new repository borrows the user's objects through `objects/info/alternates`.
	 * Every commit that touched the folder is replayed in order with its tree replaced
	 * by the folder's subtree and its parent by the previous replayed commit; the rest of
	 * the raw commit object - author, committer, both dates and the message - is kept
	 * byte for byte, and written with `hash-object`, which needs neither environment
	 * variables nor stdin. A commit that leaves the folder's tree unchanged is dropped. A
	 * commit where the folder doesn't exist (it was deleted) gets git's empty tree.
	 * `repack -a -d` then copies in only the objects the new history reaches, and the
	 * alternates file is removed, so nothing from outside the folder is left behind.
	 * Before that, the user's named snapshots are carried over (see exportTags()).
	 *
	 * @return array{success: bool, message: string}
	 */
	private function splitDirectoryHistory(string $repositoryPath, string $relativeDirectory, string $workDirectory, string $exportRepository, string $userId): array {
		$revListArgs = ['rev-list', '--reverse', 'HEAD'];
		if ($relativeDirectory !== '') {
			$revListArgs = array_merge($revListArgs, ['--', $this->literalPathspec($relativeDirectory)]);
		}
		$revList = $this->runGit($repositoryPath, $revListArgs);
		if (!$revList['success']) {
			$this->logger->warning(sprintf('git rev-list failed while exporting %s: %s', $this->directoryLabel($relativeDirectory), $revList['output']));
			return ['success' => false, 'message' => sprintf('Failed to read the folder\'s history: %s', $this->summariseGitOutput($revList['output']))];
		}

		$commits = array_values(array_filter(
			array_map('trim', explode("\n", $revList['stdout'] ?? $revList['output'])),
			fn (string $line): bool => $this->isCommitHash($line),
		));
		if ($commits === []) {
			return ['success' => false, 'message' => 'This folder has no GitCloud history.'];
		}
		if (count($commits) > self::MAX_EXPORT_COMMITS) {
			return ['success' => false, 'message' => sprintf('This folder has too much history to export (more than %d commits).', self::MAX_EXPORT_COMMITS)];
		}

		$git = $this->gitCommand();
		if ($git === false) {
			return ['success' => false, 'message' => $this->gitUnavailableMessage()];
		}

		$init = ProcessRunner::run(array_merge($git, ['init', '-q', $exportRepository]), $workDirectory);
		$exportGitDirectory = $exportRepository . '/.git';
		$objectInfoDirectory = $exportGitDirectory . '/objects/info';
		if (!$init['success'] || (!is_dir($objectInfoDirectory) && !@mkdir($objectInfoDirectory, 0700, true))) {
			$this->logger->warning(sprintf('git init failed while exporting %s: %s', $this->directoryLabel($relativeDirectory), $init['output']));
			return ['success' => false, 'message' => sprintf('Failed to prepare the export: %s', $this->summariseGitOutput($init['output']))];
		}

		$alternatesPath = $objectInfoDirectory . '/alternates';
		if (@file_put_contents($alternatesPath, $this->resolveGitDirectory($repositoryPath) . '/objects' . "\n") === false) {
			return ['success' => false, 'message' => 'Failed to prepare the export.'];
		}

		$emptyTree = $this->emptyTreeId($repositoryPath);
		if ($emptyTree === null) {
			return ['success' => false, 'message' => 'Failed to prepare the export.'];
		}

		$commitObjectPath = $workDirectory . '/commit';
		$parent = null;
		$parentTree = $emptyTree;
		// Each original commit mapped to the replayed commit holding the folder as it was
		// right after it, for carrying tags over.
		$replayed = [];
		foreach ($commits as $commit) {
			// A trailing slash makes `<commit>:<path>/` resolve only a directory, so a
			// file that once had the folder's name never counts as the folder.
			$treeSpec = $relativeDirectory === '' ? $commit . '^{tree}' : $commit . ':' . $relativeDirectory . '/';
			$treeResult = $this->runGit($repositoryPath, ['rev-parse', '--verify', '--quiet', $treeSpec]);
			$tree = trim($treeResult['stdout'] ?? $treeResult['output']);
			if (!$treeResult['success'] || !$this->isCommitHash($tree)) {
				$tree = $emptyTree;
			}
			if ($tree === $parentTree) {
				// Dropped: the folder is exactly as the previous replayed commit left it.
				if ($parent !== null) {
					$replayed[$commit] = $parent;
				}
				continue;
			}

			$raw = $this->runGit($repositoryPath, ['cat-file', 'commit', $commit]);
			if (!$raw['success'] || !isset($raw['stdout'])) {
				$this->logger->warning(sprintf('git cat-file failed for %s while exporting %s: %s', $commit, $this->directoryLabel($relativeDirectory), $raw['output']));
				return ['success' => false, 'message' => sprintf('Failed to read the folder\'s history: %s', $this->summariseGitOutput($raw['output']))];
			}

			if (@file_put_contents($commitObjectPath, $this->rewriteCommitObject($raw['stdout'], $tree, $parent)) === false) {
				return ['success' => false, 'message' => 'Failed to prepare the export.'];
			}

			$written = $this->runGitIn($exportGitDirectory, null, ['hash-object', '-t', 'commit', '-w', $commitObjectPath]);
			$newCommit = trim(explode("\n", $written['stdout'] ?? $written['output'], 2)[0]);
			if (!$written['success'] || !$this->isCommitHash($newCommit)) {
				$this->logger->warning(sprintf('git hash-object failed for %s while exporting %s: %s', $commit, $this->directoryLabel($relativeDirectory), $written['output']));
				return ['success' => false, 'message' => sprintf('Failed to write the exported history: %s', $this->summariseGitOutput($written['output']))];
			}

			$parent = $newCommit;
			$parentTree = $tree;
			$replayed[$commit] = $newCommit;
		}

		if ($parent === null) {
			return ['success' => false, 'message' => 'This folder has no GitCloud history.'];
		}

		if ($this->treeSize($exportGitDirectory, $parentTree) > self::MAX_EXPORT_SIZE) {
			return ['success' => false, 'message' => $this->exportTooLargeMessage()];
		}

		$tags = $this->exportTags($repositoryPath, $exportGitDirectory, $workDirectory, $replayed, $userId);
		if (!$tags['success']) {
			return $tags;
		}

		// No reflog: it would record the server's own user and host name. symbolic-ref
		// writes one for HEAD too, so both need it switched off. `repack -n` skips
		// update-server-info, whose info/refs and objects/info/packs only serve dumb HTTP.
		foreach ([
			['-c', 'core.logAllRefUpdates=false', 'update-ref', 'refs/heads/' . self::EXPORT_BRANCH, $parent],
			['-c', 'core.logAllRefUpdates=false', 'symbolic-ref', 'HEAD', 'refs/heads/' . self::EXPORT_BRANCH],
			['repack', '-a', '-d', '-n', '-q'],
		] as $args) {
			$result = $this->runGitIn($exportGitDirectory, null, $args);
			if (!$result['success']) {
				$this->logger->warning(sprintf('git %s failed while exporting %s: %s', implode(' ', $args), $this->directoryLabel($relativeDirectory), $result['output']));
				return ['success' => false, 'message' => sprintf('Failed to write the exported history: %s', $this->summariseGitOutput($result['output']))];
			}
		}

		if (!@unlink($alternatesPath)) {
			return ['success' => false, 'message' => 'Failed to write the exported history.'];
		}

		return ['success' => true, 'message' => 'History split.'];
	}

	/**
	 * Recreates in the export each of the user's tags whose commit is part of the folder's
	 * history, pointing at the replayed commit instead. Like the commits, the raw tag
	 * object - tagger, date and message - is kept byte for byte with only its `object`
	 * line replaced, and written with `hash-object`. A tag on a commit that never touched
	 * the folder is left out. A tag missing from git, or no longer on the commit its row
	 * names, is skipped rather than failing the export.
	 *
	 * @param array<string, string> $replayed Original commit => replayed commit.
	 * @return array{success: bool, message: string}
	 */
	private function exportTags(string $repositoryPath, string $exportGitDirectory, string $workDirectory, array $replayed, string $userId): array {
		if ($this->tagMapper === null || $replayed === []) {
			return ['success' => true, 'message' => 'No tags to export.'];
		}

		$tagObjectPath = $workDirectory . '/tag';
		foreach ($this->tagMapper->findAllForUser($userId) as $commitHash => $tag) {
			$target = $replayed[$commitHash] ?? null;
			if ($target === null) {
				continue;
			}

			$ref = 'refs/tags/' . $tag->getTagName();
			$raw = $this->runGit($repositoryPath, ['cat-file', 'tag', $ref]);
			if (!$raw['success'] || !isset($raw['stdout'])) {
				$this->logger->info(sprintf('Tag %s is missing from git; leaving it out of the export.', $tag->getTagName()));
				continue;
			}

			$rewritten = $this->rewriteTagObject($raw['stdout'], $commitHash, $target);
			if ($rewritten === null) {
				$this->logger->info(sprintf('Tag %s no longer points at commit %s; leaving it out of the export.', $tag->getTagName(), $commitHash));
				continue;
			}

			if (@file_put_contents($tagObjectPath, $rewritten) === false) {
				return ['success' => false, 'message' => 'Failed to prepare the export.'];
			}

			$written = $this->runGitIn($exportGitDirectory, null, ['hash-object', '-t', 'tag', '-w', $tagObjectPath]);
			$newTag = trim(explode("\n", $written['stdout'] ?? $written['output'], 2)[0]);
			if (!$written['success'] || !$this->isCommitHash($newTag)) {
				$this->logger->warning(sprintf('git hash-object failed for tag %s: %s', $tag->getTagName(), $written['output']));
				return ['success' => false, 'message' => sprintf('Failed to write the exported history: %s', $this->summariseGitOutput($written['output']))];
			}

			$update = $this->runGitIn($exportGitDirectory, null, ['-c', 'core.logAllRefUpdates=false', 'update-ref', $ref, $newTag]);
			if (!$update['success']) {
				$this->logger->warning(sprintf('git update-ref failed for tag %s: %s', $tag->getTagName(), $update['output']));
				return ['success' => false, 'message' => sprintf('Failed to write the exported history: %s', $this->summariseGitOutput($update['output']))];
			}
		}

		return ['success' => true, 'message' => 'Tags exported.'];
	}

	/**
	 * A raw annotated tag object with its `object` line changed from $from to $to, or null
	 * if it doesn't point at commit $from. Everything else is kept exactly.
	 */
	private function rewriteTagObject(string $raw, string $from, string $to): ?string {
		$separator = strpos($raw, "\n\n");
		$header = $separator === false ? $raw : substr($raw, 0, $separator);
		$body = $separator === false ? '' : substr($raw, $separator);

		$lines = explode("\n", $header);
		if (($lines[0] ?? '') !== 'object ' . $from || ($lines[1] ?? '') !== 'type commit') {
			return null;
		}
		$lines[0] = 'object ' . $to;

		return implode("\n", $lines) . $body;
	}

	/**
	 * A raw commit object with its tree replaced by $tree and its parents by $parent
	 * (none when null). Signature headers are dropped, since a signature no longer
	 * matches the rewritten commit. Everything else is kept exactly.
	 */
	private function rewriteCommitObject(string $raw, string $tree, ?string $parent): string {
		$separator = strpos($raw, "\n\n");
		$header = $separator === false ? rtrim($raw, "\n") : substr($raw, 0, $separator);
		$body = $separator === false ? "\n" : substr($raw, $separator);

		$lines = ['tree ' . $tree];
		if ($parent !== null) {
			$lines[] = 'parent ' . $parent;
		}

		$droppingContinuation = false;
		foreach (explode("\n", $header) as $line) {
			if ($droppingContinuation && str_starts_with($line, ' ')) {
				continue;
			}
			$droppingContinuation = false;

			if (str_starts_with($line, 'tree ') || str_starts_with($line, 'parent ')) {
				continue;
			}
			if (str_starts_with($line, 'gpgsig ') || str_starts_with($line, 'gpgsig-sha256 ') || str_starts_with($line, 'mergetag ')) {
				$droppingContinuation = true;
				continue;
			}

			$lines[] = $line;
		}

		return implode("\n", $lines) . $body;
	}

	/**
	 * Runs git against the temporary export repository. runGit() can't be used for it:
	 * gitLocationArgs() would look for a GitCloud repository beside $workTree. Uses the
	 * same binary runGit() does, so the admin's git binary choice still applies.
	 * @param list<string> $args
	 * @return array{success: bool, output: string, stdout?: string}
	 */
	private function runGitIn(string $gitDirectory, ?string $workTree, array $args): array {
		$git = $this->gitCommand();
		if ($git === false) {
			return ['success' => false, 'output' => $this->gitUnavailableMessage()];
		}

		$location = ['--git-dir=' . $gitDirectory];
		if ($workTree !== null) {
			$location[] = '--work-tree=' . $workTree;
		}

		return ProcessRunner::run(array_merge($git, $location, $args), $workTree ?? $gitDirectory);
	}

	/**
	 * Total size in bytes of the blobs in $tree, as `ls-tree -r -l` reports them. Read
	 * before anything is checked out, so an oversized folder fails early.
	 */
	private function treeSize(string $gitDirectory, string $tree): int {
		$result = $this->runGitIn($gitDirectory, null, ['ls-tree', '-r', '-l', '-z', $tree]);
		if (!$result['success']) {
			return 0;
		}

		$total = 0;
		foreach (explode("\0", $result['stdout'] ?? '') as $entry) {
			// "<mode> <type> <object> <size>\t<path>"; a submodule's size is "-".
			$fields = preg_split('/\s+/', explode("\t", $entry, 2)[0]);
			if ($fields !== false && isset($fields[3]) && ctype_digit($fields[3])) {
				$total += (int)$fields[3];
			}
		}

		return $total;
	}

	private function directorySize(string $path): int {
		$total = 0;
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
		/** @var \SplFileInfo $entry */
		foreach ($iterator as $entry) {
			if ($entry->isFile() && !$entry->isLink()) {
				$total += (int)$entry->getSize();
			}
		}

		return $total;
	}

	private function exportTooLargeMessage(): string {
		return sprintf('This folder is too large to export (more than %d MB).', intdiv(self::MAX_EXPORT_SIZE, 1024 * 1024));
	}

	/**
	 * Zips $sourceDirectory into $zipPath under a top-level folder named $rootName,
	 * keeping each entry's Unix permissions so executable files stay executable.
	 * Symbolic links are skipped rather than followed, so nothing outside
	 * $sourceDirectory can end up in the archive; the export checks out with
	 * core.symlinks=false, so a committed link is a plain file there anyway.
	 *
	 * Every entry gets $entryTime (see zipEntryTime()) as its modification time.
	 */
	private function zipDirectory(string $sourceDirectory, string $rootName, string $zipPath, int $entryTime): bool {
		$zip = new \ZipArchive();
		if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
			$this->logger->warning(sprintf('Could not create the zip archive %s.', $zipPath));
			return false;
		}

		// The top-level folder has no directory of its own on disk; give it the usual
		// rwxr-xr-x rather than libzip's default, which reads as world-writable.
		$zip->addEmptyDir($rootName);
		$zip->setExternalAttributesName($rootName . '/', \ZipArchive::OPSYS_UNIX, (0040000 | 0755) << 16);
		$zip->setMtimeName($rootName . '/', $entryTime);
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($sourceDirectory, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST,
		);
		/** @var \SplFileInfo $entry */
		foreach ($iterator as $entry) {
			if ($entry->isLink()) {
				continue;
			}

			$name = $rootName . '/' . substr($entry->getPathname(), strlen($sourceDirectory) + 1);
			$added = $entry->isDir() ? $zip->addEmptyDir($name) : $zip->addFile($entry->getPathname(), $name);
			if (!$added) {
				$this->logger->warning(sprintf('Could not add %s to the zip archive.', $entry->getPathname()));
				$zip->close();
				return false;
			}
			$entryName = $name . ($entry->isDir() ? '/' : '');
			$zip->setExternalAttributesName($entryName, \ZipArchive::OPSYS_UNIX, ((int)$entry->getPerms() & 0xFFFF) << 16);
			$zip->setMtimeName($entryName, $entryTime);
		}

		if (!$zip->close()) {
			$this->logger->warning(sprintf('Could not write the zip archive %s.', $zipPath));
			return false;
		}

		return true;
	}

	/**
	 * The timestamp to give the export's zip entries so they show the export time in
	 * the user's own timezone. A zip entry's time has no timezone and unzip tools read
	 * it as local time, so - like Nextcloud's own folder downloads (OC\Streamer) - the
	 * entries carry the user's local wall-clock time. libzip turns a timestamp into that
	 * wall-clock time with the server's *system* timezone, which is usually UTC and not
	 * PHP's, so that conversion is measured (zipLocalTimeOffset()) and taken back out.
	 */
	private function zipEntryTime(string $userId): int {
		$now = $this->timeFactory->getTime();
		$userOffset = 0;
		if ($this->dateTimeZone !== null) {
			$userOffset = $this->dateTimeZone->getTimeZone($now, $userId)->getOffset(new \DateTimeImmutable('@' . (string)$now));
		}

		return $now + $userOffset - $this->zipLocalTimeOffset($now);
	}

	/**
	 * How many seconds ahead of UTC libzip's wall-clock time is for $timestamp: zips one
	 * empty directory with that time and reads the DOS time and date back out of its
	 * local file header. 0 if the probe fails, i.e. the server is assumed to be on UTC.
	 */
	private function zipLocalTimeOffset(int $timestamp): int {
		$probePath = sys_get_temp_dir() . '/gitcloud-zip-probe-' . bin2hex(random_bytes(8)) . '.zip';
		$zip = new \ZipArchive();
		if ($zip->open($probePath, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
			return 0;
		}
		$zip->addEmptyDir('probe');
		$zip->setMtimeName('probe/', $timestamp);
		$closed = $zip->close();
		$header = $closed ? @file_get_contents($probePath, false, null, 0, 14) : false;
		@unlink($probePath);
		if ($header === false || strlen($header) !== 14 || substr($header, 0, 4) !== "PK\x03\x04") {
			return 0;
		}

		/** @var array{time: int, date: int} $dos */
		$dos = unpack('vtime/vdate', $header, 10);
		$wallClock = gmmktime(
			($dos['time'] >> 11) & 0x1F,
			($dos['time'] >> 5) & 0x3F,
			($dos['time'] & 0x1F) * 2,
			($dos['date'] >> 5) & 0x0F,
			$dos['date'] & 0x1F,
			(($dos['date'] >> 9) & 0x7F) + 1980,
		);

		// DOS times have two-second resolution; real offsets are whole minutes.
		return (int)round(($wallClock - $timestamp) / 60) * 60;
	}

	/**
	 * Best-effort pre-flight for removeDirectoryRecursive(): whether every directory
	 * involved is writable, i.e. whether the removal can be expected to fully
	 * succeed. Deleting an entry needs write permission on the directory *containing*
	 * it, so this covers $path, every directory beneath it, and $path's own parent
	 * (needed to remove $path itself).
	 */
	private function canRemoveDirectoryRecursive(string $path): bool {
		if (!is_writable(dirname($path)) || !is_writable($path)) {
			return false;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);

		foreach ($iterator as $entry) {
			if ($entry->isDir() && !is_writable($entry->getPathname())) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Recursively deletes a directory and its contents, reporting whether every
	 * entry - including $path itself - was actually removed. Each unlink/rmdir is
	 * `@`-suppressed and checked via its return value rather than its warning, the
	 * same convention ProcessRunner::run()'s own `@proc_open` uses; the walk deliberately
	 * continues past a failure so the caller learns the whole outcome rather than
	 * the first problem only.
	 */
	private function removeDirectoryRecursive(string $path): bool {
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);

		$removedEverything = true;
		foreach ($iterator as $entry) {
			$removed = $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
			if (!$removed) {
				$this->logger->warning(sprintf('Could not delete %s while removing %s.', $entry->getPathname(), $path));
				$removedEverything = false;
			}
		}

		if (!@rmdir($path)) {
			$this->logger->warning(sprintf('Could not delete the directory %s.', $path));
			$removedEverything = false;
		}

		return $removedEverything;
	}

	// Future methods: getCommitHistory(path), listSnapshots() etc.
}
