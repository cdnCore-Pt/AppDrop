<?php

declare(strict_types=1);

namespace OCA\AppDrop\Tests\Unit\Service;

use OCA\AppDrop\Service\AppInstallService;

/** AppInstallService with the running PHP / Nextcloud versions pinned by the test. */
class PinnedVersionsInstallService extends AppInstallService {
	/** null = the PHP actually running the tests */
	public ?string $phpVersion = null;
	public string $nextcloudVersion = '32.0.2.1';

	protected function currentPhpVersion(): string {
		return $this->phpVersion ?? parent::currentPhpVersion();
	}

	protected function currentNextcloudVersion(): string {
		return $this->nextcloudVersion;
	}
}
