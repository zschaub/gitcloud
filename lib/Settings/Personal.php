<?php

declare(strict_types=1);

namespace OCA\GitCloud\Settings;

use OCA\GitCloud\AppInfo\Application;
use OCA\GitCloud\Service\IgnorePatterns;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IUserSession;
use OCP\Settings\ISettings;
use OCP\Util;

/**
 * @psalm-suppress UnusedClass
 */
class Personal implements ISettings {
	public function __construct(
		private IInitialState $initialState,
		private IUserSession $userSession,
		private IUserConfig $userConfig,
		private IAppConfig $appConfig,
	) {
	}

	public function getForm(): TemplateResponse {
		$user = $this->userSession->getUser();
		$this->initialState->provideInitialState(
			'ignore-patterns',
			$user === null ? [] : IgnorePatterns::userPatterns($this->userConfig, $user->getUID()),
		);
		// Shown read-only, so the user can see what already applies to them.
		$this->initialState->provideInitialState(
			'admin-ignore-patterns',
			IgnorePatterns::adminPatterns($this->appConfig),
		);

		Util::addScript(Application::APP_ID, Application::APP_ID . '-settings-personal');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-settings-personal');

		return new TemplateResponse(Application::APP_ID, 'settings-personal', [], '');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 50;
	}
}
