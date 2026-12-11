<?php

declare(strict_types=1);

namespace Service;

use OCA\GitCloud\Activity\ActivityPublisher;
use OCA\GitCloud\Db\Snapshot;
use OCA\GitCloud\Db\SnapshotMapper;
use OCA\GitCloud\Db\Tag;
use OCA\GitCloud\Db\TagMapper;
use OCA\GitCloud\Service\VcsService;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IDateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class VcsServiceTest extends TestCase {
	private ?string $tmpRepoPath = null;
	private ?string $tmpHomePath = null;
	private ?string $tmpAppPath = null;

	protected function tearDown(): void {
		if ($this->tmpHomePath !== null && is_dir($this->tmpHomePath)) {
			exec('rm -rf ' . escapeshellarg($this->tmpHomePath));
		}
		$this->tmpHomePath = null;
		$this->tmpRepoPath = null;

		if ($this->tmpAppPath !== null && is_dir($this->tmpAppPath)) {
			exec('rm -rf ' . escapeshellarg($this->tmpAppPath));
		}
		$this->tmpAppPath = null;
	}

	/**
	 * Creates a temporary stand-in for a user's home directory laid out the way
	 * Nextcloud's really is - `<home>/files` as the working tree, with room for
	 * VcsService's own `<home>/gitcloud` repository directory beside it - and returns
	 * the working tree path. tearDown() removes the whole home directory, so the
	 * repository is cleaned up along with it.
	 */
	private function createWorkingTree(): string {
		$this->tmpHomePath = sys_get_temp_dir() . '/gitcloud-test-' . uniqid();
		mkdir($this->tmpHomePath);
		$workingTree = $this->tmpHomePath . '/files';
		mkdir($workingTree);

		return $workingTree;
	}

	/**
	 * Shell prefix for running raw git commands against the test repository the same way
	 * VcsService does: the repository directory sits beside the working tree rather than
	 * inside it, so both `--git-dir` and `--work-tree` have to be spelled out.
	 */
	private function gitCommand(): string {
		return 'git --git-dir=' . escapeshellarg($this->tmpHomePath . '/' . VcsService::GIT_DIRECTORY_NAME)
			. ' --work-tree=' . escapeshellarg($this->tmpRepoPath)
			. ' -C ' . escapeshellarg($this->tmpRepoPath);
	}

	/**
	 * Initializing the repository deliberately passes only `--git-dir`: adding
	 * `--work-tree` to `git init` produces an incomplete repository, the same constraint
	 * VcsService::ensureRepository() documents.
	 */
	private function gitInitCommand(): string {
		return 'git --git-dir=' . escapeshellarg($this->tmpHomePath . '/' . VcsService::GIT_DIRECTORY_NAME) . ' init -q';
	}

	/**
	 * Maps the real architecture PHPUnit is currently running under to the same
	 * bin/<arch>/ directory name VcsService::findBundledGitBinary() would look for,
	 * so these tests work on whatever architecture actually runs them (amd64 or
	 * arm64 CI runners alike) instead of hardcoding one.
	 */
	private function currentBundledArchDir(): string {
		return match (php_uname('m')) {
			'x86_64', 'amd64' => 'amd64',
			'aarch64', 'arm64' => 'arm64',
			default => throw new \RuntimeException('Unsupported test architecture: ' . php_uname('m')),
		};
	}

	/**
	 * Creates a fake "app install directory" containing bin/<arch>/git as an
	 * executable shell script that unconditionally prints $marker and exits 0,
	 * regardless of the git subcommand/args it's invoked with. Used to prove
	 * VcsService actually invoked this bundled binary rather than real system git,
	 * without needing a real static git binary in the test environment.
	 */
	private function createFakeBundledGitBinary(string $marker, bool $executable = true): string {
		$this->tmpAppPath = sys_get_temp_dir() . '/gitcloud-test-app-' . uniqid();
		$binDir = $this->tmpAppPath . '/bin/' . $this->currentBundledArchDir();
		mkdir($binDir, 0755, true);

		$binaryPath = $binDir . '/git';
		file_put_contents($binaryPath, "#!/bin/sh\necho '{$marker}'\nexit 0\n");
		chmod($binaryPath, $executable ? 0755 : 0644);

		return $this->tmpAppPath;
	}

	public function testCommitChangesRecordsSnapshotWithHeadCommitHashAndNoParent(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->with('testuser', 42)->willReturn(null);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Snapshot $snapshot): bool {
				return $snapshot->getUserId() === 'testuser'
					&& $snapshot->getFilePath() === 'file1.txt'
					&& $snapshot->getMessage() === 'Initial commit'
					&& $snapshot->getParentSnapshotId() === null
					&& $snapshot->getStatus() === 'committed'
					&& $snapshot->getFileId() === 42
					&& preg_match('/^[0-9a-f]{40}$/', $snapshot->getCommitHash()) === 1;
			}))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'file1.txt', 'fileId' => 42]], 'Initial commit', 'testuser');

		$this->assertTrue($result['success']);
	}

	public function testCommitChangesUsesMostRecentSnapshotForSameFileIdAsParent(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$previousSnapshot = new Snapshot();
		$previousSnapshot->setId(7);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->with('testuser', 42)->willReturn($previousSnapshot);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (Snapshot $snapshot): bool => $snapshot->getParentSnapshotId() === 7))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'file1.txt', 'fileId' => 42]], 'Second commit', 'testuser');

		$this->assertTrue($result['success']);
	}

	public function testCommitChangesStartsFreshChainWhenFileIdDiffersFromPriorPathHistory(): void {
		// A file deleted and later recreated at the same path gets a new fileid
		// from Nextcloud's filecache; the new commit must not be misattributed
		// as a continuation of the old file's history just because the path matches.
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello again');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		// The old file's history lives under fileId 42; the recreated file has fileId 99.
		$snapshotMapper->method('findLatestForFileId')->with('testuser', 99)->willReturn(null);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (Snapshot $snapshot): bool => $snapshot->getParentSnapshotId() === null && $snapshot->getFileId() === 99))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'file1.txt', 'fileId' => 99]], 'Recreated file', 'testuser');

		$this->assertTrue($result['success']);
	}

	public function testCreateSnapshotRecordPopulatesAndInsertsSnapshot(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Snapshot $snapshot): bool {
				return $snapshot->getUserId() === 'testuser'
					&& $snapshot->getFilePath() === 'file1.txt'
					&& $snapshot->getCommitHash() === 'abc123'
					&& $snapshot->getMessage() === 'Initial commit'
					&& $snapshot->getParentSnapshotId() === null
					&& $snapshot->getStatus() === 'committed'
					&& $snapshot->getCreatedAt() === 1720000000;
			}))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->createSnapshotRecord('testuser', 'file1.txt', 'abc123', 'Initial commit', null, 'committed');

		$this->assertSame('testuser', $result->getUserId());
		$this->assertNull($result->getFileId());
	}

	public function testCreateSnapshotRecordStoresGivenFileId(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (Snapshot $snapshot): bool => $snapshot->getFileId() === 42))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->createSnapshotRecord('testuser', 'file1.txt', 'abc123', 'Initial commit', null, 'committed', 42);

		$this->assertSame(42, $result->getFileId());
	}

	public function testRollbackToSnapshotRestoresFileAndRecordsSnapshot(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/file1.txt', 'original');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');
		exec($this->gitCommand() . ' rev-parse HEAD', $headOutput);
		$originalCommitHash = trim($headOutput[0]);

		file_put_contents($this->tmpRepoPath . '/file1.txt', 'changed');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Second commit"');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$targetSnapshot = new Snapshot();
		$targetSnapshot->setId(1);
		$targetSnapshot->setUserId('testuser');
		$targetSnapshot->setFilePath('file1.txt');
		$targetSnapshot->setCommitHash($originalCommitHash);
		$targetSnapshot->setFileId(55);

		$mostRecentSnapshot = new Snapshot();
		$mostRecentSnapshot->setId(2);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('find')->with(1, 'testuser')->willReturn($targetSnapshot);
		// Chained by file id, like every other snapshot writer in this class, so the
		// new row hangs off the file's real latest snapshot even if that was recorded
		// under a different path after a rename.
		$snapshotMapper->method('findLatestForFileId')->with('testuser', 55)->willReturn($mostRecentSnapshot);
		$snapshotMapper->expects($this->never())->method('findAllForFile');
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Snapshot $snapshot): bool {
				return $snapshot->getUserId() === 'testuser'
					&& $snapshot->getFilePath() === 'file1.txt'
					&& $snapshot->getParentSnapshotId() === 2
					&& $snapshot->getStatus() === 'rolled_back'
					// Carried forward from the target snapshot being restored to,
					// so the new row still links to the same fileid identity - this
					// also correctly handles rolling back an already-deleted file.
					&& $snapshot->getFileId() === 55;
			}))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->rollbackToSnapshot($this->tmpRepoPath, 'file1.txt', 1, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertSame('original', file_get_contents($this->tmpRepoPath . '/file1.txt'));
	}

	public function testRollbackToSnapshotChainsByPathForLegacySnapshotWithoutFileId(): void {
		// A snapshot recorded before the file_id migration has nothing to chain by, so
		// the parent lookup falls back to an exact path match rather than dropping the
		// chain entirely.
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/file1.txt', 'original');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');
		exec($this->gitCommand() . ' rev-parse HEAD', $headOutput);
		$originalCommitHash = trim($headOutput[0]);

		file_put_contents($this->tmpRepoPath . '/file1.txt', 'changed');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Second commit"');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$targetSnapshot = new Snapshot();
		$targetSnapshot->setId(1);
		$targetSnapshot->setUserId('testuser');
		$targetSnapshot->setFilePath('file1.txt');
		$targetSnapshot->setCommitHash($originalCommitHash);
		$targetSnapshot->setFileId(null);

		$mostRecentSnapshot = new Snapshot();
		$mostRecentSnapshot->setId(7);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('find')->with(1, 'testuser')->willReturn($targetSnapshot);
		$snapshotMapper->method('findAllForFile')->with('testuser', 'file1.txt')->willReturn([$mostRecentSnapshot]);
		$snapshotMapper->expects($this->never())->method('findLatestForFileId');
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (Snapshot $snapshot): bool => $snapshot->getParentSnapshotId() === 7 && $snapshot->getFileId() === null))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->rollbackToSnapshot($this->tmpRepoPath, 'file1.txt', 1, 'testuser');

		$this->assertTrue($result['success']);
	}

	public function testRollbackToSnapshotFailsWhenSnapshotBelongsToDifferentUser(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$snapshot = new Snapshot();
		$snapshot->setId(1);
		$snapshot->setUserId('otheruser');
		$snapshot->setFilePath('file1.txt');
		$snapshot->setCommitHash('abc123');

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('find')->with(1, 'testuser')->willReturn($snapshot);
		$snapshotMapper->expects($this->never())->method('insert');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->rollbackToSnapshot($this->tmpRepoPath, 'file1.txt', 1, 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testRollbackToSnapshotFailsWhenSnapshotNotFound(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('find')->willThrowException(new DoesNotExistException('not found'));

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->rollbackToSnapshot($this->tmpRepoPath, 'file1.txt', 99, 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testGetDirectoryStatusSumsSizeOfGivenFilesOnly(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		mkdir($this->tmpRepoPath . '/folder');
		file_put_contents($this->tmpRepoPath . '/folder/a.txt', str_repeat('a', 10));
		file_put_contents($this->tmpRepoPath . '/folder/b.txt', str_repeat('b', 20));
		file_put_contents($this->tmpRepoPath . '/other.txt', str_repeat('c', 1000));

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->getDirectoryStatus($this->tmpRepoPath, ['folder/a.txt', 'folder/b.txt']);

		$this->assertTrue($result['success']);
		$this->assertSame(30, $result['totalSizeBytes']);
	}

	public function testGetDirectoryStatusReturnsUninitializedWhenNoGitRepository(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/a.txt', 'hello');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->getDirectoryStatus($this->tmpRepoPath, ['a.txt']);

		$this->assertTrue($result['success']);
		$this->assertSame('Uninitialized', $result['gitStatus']);
	}

	public function testGetDirectoryStatusReportsCleanWhenOnlyFilesOutsideDirectoryAreModified(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		mkdir($this->tmpRepoPath . '/folder');
		file_put_contents($this->tmpRepoPath . '/folder/a.txt', 'original');
		file_put_contents($this->tmpRepoPath . '/other.txt', 'original');
		exec($this->gitCommand() . ' add .');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		// Modify a file outside the scoped directory only.
		file_put_contents($this->tmpRepoPath . '/other.txt', 'changed');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->getDirectoryStatus($this->tmpRepoPath, ['folder/a.txt']);

		$this->assertTrue($result['success']);
		$this->assertSame('Clean', $result['gitStatus']);
	}

	public function testGetDirectoryStatusReportsModifiedWhenScopedFileIsChanged(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		mkdir($this->tmpRepoPath . '/folder');
		file_put_contents($this->tmpRepoPath . '/folder/a.txt', 'original');
		exec($this->gitCommand() . ' add .');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		file_put_contents($this->tmpRepoPath . '/folder/a.txt', 'changed');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->getDirectoryStatus($this->tmpRepoPath, ['folder/a.txt']);

		$this->assertTrue($result['success']);
		$this->assertSame('Modified', $result['gitStatus']);
	}

	public function testGetFileStatusesMarksOnlyChangedFilesAsModified(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		mkdir($this->tmpRepoPath . '/folder');
		file_put_contents($this->tmpRepoPath . '/folder/a.txt', 'original');
		file_put_contents($this->tmpRepoPath . '/folder/b.txt', 'original');
		exec($this->gitCommand() . ' add .');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		file_put_contents($this->tmpRepoPath . '/folder/a.txt', 'changed');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$statuses = $service->getFileStatuses($this->tmpRepoPath, ['folder/a.txt', 'folder/b.txt']);

		$this->assertSame([
			'folder/a.txt' => 'Modified',
			'folder/b.txt' => 'Unchanged',
		], $statuses);
	}

	public function testGetFileStatusesHandlesFilePathsContainingSpaces(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		mkdir($this->tmpRepoPath . '/Test Folder');
		file_put_contents($this->tmpRepoPath . '/Test Folder/status test.txt', 'original');
		file_put_contents($this->tmpRepoPath . '/Test Folder/unchanged.txt', 'original');
		exec($this->gitCommand() . ' add .');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		file_put_contents($this->tmpRepoPath . '/Test Folder/status test.txt', 'changed');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		// Without -z, git quotes paths containing spaces in --porcelain output
		// (e.g. `"Test Folder/status test.txt"`), which would never match a plain
		// path here and silently leave every file reported as 'Unchanged'. The
		// modified file is listed first so this also covers runGit() not eating
		// the leading space of git's own status code column (e.g. " M").
		$statuses = $service->getFileStatuses($this->tmpRepoPath, ['Test Folder/status test.txt', 'Test Folder/unchanged.txt']);

		$this->assertSame([
			'Test Folder/status test.txt' => 'Modified',
			'Test Folder/unchanged.txt' => 'Unchanged',
		], $statuses);
	}

	public function testGetFileStatusesHandlesRenamedFileWithoutCorruptingOtherEntries(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/a.txt', 'original');
		file_put_contents($this->tmpRepoPath . '/b.txt', 'original');
		exec($this->gitCommand() . ' add .');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		// `git mv` stages the rename immediately, so `git status --porcelain -z`
		// emits "R  renamed.txt\0a.txt\0" — the extra NUL field for the old path
		// has no "XY " status prefix and must not be parsed as its own entry.
		exec($this->gitCommand() . ' mv a.txt renamed.txt');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$statuses = $service->getFileStatuses($this->tmpRepoPath, ['renamed.txt', 'b.txt']);

		$this->assertSame([
			'renamed.txt' => 'Modified',
			'b.txt' => 'Unchanged',
		], $statuses);
	}

	public function testGetFileStatusesReturnsUnchangedWhenNoGitRepository(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/a.txt', 'hello');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$statuses = $service->getFileStatuses($this->tmpRepoPath, ['a.txt']);

		$this->assertSame(['a.txt' => 'Unchanged'], $statuses);
	}

	public function testGetCommittedDirectoriesGroupsFilesByDirectorySortedWithRootLast(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$rootFile = new Snapshot();
		$rootFile->setFilePath('readme.txt');

		$folderFileA = new Snapshot();
		$folderFileA->setFilePath('folder/b.txt');

		$folderFileB = new Snapshot();
		$folderFileB->setFilePath('folder/a.txt');

		$nestedFile = new Snapshot();
		$nestedFile->setFilePath('/folder/sub/c.txt');

		// A second snapshot for the same file (e.g. a later commit) must not
		// produce a duplicate entry in the file list.
		$folderFileADuplicate = new Snapshot();
		$folderFileADuplicate->setFilePath('folder/b.txt');

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForUser')->with('testuser')->willReturn([
			$rootFile,
			$folderFileA,
			$folderFileB,
			$nestedFile,
			$folderFileADuplicate,
		]);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$directories = $service->getCommittedDirectories('testuser');

		$this->assertSame([
			['path' => '/', 'files' => ['readme.txt']],
			['path' => 'folder', 'files' => ['folder/a.txt', 'folder/b.txt']],
			['path' => 'folder/sub', 'files' => ['folder/sub/c.txt']],
		], $directories);
	}

	public function testGetCommittedDirectoriesReturnsEmptyArrayForUserWithNoSnapshots(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForUser')->with('testuser')->willReturn([]);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$this->assertSame([], $service->getCommittedDirectories('testuser'));
	}

	public function testGetLatestStatusByFilePathKeepsOnlyTheNewestStatusPerPath(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		// findAllForUser is ordered newest-first, so the first row seen for a path wins.
		$newest = new Snapshot();
		$newest->setFilePath('folder/a.txt');
		$newest->setStatus('deleted');

		$older = new Snapshot();
		$older->setFilePath('folder/a.txt');
		$older->setStatus('committed');

		$otherFile = new Snapshot();
		$otherFile->setFilePath('/folder/b.txt');
		$otherFile->setStatus('rolled_back');

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForUser')->with('testuser')->willReturn([$newest, $older, $otherFile]);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$this->assertSame([
			// Keyed without a leading slash, matching every other path in this class.
			'folder/a.txt' => 'deleted',
			'folder/b.txt' => 'rolled_back',
		], $service->getLatestStatusByFilePath('testuser'));
	}

	public function testSnapshotRowsAreFetchedOncePerRequestAcrossReaders(): void {
		// A dashboard load reads the same rows from two angles; VcsService is built
		// fresh per request, so that must be one query rather than one per reader.
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$snapshot = new Snapshot();
		$snapshot->setFilePath('folder/a.txt');
		$snapshot->setStatus('committed');

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->once())
			->method('findAllForUser')
			->with('testuser')
			->willReturn([$snapshot]);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$service->getCommittedDirectories('testuser');
		$service->getLatestStatusByFilePath('testuser');
		$service->getCommittedDirectories('testuser');

		$this->addToAssertionCount(1);
	}

	public function testSnapshotRowsAreRefetchedAfterANewSnapshotIsRecorded(): void {
		// The per-request memo must not survive a write, or a caller that commits and
		// then re-reads in the same request would see stale rows.
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->exactly(2))
			->method('findAllForUser')
			->with('testuser')
			->willReturn([]);
		$snapshotMapper->method('insert')->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$service->getCommittedDirectories('testuser');
		$service->createSnapshotRecord('testuser', 'folder/a.txt', 'abc123', 'msg', null, 'committed', 7);
		$service->getCommittedDirectories('testuser');

		$this->addToAssertionCount(1);
	}

	public function testUntrackFileDeletesByFileIdWhenAvailable(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$snapshot = new Snapshot();
		$snapshot->setFilePath('folder/a.txt');
		$snapshot->setFileId(42);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForFile')->with('testuser', 'folder/a.txt')->willReturn([$snapshot]);
		$snapshotMapper->expects($this->once())->method('deleteAllForFileId')->with('testuser', 42);
		$snapshotMapper->expects($this->never())->method('deleteAllForFile');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->untrackFile('testuser', 'folder/a.txt');

		$this->assertTrue($result['success']);
	}

	public function testUntrackFileFallsBackToPathMatchWhenFileIdMissing(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$snapshot = new Snapshot();
		$snapshot->setFilePath('legacy.txt');

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForFile')->with('testuser', 'legacy.txt')->willReturn([$snapshot]);
		$snapshotMapper->expects($this->once())->method('deleteAllForFile')->with('testuser', 'legacy.txt');
		$snapshotMapper->expects($this->never())->method('deleteAllForFileId');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->untrackFile('testuser', 'legacy.txt');

		$this->assertTrue($result['success']);
	}

	public function testUntrackFileFailsWhenFileHasNoGitCloudHistory(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForFile')->willReturn([]);
		$snapshotMapper->expects($this->never())->method('deleteAllForFileId');
		$snapshotMapper->expects($this->never())->method('deleteAllForFile');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->untrackFile('testuser', 'untracked.txt');

		$this->assertFalse($result['success']);
	}

	public function testUntrackDirectoryUntracksFilesUnderPrefixIncludingSubdirectories(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$docsFile = new Snapshot();
		$docsFile->setFilePath('docs/readme.md');
		$docsFile->setFileId(1);

		$nestedFile = new Snapshot();
		$nestedFile->setFilePath('docs/sub/notes.txt');
		$nestedFile->setFileId(2);

		$otherFile = new Snapshot();
		$otherFile->setFilePath('other/file.txt');
		$otherFile->setFileId(3);

		$rootFile = new Snapshot();
		$rootFile->setFilePath('root.txt');
		$rootFile->setFileId(4);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForUser')->with('testuser')
			->willReturn([$docsFile, $nestedFile, $otherFile, $rootFile]);
		$snapshotMapper->method('findAllForFile')->willReturnMap([
			['testuser', 'docs/readme.md', [$docsFile]],
			['testuser', 'docs/sub/notes.txt', [$nestedFile]],
		]);
		$snapshotMapper->expects($this->exactly(2))->method('deleteAllForFileId')
			->with('testuser', $this->logicalOr(1, 2));

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->untrackDirectory('testuser', 'docs');

		$this->assertTrue($result['success']);
	}

	public function testUntrackDirectoryAtRootOnlyAffectsTopLevelFiles(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$docsFile = new Snapshot();
		$docsFile->setFilePath('docs/readme.md');
		$docsFile->setFileId(1);

		$rootFile = new Snapshot();
		$rootFile->setFilePath('root.txt');
		$rootFile->setFileId(4);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForUser')->with('testuser')->willReturn([$docsFile, $rootFile]);
		$snapshotMapper->method('findAllForFile')->with('testuser', 'root.txt')->willReturn([$rootFile]);
		$snapshotMapper->expects($this->once())->method('deleteAllForFileId')->with('testuser', 4);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->untrackDirectory('testuser', '/');

		$this->assertTrue($result['success']);
	}

	public function testUntrackDirectoryFailsWhenDirectoryHasNoTrackedFiles(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForUser')->with('testuser')->willReturn([]);
		$snapshotMapper->expects($this->never())->method('deleteAllForFileId');
		$snapshotMapper->expects($this->never())->method('deleteAllForFile');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->untrackDirectory('testuser', 'nonexistent');

		$this->assertFalse($result['success']);
	}

	public function testDeleteHistoryRemovesGitDirectoryAndReinitializes(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->once())->method('deleteAllForUser')->with('testuser');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->deleteHistory($this->tmpRepoPath, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertDirectoryExists($this->tmpHomePath . '/' . VcsService::GIT_DIRECTORY_NAME);
		$this->assertDirectoryDoesNotExist($this->tmpRepoPath . '/.git');

		exec($this->gitCommand() . ' rev-parse HEAD 2>&1', $output, $exitCode);
		$this->assertNotSame(0, $exitCode);
	}

	public function testDeleteHistoryLeavesWorkingTreeFilesIntact(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);
		$service->deleteHistory($this->tmpRepoPath, 'testuser');

		$this->assertSame('hello', file_get_contents($this->tmpRepoPath . '/file1.txt'));
	}

	public function testDeleteHistoryFailsWhenRepositoryPathMissing(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->never())->method('deleteAllForUser');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->deleteHistory('/nonexistent/path/' . uniqid(), 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testCreateHistoryBackupProducesExtractableArchiveContainingGitDirectory(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->createHistoryBackup($this->tmpRepoPath, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertFileExists($result['path']);

		exec('tar -tzf ' . escapeshellarg($result['path']), $entries, $exitCode);
		$this->assertSame(0, $exitCode);
		$this->assertContains(VcsService::GIT_DIRECTORY_NAME . '/', $entries);

		unlink($result['path']);
	}

	public function testCreateHistoryBackupFailsWhenRepositoryPathMissing(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->createHistoryBackup('/nonexistent/path/' . uniqid(), 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testCreateHistoryBackupFailsWhenNoHistoryExistsYet(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->createHistoryBackup($this->tmpRepoPath, 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testAutoCommitDeleteStagesRemovalAndRecordsDeletedSnapshot(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		// The file is already gone from the working tree by the time GitCloud
		// reacts to the delete event - `git add` on a missing path stages the
		// removal exactly like `git rm` would.
		unlink($this->tmpRepoPath . '/file1.txt');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$previousSnapshot = new Snapshot();
		$previousSnapshot->setId(3);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->with('testuser', 42)->willReturn($previousSnapshot);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Snapshot $snapshot): bool {
				return $snapshot->getUserId() === 'testuser'
					&& $snapshot->getFilePath() === 'file1.txt'
					&& $snapshot->getParentSnapshotId() === 3
					&& $snapshot->getStatus() === 'deleted'
					&& $snapshot->getFileId() === 42
					&& preg_match('/^[0-9a-f]{40}$/', $snapshot->getCommitHash()) === 1;
			}))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->autoCommitDelete($this->tmpRepoPath, 'file1.txt', 42, 'testuser');

		$this->assertTrue($result['success']);

		exec($this->gitCommand() . ' log -1 --pretty=%s', $logOutput);
		$this->assertSame('Auto-commit: deleted file1.txt', $logOutput[0]);
	}

	public function testAutoCommitDeleteFailsWhenRepositoryNotInitialized(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->never())->method('insert');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->autoCommitDelete($this->tmpRepoPath, 'file1.txt', 42, 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testAutoCommitDeleteFailsWhenNothingStagedForThatPath(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		// Nothing was ever committed at this path, so `git add` on it stages nothing.
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->never())->method('insert');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->autoCommitDelete($this->tmpRepoPath, 'never-committed.txt', 42, 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testAutoCommitRenameStagesBothPathsAndRecordsCommittedSnapshotAtNewPath(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/old.txt', 'hello');
		exec($this->gitCommand() . ' add old.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		// Nextcloud's rename/move has already completed on disk by the time this
		// runs - there is no old.txt left to `git mv` from.
		rename($this->tmpRepoPath . '/old.txt', $this->tmpRepoPath . '/new.txt');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$previousSnapshot = new Snapshot();
		$previousSnapshot->setId(9);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->with('testuser', 42)->willReturn($previousSnapshot);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Snapshot $snapshot): bool {
				return $snapshot->getUserId() === 'testuser'
					&& $snapshot->getFilePath() === 'new.txt'
					&& $snapshot->getParentSnapshotId() === 9
					&& $snapshot->getStatus() === 'committed'
					&& $snapshot->getFileId() === 42;
			}))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->autoCommitRename($this->tmpRepoPath, 'old.txt', 'new.txt', 42, 'testuser');

		$this->assertTrue($result['success']);

		exec($this->gitCommand() . ' log -1 --pretty=%s', $logOutput);
		$this->assertSame('Auto-commit: renamed old.txt to new.txt', $logOutput[0]);
	}

	public function testAutoCommitRenameFailsWhenRepositoryNotInitialized(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->never())->method('insert');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->autoCommitRename($this->tmpRepoPath, 'old.txt', 'new.txt', 42, 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testAutoCommitRestoreStagesFileAndRecordsCommittedSnapshotClearingDeletedStatus(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');
		exec($this->gitCommand() . ' rm -q file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Auto-commit: deleted file1.txt"');

		// Nextcloud's trash restore has already put the file back on disk by the
		// time this runs, but git's index still has it removed from the earlier
		// delete commit.
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$previousSnapshot = new Snapshot();
		$previousSnapshot->setId(5);
		$previousSnapshot->setStatus('deleted');

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->with('testuser', 42)->willReturn($previousSnapshot);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(function (Snapshot $snapshot): bool {
				return $snapshot->getUserId() === 'testuser'
					&& $snapshot->getFilePath() === 'file1.txt'
					&& $snapshot->getParentSnapshotId() === 5
					&& $snapshot->getStatus() === 'committed'
					&& $snapshot->getFileId() === 42;
			}))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->autoCommitRestore($this->tmpRepoPath, 'file1.txt', 42, 'testuser');

		$this->assertTrue($result['success']);

		exec($this->gitCommand() . ' log -1 --pretty=%s', $logOutput);
		$this->assertSame('Auto-commit: restored file1.txt', $logOutput[0]);
	}

	public function testAutoCommitRestoreFailsWhenRepositoryNotInitialized(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->never())->method('insert');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->autoCommitRestore($this->tmpRepoPath, 'file1.txt', 42, 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testResolveRepositoryPathReturnsFalseForNonLocalStorage(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(false);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$this->assertFalse($service->resolveRepositoryPath($userFolder));
	}

	public function testResolveRepositoryPathReturnsLocalFilePathForLocalStorage(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$this->assertSame('/data/testuser/files', $service->resolveRepositoryPath($userFolder));
	}

	public function testRunGitReturnsClearErrorWhenGitBinaryNotOnPath(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$originalPath = getenv('PATH');
		putenv('PATH=' . sys_get_temp_dir());
		try {
			$result = $service->runGit($this->tmpRepoPath, ['init']);
		} finally {
			putenv($originalPath === false ? 'PATH' : 'PATH=' . $originalPath);
		}

		$this->assertFalse($result['success']);
		$this->assertSame(VcsService::GIT_NOT_INSTALLED_MESSAGE, $result['output']);
	}

	public function testCommitChangesFailsWithClearErrorWhenGitBinaryNotOnPath(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->never())->method('insert');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$originalPath = getenv('PATH');
		putenv('PATH=' . sys_get_temp_dir());
		try {
			$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'file1.txt', 'fileId' => 42]], 'Initial commit', 'testuser');
		} finally {
			putenv($originalPath === false ? 'PATH' : 'PATH=' . $originalPath);
		}

		$this->assertFalse($result['success']);
		$this->assertStringContainsString(VcsService::GIT_NOT_INSTALLED_MESSAGE, $result['message']);
	}

	public function testRunGitSurfacesRealReasonWhenProcOpenFailsForReasonsOtherThanMissingGit(): void {
		// A nonexistent cwd only makes proc_open() fail on PHP 8.3+, which starts the
		// process with posix_spawn(). PHP 8.2 forks and ignores a failed chdir(), so the
		// command just runs in PHP's own cwd and succeeds - nothing here to assert on.
		if (PHP_VERSION_ID < 80300) {
			$this->markTestSkipped('proc_open() ignores a nonexistent cwd before PHP 8.3.');
		}

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		// git is present on PATH, but the working directory itself doesn't exist,
		// so proc_open() fails for a different reason than "git isn't installed".
		$result = $service->runGit('/nonexistent/gitcloud-test-path-' . uniqid(), ['--version']);

		$this->assertFalse($result['success']);
		$this->assertStringStartsWith('Unable to start the git process: ', $result['output']);
		$this->assertNotSame('Unable to start the git process: ', $result['output']);
	}

	public function testRunGitPrefersBundledBinaryForCurrentArchitectureWhenPresentAndExecutable(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$appPath = $this->createFakeBundledGitBinary('BUNDLED_GIT_MARKER');

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($appPath);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager);

		$result = $service->runGit($this->tmpRepoPath, ['--version']);

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('BUNDLED_GIT_MARKER', $result['output']);
	}

	public function testRunGitPointsTheBundledBinarysExecPathAtItsOwnDirectory(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		// A fake bundled git that prints its arguments, one per line.
		$appPath = $this->createFakeBundledGitBinary('unused');
		$binDir = $appPath . '/bin/' . $this->currentBundledArchDir();
		file_put_contents($binDir . '/git', "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($appPath);

		$service = new VcsService($this->createMock(LoggerInterface::class), $this->createMock(SnapshotMapper::class), $this->createMock(ITimeFactory::class), $appManager);

		$result = $service->runGit($this->tmpRepoPath, ['--version']);

		$this->assertTrue($result['success']);
		$this->assertSame(['--exec-path=' . $binDir, '--version'], explode("\n", $result['output']));
	}

	public function testRunGitPassesNoExecPathToSystemGit(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$appPath = $this->createFakeBundledGitBinary('BUNDLED_GIT_MARKER');
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($appPath);

		$service = new VcsService($this->createMock(LoggerInterface::class), $this->createMock(SnapshotMapper::class), $this->createMock(ITimeFactory::class), $appManager, $this->createAppConfigWithGitBinaryMode('system'));

		// System git keeps its own exec path: `git --exec-path` prints it, and it is
		// never the bundled binary's directory.
		$result = $service->runGit($this->tmpRepoPath, ['--exec-path']);

		$this->assertTrue($result['success']);
		$this->assertNotSame('', $result['output']);
		$this->assertStringNotContainsString($appPath, $result['output']);
	}

	public function testRunGitFallsBackToSystemGitWhenBundledBinaryDoesNotExist(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		// Real app path, but nothing was ever fetched into bin/<arch>/git under it.
		$this->tmpAppPath = sys_get_temp_dir() . '/gitcloud-test-app-' . uniqid();
		mkdir($this->tmpAppPath);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($this->tmpAppPath);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager);

		$result = $service->runGit($this->tmpRepoPath, ['--version']);

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('git version', $result['output']);
	}

	public function testRunGitFallsBackToSystemGitWhenBundledBinaryExistsButIsNotExecutable(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$appPath = $this->createFakeBundledGitBinary('BUNDLED_GIT_MARKER', executable: false);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($appPath);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager);

		$result = $service->runGit($this->tmpRepoPath, ['--version']);

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('git version', $result['output']);
		$this->assertStringNotContainsString('BUNDLED_GIT_MARKER', $result['output']);
	}

	public function testRunGitFallsBackToSystemGitWhenAppPathCannotBeResolved(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willThrowException(new AppPathNotFoundException());

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager);

		$result = $service->runGit($this->tmpRepoPath, ['--version']);

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('git version', $result['output']);
	}

	public function testRunGitStillFailsWithClearErrorWhenNeitherBundledNorSystemGitIsAvailable(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		// Real app path, but nothing was ever fetched into bin/<arch>/git under it,
		// combined with no system git on PATH - the worst case, still a clear error.
		$this->tmpAppPath = sys_get_temp_dir() . '/gitcloud-test-app-' . uniqid();
		mkdir($this->tmpAppPath);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($this->tmpAppPath);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager);

		$originalPath = getenv('PATH');
		putenv('PATH=' . sys_get_temp_dir());
		try {
			$result = $service->runGit($this->tmpRepoPath, ['--version']);
		} finally {
			putenv($originalPath === false ? 'PATH' : 'PATH=' . $originalPath);
		}

		$this->assertFalse($result['success']);
		$this->assertSame(VcsService::GIT_NOT_INSTALLED_MESSAGE, $result['output']);
	}

	/**
	 * Builds an IAppConfig mock whose git_binary_mode value is fixed to $mode,
	 * mirroring exactly how VcsService reads it: getValueString(APP_ID, 'git_binary_mode', 'auto').
	 */
	private function createAppConfigWithGitBinaryMode(string $mode): IAppConfig {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->with('gitcloud', 'git_binary_mode', 'auto')->willReturn($mode);

		return $appConfig;
	}

	public function testResolveGitBinaryModeSystemIgnoresBundledBinaryEvenWhenPresent(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$appPath = $this->createFakeBundledGitBinary('BUNDLED_GIT_MARKER');

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($appPath);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$appConfig = $this->createAppConfigWithGitBinaryMode('system');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager, $appConfig);

		$result = $service->runGit($this->tmpRepoPath, ['--version']);

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('git version', $result['output']);
		$this->assertStringNotContainsString('BUNDLED_GIT_MARKER', $result['output']);
	}

	public function testResolveGitBinaryModeStaticUsesBundledBinaryEvenWhenSystemGitAlsoExists(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$appPath = $this->createFakeBundledGitBinary('BUNDLED_GIT_MARKER');

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($appPath);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$appConfig = $this->createAppConfigWithGitBinaryMode('static');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager, $appConfig);

		$result = $service->runGit($this->tmpRepoPath, ['--version']);

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('BUNDLED_GIT_MARKER', $result['output']);
	}

	public function testResolveGitBinaryModeStaticFailsWithDedicatedMessageWhenNoBundledBinaryExists(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		// Real app path, but nothing was ever fetched into bin/<arch>/git under it -
		// "static" mode must not silently fall back to system git even though it's
		// on PATH in this test environment.
		$this->tmpAppPath = sys_get_temp_dir() . '/gitcloud-test-app-' . uniqid();
		mkdir($this->tmpAppPath);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($this->tmpAppPath);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$appConfig = $this->createAppConfigWithGitBinaryMode('static');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager, $appConfig);

		$result = $service->runGit($this->tmpRepoPath, ['--version']);

		$this->assertFalse($result['success']);
		$this->assertSame(VcsService::GIT_STATIC_SELECTED_BUT_MISSING_MESSAGE, $result['output']);
	}

	public function testGetGitBinaryStatusReportsStaticAsResolvedWhenBundledBinaryPreferredInAutoMode(): void {
		$appPath = $this->createFakeBundledGitBinary('BUNDLED_GIT_MARKER');

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($appPath);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$appConfig = $this->createAppConfigWithGitBinaryMode('auto');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager, $appConfig);

		$status = $service->getGitBinaryStatus();

		$this->assertSame('auto', $status['mode']);
		$this->assertTrue($status['staticGitAvailable']);
		$this->assertSame('static', $status['resolvedBinary']);
	}

	public function testGetGitBinaryStatusReportsNoneWhenModeIsStaticAndNoBundledBinaryExists(): void {
		$this->tmpAppPath = sys_get_temp_dir() . '/gitcloud-test-app-' . uniqid();
		mkdir($this->tmpAppPath);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($this->tmpAppPath);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$appConfig = $this->createAppConfigWithGitBinaryMode('static');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory, $appManager, $appConfig);

		$status = $service->getGitBinaryStatus();

		$this->assertSame('static', $status['mode']);
		$this->assertFalse($status['staticGitAvailable']);
		$this->assertSame('none', $status['resolvedBinary']);
	}

	public function testResolveGitDirectoryPutsTheRepositoryBesideTheWorkingTreeNotInsideIt(): void {
		$service = new VcsService(
			$this->createMock(LoggerInterface::class),
			$this->createMock(SnapshotMapper::class),
			$this->createMock(ITimeFactory::class),
		);

		$gitDirectory = $service->resolveGitDirectory('/var/www/html/data/alice/files');

		$this->assertSame('/var/www/html/data/alice/gitcloud', $gitDirectory);
		// The whole point of the relocation: nothing under the user's own files directory,
		// which is what Nextcloud exposes over the Files app, WebDAV and sync clients.
		$this->assertStringNotContainsString('/files/', $gitDirectory);
	}

	public function testCommitChangesCreatesTheRepositoryBesideTheWorkingTreeLeavingNoDotGitInIt(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->willReturn(null);
		$snapshotMapper->method('insert')->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'file1.txt', 'fileId' => 7]], 'first', 'testuser');

		$this->assertTrue($result['success']);
		$this->assertDirectoryExists($this->tmpHomePath . '/' . VcsService::GIT_DIRECTORY_NAME);
		$this->assertDirectoryDoesNotExist($this->tmpRepoPath . '/.git');
		$this->assertFileDoesNotExist($this->tmpRepoPath . '/.git');
	}

	public function testCommitChangesWritesItsIdentityConfigIntoTheRelocatedRepositoryNotTheUsersFiles(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->willReturn(null);
		$snapshotMapper->method('insert')->willReturnArgument(0);

		$service = new VcsService(
			$this->createMock(LoggerInterface::class),
			$snapshotMapper,
			$this->createMock(ITimeFactory::class),
		);

		$this->assertTrue($service->commitChanges($this->tmpRepoPath, [['path' => 'file1.txt', 'fileId' => 7]], 'first', 'testuser')['success']);

		// Identity setup goes through runGitConfigGet/Set, which must also be pointed at
		// the relocated repository - otherwise it would silently read and write the
		// server-wide git config instead of this user's repository.
		$config = file_get_contents($this->tmpHomePath . '/' . VcsService::GIT_DIRECTORY_NAME . '/config');
		$this->assertStringContainsString('[user]', $config);
		$this->assertStringContainsString('bare = false', $config);
	}

	public function testCommitChangesTreatsAGlobCharacterInAFilenameAsALiteralPath(): void {
		// `*`, `?`, `[` and `]` are all legal Nextcloud filenames, but a bare path after
		// `--` is still a *pathspec*: `--` stops option parsing, not glob matching. So
		// committing a real file named `report-*.txt` used to silently commit every
		// sibling it happened to match, with a snapshot row recorded for only one of them.
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/report-*.txt', 'the literally-named file');
		file_put_contents($this->tmpRepoPath . '/report-private.txt', 'secret data');
		file_put_contents($this->tmpRepoPath . '/report-public.txt', 'public data');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->willReturn(null);
		$snapshotMapper->method('insert')->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'report-*.txt', 'fileId' => 42]], 'Commit the glob-named file', 'testuser');

		$this->assertTrue($result['success']);

		$committed = [];
		exec($this->gitCommand() . ' show --name-only --format= HEAD', $committed);
		$committed = array_values(array_filter(array_map('trim', $committed), static fn (string $line): bool => $line !== ''));

		$this->assertSame(['report-*.txt'], $committed);
	}

	public function testRollbackToSnapshotOnlyRestoresTheRequestedFileWhenItsNameContainsAGlobCharacter(): void {
		// The rollback half of the same pathspec-globbing defect, and the damaging one:
		// `git checkout <hash> -- report-*.txt` used to overwrite every matching sibling
		// on disk with whatever content that commit held, destroying uncommitted work.
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/report-*.txt', 'glob file v1');
		file_put_contents($this->tmpRepoPath . '/report-private.txt', 'secret data');
		exec($this->gitCommand() . ' add -A');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');
		exec($this->gitCommand() . ' rev-parse HEAD', $headOutput);
		$originalCommitHash = trim($headOutput[0]);

		file_put_contents($this->tmpRepoPath . '/report-*.txt', 'glob file v2');
		file_put_contents($this->tmpRepoPath . '/report-private.txt', 'IMPORTANT NEW PRIVATE WORK');
		exec($this->gitCommand() . ' add -A');
		exec($this->gitCommand() . ' commit -q -m "Second commit"');
		file_put_contents($this->tmpRepoPath . '/report-private.txt', 'EVEN NEWER UNCOMMITTED WORK');

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$targetSnapshot = new Snapshot();
		$targetSnapshot->setId(1);
		$targetSnapshot->setUserId('testuser');
		$targetSnapshot->setFilePath('report-*.txt');
		$targetSnapshot->setCommitHash($originalCommitHash);
		$targetSnapshot->setFileId(55);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('find')->with(1, 'testuser')->willReturn($targetSnapshot);
		$snapshotMapper->method('findLatestForFileId')->willReturn(null);
		$snapshotMapper->method('insert')->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->rollbackToSnapshot($this->tmpRepoPath, 'report-*.txt', 1, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertSame('glob file v1', file_get_contents($this->tmpRepoPath . '/report-*.txt'));
		$this->assertSame('EVEN NEWER UNCOMMITTED WORK', file_get_contents($this->tmpRepoPath . '/report-private.txt'));
	}

	public function testCommitChangesRelinksAFileGitAlreadyTracksButGitCloudHasNoHistoryFor(): void {
		// The "Stop tracking, then change your mind" flow: untrackFile() deletes the
		// snapshot rows and deliberately leaves git history alone, so `git diff --cached`
		// is empty on the next commit and the file used to be stuck as `Uncommitted`
		// forever. Nothing new is committed, but the file is tracked again from HEAD.
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/alpha.txt', 'unchanged content');
		exec($this->gitCommand() . ' add alpha.txt');
		exec($this->gitCommand() . ' commit -q -m "Committed before untracking"');
		exec($this->gitCommand() . ' rev-parse HEAD', $headOutput);
		$headCommitHash = trim($headOutput[0]);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		// No GitCloud history at all - exactly the state untrackFile() leaves behind.
		$snapshotMapper->method('findLatestForFileId')->willReturn(null);
		$snapshotMapper->method('findAllForFile')->willReturn([]);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (Snapshot $snapshot): bool => $snapshot->getFilePath() === 'alpha.txt'
				&& $snapshot->getCommitHash() === $headCommitHash
				&& $snapshot->getStatus() === 'committed'
				&& $snapshot->getParentSnapshotId() === null
				&& $snapshot->getFileId() === 42))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'alpha.txt', 'fileId' => 42]], 'Track this again', 'testuser');

		$this->assertTrue($result['success']);
	}

	public function testCommitChangesStillReportsNothingToCommitForAnUnchangedFileItAlreadyTracks(): void {
		// The counterpart to the test above: a file GitCloud *does* have history for
		// genuinely has nothing to commit, and must keep the original message rather
		// than silently accumulating a duplicate snapshot row on every click.
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/alpha.txt', 'unchanged content');
		exec($this->gitCommand() . ' add alpha.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		$existingSnapshot = new Snapshot();
		$existingSnapshot->setId(3);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->willReturn($existingSnapshot);
		$snapshotMapper->expects($this->never())->method('insert');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'alpha.txt', 'fileId' => 42]], 'Nothing changed', 'testuser');

		$this->assertFalse($result['success']);
		$this->assertSame('No changes to commit for the selected file(s).', $result['message']);
	}

	public function testCommitChangesOnlyRelinksTheFilesGitCloudHasNoHistoryFor(): void {
		// A mixed selection: nothing has changed on disk, so nothing is staged, but only
		// the file GitCloud has lost its history for needs a row recording against HEAD.
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');

		file_put_contents($this->tmpRepoPath . '/tracked.txt', 'still tracked');
		file_put_contents($this->tmpRepoPath . '/untracked.txt', 'untracked by gitcloud');
		exec($this->gitCommand() . ' add -A');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		$existingSnapshot = new Snapshot();
		$existingSnapshot->setId(3);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')
			->willReturnCallback(static fn (string $userId, int $fileId): ?Snapshot => $fileId === 42 ? $existingSnapshot : null);
		$snapshotMapper->method('findAllForFile')->willReturn([]);
		$snapshotMapper->expects($this->once())
			->method('insert')
			->with($this->callback(fn (Snapshot $snapshot): bool => $snapshot->getFilePath() === 'untracked.txt'))
			->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->commitChanges(
			$this->tmpRepoPath,
			[['path' => 'tracked.txt', 'fileId' => 42], ['path' => 'untracked.txt', 'fileId' => 43]],
			'Track this again',
			'testuser',
		);

		$this->assertTrue($result['success']);
	}

	public function testCommitChangesHoldsAnExclusiveRepositoryLockWhileItRuns(): void {
		// Concurrent commits used to collide on git's own `index.lock` and mostly fail,
		// leaking raw git stderr to the user. flock() locks belong to the open file
		// description, so a second fopen() of the same path inside this same process
		// genuinely contends for the lock and proves it is held.
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');
		$lockPath = $this->tmpHomePath . '/' . VcsService::GIT_DIRECTORY_NAME . '.lock';

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$lockedDuringCommit = null;
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findLatestForFileId')->willReturn(null);
		$snapshotMapper->method('insert')
			->willReturnCallback(function (Snapshot $snapshot) use ($lockPath, &$lockedDuringCommit): Snapshot {
				$contender = fopen($lockPath, 'c');
				$lockedDuringCommit = !flock($contender, LOCK_EX | LOCK_NB);
				fclose($contender);

				return $snapshot;
			});

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'file1.txt', 'fileId' => 42]], 'Initial commit', 'testuser');

		$this->assertTrue($result['success']);
		$this->assertTrue($lockedDuringCommit, 'The repository lock should be held for the whole stage->commit->record sequence.');

		$afterwards = fopen($lockPath, 'c');
		$this->assertTrue(flock($afterwards, LOCK_EX | LOCK_NB), 'The repository lock should be released once the commit finishes.');
		flock($afterwards, LOCK_UN);
		fclose($afterwards);
	}

	public function testDeleteHistoryRefusesAndKeepsSnapshotsWhenTheGitDirectoryIsNotWritable(): void {
		// A wipe that can only partially succeed used to report success anyway, leaving a
		// half-deleted repository that hasRepository()'s bare is_dir() still accepts (so
		// ensureRepository() never reinitialised it) with every snapshot row already
		// gone - i.e. no history, no rows, a broken repository, and a green message.
		if (posix_getuid() === 0) {
			$this->markTestSkipped('Root ignores permission bits, so a read-only directory would not actually block the wipe.');
		}

		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');
		file_put_contents($this->tmpRepoPath . '/file1.txt', 'hello');
		exec($this->gitCommand() . ' add file1.txt');
		exec($this->gitCommand() . ' commit -q -m "Initial commit"');

		$gitDirectory = $this->tmpHomePath . '/' . VcsService::GIT_DIRECTORY_NAME;
		chmod($gitDirectory, 0500);

		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->expects($this->never())->method('deleteAllForUser');

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$result = $service->deleteHistory($this->tmpRepoPath, 'testuser');

		chmod($gitDirectory, 0700);

		$this->assertFalse($result['success']);
		$this->assertStringContainsString('not writable', $result['message']);
		// Nothing was touched, so the repository is still a working one rather than a
		// half-emptied shell: its history is intact and readable.
		$log = [];
		exec($this->gitCommand() . ' log --oneline', $log);
		$this->assertCount(1, $log);
	}

	public function testCreateSnapshotRecordTruncatesAnOverlongMessageToTheColumnLimit(): void {
		// `gitcloud_snapshots`.`message` is a 4000-character column. A longer message
		// used to make the insert throw *after* git had already committed, leaving the
		// file in git history with no snapshot row - stuck as Uncommitted forever. A
		// user-supplied message is rejected at the API boundary; this is the safety net
		// for the messages GitCloud generates itself, which embed unbounded file paths.
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000000);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('insert')->willReturnArgument(0);

		$service = new VcsService($logger, $snapshotMapper, $timeFactory);

		$snapshot = $service->createSnapshotRecord('testuser', 'file1.txt', 'abc123', str_repeat('x', 5000), null, 'committed', 42);

		$this->assertSame(VcsService::MAX_COMMIT_MESSAGE_LENGTH, mb_strlen($snapshot->getMessage()));
	}

	/**
	 * Commits $content to $path in the test repository and returns the new commit hash.
	 */
	private function commitFile(string $path, string $content): string {
		$fullPath = $this->tmpRepoPath . '/' . $path;
		if (!is_dir(dirname($fullPath))) {
			mkdir(dirname($fullPath), 0755, true);
		}
		file_put_contents($fullPath, $content);
		exec($this->gitCommand() . ' add -A');
		exec($this->gitCommand() . ' commit -q -m ' . escapeshellarg('commit ' . $path));
		$headOutput = [];
		exec($this->gitCommand() . ' rev-parse HEAD', $headOutput);

		return trim($headOutput[0]);
	}

	private function initDiffTestRepository(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');
	}

	private function diffSnapshot(int $id, string $path, string $hash, ?int $parentId = null, string $status = 'committed', string $userId = 'testuser'): Snapshot {
		$snapshot = new Snapshot();
		$snapshot->setId($id);
		$snapshot->setUserId($userId);
		$snapshot->setFilePath($path);
		$snapshot->setCommitHash($hash);
		$snapshot->setParentSnapshotId($parentId);
		$snapshot->setStatus($status);

		return $snapshot;
	}

	/**
	 * @param array<int, Snapshot> $snapshotsById
	 */
	private function diffService(array $snapshotsById): VcsService {
		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('find')->willReturnCallback(function (int $id, string $userId) use ($snapshotsById): Snapshot {
			if (!isset($snapshotsById[$id]) || $snapshotsById[$id]->getUserId() !== $userId) {
				throw new DoesNotExistException('not found');
			}
			return $snapshotsById[$id];
		});
		$snapshotMapper->expects($this->never())->method('insert');

		return new VcsService($this->createMock(LoggerInterface::class), $snapshotMapper, $this->createMock(ITimeFactory::class));
	}

	public function testGetSnapshotDiffAgainstParentShowsWhatTheSnapshotChanged(): void {
		$this->initDiffTestRepository();
		$firstHash = $this->commitFile('notes.txt', "line one\nline two\n");
		$secondHash = $this->commitFile('notes.txt', "line one\nline 2\n");

		$service = $this->diffService([
			1 => $this->diffSnapshot(1, 'notes.txt', $firstHash),
			2 => $this->diffSnapshot(2, 'notes.txt', $secondHash, 1),
		]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'notes.txt', 2, VcsService::DIFF_AGAINST_PARENT, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertFalse($result['binary']);
		$this->assertFalse($result['truncated']);
		$this->assertStringContainsString("-line two\n+line 2", $result['diff']);
		$this->assertStringNotContainsString('-line one', $result['diff']);
	}

	public function testGetSnapshotDiffAgainstParentShowsEverythingAddedForAFirstSnapshot(): void {
		$this->initDiffTestRepository();
		$hash = $this->commitFile('notes.txt', "hello\n");

		$service = $this->diffService([1 => $this->diffSnapshot(1, 'notes.txt', $hash)]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'notes.txt', 1, VcsService::DIFF_AGAINST_PARENT, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('+hello', $result['diff']);
	}

	public function testGetSnapshotDiffAgainstParentFollowsARenameInsteadOfShowingTheWholeFileAsNew(): void {
		$this->initDiffTestRepository();
		$firstHash = $this->commitFile('old.txt', "kept\nchanged\n");
		rename($this->tmpRepoPath . '/old.txt', $this->tmpRepoPath . '/new.txt');
		$secondHash = $this->commitFile('new.txt', "kept\nedited\n");

		$service = $this->diffService([
			1 => $this->diffSnapshot(1, 'old.txt', $firstHash),
			2 => $this->diffSnapshot(2, 'new.txt', $secondHash, 1),
		]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'new.txt', 2, VcsService::DIFF_AGAINST_PARENT, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertStringContainsString("-changed\n+edited", $result['diff']);
		$this->assertStringNotContainsString('+kept', $result['diff']);
	}

	public function testGetSnapshotDiffAgainstParentShowsEverythingRemovedForADeletionSnapshot(): void {
		$this->initDiffTestRepository();
		$firstHash = $this->commitFile('notes.txt', "goodbye\n");
		unlink($this->tmpRepoPath . '/notes.txt');
		exec($this->gitCommand() . ' add -A');
		exec($this->gitCommand() . ' commit -q -m "delete"');
		$headOutput = [];
		exec($this->gitCommand() . ' rev-parse HEAD', $headOutput);

		$service = $this->diffService([
			1 => $this->diffSnapshot(1, 'notes.txt', $firstHash),
			2 => $this->diffSnapshot(2, 'notes.txt', trim($headOutput[0]), 1, 'deleted'),
		]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'notes.txt', 2, VcsService::DIFF_AGAINST_PARENT, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('-goodbye', $result['diff']);
	}

	public function testGetSnapshotDiffAgainstCurrentShowsWhatARollbackWouldChange(): void {
		$this->initDiffTestRepository();
		$firstHash = $this->commitFile('notes.txt', "original\n");
		$this->commitFile('notes.txt', "committed later\n");
		file_put_contents($this->tmpRepoPath . '/notes.txt', "uncommitted edit\n");

		$service = $this->diffService([1 => $this->diffSnapshot(1, 'notes.txt', $firstHash)]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'notes.txt', 1, VcsService::DIFF_AGAINST_CURRENT, 'testuser');

		$this->assertTrue($result['success']);
		// From the file as it is on disk now, to the snapshot's content.
		$this->assertStringContainsString("-uncommitted edit\n+original", $result['diff']);
		// Read-only: nothing on disk changes.
		$this->assertSame("uncommitted edit\n", file_get_contents($this->tmpRepoPath . '/notes.txt'));
	}

	public function testGetSnapshotDiffAgainstCurrentOnlyComparesTheRequestedFileWhenItsNameContainsAGlobCharacter(): void {
		$this->initDiffTestRepository();
		file_put_contents($this->tmpRepoPath . '/report-private.txt', "secret v1\n");
		$firstHash = $this->commitFile('report-*.txt', "glob v1\n");
		file_put_contents($this->tmpRepoPath . '/report-*.txt', "glob v2\n");
		file_put_contents($this->tmpRepoPath . '/report-private.txt', "secret v2\n");

		$service = $this->diffService([1 => $this->diffSnapshot(1, 'report-*.txt', $firstHash)]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'report-*.txt', 1, VcsService::DIFF_AGAINST_CURRENT, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('+glob v1', $result['diff']);
		$this->assertStringNotContainsString('secret', $result['diff']);
	}

	public function testGetSnapshotDiffFlagsABinaryFileInsteadOfReturningItsBytes(): void {
		$this->initDiffTestRepository();
		$firstHash = $this->commitFile('image.bin', "\x00\x01\x02binary");
		$secondHash = $this->commitFile('image.bin', "\x00\x03\x04binary");

		$service = $this->diffService([
			1 => $this->diffSnapshot(1, 'image.bin', $firstHash),
			2 => $this->diffSnapshot(2, 'image.bin', $secondHash, 1),
		]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'image.bin', 2, VcsService::DIFF_AGAINST_PARENT, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertTrue($result['binary']);
		$this->assertSame('', $result['diff']);
	}

	public function testGetSnapshotDiffTruncatesAnOverlongDiffAtALineBoundary(): void {
		$this->initDiffTestRepository();
		$line = str_repeat('x', 99) . "\n";
		$hash = $this->commitFile('big.txt', str_repeat($line, (int)(VcsService::MAX_DIFF_LENGTH / 100) + 500));

		$service = $this->diffService([1 => $this->diffSnapshot(1, 'big.txt', $hash)]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'big.txt', 1, VcsService::DIFF_AGAINST_PARENT, 'testuser');

		$this->assertTrue($result['success']);
		$this->assertTrue($result['truncated']);
		$this->assertLessThanOrEqual(VcsService::MAX_DIFF_LENGTH, strlen($result['diff']));
		$this->assertStringEndsWith(str_repeat('x', 99), $result['diff']);
	}

	public function testGetSnapshotDiffRejectsAnotherUsersSnapshot(): void {
		$this->initDiffTestRepository();
		$hash = $this->commitFile('notes.txt', "hello\n");

		$service = $this->diffService([1 => $this->diffSnapshot(1, 'notes.txt', $hash, null, 'committed', 'someoneelse')]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'notes.txt', 1, VcsService::DIFF_AGAINST_PARENT, 'testuser');

		$this->assertFalse($result['success']);
		$this->assertSame('Snapshot not found.', $result['message']);
	}

	public function testGetSnapshotDiffRejectsASnapshotOfADifferentFile(): void {
		$this->initDiffTestRepository();
		$hash = $this->commitFile('notes.txt', "hello\n");

		$service = $this->diffService([1 => $this->diffSnapshot(1, 'notes.txt', $hash)]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'other.txt', 1, VcsService::DIFF_AGAINST_PARENT, 'testuser');

		$this->assertFalse($result['success']);
		$this->assertSame('Snapshot does not match the requested file.', $result['message']);
	}

	public function testGetSnapshotDiffRejectsAHashThatIsNotHexadecimal(): void {
		$this->initDiffTestRepository();
		$this->commitFile('notes.txt', "hello\n");

		$service = $this->diffService([1 => $this->diffSnapshot(1, 'notes.txt', '--output=/tmp/pwned')]);

		$result = $service->getSnapshotDiff($this->tmpRepoPath, 'notes.txt', 1, VcsService::DIFF_AGAINST_CURRENT, 'testuser');

		$this->assertFalse($result['success']);
		$this->assertFileDoesNotExist('/tmp/pwned');
	}

	public function testIsBinaryFileIsTrueForBinaryContentAndFalseForText(): void {
		$this->initDiffTestRepository();
		$binaryHash = $this->commitFile('image.bin', "\x00\x01\x02binary");
		$textHash = $this->commitFile('notes.txt', "hello\n");

		$service = $this->diffService([]);

		$this->assertTrue($service->isBinaryFile($this->tmpRepoPath, [$this->diffSnapshot(1, 'image.bin', $binaryHash)]));
		$this->assertFalse($service->isBinaryFile($this->tmpRepoPath, [$this->diffSnapshot(2, 'notes.txt', $textHash)]));
	}

	public function testIsBinaryFileJudgesADeletedFileByItsLastSnapshotWithContent(): void {
		$this->initDiffTestRepository();
		$binaryHash = $this->commitFile('image.bin', "\x00\x01\x02binary");
		unlink($this->tmpRepoPath . '/image.bin');
		exec($this->gitCommand() . ' add -A');
		exec($this->gitCommand() . ' commit -q -m "delete"');
		$headOutput = [];
		exec($this->gitCommand() . ' rev-parse HEAD', $headOutput);

		$service = $this->diffService([]);

		$this->assertTrue($service->isBinaryFile($this->tmpRepoPath, [
			$this->diffSnapshot(2, 'image.bin', trim($headOutput[0]), 1, 'deleted'),
			$this->diffSnapshot(1, 'image.bin', $binaryHash),
		]));
	}

	public function testIsBinaryFileIsFalseWithoutARepository(): void {
		$this->tmpRepoPath = $this->createWorkingTree();

		$service = $this->diffService([]);

		$this->assertFalse($service->isBinaryFile($this->tmpRepoPath, [$this->diffSnapshot(1, 'image.bin', 'abc1234')]));
	}

	public function testGetWorkingTreeChangesClassifiesEachFileAgainstTheLastCommit(): void {
		$this->initDiffTestRepository();
		$this->commitFile('unchanged.txt', "same\n");
		$this->commitFile('modified.txt', "before\n");
		$this->commitFile('image.bin', "\x00\x01\x02binary");
		file_put_contents($this->tmpRepoPath . '/modified.txt', "after\n");
		file_put_contents($this->tmpRepoPath . '/image.bin', "\x00\x03\x04binary");
		file_put_contents($this->tmpRepoPath . '/new note.txt', "brand new\n");
		file_put_contents($this->tmpRepoPath . '/new.bin', "\x00\x05");

		$result = $this->diffService([])->getWorkingTreeChanges($this->tmpRepoPath, [
			'unchanged.txt', 'modified.txt', 'image.bin', 'new note.txt', 'new.bin', 'missing.txt', '../escape.txt',
		]);

		$this->assertSame([
			'unchanged.txt' => VcsService::WORKING_TREE_UNCHANGED,
			'modified.txt' => VcsService::WORKING_TREE_TEXT,
			'image.bin' => VcsService::WORKING_TREE_BINARY,
			'new note.txt' => VcsService::WORKING_TREE_TEXT,
			'new.bin' => VcsService::WORKING_TREE_BINARY,
		], $result);
	}

	public function testGetWorkingTreeChangesTreatsEveryFileAsNewBeforeTheFirstCommit(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/notes.txt', "hello\n");
		file_put_contents($this->tmpRepoPath . '/image.bin', "\x00\x01");

		$result = $this->diffService([])->getWorkingTreeChanges($this->tmpRepoPath, ['notes.txt', 'image.bin']);

		$this->assertSame(['notes.txt' => VcsService::WORKING_TREE_TEXT, 'image.bin' => VcsService::WORKING_TREE_BINARY], $result);
	}

	public function testGetWorkingTreeChangesOnlyLooksAtTheRequestedFileWhenItsNameContainsAGlobCharacter(): void {
		$this->initDiffTestRepository();
		file_put_contents($this->tmpRepoPath . '/report-private.txt', "secret v1\n");
		$this->commitFile('report-*.txt', "glob v1\n");
		file_put_contents($this->tmpRepoPath . '/report-private.txt', "secret v2\n");

		$result = $this->diffService([])->getWorkingTreeChanges($this->tmpRepoPath, ['report-*.txt']);

		$this->assertSame(['report-*.txt' => VcsService::WORKING_TREE_UNCHANGED], $result);
	}

	public function testGetWorkingTreeDiffShowsWhatChangedSinceTheLastCommit(): void {
		$this->initDiffTestRepository();
		$this->commitFile('notes.txt', "line one\nline two\n");
		file_put_contents($this->tmpRepoPath . '/notes.txt', "line one\nline 2\n");

		$result = $this->diffService([])->getWorkingTreeDiff($this->tmpRepoPath, 'notes.txt');

		$this->assertTrue($result['success']);
		$this->assertFalse($result['binary']);
		$this->assertStringContainsString("-line two\n+line 2", $result['diff']);
		// Read-only: nothing is staged.
		$staged = [];
		exec($this->gitCommand() . ' diff --cached --name-only', $staged);
		$this->assertSame([], $staged);
	}

	public function testGetWorkingTreeDiffShowsEverythingAddedForANewFile(): void {
		$this->initDiffTestRepository();
		$this->commitFile('other.txt', "x\n");
		file_put_contents($this->tmpRepoPath . '/new.txt', "first\nsecond");

		$result = $this->diffService([])->getWorkingTreeDiff($this->tmpRepoPath, 'new.txt');

		$this->assertTrue($result['success']);
		$this->assertSame("@@ -0,0 +1,2 @@\n+first\n+second\n\\ No newline at end of file", $result['diff']);
		$this->assertFalse($result['truncated']);
	}

	public function testGetWorkingTreeDiffWorksBeforeTheRepositoryExists(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		file_put_contents($this->tmpRepoPath . '/new.txt', "hello\n");

		$result = $this->diffService([])->getWorkingTreeDiff($this->tmpRepoPath, 'new.txt');

		$this->assertTrue($result['success']);
		$this->assertSame("@@ -0,0 +1,1 @@\n+hello", $result['diff']);
	}

	public function testGetWorkingTreeDiffOnlyComparesTheRequestedFileWhenItsNameContainsAGlobCharacter(): void {
		$this->initDiffTestRepository();
		file_put_contents($this->tmpRepoPath . '/report-private.txt', "secret v1\n");
		$this->commitFile('report-*.txt', "glob v1\n");
		file_put_contents($this->tmpRepoPath . '/report-*.txt', "glob v2\n");
		file_put_contents($this->tmpRepoPath . '/report-private.txt', "secret v2\n");

		$result = $this->diffService([])->getWorkingTreeDiff($this->tmpRepoPath, 'report-*.txt');

		$this->assertTrue($result['success']);
		$this->assertStringContainsString('+glob v2', $result['diff']);
		$this->assertStringNotContainsString('secret', $result['diff']);
	}

	public function testGetWorkingTreeDiffFlagsABinaryNewFile(): void {
		$this->initDiffTestRepository();
		file_put_contents($this->tmpRepoPath . '/image.bin', "\x00\x01\x02binary");

		$result = $this->diffService([])->getWorkingTreeDiff($this->tmpRepoPath, 'image.bin');

		$this->assertTrue($result['success']);
		$this->assertTrue($result['binary']);
		$this->assertSame('', $result['diff']);
	}

	public function testGetWorkingTreeDiffTruncatesAnOverlongNewFileAtALineBoundary(): void {
		$this->initDiffTestRepository();
		$line = str_repeat('x', 99) . "\n";
		file_put_contents($this->tmpRepoPath . '/big.txt', str_repeat($line, (int)(VcsService::MAX_DIFF_LENGTH / 100) + 500));

		$result = $this->diffService([])->getWorkingTreeDiff($this->tmpRepoPath, 'big.txt');

		$this->assertTrue($result['success']);
		$this->assertTrue($result['truncated']);
		$this->assertLessThanOrEqual(VcsService::MAX_DIFF_LENGTH, strlen($result['diff']));
		$this->assertStringEndsWith('+' . str_repeat('x', 99), $result['diff']);
	}

	public function testGetWorkingTreeDiffTruncatesAnOverlongTrackedDiff(): void {
		$this->initDiffTestRepository();
		$this->commitFile('big.txt', "start\n");
		$line = str_repeat('x', 99) . "\n";
		file_put_contents($this->tmpRepoPath . '/big.txt', str_repeat($line, (int)(VcsService::MAX_DIFF_LENGTH / 100) + 500));

		$result = $this->diffService([])->getWorkingTreeDiff($this->tmpRepoPath, 'big.txt');

		$this->assertTrue($result['success']);
		$this->assertTrue($result['truncated']);
		$this->assertLessThanOrEqual(VcsService::MAX_DIFF_LENGTH, strlen($result['diff']));
	}

	public function testGetWorkingTreeDiffRejectsAPathOutsideTheRepository(): void {
		$this->initDiffTestRepository();

		$result = $this->diffService([])->getWorkingTreeDiff($this->tmpRepoPath, '../gitcloud/config');

		$this->assertFalse($result['success']);
		$this->assertSame('No valid file selected.', $result['message']);
	}

	// ---- Folder rollback (rollbackDirectory / getDirectoryRollbackDiff / getDirectorySnapshots) ----

	private function initFolderRollbackRepository(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');
	}

	/**
	 * Writes $files (path => content, or null to delete), commits everything and returns
	 * the new HEAD hash.
	 * @param array<string, string|null> $files
	 */
	private function commitFiles(array $files, string $message): string {
		foreach ($files as $path => $content) {
			$absolute = $this->tmpRepoPath . '/' . $path;
			if ($content === null) {
				unlink($absolute);
				continue;
			}
			if (!is_dir(dirname($absolute))) {
				mkdir(dirname($absolute), 0755, true);
			}
			file_put_contents($absolute, $content);
		}
		exec($this->gitCommand() . ' add -A');
		exec($this->gitCommand() . ' commit -q -m ' . escapeshellarg($message));
		$output = [];
		exec($this->gitCommand() . ' rev-parse HEAD', $output);

		return trim($output[0]);
	}

	private function makeSnapshot(int $id, string $path, string $hash, ?int $fileId, string $status = 'committed'): Snapshot {
		$snapshot = new Snapshot();
		$snapshot->setId($id);
		$snapshot->setUserId('testuser');
		$snapshot->setFilePath($path);
		$snapshot->setCommitHash($hash);
		$snapshot->setMessage('Snapshot ' . $id);
		$snapshot->setStatus($status);
		$snapshot->setFileId($fileId);
		// Deliberately identical for every row: the planner must order by the mapper's
		// newest-first position (created_at DESC, id DESC), never by timestamp alone.
		$snapshot->setCreatedAt(1720000000);

		return $snapshot;
	}

	/**
	 * A mapper whose findAllForUser() returns $newestFirst and which records every
	 * inserted row into $inserted.
	 * @param list<Snapshot> $newestFirst
	 * @param list<Snapshot> $inserted
	 */
	private function folderRollbackService(array $newestFirst, array &$inserted, ?ActivityPublisher $activityPublisher = null): VcsService {
		$logger = $this->createMock(LoggerInterface::class);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000100);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('findAllForUser')->with('testuser')->willReturn($newestFirst);
		$snapshotMapper->method('findLatestForFileId')->willReturnCallback(
			static function (string $userId, int $fileId) use ($newestFirst): ?Snapshot {
				foreach ($newestFirst as $snapshot) {
					if ($snapshot->getFileId() === $fileId) {
						return $snapshot;
					}
				}
				return null;
			},
		);
		$snapshotMapper->method('insert')->willReturnCallback(
			static function (Snapshot $snapshot) use (&$inserted): Snapshot {
				$inserted[] = $snapshot;
				return $snapshot;
			},
		);

		return new VcsService($logger, $snapshotMapper, $timeFactory, null, null, null, null, $activityPublisher);
	}

	/**
	 * Two commits: the first creates docs/a.txt, docs/sub/b.txt and root.txt; the second
	 * changes all three and adds docs/new.txt. Returns the snapshot list newest first.
	 * @return list<Snapshot>
	 */
	private function buildTwoCommitFolderHistory(): array {
		$first = $this->commitFiles(['docs/a.txt' => "a1\n", 'docs/sub/b.txt' => "b1\n", 'root.txt' => "r1\n"], 'First');
		$second = $this->commitFiles(['docs/a.txt' => "a2\n", 'docs/sub/b.txt' => "b2\n", 'root.txt' => "r2\n", 'docs/new.txt' => "n1\n"], 'Second');

		return [
			$this->makeSnapshot(7, 'root.txt', $second, 12),
			$this->makeSnapshot(6, 'docs/new.txt', $second, 13),
			$this->makeSnapshot(5, 'docs/sub/b.txt', $second, 11),
			$this->makeSnapshot(4, 'docs/a.txt', $second, 10),
			$this->makeSnapshot(3, 'root.txt', $first, 12),
			$this->makeSnapshot(2, 'docs/sub/b.txt', $first, 11),
			$this->makeSnapshot(1, 'docs/a.txt', $first, 10),
		];
	}

	private function commitCount(): int {
		$output = [];
		exec($this->gitCommand() . ' rev-list --count HEAD', $output);

		return (int)trim($output[0]);
	}

	public function testRollbackDirectoryRestoresFilesAcrossSubfoldersInOneCommitAndLeavesNewerFilesAlone(): void {
		$this->initFolderRollbackRepository();
		$snapshots = $this->buildTwoCommitFolderHistory();
		$inserted = [];
		$service = $this->folderRollbackService($snapshots, $inserted);

		$result = $service->rollbackDirectory($this->tmpRepoPath, 'docs', 2, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame("a1\n", file_get_contents($this->tmpRepoPath . '/docs/a.txt'));
		$this->assertSame("b1\n", file_get_contents($this->tmpRepoPath . '/docs/sub/b.txt'));
		// First committed after the chosen moment: left alone, never deleted.
		$this->assertSame("n1\n", file_get_contents($this->tmpRepoPath . '/docs/new.txt'));
		// Outside the folder.
		$this->assertSame("r2\n", file_get_contents($this->tmpRepoPath . '/root.txt'));
		$this->assertSame(3, $this->commitCount());
		$this->assertSame(['docs/a.txt', 'docs/sub/b.txt'], $result['restoredPaths']);

		$this->assertCount(2, $inserted);
		$byPath = [];
		foreach ($inserted as $snapshot) {
			$byPath[$snapshot->getFilePath()] = $snapshot;
		}
		$this->assertSame('rolled_back', $byPath['docs/a.txt']->getStatus());
		$this->assertSame(10, $byPath['docs/a.txt']->getFileId());
		$this->assertSame(4, $byPath['docs/a.txt']->getParentSnapshotId());
		$this->assertSame(11, $byPath['docs/sub/b.txt']->getFileId());
		$this->assertSame(5, $byPath['docs/sub/b.txt']->getParentSnapshotId());
	}

	public function testRollbackDirectoryAtRootOnlyRestoresTopLevelFiles(): void {
		$this->initFolderRollbackRepository();
		$snapshots = $this->buildTwoCommitFolderHistory();
		$inserted = [];
		$service = $this->folderRollbackService($snapshots, $inserted);

		$result = $service->rollbackDirectory($this->tmpRepoPath, '/', 3, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame("r1\n", file_get_contents($this->tmpRepoPath . '/root.txt'));
		$this->assertSame("a2\n", file_get_contents($this->tmpRepoPath . '/docs/a.txt'));
		$this->assertSame(['root.txt'], $result['restoredPaths']);
	}

	public function testRollbackDirectoryReportsAlreadyAtSelectedPointWithoutCommitting(): void {
		$this->initFolderRollbackRepository();
		$snapshots = $this->buildTwoCommitFolderHistory();
		$inserted = [];
		$service = $this->folderRollbackService($snapshots, $inserted);

		$result = $service->rollbackDirectory($this->tmpRepoPath, 'docs', 6, 'testuser');

		$this->assertFalse($result['success']);
		$this->assertSame('This folder is already at the selected point in time.', $result['message']);
		$this->assertSame(2, $this->commitCount());
		$this->assertSame([], $inserted);
	}

	public function testRollbackDirectoryRejectsAnchorOutsideFolderOrNotOwnedByUser(): void {
		$this->initFolderRollbackRepository();
		$snapshots = $this->buildTwoCommitFolderHistory();
		$inserted = [];
		$service = $this->folderRollbackService($snapshots, $inserted);

		$outside = $service->rollbackDirectory($this->tmpRepoPath, 'docs', 3, 'testuser');
		$this->assertFalse($outside['success']);
		$this->assertSame('Snapshot does not belong to this folder.', $outside['message']);

		// Not in this user's own snapshot list, which is how another user's row looks.
		$foreign = $service->rollbackDirectory($this->tmpRepoPath, 'docs', 999, 'testuser');
		$this->assertFalse($foreign['success']);
		$this->assertSame('Snapshot not found.', $foreign['message']);

		$escaping = $service->rollbackDirectory($this->tmpRepoPath, 'docs/../..', 2, 'testuser');
		$this->assertFalse($escaping['success']);
		$this->assertSame('No valid folder selected.', $escaping['message']);

		$this->assertSame(2, $this->commitCount());
		$this->assertSame("a2\n", file_get_contents($this->tmpRepoPath . '/docs/a.txt'));
	}

	public function testRollbackDirectoryRecreatesFileDeletedSinceButNeverDeletesFileThatDidNotExistThen(): void {
		$this->initFolderRollbackRepository();
		$first = $this->commitFiles(['docs/a.txt' => "a1\n", 'docs/c.txt' => "c1\n", 'docs/gone.txt' => "g1\n"], 'First');
		$second = $this->commitFiles(['docs/a.txt' => null, 'docs/c.txt' => "c2\n"], 'Delete a');
		$third = $this->commitFiles(['docs/a.txt' => "a3\n", 'docs/gone.txt' => null], 'Recreate a, delete gone');

		$snapshots = [
			$this->makeSnapshot(7, 'docs/gone.txt', $third, 30, 'deleted'),
			$this->makeSnapshot(6, 'docs/a.txt', $third, 10),
			$this->makeSnapshot(5, 'docs/c.txt', $second, 20),
			$this->makeSnapshot(4, 'docs/a.txt', $second, 10, 'deleted'),
			$this->makeSnapshot(3, 'docs/gone.txt', $first, 30),
			$this->makeSnapshot(2, 'docs/c.txt', $first, 20),
			$this->makeSnapshot(1, 'docs/a.txt', $first, 10),
		];
		$inserted = [];
		$service = $this->folderRollbackService($snapshots, $inserted);

		// Anchor = a's deletion. At that moment a.txt didn't exist, so the a.txt on disk
		// now is left alone; gone.txt existed (and is deleted now), so it comes back.
		$result = $service->rollbackDirectory($this->tmpRepoPath, 'docs', 4, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame("a3\n", file_get_contents($this->tmpRepoPath . '/docs/a.txt'));
		$this->assertSame("g1\n", file_get_contents($this->tmpRepoPath . '/docs/gone.txt'));
		$this->assertSame("c1\n", file_get_contents($this->tmpRepoPath . '/docs/c.txt'));
		$this->assertSame(['docs/c.txt', 'docs/gone.txt'], $result['restoredPaths']);
	}

	public function testRollbackDirectorySkipsAndReportsFilesRenamedSince(): void {
		$this->initFolderRollbackRepository();
		$first = $this->commitFiles(['docs/a.txt' => "a1\n", 'docs/c.txt' => "c1\n"], 'First');
		exec($this->gitCommand() . ' mv docs/a.txt docs/z.txt');
		$second = $this->commitFiles(['docs/c.txt' => "c2\n"], 'Rename a, change c');

		$snapshots = [
			$this->makeSnapshot(4, 'docs/c.txt', $second, 20),
			$this->makeSnapshot(3, 'docs/z.txt', $second, 10),
			$this->makeSnapshot(2, 'docs/c.txt', $first, 20),
			$this->makeSnapshot(1, 'docs/a.txt', $first, 10),
		];
		$inserted = [];
		$service = $this->folderRollbackService($snapshots, $inserted);

		// Anchor = c's first snapshot, at which a.txt (now z.txt) still had its old name.
		$result = $service->rollbackDirectory($this->tmpRepoPath, 'docs', 2, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame(['docs/z.txt'], $result['skippedRenamed']);
		$this->assertStringContainsString('1 renamed file(s) were skipped', $result['message']);
		$this->assertSame("c1\n", file_get_contents($this->tmpRepoPath . '/docs/c.txt'));
		$this->assertFileDoesNotExist($this->tmpRepoPath . '/docs/a.txt');
		$this->assertSame("a1\n", file_get_contents($this->tmpRepoPath . '/docs/z.txt'));
	}

	public function testRollbackDirectoryTreatsGlobCharactersInFileNamesLiterally(): void {
		$this->initFolderRollbackRepository();
		$first = $this->commitFiles(['docs/report-*.txt' => "s1\n", 'docs/report-private.txt' => "p1\n"], 'First');
		$second = $this->commitFiles(['docs/report-*.txt' => "s2\n", 'docs/report-private.txt' => "p2\n"], 'Second');
		// Never committed: would be destroyed if the glob matched its sibling.
		file_put_contents($this->tmpRepoPath . '/docs/report-private.txt', "p3 uncommitted\n");

		$snapshots = [
			$this->makeSnapshot(2, 'docs/report-*.txt', $second, 10),
			$this->makeSnapshot(1, 'docs/report-*.txt', $first, 10),
		];
		$inserted = [];
		$service = $this->folderRollbackService($snapshots, $inserted);

		$result = $service->rollbackDirectory($this->tmpRepoPath, 'docs', 1, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame("s1\n", file_get_contents($this->tmpRepoPath . '/docs/report-*.txt'));
		$this->assertSame("p3 uncommitted\n", file_get_contents($this->tmpRepoPath . '/docs/report-private.txt'));

		$output = [];
		exec($this->gitCommand() . ' show --name-only --format= HEAD', $output);
		$this->assertSame(['docs/report-*.txt'], array_values(array_filter($output)));
	}

	public function testGetDirectoryRollbackDiffShowsEveryFileWithoutTouchingTheWorkingTree(): void {
		$this->initFolderRollbackRepository();
		$snapshots = $this->buildTwoCommitFolderHistory();
		$inserted = [];
		$service = $this->folderRollbackService($snapshots, $inserted);

		$result = $service->getDirectoryRollbackDiff($this->tmpRepoPath, 'docs', 2, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		// `-R` swaps git's a/ and b/ prefixes in the header.
		$this->assertStringContainsString('diff --git b/docs/a.txt a/docs/a.txt', $result['diff']);
		$this->assertStringContainsString('diff --git b/docs/sub/b.txt a/docs/sub/b.txt', $result['diff']);
		$this->assertStringContainsString("-a2\n+a1", $result['diff']);
		$this->assertStringNotContainsString('docs/new.txt', $result['diff']);
		$this->assertFalse($result['binary']);
		$this->assertSame(2, $result['fileCount']);
		$this->assertSame([], $result['skippedRenamed']);

		$this->assertSame("a2\n", file_get_contents($this->tmpRepoPath . '/docs/a.txt'));
		$status = [];
		exec($this->gitCommand() . ' status --porcelain', $status);
		$this->assertSame([], $status);
		$this->assertSame([], $inserted);
	}

	public function testGetDirectorySnapshotsReturnsOnlyFolderSnapshotsNewestFirst(): void {
		$snapshots = [
			$this->makeSnapshot(4, 'root.txt', 'aaaaaaa', 3),
			$this->makeSnapshot(3, 'docs/sub/b.txt', 'aaaaaaa', 2),
			$this->makeSnapshot(2, 'docsother/x.txt', 'aaaaaaa', 4),
			$this->makeSnapshot(1, 'docs/a.txt', 'aaaaaaa', 1),
		];
		$inserted = [];
		$service = $this->folderRollbackService($snapshots, $inserted);

		$ids = array_map(static fn (Snapshot $s): int => $s->getId(), $service->getDirectorySnapshots('testuser', 'docs'));
		$this->assertSame([3, 1], $ids);

		$rootIds = array_map(static fn (Snapshot $s): int => $s->getId(), $service->getDirectorySnapshots('testuser', '/'));
		$this->assertSame([4], $rootIds);
	}

	private function exportService(?IAppManager $appManager = null, ?IAppConfig $appConfig = null, ?IDateTimeZone $dateTimeZone = null, ?TagMapper $tagMapper = null): VcsService {
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(time());

		return new VcsService(
			$this->createMock(LoggerInterface::class),
			$this->createMock(SnapshotMapper::class),
			$timeFactory,
			$appManager,
			$appConfig,
			$dateTimeZone,
			$tagMapper,
		);
	}

	/**
	 * Extracts an export zip beside the test repository, deletes the zip, and returns
	 * the extraction directory (the exported folder sits inside it).
	 */
	private function extractExport(string $zipPath): string {
		$target = $this->tmpHomePath . '/extracted';
		mkdir($target);
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($zipPath) === true);
		$this->assertTrue($zip->extractTo($target));
		$zip->close();
		unlink($zipPath);

		return $target;
	}

	/**
	 * Runs git in an extracted export and returns its stdout, failing the test if git does.
	 */
	private function gitInExport(string $repository, string $args): string {
		$output = [];
		$exitCode = 0;
		exec('git -C ' . escapeshellarg($repository) . ' ' . $args . ' 2>&1', $output, $exitCode);
		$this->assertSame(0, $exitCode, 'git ' . $args . ' failed: ' . implode("\n", $output));

		return implode("\n", $output);
	}

	/**
	 * A raw commit object without its tree and parent lines: what an export has to keep
	 * byte for byte.
	 */
	private function commitWithoutTreeAndParents(string $gitPrefix, string $commit): string {
		$raw = (string)shell_exec($gitPrefix . ' cat-file commit ' . escapeshellarg($commit));

		return (string)preg_replace('/^(tree|parent) [0-9a-f]+\n/m', '', $raw);
	}

	public function testExportDirectoryWithHistoryContainsOnlyTheFolderAndItsOwnHistory(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['Docs/a.txt' => "a\n", 'Other/o.txt' => "o\n"], 'first');
		$docsCommit = $this->commitFiles(['Docs/sub/b.txt' => "b\n"], "docs b\n\nwith a body");
		$this->commitFiles(['Other/o.txt' => "o2\n"], 'other only');
		$otherBlobs = [
			trim((string)shell_exec($this->gitCommand() . ' rev-parse HEAD:Other/o.txt')),
			trim((string)shell_exec($this->gitCommand() . ' rev-parse HEAD~2:Other/o.txt')),
		];
		// An uncommitted edit on disk must not reach the export.
		file_put_contents($this->tmpRepoPath . '/Docs/a.txt', "uncommitted\n");

		$result = $this->exportService()->exportDirectoryWithHistory($this->tmpRepoPath, 'Docs', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame('Docs.zip', $result['filename']);
		$exported = $this->extractExport($result['path']) . '/Docs';

		$this->assertSame("a\n", file_get_contents($exported . '/a.txt'));
		$this->assertSame("b\n", file_get_contents($exported . '/sub/b.txt'));
		$this->assertFileDoesNotExist($exported . '/Other');
		$this->assertSame('', $this->gitInExport($exported, 'status --porcelain'));
		$this->gitInExport($exported, 'fsck --no-progress --strict');
		$this->assertSame("docs b\nfirst", $this->gitInExport($exported, 'log --format=%s'));
		$this->assertSame('main', $this->gitInExport($exported, 'symbolic-ref --short HEAD'));

		// Author, committer, both dates and the whole message survive unchanged.
		$this->assertSame(
			$this->commitWithoutTreeAndParents($this->gitCommand(), $docsCommit),
			$this->commitWithoutTreeAndParents('git -C ' . escapeshellarg($exported), 'HEAD'),
		);

		// No object from outside the folder is left in the exported repository.
		$objects = $this->gitInExport($exported, 'cat-file --batch-all-objects --batch-check');
		foreach ($otherBlobs as $blob) {
			$this->assertStringNotContainsString($blob, $objects);
		}
		$this->assertFileDoesNotExist($exported . '/.git/objects/info/alternates');

		// Nothing that names the server: no reflog (user and host name), and no
		// update-server-info files.
		$this->assertDirectoryDoesNotExist($exported . '/.git/logs');
		$this->assertFileDoesNotExist($exported . '/.git/info/refs');
		$this->assertFileDoesNotExist($exported . '/.git/objects/info/packs');
	}

	public function testExportDirectoryWithHistoryTreatsGlobCharactersInTheFolderNameLiterally(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['a*/x.txt' => "x\n"], 'glob folder');
		$this->commitFiles(['ab/y.txt' => "y\n"], 'sibling folder');

		$result = $this->exportService()->exportDirectoryWithHistory($this->tmpRepoPath, 'a*', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$exported = $this->extractExport($result['path']) . '/a*';
		$this->assertSame('glob folder', $this->gitInExport($exported, 'log --format=%s'));
		$this->assertSame('x.txt', $this->gitInExport($exported, 'ls-files'));
	}

	public function testExportDirectoryWithHistoryAtTheRootExportsTheWholeRepository(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['top.txt' => "t\n"], 'top');
		$this->commitFiles(['Docs/a.txt' => "a\n"], 'docs');

		$result = $this->exportService()->exportDirectoryWithHistory($this->tmpRepoPath, '/', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame('gitcloud-export.zip', $result['filename']);
		$exported = $this->extractExport($result['path']) . '/gitcloud-export';
		$this->assertSame("docs\ntop", $this->gitInExport($exported, 'log --format=%s'));
		$this->assertSame("Docs/a.txt\ntop.txt", $this->gitInExport($exported, 'ls-files'));
		$this->assertSame('', $this->gitInExport($exported, 'status --porcelain'));
	}

	public function testExportDirectoryWithHistoryKeepsAnEmptyTreeCommitWhereTheFolderWasDeleted(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['Docs/a.txt' => "a\n"], 'add');
		$this->commitFiles(['Docs/a.txt' => null], 'delete');
		$this->commitFiles(['Docs/c.txt' => "c\n"], 'recreate');

		$result = $this->exportService()->exportDirectoryWithHistory($this->tmpRepoPath, 'Docs', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$exported = $this->extractExport($result['path']) . '/Docs';
		$this->assertSame("recreate\ndelete\nadd", $this->gitInExport($exported, 'log --format=%s'));
		$this->assertSame($this->gitInExport($exported, 'hash-object -t tree /dev/null'), $this->gitInExport($exported, 'rev-parse HEAD~1^{tree}'));
		$this->assertSame('c.txt', $this->gitInExport($exported, 'ls-files'));
		$this->gitInExport($exported, 'fsck --no-progress');
	}

	public function testExportDirectoryWithHistoryDoesNotTreatAFileWithTheFolderNameAsTheFolder(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['Docs' => "a file\n"], 'file named Docs');
		$this->commitFiles(['Docs' => null], 'remove file');
		$this->commitFiles(['Docs/a.txt' => "a\n"], 'folder named Docs');

		$result = $this->exportService()->exportDirectoryWithHistory($this->tmpRepoPath, 'Docs', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$exported = $this->extractExport($result['path']) . '/Docs';
		$this->assertSame('folder named Docs', $this->gitInExport($exported, 'log --format=%s'));
	}

	public function testExportDirectoryWithHistoryFailsClearlyWithoutHistory(): void {
		$this->tmpRepoPath = $this->createWorkingTree();
		$service = $this->exportService();

		$noRepository = $service->exportDirectoryWithHistory($this->tmpRepoPath, 'Docs', 'testuser');
		$this->assertFalse($noRepository['success']);
		$this->assertSame('No commit history has been created yet.', $noRepository['message']);

		exec($this->gitInitCommand());
		exec($this->gitCommand() . ' config user.email "test@example.com"');
		exec($this->gitCommand() . ' config user.name "Test"');
		$this->commitFiles(['Docs/a.txt' => "a\n"], 'docs');

		$neverCommitted = $service->exportDirectoryWithHistory($this->tmpRepoPath, 'Nope', 'testuser');
		$this->assertFalse($neverCommitted['success']);
		$this->assertSame('This folder has no GitCloud history.', $neverCommitted['message']);

		$escaping = $service->exportDirectoryWithHistory($this->tmpRepoPath, '../other', 'testuser');
		$this->assertFalse($escaping['success']);
		$this->assertStringStartsWith('Invalid folder path', $escaping['message']);
	}

	public function testExportDirectoryWithHistoryReportsBusyWhileTheRepositoryIsLocked(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['Docs/a.txt' => "a\n"], 'docs');
		$holder = fopen($this->tmpHomePath . '/' . VcsService::GIT_DIRECTORY_NAME . '.lock', 'c');
		$this->assertTrue(flock($holder, LOCK_EX | LOCK_NB));

		try {
			$result = $this->exportService()->exportDirectoryWithHistory($this->tmpRepoPath, 'Docs', 'testuser');
		} finally {
			flock($holder, LOCK_UN);
			fclose($holder);
		}

		$this->assertFalse($result['success']);
		$this->assertSame(VcsService::REPOSITORY_BUSY_MESSAGE, $result['message']);
	}

	public function testExportDirectoryWithHistoryDatesZipEntriesInTheUsersTimezone(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['Docs/a.txt' => "a\n"], 'first');

		// 2026-12-04 16:00:00 UTC is 11:00:00 in New York.
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1796400000);
		$dateTimeZone = $this->createMock(IDateTimeZone::class);
		$dateTimeZone->expects($this->atLeastOnce())->method('getTimeZone')
			->with(1796400000, 'testuser')
			->willReturn(new \DateTimeZone('America/New_York'));
		$service = new VcsService($this->createMock(LoggerInterface::class), $this->createMock(SnapshotMapper::class), $timeFactory, null, null, $dateTimeZone);

		$result = $service->exportDirectoryWithHistory($this->tmpRepoPath, 'Docs', 'testuser');
		$this->assertTrue($result['success'], $result['message']);
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($result['path']) === true);
		$opsys = 0;
		$attributes = 0;
		$this->assertTrue($zip->getExternalAttributesName('Docs/', $opsys, $attributes));
		$zip->close();
		$this->assertSame(\ZipArchive::OPSYS_UNIX, $opsys);
		$this->assertSame(0040755, ($attributes >> 16) & 0xFFFF, 'the top-level folder is rwxr-xr-x');

		$zipBytes = (string)file_get_contents($result['path']);
		unlink($result['path']);

		// Every local file header's DOS time and date, which unzip tools read as local time.
		$offset = 0;
		$entries = 0;
		while (($offset = strpos($zipBytes, "PK\x03\x04", $offset)) !== false) {
			/** @var array{time: int, date: int} $dos */
			$dos = unpack('vtime/vdate', $zipBytes, $offset + 10);
			$this->assertSame(
				'2026-12-04 11:00:00',
				sprintf('%04d-%02d-%02d %02d:%02d:%02d', (($dos['date'] >> 9) & 0x7F) + 1980, ($dos['date'] >> 5) & 0x0F, $dos['date'] & 0x1F, ($dos['time'] >> 11) & 0x1F, ($dos['time'] >> 5) & 0x3F, ($dos['time'] & 0x1F) * 2),
			);
			$entries++;
			$offset += 4;
		}
		$this->assertGreaterThan(5, $entries);
	}

	public function testExportDirectoryWithHistoryWorksWithTheBundledStaticGit(): void {
		// The static build has no subtree or filter-branch, so this proves every command
		// the export relies on is a built-in there. It uses the real binary fetched into
		// this checkout's bin/ directory, and skips when there is none.
		$appPath = dirname(__DIR__, 3);
		if (!is_executable($appPath . '/bin/' . $this->currentBundledArchDir() . '/git')) {
			$this->markTestSkipped('No bundled static git in bin/; run composer fetch-git-static.');
		}

		$this->initFolderRollbackRepository();
		$this->commitFiles(['Docs/a.txt' => "a\n", 'Other/o.txt' => "o\n"], 'first');
		$second = $this->commitFiles(['Docs/a.txt' => "a2\n"], 'second');
		$tags = [];
		$this->labelCommit($second, 'Second draft', 'second-draft', $tags);

		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppPath')->with('gitcloud')->willReturn($appPath);
		$service = $this->exportService($appManager, $this->createAppConfigWithGitBinaryMode('static'), null, $this->inMemoryTagMapper($tags));

		// No git on PATH while the export runs, as on Nextcloud AIO. Built-ins that start
		// another git process (repack runs pack-objects) look for it on PATH after the
		// exec path, so a system git here would quietly stand in for the bundled one.
		// Restored before the checks below, which use the system git.
		$originalPath = getenv('PATH');
		putenv('PATH=' . sys_get_temp_dir() . '/gitcloud-test-no-git-' . uniqid());
		try {
			$result = $service->exportDirectoryWithHistory($this->tmpRepoPath, 'Docs', 'testuser');
		} finally {
			putenv($originalPath === false ? 'PATH' : 'PATH=' . $originalPath);
		}

		$this->assertTrue($result['success'], $result['message']);
		$exported = $this->extractExport($result['path']) . '/Docs';
		$this->assertSame("second\nfirst", $this->gitInExport($exported, 'log --format=%s'));
		$this->assertSame('', $this->gitInExport($exported, 'status --porcelain'));
		$this->gitInExport($exported, 'fsck --no-progress --strict');
		$this->assertSame('second-draft', $this->gitInExport($exported, 'tag -l'));
		$this->assertSame(
			$this->gitInExport($exported, 'rev-parse HEAD'),
			$this->gitInExport($exported, 'rev-parse second-draft^{commit}'),
		);
		$this->assertDirectoryDoesNotExist($exported . '/.git/logs');
		$this->assertFileDoesNotExist($exported . '/.git/info/refs');
		$this->assertFileDoesNotExist($exported . '/.git/objects/info/packs');
	}

	// ---- Named snapshots ----

	/**
	 * A TagMapper backed by $rows (a plain list of Tag entities), so the label code can be
	 * run against real git without a database.
	 * @param list<Tag> $rows
	 */
	private function inMemoryTagMapper(array &$rows): TagMapper {
		$mapper = $this->createMock(TagMapper::class);
		$mapper->method('findForCommit')->willReturnCallback(static function (string $userId, string $hash) use (&$rows): ?Tag {
			foreach ($rows as $tag) {
				if ($tag->getUserId() === $userId && $tag->getCommitHash() === $hash) {
					return $tag;
				}
			}
			return null;
		});
		$mapper->method('findByTagName')->willReturnCallback(static function (string $userId, string $name) use (&$rows): ?Tag {
			foreach ($rows as $tag) {
				if ($tag->getUserId() === $userId && $tag->getTagName() === $name) {
					return $tag;
				}
			}
			return null;
		});
		$mapper->method('findAllForUser')->willReturnCallback(static function (string $userId) use (&$rows): array {
			$byCommit = [];
			foreach ($rows as $tag) {
				if ($tag->getUserId() === $userId) {
					$byCommit[$tag->getCommitHash()] = $tag;
				}
			}
			return $byCommit;
		});
		$mapper->method('insert')->willReturnCallback(static function (Tag $tag) use (&$rows): Tag {
			$rows[] = $tag;
			return $tag;
		});
		$mapper->method('update')->willReturnCallback(static fn (Tag $tag): Tag => $tag);
		$mapper->method('delete')->willReturnCallback(static function (Tag $tag) use (&$rows): Tag {
			$rows = array_values(array_filter($rows, static fn (Tag $row): bool => $row !== $tag));
			return $tag;
		});
		$mapper->method('deleteAllForUser')->willReturnCallback(static function (string $userId) use (&$rows): void {
			$rows = array_values(array_filter($rows, static fn (Tag $row): bool => $row->getUserId() !== $userId));
		});

		return $mapper;
	}

	/**
	 * Labels $commit the way VcsService does - an annotated tag plus a row in $rows -
	 * without going through it, for tests about what reads labels.
	 * @param list<Tag> $rows
	 */
	private function labelCommit(string $commit, string $label, string $tagName, array &$rows): void {
		exec($this->gitCommand() . ' tag -a -m ' . escapeshellarg($label) . ' ' . escapeshellarg($tagName) . ' ' . escapeshellarg($commit));
		$tag = new Tag();
		$tag->setUserId('testuser');
		$tag->setCommitHash($commit);
		$tag->setLabel($label);
		$tag->setTagName($tagName);
		$rows[] = $tag;
	}

	/**
	 * A service whose snapshot mapper finds the snapshots in $snapshotsById for testuser
	 * only, with a TagMapper over $tags.
	 * @param array<int, Snapshot> $snapshotsById
	 * @param list<Tag> $tags
	 */
	private function labelService(array $snapshotsById, array &$tags, ?ActivityPublisher $activityPublisher = null): VcsService {
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn(1720000100);

		$snapshotMapper = $this->createMock(SnapshotMapper::class);
		$snapshotMapper->method('find')->willReturnCallback(static function (int $id, string $userId) use ($snapshotsById): Snapshot {
			$snapshot = $snapshotsById[$id] ?? null;
			if ($snapshot === null || $snapshot->getUserId() !== $userId) {
				throw new DoesNotExistException('not found');
			}
			return $snapshot;
		});
		$snapshotMapper->method('findLatestForFileId')->willReturnCallback(static function (string $userId, int $fileId) use ($snapshotsById): ?Snapshot {
			foreach ($snapshotsById as $snapshot) {
				if ($snapshot->getFileId() === $fileId) {
					return $snapshot;
				}
			}
			return null;
		});
		$snapshotMapper->method('insert')->willReturnCallback(static fn (Snapshot $snapshot): Snapshot => $snapshot);

		return new VcsService($this->createMock(LoggerInterface::class), $snapshotMapper, $timeFactory, null, null, null, $this->inMemoryTagMapper($tags), $activityPublisher);
	}

	private function gitOutput(string $args): string {
		return trim((string)shell_exec($this->gitCommand() . ' ' . $args . ' 2>/dev/null'));
	}

	public function testSetSnapshotLabelCreatesAnAnnotatedTagOnTheSnapshotsCommit(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $commit, 10)], $tags);

		$result = $service->setSnapshotLabel($this->tmpRepoPath, 1, "  v1 \t final ", 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame('v1 final', $result['label']);
		$this->assertSame('v1-final', $result['tagName']);
		$this->assertSame('tag', $this->gitOutput('cat-file -t refs/tags/v1-final'));
		$this->assertSame($commit, $this->gitOutput('rev-parse v1-final^{commit}'));
		$this->assertSame('v1 final', $this->gitOutput("tag -l --format='%(contents)' v1-final"));
		$this->assertCount(1, $tags);
		$this->assertSame($commit, $tags[0]->getCommitHash());
		$this->assertSame('v1 final', $service->getLabelsByCommit('testuser')[$commit]);
	}

	public function testSetSnapshotLabelRenamesByMovingTheTag(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $commit, 10)], $tags);
		$this->assertTrue($service->setSnapshotLabel($this->tmpRepoPath, 1, 'v1 final', 'testuser')['success']);

		$result = $service->setSnapshotLabel($this->tmpRepoPath, 1, 'Release 2', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame('release-2', $this->gitOutput('tag -l'));
		$this->assertSame($commit, $this->gitOutput('rev-parse release-2^{commit}'));
		$this->assertCount(1, $tags);
		$this->assertSame('Release 2', $tags[0]->getLabel());
		$this->assertSame('release-2', $tags[0]->getTagName());
	}

	public function testSetSnapshotLabelWithTheSameTagNameRewritesTheTagMessage(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $commit, 10)], $tags);
		$this->assertTrue($service->setSnapshotLabel($this->tmpRepoPath, 1, 'v1 final', 'testuser')['success']);

		$result = $service->setSnapshotLabel($this->tmpRepoPath, 1, 'V1 Final', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame('v1-final', $this->gitOutput('tag -l'));
		$this->assertSame('V1 Final', $this->gitOutput("tag -l --format='%(contents)' v1-final"));
		$this->assertSame('V1 Final', $tags[0]->getLabel());
	}

	public function testSetSnapshotLabelRejectsANameAnotherCommitAlreadyHas(): void {
		$this->initFolderRollbackRepository();
		$first = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$second = $this->commitFiles(['a.txt' => "a2\n"], 'second');
		$tags = [];
		$service = $this->labelService([
			1 => $this->makeSnapshot(1, 'a.txt', $first, 10),
			2 => $this->makeSnapshot(2, 'a.txt', $second, 10),
		], $tags);
		$this->assertTrue($service->setSnapshotLabel($this->tmpRepoPath, 1, 'v1 final', 'testuser')['success']);

		$result = $service->setSnapshotLabel($this->tmpRepoPath, 2, 'V1-Final', 'testuser');

		$this->assertFalse($result['success']);
		$this->assertSame('You already have a snapshot named "v1 final".', $result['message']);
		$this->assertSame($first, $this->gitOutput('rev-parse v1-final^{commit}'));
		$this->assertCount(1, $tags);
	}

	public function testSetSnapshotLabelRejectsInvalidLabelsAndOtherUsersSnapshots(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$foreign = $this->makeSnapshot(2, 'a.txt', $commit, 10);
		$foreign->setUserId('someoneelse');
		$tags = [];
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $commit, 10), 2 => $foreign], $tags);

		$this->assertSame('A label is required.', $service->setSnapshotLabel($this->tmpRepoPath, 1, " \n ", 'testuser')['message']);
		$this->assertSame(
			sprintf('A label can be at most %d characters long.', VcsService::MAX_LABEL_LENGTH),
			$service->setSnapshotLabel($this->tmpRepoPath, 1, str_repeat('x', VcsService::MAX_LABEL_LENGTH + 1), 'testuser')['message'],
		);
		$this->assertSame('A label needs at least one letter or number.', $service->setSnapshotLabel($this->tmpRepoPath, 1, '?? ..', 'testuser')['message']);
		$this->assertSame('Snapshot not found.', $service->setSnapshotLabel($this->tmpRepoPath, 2, 'mine now', 'testuser')['message']);
		$this->assertSame('Snapshot not found.', $service->setSnapshotLabel($this->tmpRepoPath, 99, 'nothing', 'testuser')['message']);
		$this->assertSame('', $this->gitOutput('tag -l'));
		$this->assertSame([], $tags);
	}

	/**
	 * @return array<string, array{0: string, 1: string|null}>
	 */
	public static function labelTagNameProvider(): array {
		return [
			'spaces' => ['v1 final', 'v1-final'],
			'case' => ['Release Candidate', 'release-candidate'],
			'forbidden characters' => ['a/b:c~d^e?f*g[h\\i', 'a-b-c-d-e-f-g-h-i'],
			'double dot' => ['a..b', 'a.b'],
			'leading dash and dot' => ['-.draft', 'draft'],
			'trailing lock' => ['backup.lock', 'backup'],
			'reflog syntax' => ['v@{1}', 'v-1}'],
			'unicode' => ['Ünïcode Straße', 'ünïcode-straße'],
			'only punctuation' => ['...', null],
			'bare at' => ['@', null],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('labelTagNameProvider')]
	public function testLabelTagNameMakesAValidRefName(string $label, ?string $expected): void {
		$this->initFolderRollbackRepository();
		$tags = [];

		$this->assertSame($expected, $this->labelService([], $tags)->labelTagName($this->tmpRepoPath, $label));
	}

	public function testRemoveSnapshotLabelDeletesTheTagAndTheRow(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $commit, 10)], $tags);
		$this->assertTrue($service->setSnapshotLabel($this->tmpRepoPath, 1, 'v1 final', 'testuser')['success']);

		$result = $service->removeSnapshotLabel($this->tmpRepoPath, 1, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame('', $this->gitOutput('tag -l'));
		$this->assertSame([], $tags);
		$this->assertSame('This snapshot has no label.', $service->removeSnapshotLabel($this->tmpRepoPath, 1, 'testuser')['message']);
	}

	public function testRemoveSnapshotLabelStillRemovesTheRowWhenTheTagIsAlreadyGone(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $commit, 10)], $tags);
		$this->assertTrue($service->setSnapshotLabel($this->tmpRepoPath, 1, 'v1 final', 'testuser')['success']);
		exec($this->gitCommand() . ' tag -d v1-final');

		$result = $service->removeSnapshotLabel($this->tmpRepoPath, 1, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame([], $tags);
	}

	public function testSetSnapshotLabelReportsBusyWhileTheRepositoryIsLocked(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $commit, 10)], $tags);
		$holder = fopen($this->tmpHomePath . '/' . VcsService::GIT_DIRECTORY_NAME . '.lock', 'c');
		$this->assertTrue(flock($holder, LOCK_EX | LOCK_NB));

		try {
			$result = $service->setSnapshotLabel($this->tmpRepoPath, 1, 'v1 final', 'testuser');
		} finally {
			flock($holder, LOCK_UN);
			fclose($holder);
		}

		$this->assertFalse($result['success']);
		$this->assertSame(VcsService::REPOSITORY_BUSY_MESSAGE, $result['message']);
		$this->assertSame('', $this->gitOutput('tag -l'));
	}

	public function testRollbackToALabelledSnapshotNamesTheLabelInTheCommitMessage(): void {
		$this->initFolderRollbackRepository();
		$first = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$this->commitFiles(['a.txt' => "a2\n"], 'second');
		$tags = [];
		$this->labelCommit($first, 'v1 final', 'v1-final', $tags);
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $first, 10)], $tags);

		$result = $service->rollbackToSnapshot($this->tmpRepoPath, 'a.txt', 1, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame('Roll back a.txt to snapshot #1 ("v1 final")', $this->gitOutput('log -1 --format=%s'));
	}

	public function testDeleteHistoryAlsoDeletesTheUsersLabels(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];
		$this->labelCommit($commit, 'v1 final', 'v1-final', $tags);
		$service = $this->labelService([], $tags);

		$result = $service->deleteHistory($this->tmpRepoPath, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame([], $tags);
	}

	public function testExportDirectoryWithHistoryCarriesTheFoldersTagsOntoTheReplayedCommits(): void {
		$this->initFolderRollbackRepository();
		$first = $this->commitFiles(['Docs/a.txt' => "a\n", 'Other/o.txt' => "o\n"], 'first');
		$second = $this->commitFiles(['Docs/a.txt' => "a2\n"], 'second');
		$otherOnly = $this->commitFiles(['Other/o.txt' => "o2\n"], 'other only');
		$tags = [];
		$this->labelCommit($first, 'Start', 'start', $tags);
		$this->labelCommit($second, 'Docs v2', 'docs-v2', $tags);
		$this->labelCommit($otherOnly, 'Other', 'other', $tags);

		$result = $this->exportService(null, null, null, $this->inMemoryTagMapper($tags))
			->exportDirectoryWithHistory($this->tmpRepoPath, 'Docs', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$exported = $this->extractExport($result['path']) . '/Docs';
		$this->gitInExport($exported, 'fsck --no-progress --strict');
		$this->assertSame("docs-v2\nstart", $this->gitInExport($exported, 'tag -l'));
		$this->assertSame($this->gitInExport($exported, 'rev-parse HEAD'), $this->gitInExport($exported, 'rev-parse docs-v2^{commit}'));
		$this->assertSame($this->gitInExport($exported, 'rev-parse HEAD~1'), $this->gitInExport($exported, 'rev-parse start^{commit}'));
		$this->assertSame('tag', $this->gitInExport($exported, 'cat-file -t docs-v2'));

		// The tagger, its date and the message survive unchanged; only the object moves.
		$withoutObject = static fn (string $raw): string => (string)preg_replace('/^object [0-9a-f]+\n/m', '', $raw);
		$this->assertSame(
			$withoutObject((string)shell_exec($this->gitCommand() . ' cat-file tag docs-v2')),
			$withoutObject((string)shell_exec('git -C ' . escapeshellarg($exported) . ' cat-file tag docs-v2')),
		);
		$this->assertDirectoryDoesNotExist($exported . '/.git/logs');
	}

	public function testCommitChangesPublishesACommitActivityForTheCommittedFiles(): void {
		$this->initFolderRollbackRepository();
		file_put_contents($this->tmpRepoPath . '/a.txt', "a\n");
		file_put_contents($this->tmpRepoPath . '/b.txt', "b\n");
		$files = [['path' => 'a.txt', 'fileId' => 10], ['path' => 'b.txt', 'fileId' => 11]];

		$publishedHash = null;
		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->once())
			->method('commit')
			->with('testuser', $files, 'First draft', $this->anything())
			->willReturnCallback(static function (string $userId, array $files, string $message, string $hash) use (&$publishedHash): void {
				$publishedHash = $hash;
			});
		$inserted = [];
		$service = $this->folderRollbackService([], $inserted, $publisher);

		$result = $service->commitChanges($this->tmpRepoPath, $files, 'First draft', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
		$this->assertSame($this->gitOutput('rev-parse HEAD'), $publishedHash);
	}

	public function testCommitChangesPublishesNothingWhenThereIsNothingToCommit(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->never())->method($this->anything());
		$inserted = [];
		$service = $this->folderRollbackService([$this->makeSnapshot(1, 'a.txt', $commit, 10)], $inserted, $publisher);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'a.txt', 'fileId' => 10]], 'Again', 'testuser');

		$this->assertFalse($result['success']);
	}

	public function testCommitChangesPublishesACommitActivityForOnlyTheRelinkedFiles(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n", 'b.txt' => "b\n"], 'first');

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->once())
			->method('commit')
			->with('testuser', [['path' => 'b.txt', 'fileId' => 11]], 'Track again', $commit);
		$inserted = [];
		// a.txt still has GitCloud history; b.txt was untracked and is re-linked.
		$service = $this->folderRollbackService([$this->makeSnapshot(1, 'a.txt', $commit, 10)], $inserted, $publisher);

		$result = $service->commitChanges($this->tmpRepoPath, [['path' => 'a.txt', 'fileId' => 10], ['path' => 'b.txt', 'fileId' => 11]], 'Track again', 'testuser');

		$this->assertTrue($result['success'], $result['message']);
	}

	public function testAutoCommitRenamePublishesAnActivityWithTheOldAndNewPath(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['old.txt' => "a\n"], 'first');
		rename($this->tmpRepoPath . '/old.txt', $this->tmpRepoPath . '/new.txt');

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->once())
			->method('autoCommit')
			->with('testuser', VcsService::AUTO_COMMIT_RENAME, 10, 'new.txt', 'old.txt');
		$inserted = [];
		$service = $this->folderRollbackService([], $inserted, $publisher);

		$result = $service->autoCommitRename($this->tmpRepoPath, 'old.txt', 'new.txt', 10, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
	}

	public function testAutoCommitDeletePublishesAnActivityWithoutAnOldPath(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['a.txt' => "a\n"], 'first');
		unlink($this->tmpRepoPath . '/a.txt');

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->once())
			->method('autoCommit')
			->with('testuser', VcsService::AUTO_COMMIT_DELETE, 10, 'a.txt', null);
		$inserted = [];
		$service = $this->folderRollbackService([], $inserted, $publisher);

		$this->assertTrue($service->autoCommitDelete($this->tmpRepoPath, 'a.txt', 10, 'testuser')['success']);
	}

	public function testAutoCommitPublishesNothingWhenNothingWasStaged(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['a.txt' => "a\n"], 'first');

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->never())->method($this->anything());
		$inserted = [];
		$service = $this->folderRollbackService([], $inserted, $publisher);

		$this->assertFalse($service->autoCommitDelete($this->tmpRepoPath, 'a.txt', 10, 'testuser')['success']);
	}

	public function testRollbackToSnapshotPublishesAnActivityNamingTheSnapshotsLabel(): void {
		$this->initFolderRollbackRepository();
		$first = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$this->commitFiles(['a.txt' => "a2\n"], 'second');
		$tags = [];
		$this->labelCommit($first, 'v1 final', 'v1-final', $tags);

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->once())->method('fileRollback')->with('testuser', 10, 'a.txt', 1, 'v1 final');
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $first, 10)], $tags, $publisher);

		$result = $service->rollbackToSnapshot($this->tmpRepoPath, 'a.txt', 1, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
	}

	public function testRollbackToSnapshotPublishesNothingWhenTheFileIsAlreadyThere(): void {
		$this->initFolderRollbackRepository();
		$first = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->never())->method($this->anything());
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $first, 10)], $tags, $publisher);

		$this->assertFalse($service->rollbackToSnapshot($this->tmpRepoPath, 'a.txt', 1, 'testuser')['success']);
	}

	public function testRollbackDirectoryPublishesOneActivityWithTheRestoredFileCount(): void {
		$this->initFolderRollbackRepository();
		$snapshots = $this->buildTwoCommitFolderHistory();
		$inserted = [];

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->once())->method('folderRollback')->with('testuser', 'docs', 2, 2, null);
		$service = $this->folderRollbackService($snapshots, $inserted, $publisher);

		$result = $service->rollbackDirectory($this->tmpRepoPath, 'docs', 2, 'testuser');

		$this->assertTrue($result['success'], $result['message']);
	}

	public function testRollbackDirectoryPublishesNothingWhenTheFolderIsAlreadyThere(): void {
		$this->initFolderRollbackRepository();
		$snapshots = $this->buildTwoCommitFolderHistory();
		$inserted = [];

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->never())->method($this->anything());
		$service = $this->folderRollbackService($snapshots, $inserted, $publisher);

		// Snapshot 6 is the newest in docs/: the folder already looks like that.
		$this->assertFalse($service->rollbackDirectory($this->tmpRepoPath, 'docs', 6, 'testuser')['success']);
	}

	public function testSnapshotLabelChangesPublishNameRenameAndRemoveActivities(): void {
		$this->initFolderRollbackRepository();
		$commit = $this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];

		$published = [];
		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->method('labelSet')->willReturnCallback(static function (string $userId, string $label, ?string $previous, string $hash) use (&$published): void {
			$published[] = ['set', $userId, $label, $previous, $hash];
		});
		$publisher->method('labelRemoved')->willReturnCallback(static function (string $userId, string $label, string $hash) use (&$published): void {
			$published[] = ['removed', $userId, $label, $hash];
		});
		$service = $this->labelService([1 => $this->makeSnapshot(1, 'a.txt', $commit, 10)], $tags, $publisher);

		$this->assertTrue($service->setSnapshotLabel($this->tmpRepoPath, 1, 'v1', 'testuser')['success']);
		// Already named this: a no-op, so nothing is published.
		$this->assertTrue($service->setSnapshotLabel($this->tmpRepoPath, 1, 'v1', 'testuser')['success']);
		$this->assertTrue($service->setSnapshotLabel($this->tmpRepoPath, 1, 'v1 final', 'testuser')['success']);
		$this->assertTrue($service->removeSnapshotLabel($this->tmpRepoPath, 1, 'testuser')['success']);
		// No label left to remove.
		$this->assertFalse($service->removeSnapshotLabel($this->tmpRepoPath, 1, 'testuser')['success']);

		$this->assertSame([
			['set', 'testuser', 'v1', null, $commit],
			['set', 'testuser', 'v1 final', 'v1', $commit],
			['removed', 'testuser', 'v1 final', $commit],
		], $published);
	}

	public function testDeleteHistoryPublishesAnActivity(): void {
		$this->initFolderRollbackRepository();
		$this->commitFiles(['a.txt' => "a\n"], 'first');
		$tags = [];

		$publisher = $this->createMock(ActivityPublisher::class);
		$publisher->expects($this->once())->method('historyDeleted')->with('testuser');
		$service = $this->labelService([], $tags, $publisher);

		$this->assertTrue($service->deleteHistory($this->tmpRepoPath, 'testuser')['success']);
	}
}
