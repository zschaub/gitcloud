<?php

declare(strict_types=1);

namespace OCA\GitCloud\Activity;

use OCA\GitCloud\AppInfo\Application;
use OCP\Activity\IFilter;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * A "GitCloud" entry in the Activity app's sidebar that shows only GitCloud's entries.
 *
 * @psalm-suppress UnusedClass
 */
class Filter implements IFilter {
	public function __construct(
		private IL10N $l,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getIdentifier() {
		return Application::APP_ID;
	}

	public function getName() {
		return $this->l->t('GitCloud');
	}

	public function getPriority() {
		return 70;
	}

	public function getIcon() {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg'));
	}

	/**
	 * @param string[] $types
	 * @return string[]
	 */
	public function filterTypes(array $types) {
		return array_values(array_intersect([ActivityPublisher::TYPE], $types));
	}

	/**
	 * @return string[]
	 */
	public function allowedApps() {
		return [Application::APP_ID];
	}
}
