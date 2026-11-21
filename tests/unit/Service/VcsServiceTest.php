<?php

declare(strict_types=1);

namespace Service;

use OCA\GitCloud\Db\Snapshot;
use OCA\GitCloud\Db\SnapshotMapper;
use OCA\GitCloud\Service\VcsService;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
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
}
