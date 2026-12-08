<?php

declare(strict_types=1);

namespace Controller;

use OCA\GitCloud\AppInfo\Application;
use OCA\GitCloud\Controller\ApiController;
use OCA\GitCloud\Db\Snapshot;
use OCA\GitCloud\Service\GitStaticBinaryService;
use OCA\GitCloud\Service\IgnorePatterns;
use OCA\GitCloud\Service\VcsService;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\Config\IUserConfig;
use OCP\Files\Cache\IUpdater;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\IStorage;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase {
	/**
	 * Default max-file-size (100MB, block mode) app config mock, used by every test
	 * that doesn't specifically exercise the file-size enforcement behavior.
	 */
	private function defaultAppConfig(): IAppConfig {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(100);
		$appConfig->method('getValueString')->willReturn('block');

		return $appConfig;
	}

	/**
	 * Default GitStaticBinaryService mock, used by every test that doesn't
	 * specifically exercise the git-binary-status/download endpoints.
	 */
	private function defaultGitStaticBinaryService(): GitStaticBinaryService {
		return $this->createMock(GitStaticBinaryService::class);
	}

	/**
	 * Builds the controller. $userConfig defaults to a mock with no per-user ignore
	 * patterns, which (with defaultAppConfig()'s unstubbed getValueArray) means no
	 * patterns apply unless a test sets them up.
	 */
	private function makeController(
		IRequest $request,
		IUserSession $userSession,
		IRootFolder $rootFolder,
		VcsService $vcsService,
		IAppConfig $appConfig,
		GitStaticBinaryService $gitStaticBinaryService,
		?IUserConfig $userConfig = null,
	): ApiController {
		return new ApiController(
			Application::APP_ID,
			$request,
			$userSession,
			$rootFolder,
			$vcsService,
			$appConfig,
			$gitStaticBinaryService,
			$userConfig ?? $this->createMock(IUserConfig::class),
		);
	}

	public function testCommitChangesSucceedsWithFilesAndMessage(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$file1 = $this->createMock(Node::class);
		$file1->method('getStorage')->willReturn($storage);
		$file1->method('getPath')->willReturn('/testuser/files/file1.txt');
		$file1->method('getId')->willReturn(101);

		$file2 = $this->createMock(Node::class);
		$file2->method('getStorage')->willReturn($storage);
		$file2->method('getPath')->willReturn('/testuser/files/file2.txt');
		$file2->method('getId')->willReturn(102);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->willReturnMap([
			['file1.txt', $file1],
			['file2.txt', $file2],
		]);
		$userFolder->method('getRelativePath')->willReturnMap([
			['/testuser/files/file1.txt', '/file1.txt'],
			['/testuser/files/file2.txt', '/file2.txt'],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('commitChanges')
			->with('/data/testuser/files', [
				['path' => 'file1.txt', 'fileId' => 101],
				['path' => 'file2.txt', 'fileId' => 102],
			], 'Initial commit', 'testuser')
			->willReturn([
				'success' => true,
				'message' => 'Successfully staged and committed changes.',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['file1.txt', 'file2.txt'], 'Initial commit');

		$this->assertEquals('success', $response->getData()['status']);
	}

	public function testCommitChangesExpandsFolderIntoContainedFiles(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		// folder/
		//   a.txt
		//   sub/
		//     b.txt
		$fileA = $this->createMock(Node::class);
		$fileA->method('getStorage')->willReturn($storage);
		$fileA->method('getPath')->willReturn('/testuser/files/folder/a.txt');
		$fileA->method('getId')->willReturn(201);

		$fileB = $this->createMock(Node::class);
		$fileB->method('getStorage')->willReturn($storage);
		$fileB->method('getPath')->willReturn('/testuser/files/folder/sub/b.txt');
		$fileB->method('getId')->willReturn(202);

		$subFolder = $this->createMock(Folder::class);
		$subFolder->method('getStorage')->willReturn($storage);
		$subFolder->method('getDirectoryListing')->willReturn([$fileB]);

		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($storage);
		$folder->method('getDirectoryListing')->willReturn([$fileA, $subFolder]);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('folder')->willReturn($folder);
		$userFolder->method('getRelativePath')->willReturnMap([
			['/testuser/files/folder/a.txt', '/folder/a.txt'],
			['/testuser/files/folder/sub/b.txt', '/folder/sub/b.txt'],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('commitChanges')
			->with('/data/testuser/files', [
				['path' => 'folder/a.txt', 'fileId' => 201],
				['path' => 'folder/sub/b.txt', 'fileId' => 202],
			], 'Initial commit', 'testuser')
			->willReturn([
				'success' => true,
				'message' => 'Successfully staged and committed changes.',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['folder'], 'Initial commit');

		$this->assertEquals('success', $response->getData()['status']);
	}

	public function testCommitChangesFailsWhenFolderContainsNestedNonLocalMount(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$localStorage = $this->createMock(IStorage::class);
		$localStorage->method('isLocal')->willReturn(true);
		$localStorage->method('getLocalFile')->willReturn('/data/testuser/files');

		// folder/ is on local storage, but has an external-storage mount nested
		// inside it (e.g. SMB mounted at folder/mount) that is not local.
		$remoteStorage = $this->createMock(IStorage::class);
		$remoteStorage->method('isLocal')->willReturn(false);

		$fileA = $this->createMock(Node::class);
		$fileA->method('getStorage')->willReturn($localStorage);
		$fileA->method('getPath')->willReturn('/testuser/files/folder/a.txt');

		$mountedFolder = $this->createMock(Folder::class);
		$mountedFolder->method('getStorage')->willReturn($remoteStorage);
		$mountedFolder->method('getPath')->willReturn('/testuser/files/folder/mount');

		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($localStorage);
		$folder->method('getDirectoryListing')->willReturn([$fileA, $mountedFolder]);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($localStorage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('folder')->willReturn($folder);
		$userFolder->method('getRelativePath')->willReturnMap([
			['/testuser/files/folder/a.txt', '/folder/a.txt'],
			['/testuser/files/folder/mount', '/folder/mount'],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('commitChanges');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['folder'], 'Initial commit');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertStringContainsString('folder/mount', $response->getData()['message']);
	}

	public function testCommitChangesFailsWhenFileIsOnAGroupFolderStorage(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$homeStorage = $this->createMock(IStorage::class);
		$homeStorage->method('isLocal')->willReturn(true);
		$homeStorage->method('getId')->willReturn('home::testuser');
		$homeStorage->method('getLocalFile')->willReturn('/data/testuser/files');

		// A group folder is a separate mount inside files/ whose bytes live under
		// <data>/__groupfolders/<numericId>/ - local (so isLocal() passes), but
		// not inside the user's home storage, i.e. not in the Git working tree.
		$groupFolderStorage = $this->createMock(IStorage::class);
		$groupFolderStorage->method('isLocal')->willReturn(true);
		$groupFolderStorage->method('getId')->willReturn('local::/data/__groupfolders/3/');

		$file = $this->createMock(Node::class);
		$file->method('getStorage')->willReturn($groupFolderStorage);
		$file->method('getPath')->willReturn('/testuser/files/Team Folder/report.md');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($homeStorage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('Team Folder/report.md')->willReturn($file);
		$userFolder->method('getRelativePath')->willReturnMap([
			['/testuser/files/Team Folder/report.md', '/Team Folder/report.md'],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('commitChanges');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['Team Folder/report.md'], 'Initial commit');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertStringContainsString('can only track files in your personal files', $response->getData()['message']);
		$this->assertStringContainsString('Team Folder/report.md', $response->getData()['message']);
	}

	public function testCommitChangesFailsWhenFolderContainsNestedDifferentStorageMount(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$homeStorage = $this->createMock(IStorage::class);
		$homeStorage->method('isLocal')->willReturn(true);
		$homeStorage->method('getId')->willReturn('home::testuser');
		$homeStorage->method('getLocalFile')->willReturn('/data/testuser/files');

		// folder/ is on the user's own home storage, but has a received share
		// (local bytes, different storage) mounted inside it.
		$sharedStorage = $this->createMock(IStorage::class);
		$sharedStorage->method('isLocal')->willReturn(true);
		$sharedStorage->method('getId')->willReturn('shared::/folder/shared.txt');

		$fileA = $this->createMock(Node::class);
		$fileA->method('getStorage')->willReturn($homeStorage);
		$fileA->method('getPath')->willReturn('/testuser/files/folder/a.txt');

		$sharedFile = $this->createMock(Node::class);
		$sharedFile->method('getStorage')->willReturn($sharedStorage);
		$sharedFile->method('getPath')->willReturn('/testuser/files/folder/shared.txt');

		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($homeStorage);
		$folder->method('getDirectoryListing')->willReturn([$fileA, $sharedFile]);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($homeStorage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('folder')->willReturn($folder);
		$userFolder->method('getRelativePath')->willReturnMap([
			['/testuser/files/folder/a.txt', '/folder/a.txt'],
			['/testuser/files/folder/shared.txt', '/folder/shared.txt'],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('commitChanges');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['folder'], 'Initial commit');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertStringContainsString('folder/shared.txt', $response->getData()['message']);
	}

	public function testCommitChangesFailsWithoutFilesOrMessage(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges();

		$this->assertEquals('error', $response->getData()['status']);
	}

	public function testCommitChangesAcceptsMessageThatIsLiteralZero(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$file1 = $this->createMock(Node::class);
		$file1->method('getStorage')->willReturn($storage);
		$file1->method('getPath')->willReturn('/testuser/files/file1.txt');
		$file1->method('getId')->willReturn(101);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('file1.txt')->willReturn($file1);
		$userFolder->method('getRelativePath')->with('/testuser/files/file1.txt')->willReturn('/file1.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('commitChanges')
			->with('/data/testuser/files', [['path' => 'file1.txt', 'fileId' => 101]], '0', 'testuser')
			->willReturn([
				'success' => true,
				'message' => 'Successfully staged and committed changes.',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['file1.txt'], '0');

		$this->assertEquals('success', $response->getData()['status']);
	}

	public function testCommitChangesFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['file1.txt'], 'Initial commit');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(401, $response->getStatus());
	}

	public function testGetSnapshotsSucceedsWithValidFilePath(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);

		$file = $this->createMock(Node::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getPath')->willReturn('/testuser/files/file1.txt');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('file1.txt')->willReturn($file);
		$userFolder->method('getRelativePath')->with('/testuser/files/file1.txt')->willReturn('/file1.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$snapshot = new Snapshot();
		$snapshot->setId(1);
		$snapshot->setCommitHash('abc123');
		$snapshot->setMessage('Initial commit');
		$snapshot->setStatus('committed');
		$snapshot->setCreatedAt(1000);
		$snapshot->setParentSnapshotId(null);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getSnapshotsForFile')
			->with('testuser', 'file1.txt')
			->willReturn([$snapshot]);
		$vcsService->method('getLabelsByCommit')->with('testuser')->willReturn(['abc123' => 'v1 final']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshots('file1.txt');

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertFalse($response->getData()['binary']);
		$this->assertEquals([
			[
				'id' => 1,
				'commitHash' => 'abc123',
				'message' => 'Initial commit',
				'status' => 'committed',
				'createdAt' => 1000,
				'parentSnapshotId' => null,
				'label' => 'v1 final',
			],
		], $response->getData()['snapshots']);
	}

	public function testGetSnapshotsFailsWithoutFilePath(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshots();

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testGetSnapshotsFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshots('file1.txt');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(401, $response->getStatus());
	}

	public function testGetSnapshotsFallsBackToPathHistoryWhenFileNoLongerExists(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('deleted.txt')->willThrowException(new NotFoundException());

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$snapshot = new Snapshot();
		$snapshot->setId(1);
		$snapshot->setCommitHash('abc123');
		$snapshot->setMessage('Auto-commit: deleted deleted.txt');
		$snapshot->setStatus('deleted');
		$snapshot->setCreatedAt(1000);
		$snapshot->setParentSnapshotId(null);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getSnapshotsForFile')
			->with('testuser', 'deleted.txt')
			->willReturn([$snapshot]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshots('deleted.txt');

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertCount(1, $response->getData()['snapshots']);
		$this->assertEquals('deleted', $response->getData()['snapshots'][0]['status']);
	}

	public function testGetSnapshotsFailsWhenFileNotFoundAndNoHistoryExists(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('nonexistent.txt')->willThrowException(new NotFoundException());

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getSnapshotsForFile')->with('testuser', 'nonexistent.txt')->willReturn([]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshots('nonexistent.txt');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testRollbackSnapshotSucceedsWithValidFileAndSnapshotId(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$updater = $this->createMock(IUpdater::class);
		$updater->expects($this->once())->method('update')->with('files/file1.txt');
		$storage->method('getUpdater')->willReturn($updater);

		$file = $this->createMock(Node::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getPath')->willReturn('/testuser/files/file1.txt');
		$file->method('getInternalPath')->willReturn('files/file1.txt');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('file1.txt')->willReturn($file);
		$userFolder->method('getRelativePath')->with('/testuser/files/file1.txt')->willReturn('/file1.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('rollbackToSnapshot')
			->with('/data/testuser/files', 'file1.txt', 1, 'testuser')
			->willReturn([
				'success' => true,
				'message' => 'Successfully rolled back file1.txt to the selected snapshot.',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->rollbackSnapshot('file1.txt', 1);

		$this->assertEquals('success', $response->getData()['status']);
	}

	public function testRollbackSnapshotDoesNotRefreshCacheWhenRollbackFails(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$updater = $this->createMock(IUpdater::class);
		$updater->expects($this->never())->method('update');
		$storage->method('getUpdater')->willReturn($updater);

		$file = $this->createMock(Node::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getPath')->willReturn('/testuser/files/file1.txt');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('file1.txt')->willReturn($file);
		$userFolder->method('getRelativePath')->with('/testuser/files/file1.txt')->willReturn('/file1.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('rollbackToSnapshot')
			->with('/data/testuser/files', 'file1.txt', 1, 'testuser')
			->willReturn([
				'success' => false,
				'message' => 'File is already at the selected snapshot.',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->rollbackSnapshot('file1.txt', 1);

		$this->assertEquals('error', $response->getData()['status']);
	}

	public function testRollbackSnapshotRestoresDeletedFileViaUserFolderUpdater(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$updater = $this->createMock(IUpdater::class);
		$updater->expects($this->once())->method('update')->with('files/deleted.txt');
		$storage->method('getUpdater')->willReturn($updater);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('deleted.txt')->willThrowException(new NotFoundException());

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('rollbackToSnapshot')
			->with('/data/testuser/files', 'deleted.txt', 1, 'testuser')
			->willReturn([
				'success' => true,
				'message' => 'Successfully rolled back deleted.txt to the selected snapshot.',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->rollbackSnapshot('deleted.txt', 1);

		$this->assertEquals('success', $response->getData()['status']);
	}

	public function testRollbackSnapshotFailsWithoutFileOrSnapshotId(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->rollbackSnapshot();

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testRollbackSnapshotFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->rollbackSnapshot('file1.txt', 1);

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(401, $response->getStatus());
	}

	public function testGetDirectoriesSucceedsWithLoggedInUser(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->willReturn(true);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => '/', 'files' => ['readme.txt']],
				['path' => 'folder', 'files' => ['folder/a.txt']],
			]);
		$vcsService->expects($this->once())
			->method('getFileStatuses')
			->with('/data/testuser/files', ['readme.txt', 'folder/a.txt'])
			->willReturn(['readme.txt' => 'Unchanged', 'folder/a.txt' => 'Modified']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getDirectories();

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals([
			['path' => '/', 'files' => [['path' => 'readme.txt', 'status' => 'Unchanged']]],
			['path' => 'folder', 'files' => [['path' => 'folder/a.txt', 'status' => 'Modified']]],
		], $response->getData()['directories']);
	}

	public function testGetDirectoriesOmitsFilesDeletedFromNextcloud(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->willReturnMap([
			['readme.txt', true],
			['folder/deleted.txt', false],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => '/', 'files' => ['readme.txt']],
				['path' => 'folder', 'files' => ['folder/deleted.txt']],
			]);
		$vcsService->expects($this->once())
			->method('getFileStatuses')
			->with('/data/testuser/files', ['readme.txt'])
			->willReturn(['readme.txt' => 'Unchanged']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getDirectories();

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals([
			['path' => '/', 'files' => [['path' => 'readme.txt', 'status' => 'Unchanged']]],
		], $response->getData()['directories']);
	}

	public function testGetDirectoriesSurfacesDeletedFileInsteadOfDroppingIt(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->willReturnMap([
			['folder/deleted.txt', false],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => 'folder', 'files' => ['folder/deleted.txt']],
			]);
		// Built once for every tracked path, rather than one lookup per missing file.
		$vcsService->expects($this->once())
			->method('getLatestStatusByFilePath')
			->with('testuser')
			->willReturn(['folder/deleted.txt' => 'deleted']);
		// The deleted path has nothing left in the working tree to shell out
		// `git status` for, so it must not be included in the batched call.
		$vcsService->expects($this->once())
			->method('getFileStatuses')
			->with('/data/testuser/files', [])
			->willReturn([]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getDirectories();

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals([
			['path' => 'folder', 'files' => [['path' => 'folder/deleted.txt', 'status' => 'Deleted']]],
		], $response->getData()['directories']);
	}

	public function testGetDirectoriesSurfacesUncommittedFilesInTrackedSubdirectory(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		// folder/
		//   a.txt      (already committed)
		//   new.txt    (never committed - should surface as 'Uncommitted')
		//   sub/       (a subfolder - should be skipped, not recursed into)
		$fileA = $this->createMock(Node::class);
		$fileA->method('getStorage')->willReturn($storage);
		$fileA->method('getPath')->willReturn('/testuser/files/folder/a.txt');

		$newFile = $this->createMock(Node::class);
		$newFile->method('getStorage')->willReturn($storage);
		$newFile->method('getPath')->willReturn('/testuser/files/folder/new.txt');

		$subFolder = $this->createMock(Folder::class);
		$subFolder->method('getStorage')->willReturn($storage);

		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($storage);
		$folder->method('getDirectoryListing')->willReturn([$fileA, $newFile, $subFolder]);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->willReturnMap([
			['folder/a.txt', true],
		]);
		$userFolder->method('get')->with('folder')->willReturn($folder);
		$userFolder->method('getRelativePath')->willReturnMap([
			['/testuser/files/folder/a.txt', '/folder/a.txt'],
			['/testuser/files/folder/new.txt', '/folder/new.txt'],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => 'folder', 'files' => ['folder/a.txt']],
			]);
		$vcsService->expects($this->once())
			->method('getFileStatuses')
			->with('/data/testuser/files', ['folder/a.txt'])
			->willReturn(['folder/a.txt' => 'Unchanged']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getDirectories();

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals([
			[
				'path' => 'folder',
				'files' => [
					['path' => 'folder/a.txt', 'status' => 'Unchanged'],
					['path' => 'folder/new.txt', 'status' => 'Uncommitted'],
				],
			],
		], $response->getData()['directories']);
	}

	public function testGetDirectoriesDoesNotSurfaceUncommittedFilesOnAnotherStorage(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$homeStorage = $this->createMock(IStorage::class);
		$homeStorage->method('isLocal')->willReturn(true);
		$homeStorage->method('getId')->willReturn('home::testuser');
		$homeStorage->method('getLocalFile')->willReturn('/data/testuser/files');

		$groupFolderStorage = $this->createMock(IStorage::class);
		$groupFolderStorage->method('isLocal')->willReturn(true);
		$groupFolderStorage->method('getId')->willReturn('local::/data/__groupfolders/3/');

		// folder/
		//   a.txt       (already committed, on the home storage)
		//   shared.txt  (never committed, on another storage - can never be
		//                committed, so it must not surface as 'Uncommitted')
		$fileA = $this->createMock(Node::class);
		$fileA->method('getStorage')->willReturn($homeStorage);
		$fileA->method('getPath')->willReturn('/testuser/files/folder/a.txt');

		$mountedFile = $this->createMock(Node::class);
		$mountedFile->method('getStorage')->willReturn($groupFolderStorage);
		$mountedFile->method('getPath')->willReturn('/testuser/files/folder/shared.txt');

		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($homeStorage);
		$folder->method('getDirectoryListing')->willReturn([$fileA, $mountedFile]);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($homeStorage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->willReturnMap([
			['folder/a.txt', true],
		]);
		$userFolder->method('get')->with('folder')->willReturn($folder);
		$userFolder->method('getRelativePath')->willReturnMap([
			['/testuser/files/folder/a.txt', '/folder/a.txt'],
			['/testuser/files/folder/shared.txt', '/folder/shared.txt'],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => 'folder', 'files' => ['folder/a.txt']],
			]);
		$vcsService->method('getFileStatuses')
			->with('/data/testuser/files', ['folder/a.txt'])
			->willReturn(['folder/a.txt' => 'Unchanged']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getDirectories();

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals([
			[
				'path' => 'folder',
				'files' => [
					['path' => 'folder/a.txt', 'status' => 'Unchanged'],
				],
			],
		], $response->getData()['directories']);
	}

	public function testGetDirectoriesDoesNotSurfaceUncommittedFilesAtRepositoryRoot(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->willReturnMap([
			['readme.txt', true],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => '/', 'files' => ['readme.txt']],
			]);
		$vcsService->expects($this->once())
			->method('getFileStatuses')
			->with('/data/testuser/files', ['readme.txt'])
			->willReturn(['readme.txt' => 'Unchanged']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getDirectories();

		// $userFolder->get() is never stubbed for '/', so if the root directory were
		// (incorrectly) passed to findUncommittedFiles, the mock's default null return
		// would fail the `instanceof Folder` check anyway - this asserts the intended
		// behavior (root is skipped entirely) rather than relying on that side effect.
		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals([
			['path' => '/', 'files' => [['path' => 'readme.txt', 'status' => 'Unchanged']]],
		], $response->getData()['directories']);
	}

	public function testGetDirectoriesFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getDirectories();

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(401, $response->getStatus());
	}

	public function testGetStatusReturnsWholeRepositoryStatsWithoutDirectoryParam(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->willReturnMap([
			['readme.txt', true],
			['folder/a.txt', true],
			['folder/b.txt', true],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => '/', 'files' => ['readme.txt']],
				['path' => 'folder', 'files' => ['folder/a.txt', 'folder/b.txt']],
			]);
		$vcsService->expects($this->once())
			->method('getDirectoryStatus')
			->with('/data/testuser/files', ['readme.txt', 'folder/a.txt', 'folder/b.txt'])
			->willReturn([
				'success' => true,
				'totalSizeBytes' => 2 * 1024 * 1024,
				'gitStatus' => 'Clean',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getStatus();

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals(3, $response->getData()['fileCount']);
		$this->assertEquals(2, $response->getData()['dirCount']);
		$this->assertEquals(2.0, $response->getData()['totalSizeMb']);
		$this->assertEquals('Clean', $response->getData()['gitStatus']);
	}

	public function testGetStatusExcludesDirectoriesWithAllFilesDeletedFromDirCount(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->willReturnMap([
			['readme.txt', true],
			['deleted-folder/gone.txt', false],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => '/', 'files' => ['readme.txt']],
				['path' => 'deleted-folder', 'files' => ['deleted-folder/gone.txt']],
			]);
		$vcsService->expects($this->once())
			->method('getDirectoryStatus')
			->with('/data/testuser/files', ['readme.txt'])
			->willReturn([
				'success' => true,
				'totalSizeBytes' => 1024,
				'gitStatus' => 'Clean',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getStatus();

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals(1, $response->getData()['fileCount']);
		$this->assertEquals(1, $response->getData()['dirCount']);
	}

	public function testGetStatusReturnsEmptyStatsWhenNothingCommitted(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([]);
		$vcsService->expects($this->once())
			->method('getDirectoryStatus')
			->with('/data/testuser/files', [])
			->willReturn([
				'success' => true,
				'totalSizeBytes' => 0,
				'gitStatus' => 'Uninitialized',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getStatus();

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals(0, $response->getData()['fileCount']);
		$this->assertEquals(0, $response->getData()['dirCount']);
		$this->assertEquals(0.0, $response->getData()['totalSizeMb']);
		$this->assertEquals('Uninitialized', $response->getData()['gitStatus']);
	}

	public function testGetStatusScopesStatsToDirectoryWhenGiven(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->willReturnMap([
			['folder/a.txt', true],
			['folder/deleted.txt', false],
		]);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => '/', 'files' => ['readme.txt']],
				['path' => 'folder', 'files' => ['folder/a.txt', 'folder/deleted.txt']],
			]);
		$vcsService->expects($this->once())
			->method('getDirectoryStatus')
			->with('/data/testuser/files', ['folder/a.txt'])
			->willReturn([
				'success' => true,
				'totalSizeBytes' => 512 * 1024,
				'gitStatus' => 'Modified',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getStatus('folder');

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals(1, $response->getData()['fileCount']);
		$this->assertEquals(0, $response->getData()['dirCount']);
		$this->assertEquals(0.5, $response->getData()['totalSizeMb']);
		$this->assertEquals('Modified', $response->getData()['gitStatus']);
	}

	public function testGetStatusRoundsSmallDirectorySizeToTwoDecimalPlacesInsteadOfZero(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('nodeExists')->with('folder/small.txt')->willReturn(true);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')
			->with('testuser')
			->willReturn([
				['path' => 'folder', 'files' => ['folder/small.txt']],
			]);
		$vcsService->expects($this->once())
			->method('getDirectoryStatus')
			->with('/data/testuser/files', ['folder/small.txt'])
			->willReturn([
				'success' => true,
				// ~48.8 KB - rounds to 0.0 MB at one decimal place, but should
				// still show as a nonzero size at two.
				'totalSizeBytes' => 50000,
				'gitStatus' => 'Clean',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getStatus('folder');

		$this->assertEquals(0.05, $response->getData()['totalSizeMb']);
	}

	public function testGetStatusFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getStatus();

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(401, $response->getStatus());
	}

	public function testCommitChangesRejectsFileOverLimitInBlockMode(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$file1 = $this->createMock(Node::class);
		$file1->method('getStorage')->willReturn($storage);
		$file1->method('getPath')->willReturn('/testuser/files/big.txt');
		$file1->method('getSize')->willReturn(200 * 1024 * 1024);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('big.txt')->willReturn($file1);
		$userFolder->method('getRelativePath')->with('/testuser/files/big.txt')->willReturn('/big.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('commitChanges');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(100);
		$appConfig->method('getValueString')->willReturn('block');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $appConfig, $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['big.txt'], 'Initial commit');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertStringContainsString('big.txt', $response->getData()['message']);
		$this->assertStringContainsString('100 MB', $response->getData()['message']);
	}

	public function testCommitChangesReturnsWarningWithoutCommittingWhenFileOverLimitInWarnModeUnconfirmed(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$file1 = $this->createMock(Node::class);
		$file1->method('getStorage')->willReturn($storage);
		$file1->method('getPath')->willReturn('/testuser/files/big.txt');
		$file1->method('getSize')->willReturn(200 * 1024 * 1024);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('big.txt')->willReturn($file1);
		$userFolder->method('getRelativePath')->with('/testuser/files/big.txt')->willReturn('/big.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('commitChanges');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(100);
		$appConfig->method('getValueString')->willReturn('warn');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $appConfig, $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['big.txt'], 'Initial commit');

		$this->assertEquals('warning', $response->getData()['status']);
		$this->assertEquals(['big.txt'], $response->getData()['warnings']);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testCommitChangesCommitsOverLimitFileInWarnModeWhenConfirmed(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$file1 = $this->createMock(Node::class);
		$file1->method('getStorage')->willReturn($storage);
		$file1->method('getPath')->willReturn('/testuser/files/big.txt');
		$file1->method('getSize')->willReturn(200 * 1024 * 1024);
		$file1->method('getId')->willReturn(301);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('big.txt')->willReturn($file1);
		$userFolder->method('getRelativePath')->with('/testuser/files/big.txt')->willReturn('/big.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->once())
			->method('commitChanges')
			->with('/data/testuser/files', [['path' => 'big.txt', 'fileId' => 301]], 'Initial commit', 'testuser')
			->willReturn([
				'success' => true,
				'message' => 'Successfully staged and committed changes.',
			]);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(100);
		$appConfig->method('getValueString')->willReturn('warn');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $appConfig, $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['big.txt'], 'Initial commit', confirmed: true);

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals(['big.txt'], $response->getData()['warnings']);
	}

	public function testCommitChangesStillRejectsFileOverLimitInBlockModeEvenWhenConfirmed(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$file1 = $this->createMock(Node::class);
		$file1->method('getStorage')->willReturn($storage);
		$file1->method('getPath')->willReturn('/testuser/files/big.txt');
		$file1->method('getSize')->willReturn(200 * 1024 * 1024);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('big.txt')->willReturn($file1);
		$userFolder->method('getRelativePath')->with('/testuser/files/big.txt')->willReturn('/big.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('commitChanges');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(100);
		$appConfig->method('getValueString')->willReturn('block');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $appConfig, $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['big.txt'], 'Initial commit', confirmed: true);

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertStringContainsString('big.txt', $response->getData()['message']);
	}

	public function testCommitChangesSucceedsWhenAllFilesUnderLimit(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$file1 = $this->createMock(Node::class);
		$file1->method('getStorage')->willReturn($storage);
		$file1->method('getPath')->willReturn('/testuser/files/file1.txt');
		$file1->method('getSize')->willReturn(1024);
		$file1->method('getId')->willReturn(101);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->with('file1.txt')->willReturn($file1);
		$userFolder->method('getRelativePath')->with('/testuser/files/file1.txt')->willReturn('/file1.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('commitChanges')
			->with('/data/testuser/files', [['path' => 'file1.txt', 'fileId' => 101]], 'Initial commit', 'testuser')
			->willReturn([
				'success' => true,
				'message' => 'Successfully staged and committed changes.',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['file1.txt'], 'Initial commit');

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertArrayNotHasKey('warnings', $response->getData());
	}

	public function testSaveAdminSettingsPersistsValues(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())
			->method('setValueInt')
			->with(Application::APP_ID, 'max_file_size_mb', 50);

		$setStringCalls = [];
		$appConfig->expects($this->exactly(2))
			->method('setValueString')
			->willReturnCallback(function (string $app, string $key, string $value) use (&$setStringCalls): bool {
				$setStringCalls[$key] = $value;
				return true;
			});

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $appConfig, $this->defaultGitStaticBinaryService());

		$response = $controller->saveAdminSettings(50, 'warn', 'static');

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertSame(['enforcement_mode' => 'warn', 'git_binary_mode' => 'static'], $setStringCalls);
	}

	public function testSaveAdminSettingsRejectsInvalidEnforcementMode(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->never())->method('setValueInt');
		$appConfig->expects($this->never())->method('setValueString');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $appConfig, $this->defaultGitStaticBinaryService());

		$response = $controller->saveAdminSettings(50, 'foo');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testSaveAdminSettingsRejectsInvalidGitBinaryMode(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->never())->method('setValueInt');
		$appConfig->expects($this->never())->method('setValueString');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $appConfig, $this->defaultGitStaticBinaryService());

		$response = $controller->saveAdminSettings(50, 'block', 'bogus');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testSaveAdminSettingsRejectsNonPositiveMaxFileSize(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->never())->method('setValueInt');
		$appConfig->expects($this->never())->method('setValueString');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $appConfig, $this->defaultGitStaticBinaryService());

		$response = $controller->saveAdminSettings(0, 'block');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testGetGitBinaryStatusReturnsCombinedStatus(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getGitBinaryStatus')->willReturn([
			'mode' => 'auto',
			'systemGitAvailable' => true,
			'staticGitAvailable' => false,
			'resolvedBinary' => 'system',
		]);

		$gitStaticBinaryService = $this->createMock(GitStaticBinaryService::class);
		$gitStaticBinaryService->method('getStatus')->willReturn([
			'architecture' => 'amd64',
			'installedVersion' => null,
			'pinnedVersion' => 'v2.55.0-1',
			'updateAvailable' => false,
		]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $gitStaticBinaryService);

		$response = $controller->getGitBinaryStatus();
		$data = $response->getData();

		$this->assertEquals('success', $data['status']);
		$this->assertSame('auto', $data['mode']);
		$this->assertTrue($data['systemGitAvailable']);
		$this->assertFalse($data['staticGitAvailable']);
		$this->assertSame('system', $data['resolvedBinary']);
		$this->assertSame('amd64', $data['architecture']);
		$this->assertNull($data['installedVersion']);
		$this->assertSame('v2.55.0-1', $data['pinnedVersion']);
		$this->assertFalse($data['updateAvailable']);
	}

	public function testGetGitBinaryStatusReportsUpdateAvailable(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getGitBinaryStatus')->willReturn([
			'mode' => 'static',
			'systemGitAvailable' => false,
			'staticGitAvailable' => true,
			'resolvedBinary' => 'static',
		]);

		$gitStaticBinaryService = $this->createMock(GitStaticBinaryService::class);
		$gitStaticBinaryService->method('getStatus')->willReturn([
			'architecture' => 'amd64',
			'installedVersion' => 'v2.54.0-1',
			'pinnedVersion' => 'v2.55.0-1',
			'updateAvailable' => true,
		]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $gitStaticBinaryService);

		$response = $controller->getGitBinaryStatus();
		$data = $response->getData();

		$this->assertSame('v2.54.0-1', $data['installedVersion']);
		$this->assertSame('v2.55.0-1', $data['pinnedVersion']);
		$this->assertTrue($data['updateAvailable']);
	}

	public function testDownloadStaticGitReturnsSuccessResponse(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$gitStaticBinaryService = $this->createMock(GitStaticBinaryService::class);
		$gitStaticBinaryService->method('downloadForCurrentArchitecture')->willReturn([
			'success' => true,
			'message' => 'Downloaded static git v2.55.0-1 for amd64.',
		]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $gitStaticBinaryService);

		$response = $controller->downloadStaticGit();

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testDownloadStaticGitReturnsErrorResponseWhenDownloadFails(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$gitStaticBinaryService = $this->createMock(GitStaticBinaryService::class);
		$gitStaticBinaryService->method('downloadForCurrentArchitecture')->willReturn([
			'success' => false,
			'message' => 'Checksum verification failed.',
		]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $gitStaticBinaryService);

		$response = $controller->downloadStaticGit();

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testDeleteHistoryCallsVcsServiceWithResolvedRepositoryPathAndUser(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->once())
			->method('deleteHistory')
			->with('/data/testuser/files', 'testuser')
			->willReturn([
				'success' => true,
				'message' => 'All commit history has been permanently deleted.',
			]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->deleteHistory();

		$this->assertEquals('success', $response->getData()['status']);
	}

	public function testDeleteHistoryFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->deleteHistory();

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(401, $response->getStatus());
	}

	public function testDownloadHistoryBackupReturnsStreamResponseForResolvedRepository(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$backupPath = sys_get_temp_dir() . '/gitcloud-test-backup-' . uniqid() . '.tar.gz';
		file_put_contents($backupPath, 'fake-archive-contents');

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->once())
			->method('createHistoryBackup')
			->with('/data/testuser/files', 'testuser')
			->willReturn(['success' => true, 'path' => $backupPath]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->downloadHistoryBackup();

		$this->assertInstanceOf(StreamResponse::class, $response);
		$this->assertEquals(200, $response->getStatus());

		unlink($backupPath);
	}

	public function testDownloadHistoryBackupFailsWhenVcsServiceReportsFailure(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('createHistoryBackup')->willReturn([
			'success' => false,
			'message' => 'No commit history has been created yet.',
		]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->downloadHistoryBackup();

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testDownloadHistoryBackupFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->downloadHistoryBackup();

		$this->assertInstanceOf(DataResponse::class, $response);
		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(401, $response->getStatus());
	}

	public function testUntrackFileCallsVcsServiceWithUserAndPath(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->once())
			->method('untrackFile')
			->with('testuser', 'folder/a.txt')
			->willReturn(['success' => true, 'message' => 'Stopped tracking folder/a.txt.']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->untrackFile('folder/a.txt');

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testUntrackFileFailsWithoutPath(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('untrackFile');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->untrackFile('');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testUntrackFileFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('untrackFile');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->untrackFile('folder/a.txt');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(401, $response->getStatus());
	}

	public function testUntrackFileReturnsErrorStatusWhenServiceReportsFailure(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('untrackFile')->willReturn(['success' => false, 'message' => 'not tracked.']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->untrackFile('untracked.txt');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testUntrackDirectoryCallsVcsServiceWithUserAndPath(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->once())
			->method('untrackDirectory')
			->with('testuser', 'docs')
			->willReturn(['success' => true, 'message' => 'Stopped tracking 2 file(s) in docs.']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->untrackDirectory('docs');

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertEquals(200, $response->getStatus());
	}

	public function testUntrackDirectoryFailsWithoutPath(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('untrackDirectory');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->untrackDirectory('');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(400, $response->getStatus());
	}

	public function testUntrackDirectoryFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('untrackDirectory');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->untrackDirectory('docs');

		$this->assertEquals('error', $response->getData()['status']);
		$this->assertEquals(401, $response->getStatus());
	}

	public function testCommitChangesRejectsAnOverlongCommitMessageBeforeTouchingGit(): void {
		// `gitcloud_snapshots`.`message` is a 4000-character column. Without this guard
		// git committed successfully and the snapshot insert then threw, returning a 500
		// and leaving the file in git history with no row - stuck as Uncommitted.
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->expects($this->never())->method('getUserFolder');

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('commitChanges');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['file1.txt'], str_repeat('x', VcsService::MAX_COMMIT_MESSAGE_LENGTH + 1));

		$this->assertEquals(400, $response->getStatus());
		$this->assertEquals('error', $response->getData()['status']);
		$this->assertStringContainsString('too long', $response->getData()['message']);
	}

	public function testCommitChangesReturnsBadRequestForAPathCoreRefuses(): void {
		// Core throws NotPermittedException (not NotFoundException) for a `..` segment,
		// via Folder::getFullPath()'s isValidPath() check. The traversal is already
		// blocked and nothing reaches git; leaving it uncaught just turned it into an
		// unhelpful OCS 996 / HTTP 500.
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->willThrowException(new NotPermittedException('Invalid path "/../../../etc/passwd"'));

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('commitChanges');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->commitChanges(['../../../etc/passwd'], 'Traversal attempt');

		$this->assertEquals(400, $response->getStatus());
		$this->assertEquals('error', $response->getData()['status']);
	}

	public function testGetSnapshotsReturnsBadRequestForAPathCoreRefuses(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->willThrowException(new NotPermittedException('Invalid path "/../../../etc/passwd"'));

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('getSnapshotsForFile');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshots('../../../etc/passwd');

		$this->assertEquals(400, $response->getStatus());
		$this->assertEquals('error', $response->getData()['status']);
	}

	public function testRollbackSnapshotReturnsBadRequestForAPathCoreRefuses(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('get')->willThrowException(new NotPermittedException('Invalid path "/../../../etc/passwd"'));

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('rollbackToSnapshot');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->rollbackSnapshot('../../../etc/passwd', 1);

		$this->assertEquals(400, $response->getStatus());
		$this->assertEquals('error', $response->getData()['status']);
	}

	public function testGetSnapshotDiffReturnsTheServiceDiffForAnExistingFile(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$file = $this->createMock(Node::class);
		$file->method('getPath')->willReturn('/testuser/files/notes/file1.txt');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('notes/file1.txt')->willReturn($file);
		$userFolder->method('getRelativePath')->with('/testuser/files/notes/file1.txt')->willReturn('/notes/file1.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->once())
			->method('getSnapshotDiff')
			->with('/data/testuser/files', 'notes/file1.txt', 7, VcsService::DIFF_AGAINST_CURRENT, 'testuser')
			->willReturn(['success' => true, 'message' => '', 'diff' => "@@ -1 +1 @@\n-new\n+old", 'binary' => false, 'truncated' => false]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshotDiff('notes/file1.txt', 7, VcsService::DIFF_AGAINST_CURRENT);

		$this->assertEquals(200, $response->getStatus());
		$this->assertSame([
			'status' => 'success',
			'message' => '',
			'diff' => "@@ -1 +1 @@\n-new\n+old",
			'binary' => false,
			'truncated' => false,
		], $response->getData());
	}

	public function testGetSnapshotDiffFallsBackToTheLastKnownPathForADeletedFile(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('deleted.txt')->willThrowException(new NotFoundException());

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->once())
			->method('getSnapshotDiff')
			->with('/data/testuser/files', 'deleted.txt', 3, VcsService::DIFF_AGAINST_PARENT, 'testuser')
			->willReturn(['success' => true, 'message' => 'No changes.', 'diff' => '', 'binary' => false, 'truncated' => false]);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshotDiff('deleted.txt', 3);

		$this->assertEquals(200, $response->getStatus());
		$this->assertEquals('success', $response->getData()['status']);
	}

	public function testGetSnapshotDiffFailsWithoutFilePathOrSnapshotId(): void {
		$request = $this->createMock(IRequest::class);
		$userSession = $this->createMock(IUserSession::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('getSnapshotDiff');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$this->assertEquals(400, $controller->getSnapshotDiff('', 1)->getStatus());
		$this->assertEquals(400, $controller->getSnapshotDiff('file1.txt', 0)->getStatus());
	}

	public function testGetSnapshotDiffFailsWhenNoUserIsLoggedIn(): void {
		$request = $this->createMock(IRequest::class);

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$rootFolder = $this->createMock(IRootFolder::class);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('getSnapshotDiff');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$this->assertEquals(401, $controller->getSnapshotDiff('file1.txt', 1)->getStatus());
	}

	public function testGetSnapshotDiffReturnsBadRequestWhenTheServiceRejectsIt(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->willThrowException(new NotFoundException());

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getSnapshotDiff')->willReturn(['success' => false, 'message' => 'Snapshot not found.']);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshotDiff('file1.txt', 99);

		$this->assertEquals(400, $response->getStatus());
		$this->assertSame(['status' => 'error', 'message' => 'Snapshot not found.'], $response->getData());
	}

	public function testGetSnapshotDiffReturnsBadRequestForAPathCoreRefuses(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->willThrowException(new NotPermittedException('Invalid path "/../../../etc/passwd"'));

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->never())->method('getSnapshotDiff');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshotDiff('../../../etc/passwd', 1);

		$this->assertEquals(400, $response->getStatus());
		$this->assertEquals('error', $response->getData()['status']);
	}

	public function testGetSnapshotsFlagsABinaryFileSoTheDrawerCanHideShowChanges(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$file = $this->createMock(Node::class);
		$file->method('getPath')->willReturn('/testuser/files/image.png');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('image.png')->willReturn($file);
		$userFolder->method('getRelativePath')->willReturn('/image.png');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$snapshot = new Snapshot();
		$snapshot->setId(1);
		$snapshot->setCommitHash('abc1234');
		$snapshot->setMessage('Add image');
		$snapshot->setStatus('committed');
		$snapshot->setCreatedAt(1000);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getSnapshotsForFile')->willReturn([$snapshot]);
		$vcsService->expects($this->once())
			->method('isBinaryFile')
			->with('/data/testuser/files', [$snapshot])
			->willReturn(true);

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshots('image.png');

		$this->assertEquals('success', $response->getData()['status']);
		$this->assertTrue($response->getData()['binary']);
	}

	public function testGetSnapshotsStillSucceedsWhenTheRepositoryPathCannotBeResolved(): void {
		$request = $this->createMock(IRequest::class);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$file = $this->createMock(Node::class);
		$file->method('getPath')->willReturn('/testuser/files/file1.txt');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->willReturn($file);
		$userFolder->method('getRelativePath')->willReturn('/file1.txt');

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($userFolder);

		$snapshot = new Snapshot();
		$snapshot->setId(1);
		$snapshot->setCommitHash('abc1234');
		$snapshot->setMessage('Initial commit');
		$snapshot->setStatus('committed');
		$snapshot->setCreatedAt(1000);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn(false);
		$vcsService->method('getSnapshotsForFile')->willReturn([$snapshot]);
		$vcsService->expects($this->never())->method('isBinaryFile');

		$controller = $this->makeController($request, $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$response = $controller->getSnapshots('file1.txt');

		$this->assertEquals(200, $response->getStatus());
		$this->assertFalse($response->getData()['binary']);
	}

	/**
	 * A logged-in "testuser" whose user folder resolves each path in $nodes, and a
	 * controller over it.
	 * @param array<string, Node|\Throwable> $nodes
	 */
	private function workingTreeController(array $nodes, VcsService $vcsService): ApiController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($this->workingTreeHomeStorage());
		$userFolder->method('get')->willReturnCallback(function (string $path) use ($nodes): Node {
			$node = $nodes[$path] ?? new NotFoundException();
			if ($node instanceof \Throwable) {
				throw $node;
			}
			return $node;
		});
		$userFolder->method('getRelativePath')->willReturnCallback(
			static fn (string $path): string => substr($path, strlen('/testuser/files')),
		);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		return $this->makeController($this->createMock(IRequest::class), $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());
	}

	/**
	 * @param class-string<Node> $class
	 */
	private function workingTreeNode(string $relativePath, string $class = Node::class, ?IStorage $storage = null): Node {
		$node = $this->createMock($class);
		$node->method('getPath')->willReturn('/testuser/files/' . $relativePath);
		$node->method('getStorage')->willReturn($storage ?? $this->workingTreeHomeStorage());
		return $node;
	}

	private ?IStorage $workingTreeHomeStorage = null;

	/** The user's home storage, shared by the user folder and every node on it. */
	private function workingTreeHomeStorage(): IStorage {
		if ($this->workingTreeHomeStorage === null) {
			$this->workingTreeHomeStorage = $this->createMock(IStorage::class);
			$this->workingTreeHomeStorage->method('isLocal')->willReturn(true);
			$this->workingTreeHomeStorage->method('getId')->willReturn('home::testuser');
		}
		return $this->workingTreeHomeStorage;
	}

	public function testGetWorkingTreeChangesKeysTheServiceResultByTheRequestedPathsAndSkipsFolders(): void {
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->once())
			->method('getWorkingTreeChanges')
			->with('/data/testuser/files', ['notes/a.txt', 'notes/b.png'])
			->willReturn(['notes/a.txt' => VcsService::WORKING_TREE_TEXT, 'notes/b.png' => VcsService::WORKING_TREE_BINARY]);

		$controller = $this->workingTreeController([
			'/notes/a.txt' => $this->workingTreeNode('notes/a.txt'),
			'notes/b.png' => $this->workingTreeNode('notes/b.png'),
			'/notes/sub' => $this->workingTreeNode('notes/sub', Folder::class),
		], $vcsService);

		$response = $controller->getWorkingTreeChanges(['/notes/a.txt', 'notes/b.png', '/notes/sub']);

		$this->assertEquals(200, $response->getStatus());
		$this->assertSame([
			'status' => 'success',
			'files' => ['/notes/a.txt' => 'text', 'notes/b.png' => 'binary'],
		], $response->getData());
	}

	public function testGetWorkingTreeChangesFailsWithoutFilesOrWithTooMany(): void {
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('getWorkingTreeChanges');

		$controller = $this->makeController($this->createMock(IRequest::class), $this->createMock(IUserSession::class), $this->createMock(IRootFolder::class), $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$this->assertEquals(400, $controller->getWorkingTreeChanges([])->getStatus());
		$tooMany = array_map(static fn (int $i): string => "file$i.txt", range(1, ApiController::MAX_WORKING_TREE_PREVIEW_FILES + 1));
		$this->assertEquals(400, $controller->getWorkingTreeChanges($tooMany)->getStatus());
	}

	public function testGetWorkingTreeChangesFailsWhenNoUserIsLoggedIn(): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('getWorkingTreeChanges');

		$controller = $this->makeController($this->createMock(IRequest::class), $userSession, $this->createMock(IRootFolder::class), $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$this->assertEquals(401, $controller->getWorkingTreeChanges(['file1.txt'])->getStatus());
	}

	public function testGetWorkingTreeChangesReturnsBadRequestForAPathCoreRefuses(): void {
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('getWorkingTreeChanges');

		$controller = $this->workingTreeController(['../../etc/passwd' => new NotPermittedException()], $vcsService);

		$response = $controller->getWorkingTreeChanges(['../../etc/passwd']);

		$this->assertEquals(400, $response->getStatus());
		$this->assertSame('File not found: ../../etc/passwd', $response->getData()['message']);
	}

	public function testGetWorkingTreeChangesRejectsAFileOutsideTheWorkingTree(): void {
		$groupFolderStorage = $this->createMock(IStorage::class);
		$groupFolderStorage->method('isLocal')->willReturn(true);
		$groupFolderStorage->method('getId')->willReturn('local::/data/__groupfolders/1/');

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('getWorkingTreeChanges');

		$controller = $this->workingTreeController([
			'Team/report.md' => $this->workingTreeNode('Team/report.md', Node::class, $groupFolderStorage),
		], $vcsService);

		$response = $controller->getWorkingTreeChanges(['Team/report.md']);

		$this->assertEquals(400, $response->getStatus());
		$this->assertStringContainsString('group folders, shared folders and external storages are not supported: Team/report.md', $response->getData()['message']);
	}

	public function testGetWorkingTreeDiffReturnsTheServiceDiff(): void {
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->once())
			->method('getWorkingTreeDiff')
			->with('/data/testuser/files', 'notes/a.txt')
			->willReturn(['success' => true, 'message' => '', 'diff' => "@@ -1 +1 @@\n-old\n+new", 'binary' => false, 'truncated' => false]);

		$controller = $this->workingTreeController(['/notes/a.txt' => $this->workingTreeNode('notes/a.txt')], $vcsService);

		$response = $controller->getWorkingTreeDiff('/notes/a.txt');

		$this->assertEquals(200, $response->getStatus());
		$this->assertSame([
			'status' => 'success',
			'message' => '',
			'diff' => "@@ -1 +1 @@\n-old\n+new",
			'binary' => false,
			'truncated' => false,
		], $response->getData());
	}

	public function testGetWorkingTreeDiffFailsWithoutFilePathOrWhenNoUserIsLoggedIn(): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('getWorkingTreeDiff');

		$controller = $this->makeController($this->createMock(IRequest::class), $userSession, $this->createMock(IRootFolder::class), $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$this->assertEquals(400, $controller->getWorkingTreeDiff('')->getStatus());
		$this->assertEquals(401, $controller->getWorkingTreeDiff('file1.txt')->getStatus());
	}

	public function testGetWorkingTreeDiffRejectsAFolderAPathCoreRefusesAndAFileOutsideTheWorkingTree(): void {
		$remoteStorage = $this->createMock(IStorage::class);
		$remoteStorage->method('isLocal')->willReturn(false);

		$groupFolderStorage = $this->createMock(IStorage::class);
		$groupFolderStorage->method('isLocal')->willReturn(true);
		$groupFolderStorage->method('getId')->willReturn('local::/data/__groupfolders/1/');

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('getWorkingTreeDiff');

		$controller = $this->workingTreeController([
			'notes' => $this->workingTreeNode('notes', Folder::class),
			'..' => new NotPermittedException(),
			'External/a.txt' => $this->workingTreeNode('External/a.txt', Node::class, $remoteStorage),
			'Team/report.md' => $this->workingTreeNode('Team/report.md', Node::class, $groupFolderStorage),
		], $vcsService);

		foreach (['notes', '..', 'External/a.txt', 'Team/report.md', 'missing.txt'] as $path) {
			$this->assertEquals(400, $controller->getWorkingTreeDiff($path)->getStatus(), $path);
		}
	}

	public function testGetWorkingTreeDiffReturnsBadRequestWhenTheServiceRejectsIt(): void {
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('getWorkingTreeDiff')->willReturn(['success' => false, 'message' => 'The file could not be read.']);

		$controller = $this->workingTreeController(['a.txt' => $this->workingTreeNode('a.txt')], $vcsService);

		$response = $controller->getWorkingTreeDiff('a.txt');

		$this->assertEquals(400, $response->getStatus());
		$this->assertSame(['status' => 'error', 'message' => 'The file could not be read.'], $response->getData());
	}

	// ---- Folder rollback routes ----

	/**
	 * A logged-in "testuser" whose user folder resolves $directory to $node (or throws
	 * $exception), on a local home storage whose updater is $updater.
	 * @return array{0: ApiController, 1: VcsService&\PHPUnit\Framework\MockObject\MockObject}
	 */
	private function folderRollbackController(?Node $node, ?\Throwable $exception, ?IUpdater $updater = null, ?IStorage $storage = null): array {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		if ($storage === null) {
			$storage = $this->createMock(IStorage::class);
			$storage->method('isLocal')->willReturn(true);
			$storage->method('getId')->willReturn('home::testuser');
		}
		$storage->method('getUpdater')->willReturn($updater ?? $this->createMock(IUpdater::class));

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('getRelativePath')->willReturnCallback(
			static fn (string $path): ?string => str_starts_with($path, '/testuser/files') ? substr($path, strlen('/testuser/files')) : null,
		);
		if ($exception !== null) {
			$userFolder->method('get')->willThrowException($exception);
		} else {
			$userFolder->method('get')->willReturn($node);
		}

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($this->createMock(IRequest::class), $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		return [$controller, $vcsService];
	}

	private function docsFolderNode(IStorage $storage): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($storage);
		$folder->method('getPath')->willReturn('/testuser/files/docs');

		return $folder;
	}

	public function testRollbackDirectorySucceedsAndRefreshesCacheForEachRestoredFile(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getId')->willReturn('home::testuser');
		$updater = $this->createMock(IUpdater::class);
		$refreshed = [];
		$updater->expects($this->exactly(2))->method('update')->willReturnCallback(
			static function (string $path) use (&$refreshed): void {
				$refreshed[] = $path;
			},
		);

		[$controller, $vcsService] = $this->folderRollbackController($this->docsFolderNode($storage), null, $updater, $storage);
		$vcsService->expects($this->once())->method('rollbackDirectory')
			->with('/data/testuser/files', 'docs', 5, 'testuser')
			->willReturn([
				'success' => true,
				'message' => 'Rolled back 2 file(s) in docs/ to the selected point in time.',
				'restoredPaths' => ['docs/a.txt', 'docs/sub/b.txt'],
				'skippedRenamed' => [],
			]);

		$response = $controller->rollbackDirectory('docs', 5);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('success', $response->getData()['status']);
		$this->assertSame(['docs/a.txt', 'docs/sub/b.txt'], $response->getData()['restoredPaths']);
		$this->assertSame(['files/docs/a.txt', 'files/docs/sub/b.txt'], $refreshed);
	}

	public function testRollbackDirectoryAtRootPassesSlashWithoutResolvingANode(): void {
		[$controller, $vcsService] = $this->folderRollbackController(null, new \LogicException('root must not be resolved'));
		$vcsService->expects($this->once())->method('rollbackDirectory')
			->with('/data/testuser/files', '/', 5, 'testuser')
			->willReturn(['success' => true, 'message' => 'ok', 'restoredPaths' => [], 'skippedRenamed' => []]);

		$response = $controller->rollbackDirectory('/', 5);

		$this->assertSame(200, $response->getStatus());
	}

	public function testRollbackDirectoryFallsBackToPathWhenFolderNoLongerExists(): void {
		[$controller, $vcsService] = $this->folderRollbackController(null, new NotFoundException());
		$vcsService->expects($this->once())->method('rollbackDirectory')
			->with('/data/testuser/files', 'docs', 5, 'testuser')
			->willReturn(['success' => true, 'message' => 'ok', 'restoredPaths' => ['docs/a.txt'], 'skippedRenamed' => []]);

		$response = $controller->rollbackDirectory('/docs/', 5);

		$this->assertSame(200, $response->getStatus());
	}

	public function testRollbackDirectoryRejectsMissingParameters(): void {
		[$controller, $vcsService] = $this->folderRollbackController(null, null);
		$vcsService->expects($this->never())->method('rollbackDirectory');

		$this->assertSame(400, $controller->rollbackDirectory('', 5)->getStatus());
		$this->assertSame(400, $controller->rollbackDirectory('docs', 0)->getStatus());
		$this->assertSame(400, $controller->getDirectoryRollbackDiff('docs', 0)->getStatus());
		$this->assertSame(400, $controller->getDirectorySnapshots('')->getStatus());
	}

	public function testFolderRollbackRoutesRequireALoggedInUser(): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('rollbackDirectory');
		$vcsService->expects($this->never())->method('getDirectorySnapshots');

		$controller = $this->makeController($this->createMock(IRequest::class), $userSession, $this->createMock(IRootFolder::class), $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$this->assertSame(401, $controller->rollbackDirectory('docs', 5)->getStatus());
		$this->assertSame(401, $controller->getDirectoryRollbackDiff('docs', 5)->getStatus());
		$this->assertSame(401, $controller->getDirectorySnapshots('docs')->getStatus());
	}

	public function testRollbackDirectoryReturnsBadRequestForAPathCoreRefuses(): void {
		[$controller, $vcsService] = $this->folderRollbackController(null, new NotPermittedException());
		$vcsService->expects($this->never())->method('rollbackDirectory');

		$response = $controller->rollbackDirectory('../../etc', 5);

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('Folder not found: ../../etc', $response->getData()['message']);
	}

	public function testRollbackDirectoryRejectsRemoteStorageAndGroupFolders(): void {
		$remote = $this->createMock(IStorage::class);
		$remote->method('isLocal')->willReturn(false);
		[$controller, $vcsService] = $this->folderRollbackController($this->docsFolderNode($remote), null);
		$vcsService->expects($this->never())->method('rollbackDirectory');
		$response = $controller->rollbackDirectory('docs', 5);
		$this->assertSame(400, $response->getStatus());
		$this->assertStringContainsString('not on local storage', $response->getData()['message']);

		$groupFolderStorage = $this->createMock(IStorage::class);
		$groupFolderStorage->method('isLocal')->willReturn(true);
		$groupFolderStorage->method('getId')->willReturn('local::/data/__groupfolders/1/');
		[$controller, $vcsService] = $this->folderRollbackController($this->docsFolderNode($groupFolderStorage), null);
		$vcsService->expects($this->never())->method('rollbackDirectory');
		$response = $controller->rollbackDirectory('Team', 5);
		$this->assertSame(400, $response->getStatus());
		$this->assertStringContainsString('group folders, shared folders and external storages are not supported', $response->getData()['message']);
	}

	public function testRollbackDirectoryRejectsAFile(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$file = $this->createMock(Node::class);
		$file->method('getStorage')->willReturn($storage);
		[$controller, $vcsService] = $this->folderRollbackController($file, null);
		$vcsService->expects($this->never())->method('rollbackDirectory');

		$response = $controller->rollbackDirectory('docs/a.txt', 5);

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('Not a folder: docs/a.txt', $response->getData()['message']);
	}

	public function testRollbackDirectorySurfacesServiceFailureAsBadRequestWithoutRefreshingCache(): void {
		$updater = $this->createMock(IUpdater::class);
		$updater->expects($this->never())->method('update');
		[$controller, $vcsService] = $this->folderRollbackController(null, new NotFoundException(), $updater);
		$vcsService->method('rollbackDirectory')->willReturn([
			'success' => false,
			'message' => 'This folder is already at the selected point in time.',
		]);

		$response = $controller->rollbackDirectory('docs', 5);

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('This folder is already at the selected point in time.', $response->getData()['message']);
	}

	public function testGetDirectoryRollbackDiffReturnsDiffAndSummary(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getId')->willReturn('home::testuser');
		[$controller, $vcsService] = $this->folderRollbackController($this->docsFolderNode($storage), null, null, $storage);
		$vcsService->expects($this->once())->method('getDirectoryRollbackDiff')
			->with('/data/testuser/files', 'docs', 5, 'testuser')
			->willReturn([
				'success' => true,
				'message' => '',
				'diff' => "diff --git a/docs/a.txt b/docs/a.txt\n",
				'binary' => false,
				'truncated' => false,
				'fileCount' => 2,
				'skippedRenamed' => ['docs/z.txt'],
			]);

		$response = $controller->getDirectoryRollbackDiff('docs', 5);

		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame("diff --git a/docs/a.txt b/docs/a.txt\n", $data['diff']);
		$this->assertSame(2, $data['fileCount']);
		$this->assertSame(['docs/z.txt'], $data['skippedRenamed']);
	}

	public function testGetDirectorySnapshotsReturnsTimelineWithFilePaths(): void {
		[$controller, $vcsService] = $this->folderRollbackController(null, null);
		$snapshot = new Snapshot();
		$snapshot->setId(5);
		$snapshot->setFilePath('/docs/a.txt');
		$snapshot->setCommitHash('abc1234');
		$snapshot->setMessage('Edit');
		$snapshot->setStatus('committed');
		$snapshot->setCreatedAt(1720000000);
		$vcsService->method('getDirectorySnapshots')->with('testuser', 'docs')->willReturn([$snapshot]);
		$vcsService->method('getLabelsByCommit')->with('testuser')->willReturn(['fff0000' => 'other']);

		$response = $controller->getDirectorySnapshots('docs');

		$this->assertSame(200, $response->getStatus());
		$entry = $response->getData()['snapshots'][0];
		$this->assertSame(5, $entry['id']);
		$this->assertSame('docs/a.txt', $entry['filePath']);
		$this->assertSame('abc1234', $entry['commitHash']);
		$this->assertNull($entry['label']);
	}

	// ---- Named snapshots ----

	/**
	 * A controller for the label routes, logged in as testuser, with a user folder on
	 * local storage resolving to /data/testuser/files.
	 *
	 * @return array{0: ApiController, 1: VcsService&\PHPUnit\Framework\MockObject\MockObject}
	 */
	private function labelController(): array {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($this->createMock(Folder::class));

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');

		$controller = $this->makeController($this->createMock(IRequest::class), $userSession, $rootFolder, $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		return [$controller, $vcsService];
	}

	public function testSetSnapshotLabelReturnsTheSavedLabelAndTagName(): void {
		[$controller, $vcsService] = $this->labelController();
		$vcsService->expects($this->once())->method('setSnapshotLabel')
			->with('/data/testuser/files', 7, 'v1 final', 'testuser')
			->willReturn(['success' => true, 'message' => 'Named this snapshot "v1 final".', 'label' => 'v1 final', 'tagName' => 'v1-final']);

		$response = $controller->setSnapshotLabel(7, 'v1 final');

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('v1 final', $response->getData()['label']);
		$this->assertSame('v1-final', $response->getData()['tagName']);
	}

	public function testSetSnapshotLabelPassesServiceErrorsOnAsBadRequest(): void {
		[$controller, $vcsService] = $this->labelController();
		$vcsService->method('setSnapshotLabel')
			->willReturn(['success' => false, 'message' => 'You already have a snapshot named "v1 final".']);

		$response = $controller->setSnapshotLabel(7, 'V1 Final');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('You already have a snapshot named "v1 final".', $response->getData()['message']);
	}

	public function testSetSnapshotLabelRejectsMissingParameters(): void {
		[$controller, $vcsService] = $this->labelController();
		$vcsService->expects($this->never())->method('setSnapshotLabel');

		$this->assertSame(400, $controller->setSnapshotLabel(0, 'v1')->getStatus());
		$this->assertSame(400, $controller->setSnapshotLabel(7, '   ')->getStatus());
	}

	public function testRemoveSnapshotLabelSucceedsAndRejectsMissingId(): void {
		[$controller, $vcsService] = $this->labelController();
		$vcsService->expects($this->once())->method('removeSnapshotLabel')
			->with('/data/testuser/files', 7, 'testuser')
			->willReturn(['success' => true, 'message' => 'Removed the label "v1 final".']);

		$this->assertSame(400, $controller->removeSnapshotLabel(0)->getStatus());

		$response = $controller->removeSnapshotLabel(7);
		$this->assertSame(200, $response->getStatus());
		$this->assertSame('success', $response->getData()['status']);
	}

	public function testRemoveSnapshotLabelPassesServiceErrorsOnAsBadRequest(): void {
		[$controller, $vcsService] = $this->labelController();
		$vcsService->method('removeSnapshotLabel')->willReturn(['success' => false, 'message' => 'This snapshot has no label.']);

		$response = $controller->removeSnapshotLabel(7);

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('This snapshot has no label.', $response->getData()['message']);
	}

	public function testLabelRoutesRequireALoggedInUser(): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('setSnapshotLabel');
		$vcsService->expects($this->never())->method('removeSnapshotLabel');

		$controller = $this->makeController($this->createMock(IRequest::class), $userSession, $this->createMock(IRootFolder::class), $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$this->assertSame(401, $controller->setSnapshotLabel(7, 'v1')->getStatus());
		$this->assertSame(401, $controller->removeSnapshotLabel(7)->getStatus());
	}

	// ---- Ignore patterns (#GC-Phase4-8) ----

	/**
	 * App config with the default size limit and the given admin ignore list.
	 *
	 * @param list<string> $adminPatterns
	 */
	private function appConfigWithIgnorePatterns(array $adminPatterns): IAppConfig {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(100);
		$appConfig->method('getValueString')->willReturn('block');
		$appConfig->method('getValueArray')->willReturn($adminPatterns);

		return $appConfig;
	}

	/**
	 * @param list<string> $userPatterns
	 */
	private function userConfigWithIgnorePatterns(array $userPatterns): IUserConfig {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValueArray')->willReturn($userPatterns);

		return $userConfig;
	}

	private function loggedInSession(): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('testuser');

		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		return $userSession;
	}

	private function localStorage(): IStorage {
		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getLocalFile')->willReturn('/data/testuser/files');

		return $storage;
	}

	private function fileNode(IStorage $storage, string $relativePath, int $id = 0): Node {
		$node = $this->createMock(Node::class);
		$node->method('getStorage')->willReturn($storage);
		$node->method('getPath')->willReturn('/testuser/files/' . $relativePath);
		$node->method('getId')->willReturn($id);

		return $node;
	}

	/**
	 * @param list<Node> $children
	 */
	private function folderNode(IStorage $storage, string $relativePath, array $children): Folder {
		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($storage);
		$folder->method('getPath')->willReturn('/testuser/files/' . $relativePath);
		$folder->method('getDirectoryListing')->willReturn($children);

		return $folder;
	}

	/**
	 * A user folder whose getRelativePath() strips the `/testuser/files` prefix the
	 * way core does, and whose get() resolves from the given map.
	 *
	 * @param array<string, Node> $nodes
	 */
	private function userFolderResolving(IStorage $storage, array $nodes, array $existing = []): Folder {
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getStorage')->willReturn($storage);
		$userFolder->method('getInternalPath')->willReturn('files');
		$userFolder->method('getRelativePath')->willReturnCallback(
			static fn (string $path): string => substr($path, strlen('/testuser/files')),
		);
		$userFolder->method('get')->willReturnCallback(static function (string $path) use ($nodes): Node {
			if (!isset($nodes[$path])) {
				throw new NotFoundException($path);
			}
			return $nodes[$path];
		});
		$userFolder->method('nodeExists')->willReturnCallback(
			static fn (string $path): bool => in_array($path, $existing, true),
		);

		return $userFolder;
	}

	private function rootFolderFor(Folder $userFolder): IRootFolder {
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('testuser')->willReturn($userFolder);

		return $rootFolder;
	}

	public function testGetDirectoriesLeavesIgnoredFilesOutOfUncommitted(): void {
		$storage = $this->localStorage();
		$folder = $this->folderNode($storage, 'folder', [
			$this->fileNode($storage, 'folder/a.txt'),
			$this->fileNode($storage, 'folder/new.txt'),
			$this->fileNode($storage, 'folder/~$report.docx'),
			$this->fileNode($storage, 'folder/.~lock.budget.ods#'),
			$this->fileNode($storage, 'folder/.DS_Store'),
		]);
		$userFolder = $this->userFolderResolving($storage, ['folder' => $folder], ['folder/a.txt']);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')->willReturn([
			['path' => 'folder', 'files' => ['folder/a.txt']],
		]);
		$vcsService->method('getFileStatuses')->willReturn(['folder/a.txt' => 'Unchanged']);

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->rootFolderFor($userFolder),
			$vcsService,
			$this->appConfigWithIgnorePatterns(IgnorePatterns::DEFAULT_PATTERNS),
			$this->defaultGitStaticBinaryService(),
		);

		$response = $controller->getDirectories();

		$this->assertEquals([
			[
				'path' => 'folder',
				'files' => [
					['path' => 'folder/a.txt', 'status' => 'Unchanged'],
					['path' => 'folder/new.txt', 'status' => 'Uncommitted'],
				],
			],
		], $response->getData()['directories']);
	}

	public function testGetDirectoriesSurfacesLockFilesWhenAdminSavedAnEmptyList(): void {
		$storage = $this->localStorage();
		$folder = $this->folderNode($storage, 'folder', [
			$this->fileNode($storage, 'folder/a.txt'),
			$this->fileNode($storage, 'folder/~$report.docx'),
		]);
		$userFolder = $this->userFolderResolving($storage, ['folder' => $folder], ['folder/a.txt']);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getCommittedDirectories')->willReturn([
			['path' => 'folder', 'files' => ['folder/a.txt']],
		]);
		$vcsService->method('getFileStatuses')->willReturn(['folder/a.txt' => 'Unchanged']);

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->rootFolderFor($userFolder),
			$vcsService,
			$this->appConfigWithIgnorePatterns([]),
			$this->defaultGitStaticBinaryService(),
		);

		$files = $controller->getDirectories()->getData()['directories'][0]['files'];

		$this->assertContains(['path' => 'folder/~$report.docx', 'status' => 'Uncommitted'], $files);
	}

	public function testCommitChangesFolderSkipsIgnoredFilesAndFoldersFromAdminAndUserLists(): void {
		$storage = $this->localStorage();
		$nodeModules = $this->folderNode($storage, 'folder/node_modules', [
			$this->fileNode($storage, 'folder/node_modules/x.js', 303),
		]);
		$folder = $this->folderNode($storage, 'folder', [
			$this->fileNode($storage, 'folder/a.txt', 301),
			$this->fileNode($storage, 'folder/scratch.tmp', 302),
			$nodeModules,
		]);
		$userFolder = $this->userFolderResolving($storage, ['folder' => $folder]);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getLatestStatusByFilePath')->willReturn([]);
		$vcsService->expects($this->once())
			->method('commitChanges')
			->with('/data/testuser/files', [['path' => 'folder/a.txt', 'fileId' => 301]], 'msg', 'testuser')
			->willReturn(['success' => true, 'message' => 'ok']);

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->rootFolderFor($userFolder),
			$vcsService,
			$this->appConfigWithIgnorePatterns(['*.tmp']),
			$this->defaultGitStaticBinaryService(),
			$this->userConfigWithIgnorePatterns(['node_modules/']),
		);

		$this->assertEquals('success', $controller->commitChanges(['folder'], 'msg')->getData()['status']);
	}

	public function testCommitChangesAlwaysCommitsAnExplicitlySelectedIgnoredFile(): void {
		$storage = $this->localStorage();
		$lockFile = $this->fileNode($storage, 'folder/~$report.docx', 401);
		$userFolder = $this->userFolderResolving($storage, ['folder/~$report.docx' => $lockFile]);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->expects($this->once())
			->method('commitChanges')
			->with('/data/testuser/files', [['path' => 'folder/~$report.docx', 'fileId' => 401]], 'msg', 'testuser')
			->willReturn(['success' => true, 'message' => 'ok']);

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->rootFolderFor($userFolder),
			$vcsService,
			$this->appConfigWithIgnorePatterns(IgnorePatterns::DEFAULT_PATTERNS),
			$this->defaultGitStaticBinaryService(),
		);

		$this->assertEquals('success', $controller->commitChanges(['folder/~$report.docx'], 'msg')->getData()['status']);
	}

	public function testCommitChangesFolderKeepsAlreadyTrackedMatchingFiles(): void {
		$storage = $this->localStorage();
		$cache = $this->folderNode($storage, 'folder/cache', [
			$this->fileNode($storage, 'folder/cache/old.bin', 503),
			$this->fileNode($storage, 'folder/cache/new.bin', 504),
		]);
		$untouchedIgnoredFolder = $this->folderNode($storage, 'folder/build', [
			$this->fileNode($storage, 'folder/build/out.o', 505),
		]);
		$folder = $this->folderNode($storage, 'folder', [
			$this->fileNode($storage, 'folder/tracked.tmp', 501),
			$this->fileNode($storage, 'folder/fresh.tmp', 502),
			$cache,
			$untouchedIgnoredFolder,
		]);
		$userFolder = $this->userFolderResolving($storage, ['folder' => $folder]);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getLatestStatusByFilePath')->willReturn([
			'folder/tracked.tmp' => 'committed',
			'folder/cache/old.bin' => 'committed',
		]);
		$vcsService->expects($this->once())
			->method('commitChanges')
			->with('/data/testuser/files', [
				['path' => 'folder/tracked.tmp', 'fileId' => 501],
				['path' => 'folder/cache/old.bin', 'fileId' => 503],
			], 'msg', 'testuser')
			->willReturn(['success' => true, 'message' => 'ok']);

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->rootFolderFor($userFolder),
			$vcsService,
			$this->appConfigWithIgnorePatterns(['*.tmp', 'cache/', 'build/']),
			$this->defaultGitStaticBinaryService(),
		);

		$this->assertEquals('success', $controller->commitChanges(['folder'], 'msg')->getData()['status']);
	}

	public function testCommitChangesFolderWithOnlyIgnoredFilesExplainsWhy(): void {
		$storage = $this->localStorage();
		$folder = $this->folderNode($storage, 'folder', [
			$this->fileNode($storage, 'folder/a.tmp', 601),
			$this->fileNode($storage, 'folder/.DS_Store', 602),
		]);
		$userFolder = $this->userFolderResolving($storage, ['folder' => $folder]);

		$vcsService = $this->createMock(VcsService::class);
		$vcsService->method('resolveRepositoryPath')->willReturn('/data/testuser/files');
		$vcsService->method('getLatestStatusByFilePath')->willReturn([]);
		$vcsService->expects($this->never())->method('commitChanges');

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->rootFolderFor($userFolder),
			$vcsService,
			$this->appConfigWithIgnorePatterns(IgnorePatterns::DEFAULT_PATTERNS),
			$this->defaultGitStaticBinaryService(),
		);

		$response = $controller->commitChanges(['folder'], 'msg');

		$this->assertEquals(400, $response->getStatus());
		$this->assertEquals('Every file in the selection matches an ignore pattern.', $response->getData()['message']);
	}

	public function testSaveAdminIgnorePatternsNormalizesAndPersists(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())
			->method('setValueArray')
			->with(Application::APP_ID, 'ignore_patterns', ['*.tmp', 'build/']);

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->createMock(IRootFolder::class),
			$this->createMock(VcsService::class),
			$appConfig,
			$this->defaultGitStaticBinaryService(),
		);

		$response = $controller->saveAdminIgnorePatterns([' *.tmp ', '', '# comment', 'build/', '*.tmp']);

		$this->assertEquals(200, $response->getStatus());
		$this->assertEquals(['*.tmp', 'build/'], $response->getData()['patterns']);
	}

	public function testSaveAdminIgnorePatternsAcceptsAnEmptyList(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())
			->method('setValueArray')
			->with(Application::APP_ID, 'ignore_patterns', []);

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->createMock(IRootFolder::class),
			$this->createMock(VcsService::class),
			$appConfig,
			$this->defaultGitStaticBinaryService(),
		);

		$this->assertEquals(200, $controller->saveAdminIgnorePatterns([])->getStatus());
	}

	public function testSaveAdminIgnorePatternsRejectsTooManyPatterns(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->never())->method('setValueArray');

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->createMock(IRootFolder::class),
			$this->createMock(VcsService::class),
			$appConfig,
			$this->defaultGitStaticBinaryService(),
		);

		$patterns = array_map(static fn (int $i): string => "*.e$i", range(1, 201));
		$response = $controller->saveAdminIgnorePatterns($patterns);

		$this->assertEquals(400, $response->getStatus());
		$this->assertStringContainsString('Too many', $response->getData()['message']);
	}

	public function testSavePersonalIgnorePatternsPersistsForTheCurrentUser(): void {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->once())
			->method('setValueArray')
			->with('testuser', Application::APP_ID, 'ignore_patterns', ['*.bak']);

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->createMock(IRootFolder::class),
			$this->createMock(VcsService::class),
			$this->defaultAppConfig(),
			$this->defaultGitStaticBinaryService(),
			$userConfig,
		);

		$response = $controller->savePersonalIgnorePatterns(['*.bak', '  ']);

		$this->assertEquals(200, $response->getStatus());
		$this->assertEquals(['*.bak'], $response->getData()['patterns']);
	}

	public function testSavePersonalIgnorePatternsRejectsAnOverlongPattern(): void {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->never())->method('setValueArray');

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$this->loggedInSession(),
			$this->createMock(IRootFolder::class),
			$this->createMock(VcsService::class),
			$this->defaultAppConfig(),
			$this->defaultGitStaticBinaryService(),
			$userConfig,
		);

		$response = $controller->savePersonalIgnorePatterns([str_repeat('x', 256)]);

		$this->assertEquals(400, $response->getStatus());
		$this->assertStringContainsString('too long', $response->getData()['message']);
	}

	public function testSavePersonalIgnorePatternsFailsWhenNoUserIsLoggedIn(): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);

		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->expects($this->never())->method('setValueArray');

		$controller = $this->makeController(
			$this->createMock(IRequest::class),
			$userSession,
			$this->createMock(IRootFolder::class),
			$this->createMock(VcsService::class),
			$this->defaultAppConfig(),
			$this->defaultGitStaticBinaryService(),
			$userConfig,
		);

		$this->assertEquals(401, $controller->savePersonalIgnorePatterns(['*.bak'])->getStatus());
	}

	// ---- Export route ----

	public function testExportDirectoryStreamsTheZipWithItsFilename(): void {
		$storage = $this->createMock(IStorage::class);
		$storage->method('isLocal')->willReturn(true);
		$storage->method('getId')->willReturn('home::testuser');
		[$controller, $vcsService] = $this->folderRollbackController($this->docsFolderNode($storage), null, null, $storage);

		$zipPath = sys_get_temp_dir() . '/gitcloud-test-export-' . uniqid() . '.zip';
		file_put_contents($zipPath, 'fake-zip-contents');
		$vcsService->expects($this->once())->method('exportDirectoryWithHistory')
			->with('/data/testuser/files', 'docs', 'testuser')
			->willReturn(['success' => true, 'message' => 'Export created.', 'path' => $zipPath, 'filename' => 'Résumé "v2".zip']);

		$response = $controller->exportDirectory('docs');

		$this->assertInstanceOf(StreamResponse::class, $response);
		$this->assertSame(200, $response->getStatus());
		$headers = $response->getHeaders();
		$this->assertSame('application/zip', $headers['Content-Type']);
		$this->assertSame(
			'attachment; filename="R_sum_v2_.zip"; filename*=UTF-8\'\'R%C3%A9sum%C3%A9%20%22v2%22.zip',
			$headers['Content-Disposition'],
		);

		unlink($zipPath);
	}

	public function testExportDirectoryAtRootAndForAFolderThatNoLongerExists(): void {
		[$controller, $vcsService] = $this->folderRollbackController(null, new \LogicException('root must not be resolved'));
		$vcsService->expects($this->once())->method('exportDirectoryWithHistory')
			->with('/data/testuser/files', '/', 'testuser')
			->willReturn(['success' => false, 'message' => 'No commit history has been created yet.']);
		$this->assertSame(400, $controller->exportDirectory('/')->getStatus());

		[$controller, $vcsService] = $this->folderRollbackController(null, new NotFoundException());
		$vcsService->expects($this->once())->method('exportDirectoryWithHistory')
			->with('/data/testuser/files', 'docs', 'testuser')
			->willReturn(['success' => false, 'message' => 'This folder has no GitCloud history.']);
		$response = $controller->exportDirectory('/docs/');
		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['status' => 'error', 'message' => 'This folder has no GitCloud history.'], $response->getData());
	}

	public function testExportDirectoryRejectsMissingPathsAndPathsItCannotExport(): void {
		[$controller, $vcsService] = $this->folderRollbackController(null, new NotPermittedException());
		$vcsService->expects($this->never())->method('exportDirectoryWithHistory');
		$this->assertSame(400, $controller->exportDirectory('')->getStatus());
		$this->assertSame('Folder not found: ../../etc', $controller->exportDirectory('../../etc')->getData()['message']);

		$fileStorage = $this->createMock(IStorage::class);
		$fileStorage->method('isLocal')->willReturn(true);
		$file = $this->createMock(Node::class);
		$file->method('getStorage')->willReturn($fileStorage);
		[$controller, $vcsService] = $this->folderRollbackController($file, null);
		$vcsService->expects($this->never())->method('exportDirectoryWithHistory');
		$this->assertSame('Not a folder: docs/a.txt', $controller->exportDirectory('docs/a.txt')->getData()['message']);

		$remote = $this->createMock(IStorage::class);
		$remote->method('isLocal')->willReturn(false);
		[$controller, $vcsService] = $this->folderRollbackController($this->docsFolderNode($remote), null);
		$vcsService->expects($this->never())->method('exportDirectoryWithHistory');
		$this->assertStringContainsString('not on local storage', $controller->exportDirectory('docs')->getData()['message']);

		$groupFolderStorage = $this->createMock(IStorage::class);
		$groupFolderStorage->method('isLocal')->willReturn(true);
		$groupFolderStorage->method('getId')->willReturn('local::/data/__groupfolders/1/');
		[$controller, $vcsService] = $this->folderRollbackController($this->docsFolderNode($groupFolderStorage), null);
		$vcsService->expects($this->never())->method('exportDirectoryWithHistory');
		$this->assertStringContainsString(
			'group folders, shared folders and external storages are not supported',
			$controller->exportDirectory('Team')->getData()['message'],
		);
	}

	public function testExportDirectoryRequiresALoggedInUser(): void {
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn(null);
		$vcsService = $this->createMock(VcsService::class);
		$vcsService->expects($this->never())->method('exportDirectoryWithHistory');

		$controller = $this->makeController($this->createMock(IRequest::class), $userSession, $this->createMock(IRootFolder::class), $vcsService, $this->defaultAppConfig(), $this->defaultGitStaticBinaryService());

		$this->assertSame(401, $controller->exportDirectory('docs')->getStatus());
	}
}
