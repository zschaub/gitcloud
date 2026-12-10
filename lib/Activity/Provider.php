<?php

declare(strict_types=1);

namespace OCA\GitCloud\Activity;

use OCA\GitCloud\AppInfo\Application;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IEventMerger;
use OCP\Activity\IProvider;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/**
 * Turns the raw subject parameters ActivityPublisher stores into the translated, rich
 * text the Activity app and the Files sidebar show.
 *
 * Commits, auto-committed deletions and restores are merged through IEventMerger: a
 * commit of several files is published as one event per file, and deleting a tracked
 * folder auto-commits each file in it separately, so without merging either would fill
 * the stream with one line per file. Core merges at most five events into one line.
 * Renames are not merged, because each one has its own old name.
 *
 * @psalm-suppress UnusedClass
 */
class Provider implements IProvider {
	/** Longest commit message shown in an entry, in characters, before it is cut short. */
	private const MAX_MESSAGE_LENGTH = 120;

	public function __construct(
		private IFactory $languageFactory,
		private IURLGenerator $urlGenerator,
		private IEventMerger $eventMerger,
	) {
	}

	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent {
		if ($event->getApp() !== Application::APP_ID || $event->getType() !== ActivityPublisher::TYPE) {
			throw new UnknownActivityException();
		}

		$l = $this->languageFactory->get(Application::APP_ID, $language);
		/** @var array<string, mixed> $parameters */
		$parameters = $event->getSubjectParameters();

		[$subject, $richParameters, $mergeParameter] = match ($event->getSubject()) {
			ActivityPublisher::SUBJECT_COMMIT => [
				$l->t('You committed {file} ({commit}): {message}'),
				[
					'file' => $this->fileParameter($parameters['file'] ?? null),
					'commit' => $this->highlight('commit', (string)($parameters['commit'] ?? '')),
					'message' => $this->highlight('message', $this->shorten((string)($parameters['message'] ?? ''))),
				],
				'file',
			],
			ActivityPublisher::SUBJECT_AUTO_DELETE => [
				$l->t('GitCloud recorded the deletion of {file}'),
				['file' => $this->fileParameter($parameters['file'] ?? null)],
				'file',
			],
			ActivityPublisher::SUBJECT_AUTO_RESTORE => [
				$l->t('GitCloud recorded the restore of {file}'),
				['file' => $this->fileParameter($parameters['file'] ?? null)],
				'file',
			],
			ActivityPublisher::SUBJECT_AUTO_RENAME => [
				$l->t('GitCloud recorded the rename of {oldfile} to {file}'),
				[
					'file' => $this->fileParameter($parameters['file'] ?? null),
					'oldfile' => $this->fileParameter($parameters['oldfile'] ?? null, false),
				],
				null,
			],
			ActivityPublisher::SUBJECT_ROLLBACK_FILE => [
				$l->t('You rolled back {file} to {snapshot}'),
				[
					'file' => $this->fileParameter($parameters['file'] ?? null),
					'snapshot' => $this->snapshotParameter($l, $parameters),
				],
				null,
			],
			ActivityPublisher::SUBJECT_ROLLBACK_FOLDER => [
				$l->n(
					'You rolled back {folder} to {snapshot}, restoring %n file',
					'You rolled back {folder} to {snapshot}, restoring %n files',
					(int)($parameters['count'] ?? 0),
				),
				[
					'folder' => $this->fileParameter($parameters['folder'] ?? null),
					'snapshot' => $this->snapshotParameter($l, $parameters),
				],
				null,
			],
			ActivityPublisher::SUBJECT_LABEL_SET => [
				$l->t('You named snapshot {commit} {label}'),
				[
					'commit' => $this->highlight('commit', (string)($parameters['commit'] ?? '')),
					'label' => $this->highlight('label', $this->quote($l, (string)($parameters['label'] ?? ''))),
				],
				null,
			],
			ActivityPublisher::SUBJECT_LABEL_RENAMED => [
				$l->t('You renamed snapshot {commit} from {previous} to {label}'),
				[
					'commit' => $this->highlight('commit', (string)($parameters['commit'] ?? '')),
					'previous' => $this->highlight('previous', $this->quote($l, (string)($parameters['previous'] ?? ''))),
					'label' => $this->highlight('label', $this->quote($l, (string)($parameters['label'] ?? ''))),
				],
				null,
			],
			ActivityPublisher::SUBJECT_LABEL_REMOVED => [
				$l->t('You removed the name {label} from snapshot {commit}'),
				[
					'commit' => $this->highlight('commit', (string)($parameters['commit'] ?? '')),
					'label' => $this->highlight('label', $this->quote($l, (string)($parameters['label'] ?? ''))),
				],
				null,
			],
			ActivityPublisher::SUBJECT_HISTORY_DELETED => [
				$l->t('You deleted all of your GitCloud history'),
				[],
				null,
			],
			default => throw new UnknownActivityException(),
		};

		$event->setRichSubject($subject, $richParameters);
		$event->setParsedSubject($this->plainText($subject, $richParameters));
		$event->setIcon($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')));

		if ($mergeParameter !== null) {
			return $this->eventMerger->mergeEvents($mergeParameter, $event, $previousEvent);
		}

		return $event;
	}

	/**
	 * A rich `file` parameter linking to the file in the Files app, or a plain
	 * `highlight` with its path when there is no file id (a snapshot recorded before
	 * GitCloud stored file ids).
	 *
	 * @param mixed $file An ['id' => int|null, 'path' => string] array from ActivityPublisher.
	 * @param bool $link False for a rename's old name, which no longer exists.
	 * @return array<string, string>
	 * @throws UnknownActivityException When $file is malformed.
	 */
	private function fileParameter(mixed $file, bool $link = true): array {
		if (!is_array($file) || !isset($file['path']) || !is_string($file['path'])) {
			throw new UnknownActivityException('Malformed file parameter');
		}

		$path = trim($file['path'], '/');
		$name = $path === '' ? '/' : basename($path);
		$id = isset($file['id']) && is_int($file['id']) ? $file['id'] : null;

		if ($id === null || !$link) {
			return ['type' => 'highlight', 'id' => $path === '' ? '/' : $path, 'name' => $path === '' ? '/' : $path];
		}

		return [
			'type' => 'file',
			'id' => (string)$id,
			'name' => $name,
			'path' => $path,
			'link' => $this->urlGenerator->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => $id]),
		];
	}

	/**
	 * The snapshot a rollback restored: its quoted name when it has one, else its number.
	 * @param array<string, mixed> $parameters
	 * @return array<string, string>
	 */
	private function snapshotParameter(IL10N $l, array $parameters): array {
		$label = $parameters['label'] ?? null;
		$name = is_string($label) && $label !== ''
			? $this->quote($l, $label)
			: $l->t('snapshot #%d', [(int)($parameters['snapshot'] ?? 0)]);

		return $this->highlight('snapshot', $name);
	}

	/**
	 * @return array<string, string>
	 */
	private function highlight(string $id, string $name): array {
		return ['type' => 'highlight', 'id' => $id, 'name' => $name];
	}

	private function quote(IL10N $l, string $text): string {
		return $l->t('“%s”', [$text]);
	}

	/**
	 * The first line of $message, cut at MAX_MESSAGE_LENGTH characters.
	 */
	private function shorten(string $message): string {
		$firstLine = trim(strtok($message, "\n") ?: '');
		if (mb_strlen($firstLine) <= self::MAX_MESSAGE_LENGTH) {
			return $firstLine;
		}

		return rtrim(mb_substr($firstLine, 0, self::MAX_MESSAGE_LENGTH - 1)) . '…';
	}

	/**
	 * The subject with every placeholder replaced by its parameter's plain-text name, for
	 * emails and clients that don't render rich text.
	 * @param array<string, array<string, string>> $parameters
	 */
	private function plainText(string $subject, array $parameters): string {
		$replacements = [];
		foreach ($parameters as $key => $parameter) {
			$replacements['{' . $key . '}'] = $parameter['type'] === 'file' ? $parameter['path'] : $parameter['name'];
		}

		return strtr($subject, $replacements);
	}
}
