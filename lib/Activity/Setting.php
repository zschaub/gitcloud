<?php

declare(strict_types=1);

namespace OCA\GitCloud\Activity;

use OCP\Activity\ActivitySettings;
use OCP\IL10N;

/**
 * The row in Settings > Personal > Activity that turns GitCloud's entries on or off.
 * Shown in the stream by default; sent by email only if the user opts in.
 *
 * @psalm-suppress UnusedClass
 */
class Setting extends ActivitySettings {
	public function __construct(
		private IL10N $l,
	) {
	}

	public function getIdentifier() {
		return ActivityPublisher::TYPE;
	}

	public function getName() {
		return $this->l->t('<strong>GitCloud</strong> commits, rollbacks and snapshot names');
	}

	public function getGroupIdentifier() {
		return 'files';
	}

	public function getGroupName() {
		return $this->l->t('Files');
	}

	public function getPriority() {
		return 70;
	}

	public function canChangeMail() {
		return true;
	}

	public function isDefaultEnabledMail() {
		return false;
	}
}
