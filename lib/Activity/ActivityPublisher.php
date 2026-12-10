<?php

declare(strict_types=1);

namespace OCA\GitCloud\Activity;

use OCA\GitCloud\AppInfo\Application;
use OCA\GitCloud\Service\VcsService;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Publishes GitCloud's entries in Nextcloud's Activity stream. Called by VcsService after
 * an operation has succeeded and the repository lock is released.
 *
 * Each event stores only raw data as its subject parameters: file ids, paths relative to
 * the user's files, labels. Provider turns them into rich, translated text when the
 * stream is shown. Publishing never throws: a failure is logged, because the git
 * operation it describes has already happened and must still be reported as a success.
 *
 * A file is stored as ['id' => int|null, 'path' => string]. When there is a file id, the
 * event's object is set to it as well, so the entry also shows in that file's Activity
 * tab in the Files sidebar.
 */
class ActivityPublisher {
	/** The activity type, and the identifier of Setting. */
	public const TYPE = 'gitcloud';

	public const SUBJECT_COMMIT = 'commit';
	public const SUBJECT_AUTO_DELETE = 'auto_delete';
	public const SUBJECT_AUTO_RENAME = 'auto_rename';
	public const SUBJECT_AUTO_RESTORE = 'auto_restore';
	public const SUBJECT_ROLLBACK_FILE = 'rollback_file';
	public const SUBJECT_ROLLBACK_FOLDER = 'rollback_folder';
	public const SUBJECT_LABEL_SET = 'label_set';
	public const SUBJECT_LABEL_RENAMED = 'label_renamed';
	public const SUBJECT_LABEL_REMOVED = 'label_removed';
	public const SUBJECT_HISTORY_DELETED = 'history_deleted';

	/** How many characters of a commit hash an entry shows. */
	private const SHORT_HASH_LENGTH = 7;

	public function __construct(
		private IManager $activityManager,
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * One entry per committed file, each with that file as its object, so every file's
	 * Files sidebar shows the commit. Provider merges consecutive entries of the same
	 * commit into one line in the stream.
	 * @param list<array{path: string, fileId: int}> $files
	 */
	public function commit(string $userId, array $files, string $message, string $commitHash): void {
		foreach ($files as $file) {
			$this->publish($userId, self::SUBJECT_COMMIT, [
				'file' => $this->file($file['fileId'], $file['path']),
				'message' => $message,
				'commit' => $this->shortHash($commitHash),
			], $file['fileId'], $file['path']);
		}
	}

	/**
	 * @param VcsService::AUTO_COMMIT_* $changeKind
	 * @param string|null $oldPath The path before a rename; null otherwise.
	 */
	public function autoCommit(string $userId, string $changeKind, int $fileId, string $path, ?string $oldPath = null): void {
		$subject = match ($changeKind) {
			VcsService::AUTO_COMMIT_DELETE => self::SUBJECT_AUTO_DELETE,
			VcsService::AUTO_COMMIT_RENAME => self::SUBJECT_AUTO_RENAME,
			VcsService::AUTO_COMMIT_RESTORE => self::SUBJECT_AUTO_RESTORE,
		};

		$parameters = ['file' => $this->file($fileId, $path)];
		if ($subject === self::SUBJECT_AUTO_RENAME && $oldPath !== null) {
			$parameters['oldfile'] = $this->file($fileId, $oldPath);
		}

		$this->publish($userId, $subject, $parameters, $fileId, $path);
	}

	public function fileRollback(string $userId, ?int $fileId, string $path, int $snapshotId, ?string $label): void {
		$this->publish($userId, self::SUBJECT_ROLLBACK_FILE, [
			'file' => $this->file($fileId, $path),
			'snapshot' => $snapshotId,
			'label' => $label,
		], $fileId, $path);
	}

	/**
	 * @param string $directory The folder, relative to the user's files; '' or '/' for the root.
	 */
	public function folderRollback(string $userId, string $directory, int $restoredCount, int $snapshotId, ?string $label): void {
		$path = trim($directory, '/');
		$folderId = $this->folderId($userId, $path);
		$this->publish($userId, self::SUBJECT_ROLLBACK_FOLDER, [
			'folder' => $this->file($folderId, $path),
			'count' => $restoredCount,
			'snapshot' => $snapshotId,
			'label' => $label,
		], $folderId, $path);
	}

	/**
	 * @param string|null $previousLabel The label it had before, for a rename; null for a new one.
	 */
	public function labelSet(string $userId, string $label, ?string $previousLabel, string $commitHash): void {
		$parameters = ['label' => $label, 'commit' => $this->shortHash($commitHash)];
		if ($previousLabel !== null) {
			$parameters['previous'] = $previousLabel;
		}

		$this->publish($userId, $previousLabel === null ? self::SUBJECT_LABEL_SET : self::SUBJECT_LABEL_RENAMED, $parameters);
	}

	public function labelRemoved(string $userId, string $label, string $commitHash): void {
		$this->publish($userId, self::SUBJECT_LABEL_REMOVED, ['label' => $label, 'commit' => $this->shortHash($commitHash)]);
	}

	public function historyDeleted(string $userId): void {
		$this->publish($userId, self::SUBJECT_HISTORY_DELETED, []);
	}

	/**
	 * @param array<string, mixed> $parameters
	 */
	private function publish(string $userId, string $subject, array $parameters, ?int $fileId = null, ?string $path = null): void {
		try {
			$event = $this->activityManager->generateEvent();
			$event->setApp(Application::APP_ID)
				->setType(self::TYPE)
				->setAffectedUser($userId)
				->setSubject($subject, $parameters);
			$this->setObject($event, $fileId, $path);
			// The author is left empty: IManager::publish() fills in the logged-in user,
			// and leaves it empty when there is none (a background job or occ).
			$this->activityManager->publish($event);
		} catch (\Throwable $e) {
			$this->logger->warning(sprintf('Could not publish the GitCloud activity "%s" for user %s: %s', $subject, $userId, $e->getMessage()), ['exception' => $e]);
		}
	}

	private function setObject(IEvent $event, ?int $fileId, ?string $path): void {
		if ($fileId !== null && $fileId > 0 && $path !== null) {
			$event->setObject('files', $fileId, '/' . trim($path, '/'));
		}
	}

	/**
	 * @return array{id: int|null, path: string}
	 */
	private function file(?int $fileId, string $path): array {
		return ['id' => $fileId !== null && $fileId > 0 ? $fileId : null, 'path' => trim($path, '/')];
	}

	/**
	 * The folder's file id, or null if it can't be found. A folder rollback has only the
	 * folder's path; the id is what lets the entry link to the folder.
	 */
	private function folderId(string $userId, string $path): ?int {
		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
			$node = $path === '' ? $userFolder : $userFolder->get($path);
			return $node->getId();
		} catch (\Throwable) {
			return null;
		}
	}

	private function shortHash(string $commitHash): string {
		return substr(trim($commitHash), 0, self::SHORT_HASH_LENGTH);
	}
}
