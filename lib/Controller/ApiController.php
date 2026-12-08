<?php

declare(strict_types=1);

namespace OCA\GitCloud\Controller;

use OCA\GitCloud\AppInfo\Application;
use OCA\GitCloud\Db\Snapshot;
use OCA\GitCloud\Exception\FileTooLargeException;
use OCA\GitCloud\Exception\NotInWorkingTreeException;
use OCA\GitCloud\Exception\NotLocalStorageException;
use OCA\GitCloud\Service\GitStaticBinaryService;
use OCA\GitCloud\Service\IgnorePatterns;
use OCA\GitCloud\Service\VcsService;
use OCA\GitCloud\Service\WorkingTree;
use OCA\GitCloud\Settings\Admin;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\AppFramework\OCSController;
use OCP\Config\IUserConfig;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * @psalm-suppress UnusedClass
 */
class ApiController extends OCSController {
	/**
	 * Most files the commit dialog's change preview classifies at once. A larger
	 * selection (e.g. a big Files-app multi-select) gets no preview rather than a slow
	 * request; the dialog applies the same limit before asking.
	 */
	public const MAX_WORKING_TREE_PREVIEW_FILES = 50;

	/** @var list<string> */
	private array $ignorePatterns = [];

	private ?string $ignorePatternsUserId = null;

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IRootFolder $rootFolder,
		private VcsService $vcsService,
		private IAppConfig $appConfig,
		private GitStaticBinaryService $gitStaticBinaryService,
		private IUserConfig $userConfig,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Commits staged file changes using a provided message.
	 *
	 * @param list<string> $files File paths, relative to the user's storage, to stage and commit.
	 * @param string $message The commit message.
	 * @param bool $confirmed Whether the user has already confirmed committing file(s) that exceed the
	 *                        configured size limit under "warn" enforcement mode. Ignored in "block" mode,
	 *                        which always rejects an oversized file outright regardless of this flag.
	 * @return DataResponse<Http::STATUS_OK, array{status: 'success', message: string, warnings?: list<string>}|array{status: 'warning', message: string, warnings: list<string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Commit successful (status "success"), or awaiting confirmation of oversized file(s) in warn mode (status "warning", nothing committed yet).
	 * 400: Missing or invalid data, or the commit failed.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/commit')]
	public function commitChanges(array $files = [], string $message = '', bool $confirmed = false): DataResponse {
		if (empty($files) || trim($message) === '') {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing file paths or commit message.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		// Rejected here, before any git work happens: `gitcloud_snapshots`.`message` is a
		// 4000-character column, so a longer message would otherwise let git commit
		// successfully and then blow up on the snapshot insert, leaving the file in git
		// history with no row to prove it (and so stuck as Uncommitted on the dashboard).
		if (mb_strlen($message) > VcsService::MAX_COMMIT_MESSAGE_LENGTH) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('The commit message is too long (maximum %d characters).', VcsService::MAX_COMMIT_MESSAGE_LENGTH),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		$maxFileSizeMb = $this->appConfig->getValueInt(Application::APP_ID, 'max_file_size_mb', 100);
		$enforcementMode = $this->appConfig->getValueString(Application::APP_ID, 'enforcement_mode', 'block');
		$maxFileSizeBytes = $maxFileSizeMb * 1024 * 1024;

		// Ignore patterns only filter what a *folder* sweeps in: the node the user
		// selected is always committed (like `git add -f`), and a file that already
		// has GitCloud history keeps being tracked (like .gitignore).
		$userId = $this->userSession->getUser()->getUID();
		$ignorePatterns = $this->effectiveIgnorePatterns($userId);
		$trackedPaths = $ignorePatterns === [] ? [] : $this->vcsService->getLatestStatusByFilePath($userId);
		$ignoredCount = 0;

		$relativePaths = [];
		$warnings = [];
		foreach ($files as $filePath) {
			if (!is_string($filePath) || $filePath === '') {
				continue;
			}

			try {
				$node = $userFolder->get($filePath);
			} catch (NotFoundException|NotPermittedException) {
				// NotPermittedException is the other half of `OCP\Files\Folder::get()`'s
				// documented contract, and is what core throws for a traversal-shaped path
				// (a `..` segment): Folder::getFullPath() rejects it via isValidPath().
				// Core has already blocked the traversal and nothing reaches git; catching
				// it turns an uncaught-exception 500 into the same clean 400 a missing
				// file gets.
				return new DataResponse(
					[
						'status' => 'error',
						'message' => sprintf('File not found: %s', $filePath),
					],
					Http::STATUS_BAD_REQUEST,
				);
			}

			try {
				array_push(
					$relativePaths,
					...$this->collectRelativeFilePaths($node, $userFolder, $maxFileSizeBytes, $enforcementMode, $warnings, $ignorePatterns, $trackedPaths, $ignoredCount),
				);
			} catch (NotLocalStorageException $e) {
				return new DataResponse(
					[
						'status' => 'error',
						'message' => sprintf('File is not on local storage: %s', $e->getMessage()),
					],
					Http::STATUS_BAD_REQUEST,
				);
			} catch (NotInWorkingTreeException $e) {
				return new DataResponse(
					[
						'status' => 'error',
						'message' => sprintf(
							'GitCloud can only track files in your personal files - group folders, shared folders and external storages are not supported: %s',
							$e->getMessage(),
						),
					],
					Http::STATUS_BAD_REQUEST,
				);
			} catch (FileTooLargeException $e) {
				return new DataResponse(
					[
						'status' => 'error',
						'message' => sprintf('File exceeds the %d MB size limit: %s', $maxFileSizeMb, $e->getMessage()),
					],
					Http::STATUS_BAD_REQUEST,
				);
			}
		}

		if (empty($relativePaths)) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => $ignoredCount > 0
						? 'Every file in the selection matches an ignore pattern.'
						: 'No valid files were provided.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		if (!empty($warnings) && !$confirmed) {
			return new DataResponse(
				[
					'status' => 'warning',
					'message' => 'One or more files exceed the configured size limit and may not be handled correctly by Git.',
					'warnings' => $warnings,
				],
				Http::STATUS_OK,
			);
		}

		$result = $this->vcsService->commitChanges(
			$repositoryPath,
			$relativePaths,
			$message,
			$userId,
		);

		$responseData = [
			'status' => $result['success'] ? 'success' : 'error',
			'message' => $result['message'],
		];
		if ($result['success'] && !empty($warnings)) {
			$responseData['warnings'] = $warnings;
		}

		return new DataResponse(
			$responseData,
			$result['success'] ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST,
		);
	}

	/**
	 * Saves the admin-configured max file size, enforcement mode, and git binary mode.
	 *
	 * @param int $maxFileSizeMb Maximum size, in megabytes, a single file may be to be committed.
	 * @param string $enforcementMode Either "warn" or "block".
	 * @param string $gitBinaryMode Which git executable to use: "auto" (prefer bundled static git,
	 *                              fall back to system git), "system" (always use system git), or
	 *                              "static" (always use the bundled static binary).
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{status: string, message: string}, array{}>
	 *
	 * 200: Settings saved.
	 * 400: Invalid settings values.
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[ApiRoute(verb: 'POST', url: '/admin/settings')]
	public function saveAdminSettings(int $maxFileSizeMb = 0, string $enforcementMode = '', string $gitBinaryMode = 'auto'): DataResponse {
		if ($maxFileSizeMb <= 0
			|| !in_array($enforcementMode, ['warn', 'block'], true)
			|| !in_array($gitBinaryMode, ['auto', 'system', 'static'], true)
		) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Invalid max file size, enforcement mode, or git binary mode.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$this->appConfig->setValueInt(Application::APP_ID, 'max_file_size_mb', $maxFileSizeMb);
		$this->appConfig->setValueString(Application::APP_ID, 'enforcement_mode', $enforcementMode);
		$this->appConfig->setValueString(Application::APP_ID, 'git_binary_mode', $gitBinaryMode);

		return new DataResponse(
			[
				'status' => 'success',
				'message' => 'Settings saved.',
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Saves the admin ignore-pattern list, which applies to every user on top of their
	 * own list. Saving an empty list turns the built-in defaults off.
	 *
	 * @param list<string> $patterns One pattern per entry; blank entries and `#` comments are dropped.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string, patterns: list<string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{status: string, message: string}, array{}>
	 *
	 * 200: Patterns saved; the normalized list is returned.
	 * 400: Too many patterns, or a pattern is too long.
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[ApiRoute(verb: 'POST', url: '/admin/ignore-patterns')]
	public function saveAdminIgnorePatterns(array $patterns = []): DataResponse {
		$normalized = IgnorePatterns::normalize($patterns);
		$error = IgnorePatterns::validate($normalized);
		if ($error !== null) {
			return new DataResponse(['status' => 'error', 'message' => $error], Http::STATUS_BAD_REQUEST);
		}

		$this->appConfig->setValueArray(Application::APP_ID, IgnorePatterns::CONFIG_KEY, $normalized);

		return new DataResponse(
			[
				'status' => 'success',
				'message' => 'Ignore patterns saved.',
				'patterns' => $normalized,
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Saves the current user's own ignore-pattern list, applied on top of the admin list.
	 *
	 * @param list<string> $patterns One pattern per entry; blank entries and `#` comments are dropped.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string, patterns: list<string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Patterns saved; the normalized list is returned.
	 * 400: Too many patterns, or a pattern is too long.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/personal/ignore-patterns')]
	public function savePersonalIgnorePatterns(array $patterns = []): DataResponse {
		$userId = $this->getUserIdOrErrorResponse();
		if ($userId instanceof DataResponse) {
			return $userId;
		}

		$normalized = IgnorePatterns::normalize($patterns);
		$error = IgnorePatterns::validate($normalized);
		if ($error !== null) {
			return new DataResponse(['status' => 'error', 'message' => $error], Http::STATUS_BAD_REQUEST);
		}

		$this->userConfig->setValueArray($userId, Application::APP_ID, IgnorePatterns::CONFIG_KEY, $normalized);

		return new DataResponse(
			[
				'status' => 'success',
				'message' => 'Ignore patterns saved.',
				'patterns' => $normalized,
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Returns the current git-binary configuration for the admin settings page: which
	 * mode is selected, whether system git is on PATH, whether a bundled static binary
	 * is already present for this server's architecture, which of the two actually
	 * resolves right now given the selected mode, and whether a newer static git build
	 * is pinned by this version of GitCloud than the one currently installed.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{status: string, mode: string, systemGitAvailable: bool, staticGitAvailable: bool, resolvedBinary: string, architecture: string|null, installedVersion: string|null, pinnedVersion: string|null, updateAvailable: bool}, array{}>
	 *
	 * 200: Status computed and returned.
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[ApiRoute(verb: 'GET', url: '/admin/git-binary-status')]
	public function getGitBinaryStatus(): DataResponse {
		$vcsStatus = $this->vcsService->getGitBinaryStatus();
		$staticStatus = $this->gitStaticBinaryService->getStatus();

		return new DataResponse(
			[
				'status' => 'success',
				'mode' => $vcsStatus['mode'],
				'systemGitAvailable' => $vcsStatus['systemGitAvailable'],
				'staticGitAvailable' => $vcsStatus['staticGitAvailable'],
				'resolvedBinary' => $vcsStatus['resolvedBinary'],
				'architecture' => $staticStatus['architecture'],
				'installedVersion' => $staticStatus['installedVersion'],
				'pinnedVersion' => $staticStatus['pinnedVersion'],
				'updateAvailable' => $staticStatus['updateAvailable'],
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Downloads, checksum-verifies, and installs the static git binary for this
	 * server's own architecture, so an admin can opt into static git without needing
	 * shell access to run `composer fetch-git-static` themselves.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{status: string, message: string}, array{}>
	 *
	 * 200: Download and install successful.
	 * 400: The download, verification, or install failed.
	 */
	#[AuthorizedAdminSetting(settings: Admin::class)]
	#[ApiRoute(verb: 'POST', url: '/admin/download-static-git')]
	public function downloadStaticGit(): DataResponse {
		$result = $this->gitStaticBinaryService->downloadForCurrentArchitecture();

		return new DataResponse(
			[
				'status' => $result['success'] ? 'success' : 'error',
				'message' => $result['message'],
			],
			$result['success'] ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST,
		);
	}

	/**
	 * Permanently deletes the current user's Git history (the whole repository is
	 * reinitialized) and every recorded snapshot row for them. Working tree files
	 * are left untouched. This cannot be undone.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: History deleted.
	 * 400: The repository path could not be resolved, or the deletion failed.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/history/delete')]
	public function deleteHistory(): DataResponse {
		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		$result = $this->vcsService->deleteHistory($repositoryPath, $this->userSession->getUser()->getUID());

		return new DataResponse(
			[
				'status' => $result['success'] ? 'success' : 'error',
				'message' => $result['message'],
			],
			$result['success'] ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST,
		);
	}

	/**
	 * Streams a gzipped tarball of the current user's GitCloud Git history (the Git
	 * directory only, see VcsService::resolveGitDirectory()) for download, so it can
	 * be backed up somewhere outside this Nextcloud instance. Working-tree files are
	 * not included - they're already covered by whatever backs up the user's
	 * Nextcloud storage itself.
	 *
	 * @return StreamResponse<Http::STATUS_OK, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Backup archive streamed.
	 * 400: The repository path could not be resolved, or no history exists yet.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/history/backup')]
	public function downloadHistoryBackup(): StreamResponse|DataResponse {
		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		$result = $this->vcsService->createHistoryBackup($repositoryPath, $this->userSession->getUser()->getUID());
		if (!$result['success']) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => $result['message'] ?? 'Failed to create backup archive.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$backupPath = $result['path'];
		register_shutdown_function(static function () use ($backupPath): void {
			@unlink($backupPath);
		});

		return new StreamResponse($backupPath, Http::STATUS_OK, [
			'Content-Type' => 'application/gzip',
			'Content-Disposition' => sprintf('attachment; filename="gitcloud-backup-%s.tar.gz"', date('Y-m-d')),
		]);
	}

	/**
	 * Streams a zip of one folder as an ordinary Git project: its last committed content
	 * plus a `.git` holding only that folder's history, with the folder as the
	 * repository root. The history of other folders is never included.
	 *
	 * @param string $directory Directory path, as returned by GET /directories or as the Files app names it; "/" for the whole repository.
	 * @return StreamResponse<Http::STATUS_OK, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Zip archive streamed.
	 * 400: Missing or invalid folder, no history, too large, or the export failed.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/export')]
	public function exportDirectory(string $directory = ''): StreamResponse|DataResponse {
		if (trim($directory) === '') {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing directory path.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$resolved = $this->resolveDirectoryOrErrorResponse($directory);
		if ($resolved instanceof DataResponse) {
			return $resolved;
		}
		[, $repositoryPath, $relativeDirectory] = $resolved;

		$result = $this->vcsService->exportDirectoryWithHistory(
			$repositoryPath,
			$relativeDirectory,
			$this->userSession->getUser()->getUID(),
		);
		if (!$result['success'] || !isset($result['path'])) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => $result['message'],
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$zipPath = $result['path'];
		register_shutdown_function(static function () use ($zipPath): void {
			@unlink($zipPath);
		});

		$filename = $result['filename'] ?? 'gitcloud-export.zip';
		// A plain ASCII name for old clients, and the real one per RFC 6266 / 5987.
		$asciiFilename = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?? 'gitcloud-export.zip';

		return new StreamResponse($zipPath, Http::STATUS_OK, [
			'Content-Type' => 'application/zip',
			'Content-Disposition' => sprintf('attachment; filename="%s"; filename*=UTF-8\'\'%s', $asciiFilename, rawurlencode($filename)),
		]);
	}

	/**
	 * Returns live dashboard stats (file/dir counts, total size, Git status)
	 * for the current user's GitCloud repository. When $directory is given, the
	 * total size and Git status are scoped to that directory's still-existing
	 * committed files instead of the whole repository; dirCount is not meaningful
	 * for a single directory and is always 0 in that case.
	 *
	 * @param string $directory Directory path (as returned by /directories) to scope stats to; empty for the whole repository.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, fileCount: int, dirCount: int, totalSizeMb: float, gitStatus: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Status computed and returned.
	 * 400: Repository path could not be resolved or read.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/status')]
	public function getStatus(string $directory = ''): DataResponse {
		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		$userId = $this->userSession->getUser()->getUID();

		if ($directory === '') {
			$dirCount = 0;
			$existingFiles = [];
			foreach ($this->vcsService->getCommittedDirectories($userId) as $committedDirectory) {
				$directoryExistingFiles = $this->filterExistingFiles($userFolder, $committedDirectory['files']);
				if ($directoryExistingFiles === []) {
					continue;
				}

				$dirCount++;
				array_push($existingFiles, ...$directoryExistingFiles);
			}
		} else {
			$dirCount = 0;
			$existingFiles = $this->resolveExistingFilesForDirectory($userFolder, $userId, $directory);
		}

		$result = $this->vcsService->getDirectoryStatus($repositoryPath, $existingFiles);
		if (!$result['success']) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => $result['message'],
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		return new DataResponse(
			[
				'status' => 'success',
				'fileCount' => count($existingFiles),
				'dirCount' => $dirCount,
				'totalSizeMb' => round($result['totalSizeBytes'] / 1024 / 1024, 2),
				'gitStatus' => $result['gitStatus'],
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Returns the directories the current user has ever committed files under,
	 * each with the list of files tracked in it and each file's status relative
	 * to HEAD ('Modified'/'Unchanged'), for the dashboard's committed-directories
	 * list. A subfolder (not the repository root) that already has at least one
	 * committed file also surfaces any other files sitting in it that have never
	 * been committed, tagged 'Uncommitted', so newly added files aren't invisible
	 * until a user manually commits them. A committed file that no longer exists
	 * because it was deleted outside GitCloud (and auto-committed as such, see
	 * GitTrackedNodeDeletedListener) is kept in the list tagged 'Deleted' instead
	 * of being silently dropped, so its history stays reachable/restorable.
	 *
	 * @return DataResponse<Http::STATUS_OK, array{status: string, directories: list<array{path: string, files: list<array{path: string, status: string}>}>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Directories retrieved.
	 * 400: Repository path could not be resolved.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/directories')]
	public function getDirectories(): DataResponse {
		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		$userId = $this->userSession->getUser()->getUID();
		$latestStatuses = $this->vcsService->getLatestStatusByFilePath($userId);
		$ignorePatterns = $this->effectiveIgnorePatterns($userId);

		$directoriesWithExistingFiles = [];
		$allExistingFiles = [];
		foreach ($this->vcsService->getCommittedDirectories($userId) as $directory) {
			// Snapshot rows for a file are kept even after the file itself is
			// deleted from Nextcloud, so this list must be filtered against
			// what's still actually on disk or it'll show ghost entries.
			$existingFiles = $this->filterExistingFiles($userFolder, $directory['files']);

			// A committed path that no longer exists but was auto-committed as a
			// deletion (see GitTrackedNodeDeletedListener) is kept, not dropped,
			// so its history stays reachable/restorable via the dashboard.
			$deletedFiles = $this->findDeletedFiles($directory['files'], $existingFiles, $latestStatuses);

			// The repository root ("/") is excluded: it groups files purely because
			// they sit at the top level of the user's whole Nextcloud storage, not
			// because that folder was deliberately tracked, so listing "new files in
			// it" would surface every unrelated file at the root.
			$uncommittedFiles = $directory['path'] === '/'
				? []
				: $this->findUncommittedFiles($userFolder, $directory['path'], $directory['files'], $ignorePatterns);

			if ($existingFiles === [] && $uncommittedFiles === [] && $deletedFiles === []) {
				continue;
			}

			$directoriesWithExistingFiles[] = [
				'path' => $directory['path'],
				'files' => $existingFiles,
				'uncommittedFiles' => $uncommittedFiles,
				'deletedFiles' => $deletedFiles,
			];
			array_push($allExistingFiles, ...$existingFiles);
		}

		// Computed once over every tracked file instead of once per directory, so a
		// dashboard load only shells out to git a single time regardless of how many
		// directories are tracked.
		$fileStatuses = $this->vcsService->getFileStatuses($repositoryPath, $allExistingFiles);

		$directories = array_map(
			static fn (array $directory): array => [
				'path' => $directory['path'],
				'files' => array_merge(
					array_map(
						static fn (string $filePath): array => ['path' => $filePath, 'status' => $fileStatuses[$filePath] ?? 'Unchanged'],
						$directory['files'],
					),
					array_map(
						static fn (string $filePath): array => ['path' => $filePath, 'status' => 'Uncommitted'],
						$directory['uncommittedFiles'],
					),
					array_map(
						static fn (string $filePath): array => ['path' => $filePath, 'status' => 'Deleted'],
						$directory['deletedFiles'],
					),
				),
			],
			$directoriesWithExistingFiles,
		);

		return new DataResponse(
			[
				'status' => 'success',
				'directories' => $directories,
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Returns the snapshot history for a single file, newest first.
	 *
	 * @param string $filePath File path, relative to the user's storage, to fetch snapshots for.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, binary: bool, snapshots: list<array{id: int, commitHash: string, message: string, status: string, createdAt: int, parentSnapshotId: int|null, label: string|null}>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Snapshots retrieved.
	 * 400: Missing file path, or the file could not be resolved.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/snapshots')]
	public function getSnapshots(string $filePath = ''): DataResponse {
		if ($filePath === '') {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing file path.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		try {
			$node = $userFolder->get($filePath);
			$relativePath = ltrim($userFolder->getRelativePath($node->getPath()), '/');
		} catch (NotPermittedException) {
			// A path core refuses outright (e.g. a `..` segment) can have no recorded
			// history to fall back to, unlike the deleted-file case below, so it is
			// rejected here rather than being looked up as a last known path.
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('File not found: %s', $filePath),
				],
				Http::STATUS_BAD_REQUEST,
			);
		} catch (NotFoundException) {
			// The file may have been deleted or renamed outside GitCloud; its
			// recorded history is still reachable by its last known path, which
			// is exactly what $filePath already is in that case (the dashboard
			// only ever passes a path it got back from a prior /directories call).
			$node = null;
			$relativePath = ltrim($filePath, '/');
		}

		$userId = $this->userSession->getUser()->getUID();
		$snapshots = $this->vcsService->getSnapshotsForFile($userId, $relativePath);

		if ($node === null && $snapshots === []) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('File not found: %s', $filePath),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		// Lets the History drawer leave out "Show changes" for a binary file, which has no
		// text diff to show. Resolved quietly rather than via getRepositoryPathOrErrorResponse():
		// listing snapshots never needed the repository path before, and must not start
		// failing just because it can't be resolved.
		$repositoryPath = $this->vcsService->resolveRepositoryPath($userFolder);
		$binary = $repositoryPath !== false && $this->vcsService->isBinaryFile($repositoryPath, $snapshots);
		$labels = $this->vcsService->getLabelsByCommit($userId);

		return new DataResponse(
			[
				'status' => 'success',
				'binary' => $binary,
				'snapshots' => array_map(static fn (Snapshot $snapshot): array => [
					'id' => $snapshot->getId(),
					'commitHash' => $snapshot->getCommitHash(),
					'message' => $snapshot->getMessage(),
					'status' => $snapshot->getStatus(),
					'createdAt' => $snapshot->getCreatedAt(),
					'parentSnapshotId' => $snapshot->getParentSnapshotId(),
					'label' => $labels[trim($snapshot->getCommitHash())] ?? null,
				], $snapshots),
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Returns a unified diff for one of a file's snapshots - either what that snapshot
	 * changed relative to the file's previous snapshot, or what rolling back to it would
	 * change on disk. Read-only.
	 *
	 * @param string $filePath File path, relative to the user's storage, the snapshot belongs to.
	 * @param int $snapshotId ID of the snapshot to compare.
	 * @param 'parent'|'current' $against "parent" for what the snapshot changed, "current" for what a rollback to it would change.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string, diff: string, binary: bool, truncated: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Diff computed (possibly empty, binary or truncated).
	 * 400: Missing or invalid data, or the diff could not be computed.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/diff')]
	public function getSnapshotDiff(string $filePath = '', int $snapshotId = 0, string $against = VcsService::DIFF_AGAINST_PARENT): DataResponse {
		if ($filePath === '' || $snapshotId <= 0) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing file path or snapshot ID.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		try {
			$node = $userFolder->get($filePath);
			$relativePath = ltrim($userFolder->getRelativePath($node->getPath()), '/');
		} catch (NotPermittedException) {
			// As in getSnapshots(): a path core refuses outright has no history to compare.
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('File not found: %s', $filePath),
				],
				Http::STATUS_BAD_REQUEST,
			);
		} catch (NotFoundException) {
			// A deleted file keeps its History, so it keeps its diffs too: VcsService
			// authorizes the request through the snapshot's own owner and path.
			$relativePath = ltrim($filePath, '/');
		}

		$result = $this->vcsService->getSnapshotDiff(
			$repositoryPath,
			$relativePath,
			$snapshotId,
			$against,
			$this->userSession->getUser()->getUID(),
		);

		if (!$result['success']) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => $result['message'],
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		return new DataResponse(
			[
				'status' => 'success',
				'message' => $result['message'],
				'diff' => $result['diff'] ?? '',
				'binary' => $result['binary'] ?? false,
				'truncated' => $result['truncated'] ?? false,
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Classifies each selected file for the commit dialog's "Show changes" preview by
	 * comparing it on disk with its last commit. Folders are skipped. Read-only.
	 *
	 * @param list<string> $files File paths, relative to the user's storage, as the commit dialog holds them.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, files: array<string, string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Each file mapped to "text", "binary" or "unchanged"; files that can't be compared are left out.
	 * 400: Missing or invalid data.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/working-changes')]
	public function getWorkingTreeChanges(array $files = []): DataResponse {
		$files = array_values(array_filter($files, static fn ($file): bool => is_string($file) && $file !== ''));
		if ($files === []) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing file paths.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		if (count($files) > self::MAX_WORKING_TREE_PREVIEW_FILES) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('Too many files to preview (maximum %d).', self::MAX_WORKING_TREE_PREVIEW_FILES),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		// Relative path => the path as the dialog sent it, so the response can be keyed by
		// what the dialog looks its chips up by (the Files app sends a leading slash).
		$requestPathsByRelativePath = [];
		foreach ($files as $filePath) {
			$node = $this->resolveWorkingTreeNodeOrErrorResponse($userFolder, $filePath);
			if ($node instanceof DataResponse) {
				return $node;
			}
			if ($node instanceof Folder) {
				continue;
			}
			$requestPathsByRelativePath[ltrim($userFolder->getRelativePath($node->getPath()), '/')] = $filePath;
		}

		$kinds = $this->vcsService->getWorkingTreeChanges($repositoryPath, array_map('strval', array_keys($requestPathsByRelativePath)));

		$result = [];
		foreach ($kinds as $relativePath => $kind) {
			$requestPath = $requestPathsByRelativePath[(string)$relativePath] ?? null;
			if ($requestPath !== null) {
				$result[$requestPath] = $kind;
			}
		}

		return new DataResponse(
			[
				'status' => 'success',
				'files' => $result,
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Returns a unified diff of a file on disk against its last commit, for the commit
	 * dialog's "Show changes" preview. A file never committed reads as everything added.
	 * Read-only.
	 *
	 * @param string $filePath File path, relative to the user's storage.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string, diff: string, binary: bool, truncated: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Diff computed (possibly empty, binary or truncated).
	 * 400: Missing or invalid data, or the diff could not be computed.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/working-diff')]
	public function getWorkingTreeDiff(string $filePath = ''): DataResponse {
		if ($filePath === '') {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing file path.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		$node = $this->resolveWorkingTreeNodeOrErrorResponse($userFolder, $filePath);
		if ($node instanceof DataResponse) {
			return $node;
		}
		if ($node instanceof Folder) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Changes can only be shown for a single file, not a folder.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$result = $this->vcsService->getWorkingTreeDiff(
			$repositoryPath,
			ltrim($userFolder->getRelativePath($node->getPath()), '/'),
		);

		if (!$result['success']) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => $result['message'],
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		return new DataResponse(
			[
				'status' => 'success',
				'message' => $result['message'],
				'diff' => $result['diff'] ?? '',
				'binary' => $result['binary'] ?? false,
				'truncated' => $result['truncated'] ?? false,
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Resolves a path for the commit-dialog preview endpoints with the same rules
	 * commitChanges() applies: it must exist, be on local storage, and be inside the
	 * user's own working tree - otherwise the matching 400.
	 */
	private function resolveWorkingTreeNodeOrErrorResponse(Folder $userFolder, string $filePath): Node|DataResponse {
		try {
			$node = $userFolder->get($filePath);
		} catch (NotFoundException|NotPermittedException) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('File not found: %s', $filePath),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		if (!$node->getStorage()->isLocal()) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('File is not on local storage: %s', $filePath),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		if (!WorkingTree::contains($node, $userFolder)) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf(
						'GitCloud can only track files in your personal files - group folders, shared folders and external storages are not supported: %s',
						$filePath,
					),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		return $node;
	}

	/**
	 * Rolls back a single file to a previously recorded snapshot.
	 *
	 * @param string $filePath File path, relative to the user's storage, to roll back.
	 * @param int $snapshotId ID of the snapshot to restore the file to.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Rollback successful, data returned.
	 * 400: Missing or invalid data, or the rollback failed.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/rollback')]
	public function rollbackSnapshot(string $filePath = '', int $snapshotId = 0): DataResponse {
		if ($filePath === '' || $snapshotId <= 0) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing file path or snapshot ID.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		try {
			$node = $userFolder->get($filePath);
		} catch (NotPermittedException) {
			// As in getSnapshots(): a path core refuses outright is not a "file that used
			// to exist here", so it gets the same clean 400 rather than being passed on
			// to git as a last known path.
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('File not found: %s', $filePath),
				],
				Http::STATUS_BAD_REQUEST,
			);
		} catch (NotFoundException) {
			// The file may have been deleted outside GitCloud; VcsService::rollbackToSnapshot()
			// only needs a path string + repo path (not a live node) and authorizes the
			// request itself via the snapshot's own owner/path, so `git checkout` can still
			// recreate the file on disk from history even though there's nothing to resolve here.
			$node = null;
		}

		if ($node !== null && !$node->getStorage()->isLocal()) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('File is not on local storage: %s', $filePath),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		// Same reasoning as the commit path's guard (see collectRelativeFilePaths):
		// a node on any storage other than the user's own home isn't in the Git
		// working tree, so there is nothing for git to check out at that path.
		if ($node !== null && !WorkingTree::contains($node, $userFolder)) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf(
						'GitCloud can only track files in your personal files - group folders, shared folders and external storages are not supported: %s',
						$filePath,
					),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$relativePath = $node !== null
			? ltrim($userFolder->getRelativePath($node->getPath()), '/')
			: ltrim($filePath, '/');

		$result = $this->vcsService->rollbackToSnapshot(
			$repositoryPath,
			$relativePath,
			$snapshotId,
			$this->userSession->getUser()->getUID(),
		);

		if ($result['success']) {
			// Rollback restores content via `git checkout` directly on disk, bypassing the
			// Node API, so Nextcloud's filecache (mtime/etag/size) is left stale until the
			// next full filesystem scan. Sync clients detect changes by polling for etag
			// changes via WebDAV, so without this they won't see the rolled-back content.
			// This mirrors how DAV's own PUT handler (apps/dav/lib/Connector/Sabre/File.php)
			// resyncs the cache after writing file content outside the Node/View write path.
			if ($node !== null) {
				$node->getStorage()->getUpdater()->update($node->getInternalPath());
			} else {
				// There was no node before the rollback (the file had been deleted);
				// git checkout just recreated it on disk, so resync via the user
				// folder's storage/updater instead of a per-node one.
				$userFolder->getStorage()->getUpdater()->update($userFolder->getInternalPath() . '/' . $relativePath);
			}
		}

		return new DataResponse(
			[
				'status' => $result['success'] ? 'success' : 'error',
				'message' => $result['message'],
			],
			$result['success'] ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST,
		);
	}

	/**
	 * Names the commit behind a snapshot, or renames it if it already has a label. A label
	 * names the whole commit, so every file's snapshot from that commit shows it. It is
	 * backed by an annotated git tag.
	 *
	 * @param int $snapshotId ID of a snapshot recorded with the commit to name.
	 * @param string $label The name to give it.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string, label: string, tagName: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Snapshot named.
	 * 400: Missing or invalid data, or the label could not be saved.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/snapshot-label')]
	public function setSnapshotLabel(int $snapshotId = 0, string $label = ''): DataResponse {
		if ($snapshotId <= 0 || trim($label) === '') {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing snapshot ID or label.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		$result = $this->vcsService->setSnapshotLabel($repositoryPath, $snapshotId, $label, $this->userSession->getUser()->getUID());
		if (!$result['success']) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => $result['message'],
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		return new DataResponse(
			[
				'status' => 'success',
				'message' => $result['message'],
				'label' => $result['label'] ?? '',
				'tagName' => $result['tagName'] ?? '',
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Removes the label from the commit behind a snapshot, and its git tag.
	 *
	 * @param int $snapshotId ID of a snapshot recorded with the labelled commit.
	 * @return DataResponse<Http::STATUS_OK|Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Label removed.
	 * 400: Missing snapshot ID, or the label could not be removed.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/snapshot-label/delete')]
	public function removeSnapshotLabel(int $snapshotId = 0): DataResponse {
		if ($snapshotId <= 0) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing snapshot ID.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		$result = $this->vcsService->removeSnapshotLabel($repositoryPath, $snapshotId, $this->userSession->getUser()->getUID());

		return new DataResponse(
			[
				'status' => $result['success'] ? 'success' : 'error',
				'message' => $result['message'],
			],
			$result['success'] ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST,
		);
	}

	/**
	 * Returns the merged snapshot timeline of every file in a folder, newest first, for
	 * the folder rollback drawer. Subfolders are included, except at the repository root
	 * ("/"), where only top-level files are.
	 *
	 * @param string $directory Directory path, as returned by GET /directories.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, snapshots: list<array{id: int, filePath: string, commitHash: string, message: string, status: string, createdAt: int, parentSnapshotId: int|null, label: string|null}>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Snapshots retrieved.
	 * 400: Missing directory path.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/directory-snapshots')]
	public function getDirectorySnapshots(string $directory = ''): DataResponse {
		if (trim($directory) === '') {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing directory path.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userId = $this->getUserIdOrErrorResponse();
		if ($userId instanceof DataResponse) {
			return $userId;
		}

		$labels = $this->vcsService->getLabelsByCommit($userId);

		return new DataResponse(
			[
				'status' => 'success',
				'snapshots' => array_map(static fn (Snapshot $snapshot): array => [
					'id' => $snapshot->getId(),
					'filePath' => ltrim($snapshot->getFilePath(), '/'),
					'commitHash' => $snapshot->getCommitHash(),
					'message' => $snapshot->getMessage(),
					'status' => $snapshot->getStatus(),
					'createdAt' => $snapshot->getCreatedAt(),
					'parentSnapshotId' => $snapshot->getParentSnapshotId(),
					'label' => $labels[trim($snapshot->getCommitHash())] ?? null,
				], $this->vcsService->getDirectorySnapshots($userId, $directory)),
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Previews a folder rollback: the diff from the folder as it is on disk now to how it
	 * looked right after the chosen snapshot. Read-only.
	 *
	 * @param string $directory Directory path, as returned by GET /directories.
	 * @param int $snapshotId ID of the snapshot marking the point in time to restore to.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string, diff: string, binary: bool, truncated: bool, fileCount: int, skippedRenamed: list<string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Diff computed (possibly empty or truncated).
	 * 400: Missing or invalid data, or the diff could not be computed.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/directory-diff')]
	public function getDirectoryRollbackDiff(string $directory = '', int $snapshotId = 0): DataResponse {
		$resolved = $this->resolveDirectoryRollbackOrErrorResponse($directory, $snapshotId);
		if ($resolved instanceof DataResponse) {
			return $resolved;
		}
		[, $repositoryPath, $relativeDirectory] = $resolved;

		$result = $this->vcsService->getDirectoryRollbackDiff(
			$repositoryPath,
			$relativeDirectory,
			$snapshotId,
			$this->userSession->getUser()->getUID(),
		);

		if (!$result['success']) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => $result['message'],
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		return new DataResponse(
			[
				'status' => 'success',
				'message' => $result['message'],
				'diff' => $result['diff'] ?? '',
				'binary' => $result['binary'] ?? false,
				'truncated' => $result['truncated'] ?? false,
				'fileCount' => $result['fileCount'] ?? 0,
				'skippedRenamed' => $result['skippedRenamed'] ?? [],
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Rolls back every tracked file in a folder (subfolders included, except at the
	 * repository root) to how it looked right after the chosen snapshot, as one commit.
	 * Files added later are left alone and nothing is deleted; files renamed since are
	 * skipped and reported.
	 *
	 * @param string $directory Directory path, as returned by GET /directories.
	 * @param int $snapshotId ID of the snapshot marking the point in time to restore to.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string, restoredPaths: list<string>, skippedRenamed: list<string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Folder rolled back.
	 * 400: Missing or invalid data, or the rollback failed.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/rollback-directory')]
	public function rollbackDirectory(string $directory = '', int $snapshotId = 0): DataResponse {
		$resolved = $this->resolveDirectoryRollbackOrErrorResponse($directory, $snapshotId);
		if ($resolved instanceof DataResponse) {
			return $resolved;
		}
		[$userFolder, $repositoryPath, $relativeDirectory] = $resolved;

		$result = $this->vcsService->rollbackDirectory(
			$repositoryPath,
			$relativeDirectory,
			$snapshotId,
			$this->userSession->getUser()->getUID(),
		);

		if (!$result['success']) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => $result['message'],
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		// As in rollbackSnapshot(): git wrote these files directly on disk, so the
		// filecache has to be resynced or sync clients never see the restored content.
		// Done through the user folder's updater, since a restored file may not have had
		// a node before the rollback (it had been deleted).
		$updater = $userFolder->getStorage()->getUpdater();
		foreach ($result['restoredPaths'] ?? [] as $restoredPath) {
			$updater->update($userFolder->getInternalPath() . '/' . $restoredPath);
		}

		return new DataResponse(
			[
				'status' => 'success',
				'message' => $result['message'],
				'restoredPaths' => $result['restoredPaths'] ?? [],
				'skippedRenamed' => $result['skippedRenamed'] ?? [],
			],
			Http::STATUS_OK,
		);
	}

	/**
	 * Shared request handling for the two folder rollback routes, mirroring
	 * rollbackSnapshot(): requires a snapshot ID, then resolves the folder through
	 * resolveDirectoryOrErrorResponse(). A folder deleted outright can still be restored
	 * from history.
	 *
	 * @return array{0: Folder, 1: string, 2: string}|DataResponse The user folder, the
	 *                                                             repository path, and the
	 *                                                             repository-relative directory
	 *                                                             ("/" for the root).
	 */
	private function resolveDirectoryRollbackOrErrorResponse(string $directory, int $snapshotId): array|DataResponse {
		if (trim($directory) === '' || $snapshotId <= 0) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing directory path or snapshot ID.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		return $this->resolveDirectoryOrErrorResponse($directory);
	}

	/**
	 * Resolves the user folder, the repository and a folder given by the dashboard or the
	 * Files app, for every route that acts on a whole folder through its history. Rejects
	 * a path core refuses, a file, a folder on non-local storage and one outside the
	 * user's own working tree. A folder that no longer exists falls back to its path,
	 * since its history can still be read.
	 *
	 * @return array{0: Folder, 1: string, 2: string}|DataResponse The user folder, the
	 *                                                             repository path, and the
	 *                                                             repository-relative directory
	 *                                                             ("/" for the root).
	 */
	private function resolveDirectoryOrErrorResponse(string $directory): array|DataResponse {
		$userFolder = $this->getUserFolderOrErrorResponse();
		if ($userFolder instanceof DataResponse) {
			return $userFolder;
		}

		$repositoryPath = $this->getRepositoryPathOrErrorResponse($userFolder);
		if ($repositoryPath instanceof DataResponse) {
			return $repositoryPath;
		}

		if (trim($directory, '/') === '') {
			return [$userFolder, $repositoryPath, '/'];
		}

		try {
			$node = $userFolder->get($directory);
		} catch (NotPermittedException) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('Folder not found: %s', $directory),
				],
				Http::STATUS_BAD_REQUEST,
			);
		} catch (NotFoundException) {
			// VcsService only needs the path: it authorizes through the user's own
			// snapshot rows, and git can recreate the folder's files from history.
			return [$userFolder, $repositoryPath, trim($directory, '/')];
		}

		if (!$node instanceof Folder) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('Not a folder: %s', $directory),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		if (!$node->getStorage()->isLocal()) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('Folder is not on local storage: %s', $directory),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		if (!WorkingTree::contains($node, $userFolder)) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf(
						'GitCloud can only track files in your personal files - group folders, shared folders and external storages are not supported: %s',
						$directory,
					),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$relativeDirectory = $userFolder->getRelativePath($node->getPath());
		if ($relativeDirectory === null) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => sprintf('Folder not found: %s', $directory),
				],
				Http::STATUS_BAD_REQUEST,
			);
		}
		$relativeDirectory = trim($relativeDirectory, '/');

		return [$userFolder, $repositoryPath, $relativeDirectory === '' ? '/' : $relativeDirectory];
	}

	/**
	 * Stops GitCloud from tracking a single file - deletes its recorded snapshot
	 * history so it stops appearing on the dashboard and stops reacting to further
	 * changes. The file itself, and any Git history already committed for it, is
	 * left untouched on disk.
	 *
	 * @param string $path File path, relative to the user's storage, to stop tracking.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: File untracked.
	 * 400: Missing path, or the file is not tracked by GitCloud.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/untrack')]
	public function untrackFile(string $path = ''): DataResponse {
		if (trim($path) === '') {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing file path.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userId = $this->getUserIdOrErrorResponse();
		if ($userId instanceof DataResponse) {
			return $userId;
		}

		$result = $this->vcsService->untrackFile($userId, $path);

		return new DataResponse(
			[
				'status' => $result['success'] ? 'success' : 'error',
				'message' => $result['message'],
			],
			$result['success'] ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST,
		);
	}

	/**
	 * Stops GitCloud from tracking every currently-tracked file under a directory,
	 * including nested subdirectories. The repository root ("/") only affects files
	 * directly at the top level, not the whole repository - see VcsService::untrackDirectory().
	 *
	 * @param string $path Directory path, as returned by GET /directories, to stop tracking.
	 * @return DataResponse<Http::STATUS_OK, array{status: string, message: string}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 *
	 * 200: Directory untracked.
	 * 400: Missing path, or the directory is not tracked by GitCloud.
	 * 401: No user is logged in.
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/untrack-directory')]
	public function untrackDirectory(string $path = ''): DataResponse {
		if (trim($path) === '') {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'Missing directory path.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		$userId = $this->getUserIdOrErrorResponse();
		if ($userId instanceof DataResponse) {
			return $userId;
		}

		$result = $this->vcsService->untrackDirectory($userId, $path);

		return new DataResponse(
			[
				'status' => $result['success'] ? 'success' : 'error',
				'message' => $result['message'],
			],
			$result['success'] ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST,
		);
	}

	/**
	 * Resolves $node to the repository-relative path(s) of the file(s) it represents,
	 * each paired with its Nextcloud fileid (used to link commit history across a later
	 * rename/move/delete). A folder's own path can't be committed as-is (git has no
	 * notion of committing a bare directory, and recording a snapshot for the folder
	 * path itself hides every file inside it from the directories/snapshots API), so
	 * folders are expanded recursively into their contained files instead.
	 *
	 * Each leaf file's size is checked against $maxFileSizeBytes: in "block" mode an
	 * oversized file throws FileTooLargeException (aborting the whole commit, matching
	 * the existing all-or-nothing NotLocalStorageException behavior); in "warn" mode its
	 * path is appended to $warnings instead and the file is still committed.
	 *
	 * Inside a folder, a child matching an ignore pattern is skipped (and counted in
	 * $ignoredCount) unless it already has GitCloud history; a matching subfolder is
	 * skipped whole unless something under it is already tracked. The node passed in
	 * by the caller - what the user actually selected - is never filtered.
	 *
	 * @param string[] $warnings
	 * @param list<string> $ignorePatterns
	 * @param array<string, string> $trackedPaths Keyed by path relative to the repository root.
	 * @return list<array{path: string, fileId: int}>
	 * @throws FileTooLargeException
	 * @throws NotLocalStorageException
	 * @throws NotInWorkingTreeException
	 */
	private function collectRelativeFilePaths(
		Node $node,
		Folder $userFolder,
		int $maxFileSizeBytes,
		string $enforcementMode,
		array &$warnings,
		array $ignorePatterns,
		array $trackedPaths,
		int &$ignoredCount,
	): array {
		if (!$node->getStorage()->isLocal()) {
			throw new NotLocalStorageException(ltrim($userFolder->getRelativePath($node->getPath()), '/'));
		}

		// isLocal() only means "the bytes are on this filesystem", not "in this
		// user's home" - a group folder, a received share or a local external
		// mount passes it while living outside the Git working tree entirely.
		// Checked after isLocal() so a remote external storage keeps its own,
		// more specific message.
		if (!WorkingTree::contains($node, $userFolder)) {
			throw new NotInWorkingTreeException(ltrim($userFolder->getRelativePath($node->getPath()), '/'));
		}

		if (!($node instanceof Folder)) {
			$relativePath = ltrim($userFolder->getRelativePath($node->getPath()), '/');

			if ($node->getSize() > $maxFileSizeBytes) {
				if ($enforcementMode === 'warn') {
					$warnings[] = $relativePath;
				} else {
					throw new FileTooLargeException($relativePath);
				}
			}

			return [['path' => $relativePath, 'fileId' => $node->getId()]];
		}

		$relativePaths = [];
		foreach ($node->getDirectoryListing() as $child) {
			if ($ignorePatterns !== [] && $this->isIgnoredUntrackedNode($child, $userFolder, $ignorePatterns, $trackedPaths)) {
				$ignoredCount++;
				continue;
			}

			array_push(
				$relativePaths,
				...$this->collectRelativeFilePaths($child, $userFolder, $maxFileSizeBytes, $enforcementMode, $warnings, $ignorePatterns, $trackedPaths, $ignoredCount),
			);
		}

		return $relativePaths;
	}

	/**
	 * Whether a folder's child should be left out of a folder commit: it matches an
	 * ignore pattern and has no GitCloud history (for a folder: nothing under it does).
	 *
	 * @param list<string> $ignorePatterns
	 * @param array<string, string> $trackedPaths
	 */
	private function isIgnoredUntrackedNode(Node $child, Folder $userFolder, array $ignorePatterns, array $trackedPaths): bool {
		$relativePath = ltrim($userFolder->getRelativePath($child->getPath()), '/');
		$isFolder = $child instanceof Folder;
		if (!IgnorePatterns::matches($relativePath, $isFolder, $ignorePatterns)) {
			return false;
		}

		if (!$isFolder) {
			return !isset($trackedPaths[$relativePath]);
		}

		// Recurse into an ignored folder only to reach files already tracked
		// inside it; each of its other files still matches (via this folder) and
		// is skipped one by one.
		$prefix = $relativePath . '/';
		foreach (array_keys($trackedPaths) as $trackedPath) {
			if (str_starts_with((string)$trackedPath, $prefix)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The admin list (defaults until an admin saves one) combined with the user's
	 * own list, loaded once per request.
	 *
	 * @return list<string>
	 */
	private function effectiveIgnorePatterns(string $userId): array {
		if ($this->ignorePatternsUserId !== $userId) {
			$this->ignorePatterns = IgnorePatterns::normalize(array_merge(
				IgnorePatterns::adminPatterns($this->appConfig),
				IgnorePatterns::userPatterns($this->userConfig, $userId),
			));
			$this->ignorePatternsUserId = $userId;
		}

		return $this->ignorePatterns;
	}

	/**
	 * Returns the still-existing committed files under the given directory for a user,
	 * filtering out any that have since been deleted from Nextcloud.
	 * @return string[]
	 */
	private function resolveExistingFilesForDirectory(Folder $userFolder, string $userId, string $directory): array {
		foreach ($this->vcsService->getCommittedDirectories($userId) as $committedDirectory) {
			if ($committedDirectory['path'] === $directory) {
				return $this->filterExistingFiles($userFolder, $committedDirectory['files']);
			}
		}

		return [];
	}

	/**
	 * @param string[] $filePaths
	 * @return string[]
	 */
	private function filterExistingFiles(Folder $userFolder, array $filePaths): array {
		return array_values(array_filter(
			$filePaths,
			static fn (string $filePath): bool => $userFolder->nodeExists($filePath),
		));
	}

	/**
	 * Of the committed paths that no longer exist on disk (i.e. everything in
	 * $filePaths not already in $existingFiles), returns those whose most recent
	 * snapshot is status 'deleted' - meaning GitCloud itself recorded the deletion
	 * (see GitTrackedNodeDeletedListener) rather than the path merely being stale/
	 * unlinked for some other reason, in which case the safer default is to keep
	 * dropping it as today.
	 *
	 * $latestStatuses is passed in already built for every path at once (see
	 * VcsService::getLatestStatusByFilePath) rather than looked up per path, which
	 * would be one query per missing file on every dashboard load.
	 *
	 * @param string[] $filePaths
	 * @param string[] $existingFiles
	 * @param array<string, string> $latestStatuses
	 * @return string[]
	 */
	private function findDeletedFiles(array $filePaths, array $existingFiles, array $latestStatuses): array {
		$existingFileSet = array_flip($existingFiles);

		$deletedFiles = [];
		foreach ($filePaths as $filePath) {
			if (isset($existingFileSet[$filePath])) {
				continue;
			}

			if (($latestStatuses[$filePath] ?? null) === 'deleted') {
				$deletedFiles[] = $filePath;
			}
		}

		return $deletedFiles;
	}

	/**
	 * Finds files sitting directly inside $directory that have never been committed
	 * (i.e. not in $committedFiles), so a file newly added to an already-tracked
	 * directory still surfaces in the dashboard instead of being invisible until a
	 * user manually commits it. Subfolders of $directory are not recursed into —
	 * each is its own directory entry, grouped the same way committed files are.
	 *
	 * A file matching an ignore pattern is left out: it would only be noise (a lock
	 * file, a swap file, ...) the user never meant to track.
	 *
	 * @param string[] $committedFiles
	 * @param list<string> $ignorePatterns
	 * @return string[]
	 */
	private function findUncommittedFiles(Folder $userFolder, string $directory, array $committedFiles, array $ignorePatterns): array {
		try {
			$folderNode = $userFolder->get($directory);
		} catch (NotFoundException|NotPermittedException) {
			return [];
		}

		if (!($folderNode instanceof Folder)) {
			return [];
		}

		$committedFileSet = array_flip($committedFiles);
		$uncommittedFiles = [];
		foreach ($folderNode->getDirectoryListing() as $child) {
			if ($child instanceof Folder) {
				continue;
			}

			// A file on another storage (group folder, received share, external
			// mount) can never be committed, so don't surface it as Uncommitted.
			if (!WorkingTree::contains($child, $userFolder)) {
				continue;
			}

			$relativePath = ltrim($userFolder->getRelativePath($child->getPath()), '/');
			if (!isset($committedFileSet[$relativePath]) && !IgnorePatterns::matches($relativePath, false, $ignorePatterns)) {
				$uncommittedFiles[] = $relativePath;
			}
		}

		sort($uncommittedFiles);

		return $uncommittedFiles;
	}

	/**
	 * Resolves the current user's Nextcloud folder, or an error DataResponse if none is logged in.
	 * @return Folder|DataResponse<Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 */
	private function getUserFolderOrErrorResponse(): Folder|DataResponse {
		$userId = $this->getUserIdOrErrorResponse();
		if ($userId instanceof DataResponse) {
			return $userId;
		}

		return $this->rootFolder->getUserFolder($userId);
	}

	/**
	 * The logged-in user's UID, or a 401 response. For the handlers that genuinely
	 * only need to know *who* is asking - untrackFile()/untrackDirectory() work purely
	 * on `gitcloud_snapshots` rows and never resolve a path through the user folder -
	 * so they no longer mount the user's filesystem just to use it as an auth gate and
	 * throw the result away.
	 * @return string|DataResponse<Http::STATUS_UNAUTHORIZED, array{status: string, message: string}, array{}>
	 */
	private function getUserIdOrErrorResponse(): string|DataResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'No user is logged in.',
				],
				Http::STATUS_UNAUTHORIZED,
			);
		}

		return $user->getUID();
	}

	/**
	 * Resolves the local filesystem path backing the given user folder, or an error DataResponse.
	 * @return string|DataResponse<Http::STATUS_BAD_REQUEST, array{status: string, message: string}, array{}>
	 */
	private function getRepositoryPathOrErrorResponse(Folder $userFolder): string|DataResponse {
		// VcsService::resolveRepositoryPath() is the single implementation of this,
		// shared with the Node-event listeners, which have no response to return; all
		// this adds is turning its false into an error response.
		$repositoryPath = $this->vcsService->resolveRepositoryPath($userFolder);
		if ($repositoryPath === false) {
			return new DataResponse(
				[
					'status' => 'error',
					'message' => 'GitCloud could not resolve a local filesystem path for your files - only local storage is supported.',
				],
				Http::STATUS_BAD_REQUEST,
			);
		}

		return $repositoryPath;
	}
}
