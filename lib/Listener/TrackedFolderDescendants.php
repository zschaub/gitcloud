<?php

declare(strict_types=1);

namespace OCA\GitCloud\Listener;

use OCA\GitCloud\Service\VcsService;
use OCP\Files\Folder;
use OCP\Files\Node;

/**
 * Shared by the three auto-commit listeners (delete, rename, restore) for the case
 * where the node an event carries is a *folder*. A folder never has GitCloud history
 * of its own - only the files inside it do (see ApiController::collectRelativeFilePaths)
 * - and a deleted folder's contents can no longer be listed from disk by the time the
 * event arrives, so each listener falls back to treating the node's own path as a
 * prefix and finding its tracked descendants from snapshot history instead.
 *
 * All three did that with the same ~60 lines copy-pasted: resolve the user folder,
 * derive the working-tree-relative folder path, guard against the storage root, query
 * the snapshots under that prefix, reduce them to each file_id's latest, filter by
 * status, and resolve the repository path - differing only in which status they want
 * and what they then do per descendant. That sequence lives here once; what to do with
 * each descendant stays in the listener, the same way VcsService::autoCommitChange()
 * centralises the shared stage->commit->record sequence behind three thin wrappers.
 *
 * Requires the using class to have $rootFolder, $snapshotMapper, $vcsService and
 * $logger, which all three listeners already declare identically.
 */
trait TrackedFolderDescendants {
	/**
	 * Resolves the event's node to the user folder and the working-tree-relative path
	 * to search under, or null when there is nothing to react to.
	 *
	 * @param string $changeKind One of VcsService::AUTO_COMMIT_*.
	 * @return array{userFolder: Folder, relativeFolderPath: string}|null
	 */
	private function resolveTrackedFolderContext(Node $folderNode, string $userId, string $changeKind): ?array {
		try {
			$nodePath = $folderNode->getPath();
		} catch (\Throwable $e) {
			return null;
		}

		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
		} catch (\Throwable $e) {
			$this->logger->warning(sprintf(
				'Could not resolve user folder for %s while auto-committing %s: %s',
				$userId,
				$this->describeFolderChange($changeKind),
				$e->getMessage(),
			));
			return null;
		}

		$relativeFolderPath = $this->relativeFolderPath($userFolder, $nodePath);
		if ($relativeFolderPath === null) {
			return null;
		}

		return ['userFolder' => $userFolder, 'relativeFolderPath' => $relativeFolderPath];
	}

	/**
	 * The working-tree-relative form of $absolutePath, or null if it can't be resolved
	 * or is the storage root itself - GitCloud never reacts to the user's whole storage
	 * being deleted, renamed or restored wholesale.
	 */
	private function relativeFolderPath(Folder $userFolder, string $absolutePath): ?string {
		$relativePath = $userFolder->getRelativePath($absolutePath);
		if ($relativePath === null) {
			return null;
		}

		$relativePath = ltrim($relativePath, '/');

		return $relativePath === '' ? null : $relativePath;
	}

	/**
	 * Every tracked file whose most recently known path falls inside
	 * $relativeFolderPath and whose latest status is relevant to $changeKind, as a map
	 * of Nextcloud file id to that path.
	 *
	 * @param string $changeKind One of VcsService::AUTO_COMMIT_*.
	 * @return array<int, string>
	 */
	private function findTrackedDescendants(string $userId, string $relativeFolderPath, string $changeKind): array {
		// Scoped to the path in SQL rather than walking every snapshot the user has ever
		// recorded: this fallback runs for *every* delete/rename/restore in the instance
		// that isn't itself a tracked file, so it must stay cheap for the overwhelmingly
		// common case of an ordinary untracked node, which matches nothing here.
		$latestSnapshotsByFileId = [];
		foreach ($this->snapshotMapper->findAllForUserUnderPath($userId, $relativeFolderPath . '/') as $snapshot) {
			$fileId = $snapshot->getFileId();
			if ($fileId === null || isset($latestSnapshotsByFileId[$fileId])) {
				// Ordered newest-first, so the first snapshot seen for a given
				// file_id is already its latest.
				continue;
			}
			$latestSnapshotsByFileId[$fileId] = $snapshot;
		}

		// A restore only concerns descendants GitCloud still believes are deleted -
		// anything already in sync is left alone. A delete or rename is the other way
		// round: an already-deleted descendant can't be deleted or moved again.
		$wantDeleted = $changeKind === VcsService::AUTO_COMMIT_RESTORE;

		$descendants = [];
		foreach ($latestSnapshotsByFileId as $fileId => $snapshot) {
			if (($snapshot->getStatus() === 'deleted') !== $wantDeleted) {
				continue;
			}

			$descendants[(int)$fileId] = ltrim($snapshot->getFilePath(), '/');
		}

		return $descendants;
	}

	/**
	 * @param string $changeKind One of VcsService::AUTO_COMMIT_*.
	 */
	private function resolveRepositoryPathForFolderChange(Folder $userFolder, string $userId, string $changeKind): string|false {
		$repositoryPath = $this->vcsService->resolveRepositoryPath($userFolder);
		if ($repositoryPath === false) {
			$this->logger->warning(sprintf(
				'Could not resolve repository path for %s while auto-committing %s.',
				$userId,
				$this->describeFolderChange($changeKind),
			));
		}

		return $repositoryPath;
	}

	/**
	 * The phrase the log lines above embed, mirroring how VcsService::autoCommitChange()
	 * turns the same constants into its own messages.
	 */
	private function describeFolderChange(string $changeKind): string {
		return match ($changeKind) {
			VcsService::AUTO_COMMIT_DELETE => 'a folder delete',
			VcsService::AUTO_COMMIT_RENAME => 'a folder rename',
			VcsService::AUTO_COMMIT_RESTORE => 'a folder restore',
		};
	}
}
