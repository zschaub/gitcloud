<?php

declare(strict_types=1);

namespace Activity;

use OCA\GitCloud\Activity\ActivityPublisher;
use OCA\GitCloud\Activity\Provider;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IEventMerger;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ProviderTest extends TestCase {
	private IEventMerger&MockObject $eventMerger;
	private Provider $provider;

	protected function setUp(): void {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$l->method('n')->willReturnCallback(static fn (string $singular, string $plural, int $count): string => str_replace('%n', (string)$count, $count === 1 ? $singular : $plural));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->with('gitcloud', 'en')->willReturn($l);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://cloud.example/f/' . $parameters['fileid']);
		$urlGenerator->method('imagePath')->willReturnCallback(static fn (string $app, string $image): string => "/apps/$app/img/$image");
		$urlGenerator->method('getAbsoluteURL')->willReturnCallback(static fn (string $url): string => 'https://cloud.example' . $url);

		$this->eventMerger = $this->createMock(IEventMerger::class);
		$this->provider = new Provider($factory, $urlGenerator, $this->eventMerger);
	}

	/**
	 * An event mock that returns the given app, type, subject and parameters, and records
	 * what the provider sets on it into $parsed.
	 * @param array<string, mixed> $parameters
	 * @param array<string, mixed> $parsed
	 */
	private function event(string $subject, array $parameters, array &$parsed, string $app = 'gitcloud'): IEvent {
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn($app);
		$event->method('getType')->willReturn(ActivityPublisher::TYPE);
		$event->method('getSubject')->willReturn($subject);
		$event->method('getSubjectParameters')->willReturn($parameters);
		$event->method('setRichSubject')->willReturnCallback(static function (string $subject, array $parameters) use (&$parsed, $event): IEvent {
			$parsed['rich'] = $subject;
			$parsed['parameters'] = $parameters;
			return $event;
		});
		$event->method('setParsedSubject')->willReturnCallback(static function (string $subject) use (&$parsed, $event): IEvent {
			$parsed['plain'] = $subject;
			return $event;
		});
		$event->method('setIcon')->willReturnCallback(static function (string $icon) use (&$parsed, $event): IEvent {
			$parsed['icon'] = $icon;
			return $event;
		});

		return $event;
	}

	public function testRejectsAnotherAppsEvent(): void {
		$parsed = [];
		$this->expectException(UnknownActivityException::class);
		$this->provider->parse('en', $this->event('commit', [], $parsed, 'files'));
	}

	public function testRejectsAnUnknownSubject(): void {
		$parsed = [];
		$this->expectException(UnknownActivityException::class);
		$this->provider->parse('en', $this->event('something_else', [], $parsed));
	}

	public function testRejectsAMalformedFileParameter(): void {
		$parsed = [];
		$this->expectException(UnknownActivityException::class);
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_AUTO_DELETE, ['file' => 'a.txt'], $parsed));
	}

	public function testCommitLinksTheFileAndIsMergedByFile(): void {
		$parsed = [];
		$previous = $this->createMock(IEvent::class);
		$event = $this->event(ActivityPublisher::SUBJECT_COMMIT, [
			'file' => ['id' => 42, 'path' => 'Docs/report.txt'],
			'message' => "Fix the totals\n\nLonger body that is not shown.",
			'commit' => 'abc1234',
		], $parsed);
		$this->eventMerger->expects($this->once())->method('mergeEvents')->with('file', $event, $previous)->willReturn($event);

		$this->assertSame($event, $this->provider->parse('en', $event, $previous));

		$this->assertSame('You committed {file} ({commit}): {message}', $parsed['rich']);
		$this->assertSame([
			'type' => 'file',
			'id' => '42',
			'name' => 'report.txt',
			'path' => 'Docs/report.txt',
			'link' => 'https://cloud.example/f/42',
		], $parsed['parameters']['file']);
		$this->assertSame('Fix the totals', $parsed['parameters']['message']['name']);
		$this->assertSame('You committed Docs/report.txt (abc1234): Fix the totals', $parsed['plain']);
		$this->assertSame('https://cloud.example/apps/gitcloud/img/app-dark.svg', $parsed['icon']);
	}

	public function testALongCommitMessageIsCutShort(): void {
		$parsed = [];
		$this->eventMerger->method('mergeEvents')->willReturnArgument(1);
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_COMMIT, [
			'file' => ['id' => 42, 'path' => 'a.txt'],
			'message' => str_repeat('x', 300),
			'commit' => 'abc1234',
		], $parsed));

		$this->assertSame(120, mb_strlen($parsed['parameters']['message']['name']));
		$this->assertStringEndsWith('…', $parsed['parameters']['message']['name']);
	}

	public function testAutoDeleteIsMergedButAutoRenameIsNot(): void {
		$parsed = [];
		$this->eventMerger->expects($this->once())->method('mergeEvents')->with('file')->willReturnArgument(1);
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_AUTO_DELETE, ['file' => ['id' => 7, 'path' => 'a.txt']], $parsed));
		$this->assertSame('GitCloud recorded the deletion of {file}', $parsed['rich']);

		$renamed = [];
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_AUTO_RENAME, [
			'file' => ['id' => 7, 'path' => 'Docs/b.txt'],
			'oldfile' => ['id' => 7, 'path' => 'a.txt'],
		], $renamed));
		$this->assertSame('GitCloud recorded the rename of {oldfile} to {file}', $renamed['rich']);
		// The old name no longer exists, so it is not a link.
		$this->assertSame(['type' => 'highlight', 'id' => 'a.txt', 'name' => 'a.txt'], $renamed['parameters']['oldfile']);
		$this->assertSame('file', $renamed['parameters']['file']['type']);
	}

	public function testAFileWithoutAnIdIsShownByPath(): void {
		$parsed = [];
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_ROLLBACK_FILE, [
			'file' => ['id' => null, 'path' => 'old/a.txt'],
			'snapshot' => 12,
			'label' => null,
		], $parsed));

		$this->assertSame(['type' => 'highlight', 'id' => 'old/a.txt', 'name' => 'old/a.txt'], $parsed['parameters']['file']);
		$this->assertSame('You rolled back old/a.txt to snapshot #12', $parsed['plain']);
	}

	public function testARollbackNamesTheSnapshotsLabel(): void {
		$parsed = [];
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_ROLLBACK_FILE, [
			'file' => ['id' => 42, 'path' => 'a.txt'],
			'snapshot' => 12,
			'label' => 'v1 final',
		], $parsed));

		$this->assertSame('You rolled back a.txt to “v1 final”', $parsed['plain']);
	}

	public function testAFolderRollbackCountsTheRestoredFiles(): void {
		$parsed = [];
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_ROLLBACK_FOLDER, [
			'folder' => ['id' => 5, 'path' => 'Docs'],
			'count' => 3,
			'snapshot' => 12,
			'label' => null,
		], $parsed));
		$this->assertSame('You rolled back Docs to snapshot #12, restoring 3 files', $parsed['plain']);

		$root = [];
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_ROLLBACK_FOLDER, [
			'folder' => ['id' => 1, 'path' => ''],
			'count' => 1,
			'snapshot' => 12,
			'label' => null,
		], $root));
		$this->assertSame('/', $root['parameters']['folder']['name']);
		$this->assertSame('You rolled back {folder} to {snapshot}, restoring 1 file', $root['rich']);
	}

	public function testLabelAndHistorySubjects(): void {
		$set = [];
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_LABEL_SET, ['label' => 'v1', 'commit' => 'abc1234'], $set));
		$this->assertSame('You named snapshot abc1234 “v1”', $set['plain']);

		$renamed = [];
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_LABEL_RENAMED, ['label' => 'v2', 'previous' => 'v1', 'commit' => 'abc1234'], $renamed));
		$this->assertSame('You renamed snapshot abc1234 from “v1” to “v2”', $renamed['plain']);

		$removed = [];
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_LABEL_REMOVED, ['label' => 'v2', 'commit' => 'abc1234'], $removed));
		$this->assertSame('You removed the name “v2” from snapshot abc1234', $removed['plain']);

		$history = [];
		$this->provider->parse('en', $this->event(ActivityPublisher::SUBJECT_HISTORY_DELETED, [], $history));
		$this->assertSame('You deleted all of your GitCloud history', $history['plain']);
		$this->assertSame([], $history['parameters']);
	}
}
