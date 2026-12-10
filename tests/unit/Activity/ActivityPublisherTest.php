<?php

declare(strict_types=1);

namespace Activity;

use OCA\GitCloud\Activity\ActivityPublisher;
use OCA\GitCloud\Service\VcsService;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ActivityPublisherTest extends TestCase {
	private IManager&MockObject $manager;
	private IRootFolder&MockObject $rootFolder;
	private LoggerInterface&MockObject $logger;
	private ActivityPublisher $publisher;
	/** @var list<array<string, mixed>> What each published event was given. */
	private array $published = [];

	protected function setUp(): void {
		$this->manager = $this->createMock(IManager::class);
		$this->manager->method('generateEvent')->willReturnCallback(fn (): IEvent => $this->recordingEvent());
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->publisher = new ActivityPublisher($this->manager, $this->rootFolder, $this->logger);
	}

	/**
	 * An event whose setters record their arguments into a new entry of $this->published.
	 */
	private function recordingEvent(): IEvent {
		$index = count($this->published);
		$this->published[$index] = [];
		$event = $this->createMock(IEvent::class);
		foreach (['setApp', 'setType', 'setAffectedUser', 'setAuthor'] as $setter) {
			$event->method($setter)->willReturnCallback(function (string $value) use ($event, $index, $setter): IEvent {
				$this->published[$index][$setter] = $value;
				return $event;
			});
		}
		$event->method('setSubject')->willReturnCallback(function (string $subject, array $parameters) use ($event, $index): IEvent {
			$this->published[$index]['subject'] = $subject;
			$this->published[$index]['parameters'] = $parameters;
			return $event;
		});
		$event->method('setObject')->willReturnCallback(function (string $type, int $id, string $name) use ($event, $index): IEvent {
			$this->published[$index]['object'] = [$type, $id, $name];
			return $event;
		});

		return $event;
	}

	public function testACommitPublishesOneEventPerFileWithTheFileAsObject(): void {
		$this->manager->expects($this->exactly(2))->method('publish');

		$this->publisher->commit('alice', [['path' => 'Docs/a.txt', 'fileId' => 10], ['path' => 'b.txt', 'fileId' => 11]], 'Draft', str_repeat('a', 40));

		$this->assertCount(2, $this->published);
		$this->assertSame([
			'setApp' => 'gitcloud',
			'setType' => 'gitcloud',
			'setAffectedUser' => 'alice',
			'subject' => 'commit',
			'parameters' => [
				'file' => ['id' => 10, 'path' => 'Docs/a.txt'],
				'message' => 'Draft',
				'commit' => 'aaaaaaa',
			],
			'object' => ['files', 10, '/Docs/a.txt'],
		], $this->published[0]);
		$this->assertSame(['files', 11, '/b.txt'], $this->published[1]['object']);
		// The author is left for IManager::publish() to fill in from the session.
		$this->assertArrayNotHasKey('setAuthor', $this->published[0]);
	}

	public function testARenameKeepsTheOldPathAndADeleteHasNone(): void {
		$this->publisher->autoCommit('alice', VcsService::AUTO_COMMIT_RENAME, 10, 'new.txt', 'old.txt');
		$this->publisher->autoCommit('alice', VcsService::AUTO_COMMIT_DELETE, 10, 'new.txt');
		$this->publisher->autoCommit('alice', VcsService::AUTO_COMMIT_RESTORE, 10, 'new.txt');

		$this->assertSame('auto_rename', $this->published[0]['subject']);
		$this->assertSame(['id' => 10, 'path' => 'old.txt'], $this->published[0]['parameters']['oldfile']);
		$this->assertSame('auto_delete', $this->published[1]['subject']);
		$this->assertSame(['file' => ['id' => 10, 'path' => 'new.txt']], $this->published[1]['parameters']);
		$this->assertSame('auto_restore', $this->published[2]['subject']);
	}

	public function testAFileRollbackWithoutAFileIdHasNoObject(): void {
		$this->publisher->fileRollback('alice', null, 'a.txt', 12, 'v1');

		$this->assertSame(['file' => ['id' => null, 'path' => 'a.txt'], 'snapshot' => 12, 'label' => 'v1'], $this->published[0]['parameters']);
		$this->assertArrayNotHasKey('object', $this->published[0]);
	}

	public function testAFolderRollbackLooksUpTheFoldersId(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(5);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->with('Docs')->willReturn($folder);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$this->publisher->folderRollback('alice', '/Docs/', 3, 12, null);

		$this->assertSame('rollback_folder', $this->published[0]['subject']);
		$this->assertSame(['id' => 5, 'path' => 'Docs'], $this->published[0]['parameters']['folder']);
		$this->assertSame(3, $this->published[0]['parameters']['count']);
		$this->assertSame(['files', 5, '/Docs'], $this->published[0]['object']);
	}

	public function testAFolderRollbackOfAFolderThatIsGoneStillPublishes(): void {
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->willThrowException(new NotFoundException());
		$this->rootFolder->method('getUserFolder')->willReturn($userFolder);

		$this->publisher->folderRollback('alice', 'Docs', 3, 12, null);

		$this->assertSame(['id' => null, 'path' => 'Docs'], $this->published[0]['parameters']['folder']);
		$this->assertArrayNotHasKey('object', $this->published[0]);
	}

	public function testLabelSubjects(): void {
		$hash = str_repeat('b', 40);
		$this->publisher->labelSet('alice', 'v1', null, $hash);
		$this->publisher->labelSet('alice', 'v2', 'v1', $hash);
		$this->publisher->labelRemoved('alice', 'v2', $hash);
		$this->publisher->historyDeleted('alice');

		$this->assertSame(['label_set', 'label_renamed', 'label_removed', 'history_deleted'], array_column($this->published, 'subject'));
		$this->assertSame(['label' => 'v2', 'commit' => 'bbbbbbb', 'previous' => 'v1'], $this->published[1]['parameters']);
		$this->assertSame([], $this->published[3]['parameters']);
	}

	public function testAFailureToPublishIsLoggedAndNotThrown(): void {
		$this->manager->method('publish')->willThrowException(new \RuntimeException('no activity app'));
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('history_deleted'));

		$this->publisher->historyDeleted('alice');
	}
}
