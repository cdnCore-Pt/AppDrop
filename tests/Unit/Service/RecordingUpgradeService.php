<?php

declare(strict_types=1);

namespace OCA\AppDrop\Tests\Unit\Service;

use OCA\AppDrop\Service\AppUpgradeService;

/** AppUpgradeService with the `occ app:enable` subprocess replaced by a recorder. */
class RecordingUpgradeService extends AppUpgradeService {
	/** @var list<string> */
	public array $occCalls = [];
	public bool $occSucceeds = true;
	/** @var \Closure(string): string */
	public \Closure $installedVersionReader;
	/** non-null: pretend to run on NC 30/31, where \OC_App::updateApp() returns this */
	public ?bool $legacyUpdateAppReturns = null;

	/** non-null: Nextcloud's dependency check refuses the code on disk with this */
	public ?\Throwable $dependencyFailure = null;

	protected function checkDependencies(string $appId): void {
		if ($this->dependencyFailure !== null) {
			throw $this->dependencyFailure;
		}
		// the real check: a no-op here, \OC_App does not exist outside Nextcloud
		parent::checkDependencies($appId);
	}

	protected function runUpgradeRoutine(string $appId): bool {
		return $this->legacyUpdateAppReturns ?? parent::runUpgradeRoutine($appId);
	}

	protected function queryInstalledVersion(string $appId): string {
		return ($this->installedVersionReader)($appId);
	}

	protected function runOccEnable(string $appId): bool {
		$this->occCalls[] = $appId;
		return $this->occSucceeds;
	}
}
