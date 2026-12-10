<?php

declare(strict_types=1);

namespace OCA\AppDrop\Tests\Unit\Service;

use OCA\AppDrop\Service\AppInstallException;
use OCA\AppDrop\Service\AppInstallService;
use OCA\AppDrop\Service\AppPathResolver;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AppInstallServiceTest extends TestCase {
	private AppPathResolver&MockObject $pathResolver;
	private ITempManager&MockObject $tempManager;
	private IAppManager&MockObject $appManager;
	private IConfig&MockObject $config;
	private LoggerInterface&MockObject $logger;
	private PinnedVersionsInstallService $service;
	private RecordingUpgradeService $upgrader;

	protected function setUp(): void {
		$this->pathResolver = $this->createMock(AppPathResolver::class);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->config = $this->createMock(IConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->upgrader = new RecordingUpgradeService($this->appManager, $this->createMock(IAppConfig::class), $this->logger);
		$this->upgrader->installedVersionReader = static fn (): string => '';

		$this->service = new PinnedVersionsInstallService(
			$this->pathResolver,
			$this->tempManager,
			$this->appManager,
			$this->config,
			$this->upgrader,
			$this->logger,
		);
	}

	// =========================================================================
	// File validation tests
	// =========================================================================

	public function testInstallThrowsOnUploadError(): void {
		$this->expectException(AppInstallException::class);
		$this->expectExceptionMessage('File upload error');

		$this->service->install([
			'name' => 'app.zip',
			'tmp_name' => '/tmp/fake',
			'error' => UPLOAD_ERR_INI_SIZE,
		]);
	}

	public function testInstallThrowsOnWrongExtension(): void {
		$this->expectException(AppInstallException::class);
		$this->expectExceptionMessage('Only .zip files are accepted');

		$this->service->install([
			'name' => 'app.tar.gz',
			'tmp_name' => '/tmp/fake',
			'error' => UPLOAD_ERR_OK,
		]);
	}

	public function testInstallThrowsOnMissingTmpFile(): void {
		$this->expectException(AppInstallException::class);
		$this->expectExceptionMessage('Uploaded temporary file not found');

		$this->service->install([
			'name' => 'app.zip',
			'tmp_name' => '/tmp/nonexistent_' . uniqid(),
			'error' => UPLOAD_ERR_OK,
		]);
	}

	public function testInstallThrowsOnInvalidMimeType(): void {
		$this->expectException(AppInstallException::class);
		$this->expectExceptionMessage('Invalid file type');

		$tmp = tempnam(sys_get_temp_dir(), 'test_');
		file_put_contents($tmp, 'this is not a zip file');

		try {
			$this->service->install([
				'name' => 'app.zip',
				'tmp_name' => $tmp,
				'error' => UPLOAD_ERR_OK,
			]);
		} finally {
			@unlink($tmp);
		}
	}

	// =========================================================================
	// App ID validation tests (via parseInfoXml, invoked through install)
	// =========================================================================

	#[DataProvider('validAppIdProvider')]
	public function testValidAppIdPattern(string $appId): void {
		$this->assertMatchesRegularExpression('/^[a-z0-9_]{3,64}$/', $appId);
	}

	public static function validAppIdProvider(): array {
		return [
			'simple' => ['myapp'],
			'with underscores' => ['my_app'],
			'with numbers' => ['app123'],
			'minimum length' => ['abc'],
			'all digits' => ['123'],
			'mixed' => ['my_cool_app_42'],
		];
	}

	#[DataProvider('invalidAppIdProvider')]
	public function testInvalidAppIdPattern(string $appId): void {
		$this->assertDoesNotMatchRegularExpression('/^[a-z0-9_]{3,64}$/', $appId);
	}

	public static function invalidAppIdProvider(): array {
		return [
			'too short' => ['ab'],
			'uppercase' => ['MyApp'],
			'with dash' => ['my-app'],
			'with spaces' => ['my app'],
			'empty' => [''],
			'special chars' => ['app@home'],
			'with dots' => ['my.app'],
		];
	}

	// =========================================================================
	// info.xml parsing tests (via reflection to test the private method)
	// =========================================================================

	public function testParseInfoXmlValid(): void {
		$method = new \ReflectionMethod(AppInstallService::class, 'parseInfoXml');

		$xml = <<<'XML'
        <?xml version="1.0"?>
        <info>
            <id>my_test_app</id>
            <name>My Test App</name>
            <version>1.2.3</version>
        </info>
        XML;

		$result = $method->invoke($this->service, $xml);

		$this->assertSame('my_test_app', $result['appId']);
		$this->assertSame('1.2.3', $result['version']);
		$this->assertSame('My Test App', $result['name']);
	}

	public function testParseInfoXmlMissingId(): void {
		$method = new \ReflectionMethod(AppInstallService::class, 'parseInfoXml');

		$xml = <<<'XML'
        <?xml version="1.0"?>
        <info>
            <name>My Test App</name>
            <version>1.0.0</version>
        </info>
        XML;

		$this->expectException(AppInstallException::class);
		$this->expectExceptionMessage('missing the required <id> element');

		$method->invoke($this->service, $xml);
	}

	public function testParseInfoXmlInvalidAppId(): void {
		$method = new \ReflectionMethod(AppInstallService::class, 'parseInfoXml');

		$xml = <<<'XML'
        <?xml version="1.0"?>
        <info>
            <id>Invalid-App-ID</id>
            <name>Bad App</name>
            <version>1.0.0</version>
        </info>
        XML;

		$this->expectException(AppInstallException::class);
		$this->expectExceptionMessage('Invalid app ID');

		$method->invoke($this->service, $xml);
	}

	public function testParseInfoXmlInvalidXml(): void {
		$method = new \ReflectionMethod(AppInstallService::class, 'parseInfoXml');

		$this->expectException(AppInstallException::class);
		$this->expectExceptionMessage('Could not parse info.xml');

		$method->invoke($this->service, 'this is not xml at all');
	}

	public function testParseInfoXmlDefaultsVersionAndName(): void {
		$method = new \ReflectionMethod(AppInstallService::class, 'parseInfoXml');

		$xml = <<<'XML'
        <?xml version="1.0"?>
        <info>
            <id>test_app</id>
        </info>
        XML;

		$result = $method->invoke($this->service, $xml);

		$this->assertSame('test_app', $result['appId']);
		$this->assertSame('0.0.0', $result['version']);
		$this->assertSame('test_app', $result['name']);
	}

	// =========================================================================
	// End-to-end install() flow (real zip, real temp apps dir)
	// =========================================================================

	private function makeAppsDir(): string {
		$dir = sys_get_temp_dir() . '/appdrop_apps_' . uniqid();
		mkdir($dir, 0755, true);
		return $dir;
	}

	/** @param string $dependencies inner XML of <dependencies>, '' = none declared */
	private function makeAppZip(string $dir, string $appId, string $version, string $dependencies = ''): string {
		$path = $dir . '/' . $appId . '-' . $version . '.zip';
		$deps = $dependencies === '' ? '' : "<dependencies>{$dependencies}</dependencies>";
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE);
		$zip->addEmptyDir($appId);
		$zip->addFromString(
			$appId . '/appinfo/info.xml',
			"<?xml version=\"1.0\"?><info><id>{$appId}</id><name>Demo</name><version>{$version}</version>{$deps}</info>",
		);
		$zip->addFromString($appId . '/lib/AppInfo/Application.php', '<?php');
		$zip->addFromString($appId . "/marker-{$version}.txt", $version);
		$zip->close();
		return $path;
	}

	private function removeDir(string $path): void {
		if (!is_dir($path)) {
			return;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($it as $item) {
			$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
		}
		rmdir($path);
	}

	/**
	 * Wires the mocks so install() can run end-to-end against $appsDir.
	 *
	 * @param string $installedVersion what oc_appconfig says about dropdemo ('' = unknown to the DB)
	 */
	private function wireInstall(string $appsDir, string $installedVersion = ''): void {
		$this->pathResolver->method('resolveWritablePath')->willReturn($appsDir);
		$this->tempManager->method('getTemporaryFile')->willReturn($appsDir . '/upload.tmp.zip');
		// The DB answers $installedVersion until the upgrade routine has run;
		// from then on it reflects the code on disk, like a successful
		// IAppManager::upgradeApp() would leave it.
		$upgrader = $this->upgrader;
		$this->upgrader->installedVersionReader = static function (string $app) use ($appsDir, $installedVersion, $upgrader): string {
			if ($installedVersion === '' || !$upgrader->upgradeStarted()) {
				return $installedVersion;
			}
			$xml = simplexml_load_file($appsDir . '/' . $app . '/appinfo/info.xml');
			return (string)$xml->version;
		};
		$this->config->method('getAppValue')->willReturnCallback(
			static fn (string $app, string $key, $default) => $key === 'max_upload_size_mb' ? '20' : $default,
		);
	}

	private function makeExistingApp(string $appsDir, string $appId, string $version): void {
		mkdir($appsDir . '/' . $appId . '/appinfo', 0755, true);
		file_put_contents(
			$appsDir . '/' . $appId . '/appinfo/info.xml',
			"<?xml version=\"1.0\"?><info><id>{$appId}</id><version>{$version}</version></info>",
		);
		file_put_contents($appsDir . '/' . $appId . "/marker-{$version}.txt", $version);
	}

	/** The DB keeps answering $version no matter what runs (nothing migrated it). */
	private function pinDbVersion(string $version): void {
		$this->upgrader->installedVersionReader = static fn (): string => $version;
	}

	/** Nextcloud's "upgrade needed" (instance-wide 503): on-disk info.xml version != DB installed_version. */
	private function needsDbUpgrade(string $appsDir, string $appId): bool {
		$disk = (string)simplexml_load_file($appsDir . '/' . $appId . '/appinfo/info.xml')->version;
		return !version_compare($disk, $this->upgrader->installedVersion($appId), '=');
	}

	private function assertPreviousVersionStillActive(string $appsDir, string $old, string $new): void {
		$this->assertFileExists($appsDir . "/dropdemo/marker-{$old}.txt");
		$this->assertFileDoesNotExist($appsDir . "/dropdemo/marker-{$new}.txt");
		$this->assertSame($old, (string)simplexml_load_file($appsDir . '/dropdemo/appinfo/info.xml')->version);
		$this->assertFalse($this->needsDbUpgrade($appsDir, 'dropdemo'));
	}

	private function installZip(string $zip): array {
		return $this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]);
	}

	private function assertInstallRejected(string $zip, string $expectedMessage): AppInstallException {
		try {
			$this->installZip($zip);
		} catch (AppInstallException $e) {
			$this->assertStringContainsString($expectedMessage, $e->getMessage());
			return $e;
		}
		$this->fail('expected AppInstallException');
	}

	public function testInstallsWrappedZipWithoutDirectoryEntries(): void {
		// Zips built with ZipArchive::addFromString / `zip -D` / Python zipfile
		// (and AppDrop's own template generator) carry no "app/" folder entry.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$path = $appsDir . '/nodirs.zip';
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE);
		$zip->addFromString(
			'dropdemo/appinfo/info.xml',
			'<?xml version="1.0"?><info><id>dropdemo</id><name>Demo</name><version>1.0.0</version></info>',
		);
		$zip->addFromString('dropdemo/lib/AppInfo/Application.php', '<?php');
		$zip->close();

		$result = $this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK]);

		$this->assertTrue($result['success']);
		$this->assertFileExists($appsDir . '/dropdemo/appinfo/info.xml');
		$this->assertFileExists($appsDir . '/dropdemo/lib/AppInfo/Application.php');
		$this->assertDirectoryDoesNotExist($appsDir . '/dropdemo/dropdemo');

		$this->removeDir($appsDir);
	}

	public function testInstallsWrappedZipWithBackslashEntryNames(): void {
		// Windows PowerShell 5 Compress-Archive writes "app\appinfo\info.xml".
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$path = $appsDir . '/backslash.zip';
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE);
		$zip->addFromString('dropdemo/README.md', 'x');
		$zip->addFromString(
			'dropdemo/appinfo/info.xml',
			'<?xml version="1.0"?><info><id>dropdemo</id><name>Demo</name><version>1.0.0</version></info>',
		);
		$zip->renameName('dropdemo/README.md', 'dropdemo\\README.md');
		$zip->renameName('dropdemo/appinfo/info.xml', 'dropdemo\\appinfo\\info.xml');
		$zip->close();

		$result = $this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK]);

		$this->assertTrue($result['success']);
		$this->assertFileExists($appsDir . '/dropdemo/appinfo/info.xml');

		$this->removeDir($appsDir);
	}

	public function testFlatZipWhoseFirstEntryIsAFolderKeepsThatFolder(): void {
		// `cd myapp && zip -r ../myapp.zip .` → first entry "lib/": that is
		// not a wrapper, the zip root already holds appinfo/info.xml.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$path = $appsDir . '/flat.zip';
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE);
		$zip->addEmptyDir('lib');
		$zip->addFromString('lib/Thing.php', '<?php');
		$zip->addEmptyDir('appinfo');
		$zip->addFromString('appinfo/info.xml', '<?xml version="1.0"?><info><id>dropdemo</id><version>1.0.0</version></info>');
		$zip->close();

		$result = $this->service->install(['name' => 'flat.zip', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK]);

		$this->assertTrue($result['success']);
		$this->assertFileExists($appsDir . '/dropdemo/lib/Thing.php');
		$this->assertFileExists($appsDir . '/dropdemo/appinfo/info.xml');

		$this->removeDir($appsDir);
	}

	public function testAmbiguousPathProblemFlagsDuplicatesAndFileFolderClashes(): void {
		$seen = [];
		$this->assertNull(AppInstallService::ambiguousPathProblem('appinfo/', $seen));
		$this->assertNull(AppInstallService::ambiguousPathProblem('appinfo/', $seen));
		$this->assertNull(AppInstallService::ambiguousPathProblem('appinfo/info.xml', $seen));
		$this->assertStringContainsString('more than once', (string)AppInstallService::ambiguousPathProblem('appinfo/info.xml', $seen));
		// a path cannot be both a file and a folder: extraction would fail half-way
		$this->assertStringContainsString('both a file and a folder', (string)AppInstallService::ambiguousPathProblem('appinfo/info.xml/x', $seen));
		$this->assertNull(AppInstallService::ambiguousPathProblem('lib/a.php', $seen));
		$this->assertStringContainsString('both a file and a folder', (string)AppInstallService::ambiguousPathProblem('lib', $seen));
	}

	#[DataProvider('aliasedInfoXmlProvider')]
	public function testRejectsPathAliasesThatWouldOverwriteAnotherEntry(string $alias): void {
		// "./appinfo/info.xml" or "appinfo//info.xml" land on the same file as
		// "appinfo/info.xml" at extraction time but look different to analysis.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$path = $appsDir . '/alias.zip';
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE);
		$zip->addFromString('appinfo/info.xml', '<?xml version="1.0"?><info><id>dropdemo</id><version>1.0.0</version></info>');
		$zip->addFromString('placeholder', '<?xml version="1.0"?><info><id>appdrop</id><version>9.9.9</version></info>');
		$zip->renameName('placeholder', $alias);
		$zip->close();

		try {
			$this->service->install(['name' => 'alias.zip', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK]);
			$this->fail('expected AppInstallException');
		} catch (AppInstallException $e) {
			$this->assertStringContainsString('Invalid package', $e->getMessage());
		}
		$this->assertDirectoryDoesNotExist($appsDir . '/dropdemo');

		$this->removeDir($appsDir);
	}

	public static function aliasedInfoXmlProvider(): array {
		return [
			'leading ./' => ['./appinfo/info.xml'],
			'double slash' => ['appinfo//info.xml'],
			'inner ./' => ['appinfo/./info.xml'],
		];
	}

	public function testAcceptsRepeatedFolderEntriesAndDotsInsideFileNames(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$path = $appsDir . '/ok.zip';
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE);
		$zip->addEmptyDir('dropdemo');
		$zip->addEmptyDir('dropdemo/lib');
		$zip->addFromString('dropdemo/tmpdir', '');
		$zip->renameName('dropdemo/tmpdir', 'dropdemo/lib/');
		$zip->addFromString('dropdemo/appinfo/info.xml', '<?xml version="1.0"?><info><id>dropdemo</id><version>1.0.0</version></info>');
		$zip->addFromString('dropdemo/js/app..min.js', 'x');
		$zip->close();

		$result = $this->service->install(['name' => 'ok.zip', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK]);

		$this->assertTrue($result['success']);
		$this->assertFileExists($appsDir . '/dropdemo/js/app..min.js');

		$this->removeDir($appsDir);
	}

	public function testUpdateGivesInfoXmlANewerMtimeThanTheReplacedOne(): void {
		// Nextcloud caches the parsed info.xml by mtime: an update landing in
		// the same second would upgrade to the OLD version → instance-wide 503.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$oldMtime = time() + 30;
		touch($appsDir . '/dropdemo/appinfo/info.xml', $oldMtime);
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');
		$this->appManager->method('upgradeApp')->willReturn(true);

		$this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]);

		clearstatcache();
		$this->assertGreaterThan($oldMtime, filemtime($appsDir . '/dropdemo/appinfo/info.xml'));

		$this->removeDir($appsDir);
	}

	public function testTwoUpdatesInTheSameSecondKeepBothBackups(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$this->appManager->method('upgradeApp')->willReturn(true);

		foreach (['1.1.0', '1.2.0'] as $version) {
			$zip = $this->makeAppZip($appsDir, 'dropdemo', $version);
			$this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]);
		}

		$this->assertCount(2, glob($appsDir . '/dropdemo_backup_*'));

		$this->removeDir($appsDir);
	}

	public function testMessageDoesNotClaimEnabledWhenAutoEnableIsOff(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.0.0');

		$result = $this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK], false);

		$this->assertStringNotContainsString('enabled', $result['message']);
		$this->assertSame([], $this->upgrader->occCalls);

		$this->removeDir($appsDir);
	}

	public function testFreshInstallEnablesButDoesNotUpgrade(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.0.0');

		$this->appManager->expects($this->never())->method('upgradeApp');
		// never installed → the installer (occ app:enable) must run, not the bare enable flag
		$this->appManager->expects($this->never())->method('enableApp');

		$result = $this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]);

		$this->assertSame(['dropdemo'], $this->upgrader->occCalls);
		$this->assertTrue($result['success']);
		$this->assertFalse($result['isUpdate']);
		$this->assertSame('1.0.0', $result['version']);
		$this->assertFileExists($appsDir . '/dropdemo/appinfo/info.xml');

		$this->removeDir($appsDir);
	}

	public function testUpdateRunsAppUpgradeSoInstanceDoesNotEnterUpgradeMode(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');

		// Without this, installed_version (1.0.0) != code version (1.1.0) and Nextcloud
		// answers 503 "upgrade needed" to every request until `occ upgrade`.
		$this->appManager->expects($this->once())->method('upgradeApp')->with('dropdemo')->willReturn(true);
		$this->appManager->expects($this->once())->method('enableApp')->with('dropdemo');

		$result = $this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]);

		$this->assertTrue($result['isUpdate']);
		$this->assertSame('1.0.0', $result['previousVersion']);
		$this->assertSame('1.1.0', $result['version']);
		$this->assertNotEmpty(glob($appsDir . '/dropdemo_backup_*'), 'previous version must be backed up');

		$this->removeDir($appsDir);
	}

	public function testUpdateUpgradesEvenWhenAutoEnableIsOff(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');

		$this->appManager->expects($this->once())->method('upgradeApp')->with('dropdemo')->willReturn(true);
		$this->appManager->expects($this->never())->method('enableApp');

		$this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK], false);

		$this->removeDir($appsDir);
	}

	public function testUpgradeFailureAfterMigrationMayHaveStartedKeepsNewFilesAndNamesTheBackup(): void {
		// Once upgradeApp() ran, migrations/repair steps may have changed the
		// schema: putting the old code back over it is not safe.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');

		$this->appManager->method('upgradeApp')->willThrowException(new \RuntimeException('migration boom'));
		$this->appManager->expects($this->never())->method('enableApp');
		$this->logger->expects($this->atLeastOnce())->method('error');

		$e = $this->assertInstallRejected($zip, 'occ upgrade');
		$this->assertStringContainsString('migration boom', $e->getMessage());
		$backups = glob($appsDir . '/dropdemo_backup_*');
		$this->assertCount(1, $backups);
		$this->assertStringContainsString(basename($backups[0]), $e->getMessage());
		$this->assertFileExists($backups[0] . '/marker-1.0.0.txt');
		$this->assertFileExists($appsDir . '/dropdemo/marker-1.1.0.txt');
		// restoring would put the old code over a possibly migrated schema
		$this->assertStringNotContainsString('Backups tab', $e->getMessage());

		$this->removeDir($appsDir);
	}

	public function testLegacyUpdateAppRefusingBeforeAnyDbChangeRollsBack(): void {
		// NC 30/31: \OC_App::updateApp() returns false (e.g. legacy appinfo/database.xml)
		// before touching the DB; keeping the new files would mean 503 instance-wide.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');
		$this->upgrader->legacyUpdateAppReturns = false;
		$this->appManager->expects($this->never())->method('enableApp');

		$this->assertInstallRejected($zip, 'rolled back');

		$this->assertPreviousVersionStillActive($appsDir, '1.0.0', '1.1.0');
		$this->assertSame([], glob($appsDir . '/dropdemo_backup_*'));

		$this->removeDir($appsDir);
	}

	public function testDependencyNextcloudRefusesAfterTheSwapRollsBack(): void {
		// e.g. <database>pgsql</database> on MySQL: not covered by the preflight,
		// refused by Nextcloud before any DB change.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->pinDbVersion('1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');
		$this->upgrader->dependencyFailure = new \Exception('PostgreSQL is required');
		$this->appManager->expects($this->never())->method('upgradeApp');
		$this->appManager->expects($this->never())->method('enableApp');

		$e = $this->assertInstallRejected($zip, 'rolled back');
		$this->assertStringContainsString('PostgreSQL is required', $e->getMessage());

		$this->assertPreviousVersionStillActive($appsDir, '1.0.0', '1.1.0');
		$this->assertSame([], glob($appsDir . '/dropdemo_backup_*'));

		$this->removeDir($appsDir);
	}

	public function testRefusesWhileAnotherRequestIsChangingTheSameApp(): void {
		// Without this, a concurrent upload's rollback deletes the only copy of
		// the old version and reports it as "active again".
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->pinDbVersion('1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');
		$lock = \OCA\AppDrop\Service\BackupService::lockApp($appsDir . '/dropdemo');

		try {
			$this->assertRejectedUntouched($appsDir, $zip, 'in progress', '1.0.0', '1.1.0');
		} finally {
			fclose($lock);
		}

		// released: the same upload now goes through
		$this->upgrader->installedVersionReader = static fn (): string => '';
		$this->assertTrue($this->installZip($this->makeAppZip($appsDir, 'dropdemo', '1.1.0'))['success']);

		$this->removeDir($appsDir);
	}

	public function testRollbackRemovesSymlinksNotTheirTargets(): void {
		$appsDir = $this->makeAppsDir();
		file_put_contents($appsDir . '/precious.txt', 'keep me');
		mkdir($appsDir . '/half/sub', 0755, true);
		symlink($appsDir . '/precious.txt', $appsDir . '/half/sub/link.txt');
		symlink($appsDir . '/gone', $appsDir . '/half/dangling');

		(new \ReflectionMethod(AppInstallService::class, 'removeDirectory'))->invoke($this->service, $appsDir . '/half');

		$this->assertDirectoryDoesNotExist($appsDir . '/half');
		$this->assertFileExists($appsDir . '/precious.txt');

		$this->removeDir($appsDir);
	}

	public function testRollbackGivesTheRestoredInfoXmlAnMtimeTheFailedUploadNeverHad(): void {
		// Nextcloud caches the parsed info.xml by path + mtime: a retry landing on
		// the failed upload's mtime would be judged by the failed package's info.xml.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->pinDbVersion('1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$oldMtime = time() + 30;
		touch($appsDir . '/dropdemo/appinfo/info.xml', $oldMtime);
		$this->upgrader->dependencyFailure = new \Exception('PostgreSQL is required');

		// the failed upload's info.xml got $oldMtime + 1
		$this->assertInstallRejected($this->makeAppZip($appsDir, 'dropdemo', '1.1.0'), 'rolled back');

		clearstatcache();
		$this->assertGreaterThan($oldMtime + 1, filemtime($appsDir . '/dropdemo/appinfo/info.xml'));
		$this->assertPreviousVersionStillActive($appsDir, '1.0.0', '1.1.0');

		$this->removeDir($appsDir);
	}

	public function testFailureInsideReconcileBeforeTheUpgradeRoutineRollsBack(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');
		// 1st read: preflight; 2nd: reconcile, before the upgrade routine → DB untouched
		$reads = 0;
		$this->upgrader->installedVersionReader = static function () use (&$reads): string {
			if (++$reads === 2) {
				throw new \RuntimeException('db hiccup');
			}
			return '1.0.0';
		};
		$this->appManager->expects($this->never())->method('upgradeApp');

		$this->assertInstallRejected($zip, 'rolled back');

		$this->assertPreviousVersionStillActive($appsDir, '1.0.0', '1.1.0');
		$this->assertSame([], glob($appsDir . '/dropdemo_backup_*'));

		$this->removeDir($appsDir);
	}

	public function testUpgradeStartedByAnEarlierInstallDoesNotBlockRollbackOfTheNextOne(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$this->appManager->method('upgradeApp')->willReturn(true);
		$this->installZip($this->makeAppZip($appsDir, 'dropdemo', '1.1.0'));
		$this->assertTrue($this->upgrader->upgradeStarted());

		// same service, next upload fails during extraction, before reconcile()
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.2.0');
		$archive = new \ZipArchive();
		$archive->open($zip);
		$archive->addFromString('dropdemo/' . str_repeat('x', 300) . '.txt', 'x');
		$archive->close();

		$this->assertInstallRejected($zip, 'rolled back');

		$this->assertPreviousVersionStillActive($appsDir, '1.1.0', '1.2.0');

		$this->removeDir($appsDir);
	}

	public function testFailureAfterFilesWereReplacedButBeforeAnyDbChangeRestoresThePreviousVersion(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->pinDbVersion('1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		// passes validation, but no filesystem accepts a 300-byte file name:
		// extraction stops half-way, after the old version was moved aside
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');
		$archive = new \ZipArchive();
		$archive->open($zip);
		$archive->addFromString('dropdemo/' . str_repeat('x', 300) . '.txt', 'x');
		$archive->close();

		$this->appManager->expects($this->never())->method('upgradeApp');
		$this->logger->expects($this->atLeastOnce())->method('error')
			->with($this->anything(), $this->callback(fn (array $ctx) => ($ctx['exception'] ?? null) instanceof \Throwable));

		$this->assertInstallRejected($zip, 'rolled back');

		$this->assertPreviousVersionStillActive($appsDir, '1.0.0', '1.1.0');
		$this->assertSame([], glob($appsDir . '/dropdemo_backup_*'));

		$this->removeDir($appsDir);
	}

	public function testFailedFreshInstallLeavesNoHalfExtractedApp(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.0.0');
		$archive = new \ZipArchive();
		$archive->open($zip);
		$archive->addFromString('dropdemo/' . str_repeat('x', 300) . '.txt', 'x');
		$archive->close();

		$this->assertInstallRejected($zip, 'rolled back');

		$this->assertDirectoryDoesNotExist($appsDir . '/dropdemo');

		$this->removeDir($appsDir);
	}

	public function testUpdateAbortsUntouchedWhenTheOldVersionCannotBeMovedAside(): void {
		if (function_exists('posix_getuid') && posix_getuid() === 0) {
			$this->markTestSkipped('root ignores the read-only apps folder this test relies on');
		}
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip(sys_get_temp_dir(), 'dropdemo', '1.1.0');
		$upload = sys_get_temp_dir() . '/appdrop_upload_' . uniqid() . '.zip';
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->tempManager->method('getTemporaryFile')->willReturn($upload);
		$this->service = new PinnedVersionsInstallService(
			$this->pathResolver, $this->tempManager, $this->appManager, $this->config, $this->upgrader, $this->logger,
		);
		chmod($appsDir, 0555); // rename() of a child needs write access to the parent

		try {
			$this->assertInstallRejected($zip, 'Nothing was changed');
		} finally {
			chmod($appsDir, 0755);
			@unlink($zip);
		}

		$this->assertPreviousVersionStillActive($appsDir, '1.0.0', '1.1.0');

		$this->removeDir($appsDir);
	}

	public function testFailedRollbackLogsAndNeverClaimsTheOldVersionIsBack(): void {
		if (function_exists('posix_getuid') && posix_getuid() === 0) {
			$this->markTestSkipped('root ignores the read-only apps folder this test relies on');
		}
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');
		// 1st read: preflight; 2nd: reconcile, before the upgrade routine → DB untouched.
		// The apps folder turns read-only, so the rollback cannot rename anything back.
		$reads = 0;
		$this->upgrader->installedVersionReader = static function () use ($appsDir, &$reads): string {
			if ($reads++ === 0) {
				return '1.0.0';
			}
			chmod($appsDir, 0555);
			throw new \RuntimeException('db gone');
		};
		$this->logger->expects($this->once())->method('critical')
			->with($this->anything(), $this->callback(fn (array $ctx) => ($ctx['exception'] ?? null) instanceof \Throwable));

		try {
			$e = $this->assertInstallRejected($zip, 'db gone');
		} finally {
			chmod($appsDir, 0755);
		}

		$this->assertStringNotContainsString('rolled back', $e->getMessage());
		$backups = glob($appsDir . '/dropdemo_backup_*');
		$this->assertCount(1, $backups);
		$this->assertStringContainsString(basename($backups[0]), $e->getMessage());
		$this->assertFileExists($backups[0] . '/marker-1.0.0.txt');

		$this->removeDir($appsDir);
	}

	public function testReinstallAfterRemoveUpgradesWhenDbKnowsAnOlderVersion(): void {
		$appsDir = $this->makeAppsDir();
		// Directory is gone (removed via AppDrop or `occ app:remove`) but the DB
		// still records 1.0.0; re-installing 1.1.0 must reconcile or NC goes 503.
		$this->wireInstall($appsDir, '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0');

		$this->appManager->expects($this->once())->method('upgradeApp')->with('dropdemo')->willReturn(true);
		$this->appManager->expects($this->once())->method('enableApp')->with('dropdemo');

		$result = $this->installZip($zip);

		$this->assertFalse($result['isUpdate']);

		$this->removeDir($appsDir);
	}

	public function testReinstallAfterRemoveRejectsAVersionOlderThanTheDbRecords(): void {
		// The DB still holds 1.1.0's schema: Nextcloud would "upgrade" it to
		// 1.0.0 without migrating anything back. Same rule as an update.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.1.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.0.0');

		$this->appManager->expects($this->never())->method('upgradeApp');
		$this->appManager->expects($this->never())->method('enableApp');

		$this->assertInstallRejected($zip, 'downgrade');

		$this->assertDirectoryDoesNotExist($appsDir . '/dropdemo');

		$this->removeDir($appsDir);
	}

	// =========================================================================
	// Preflight: nothing is touched when the package cannot run here
	// =========================================================================

	private function assertRejectedUntouched(string $appsDir, string $zip, string $message, string $old, string $new): void {
		$this->appManager->expects($this->never())->method('upgradeApp');
		$this->assertInstallRejected($zip, $message);
		$this->assertPreviousVersionStillActive($appsDir, $old, $new);
		$this->assertSame([], glob($appsDir . '/dropdemo_backup_*'));
	}

	public function testRejectsUpdateWhosePhpMaxVersionIsBelowTheRunningPhp(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->pinDbVersion('1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0', '<php max-version="8.0"/>');

		$this->assertRejectedUntouched($appsDir, $zip, 'PHP', '1.0.0', '1.1.0');

		$this->removeDir($appsDir);
	}

	public function testRejectsUpdateDeclaringPhp84MaxOnPhp85(): void {
		// The incident: max-version="8.4" on PHP 8.5.12 was only refused by
		// Nextcloud after the files were swapped → instance-wide 503.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->pinDbVersion('1.0.0');
		$this->service->phpVersion = '8.5.12';
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0', '<php min-version="8.1" max-version="8.4"/>');

		$this->assertRejectedUntouched($appsDir, $zip, 'PHP 8.5.12', '1.0.0', '1.1.0');

		$this->removeDir($appsDir);
	}

	public function testAcceptsPhpPatchReleaseWithinTheDeclaredMaxMinor(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->service->phpVersion = '8.4.9';
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0', '<php max-version="8.4"/>');
		$this->appManager->expects($this->once())->method('upgradeApp')->willReturn(true);

		$this->assertTrue($this->installZip($zip)['success']);

		$this->removeDir($appsDir);
	}

	public function testRejectsUpdateNeedingANewerPhp(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->pinDbVersion('1.0.0');
		$this->service->phpVersion = '8.1.30';
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0', '<php min-version="8.2"/>');

		$this->assertRejectedUntouched($appsDir, $zip, 'PHP', '1.0.0', '1.1.0');

		$this->removeDir($appsDir);
	}

	public function testRejectsUpdateNotCompatibleWithThisNextcloud(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->pinDbVersion('1.0.0');
		$this->service->nextcloudVersion = '33.0.0.1';
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0', '<nextcloud min-version="30" max-version="32"/>');

		$this->assertRejectedUntouched($appsDir, $zip, 'Nextcloud', '1.0.0', '1.1.0');

		$this->removeDir($appsDir);
	}

	public function testRejectsUpdateWhoseLegacyOwncloudRangeExcludesThisNextcloud(): void {
		// Nextcloud falls back to <owncloud> (then requiremin/require/requiremax)
		// when <nextcloud> is absent, and would refuse after the swap.
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->pinDbVersion('1.0.0');
		$this->service->nextcloudVersion = '35.0.2.1';
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.1.0', '<owncloud min-version="10" max-version="10"/>');

		$this->assertRejectedUntouched($appsDir, $zip, 'Nextcloud', '1.0.0', '1.1.0');

		$this->removeDir($appsDir);
	}

	public function testRejectsFreshInstallNeedingANewerNextcloud(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$this->service->nextcloudVersion = '31.0.9.1';
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.0.0', '<nextcloud min-version="32" max-version="35"/>');

		$this->assertInstallRejected($zip, 'Nextcloud');

		$this->assertDirectoryDoesNotExist($appsDir . '/dropdemo');

		$this->removeDir($appsDir);
	}

	public function testAppInstallOverwriteLiftsOnlyTheNextcloudMaxVersion(): void {
		// Same escape hatch Nextcloud itself honours (config.php `app_install_overwrite`).
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$this->config->method('getSystemValue')->willReturnCallback(
			static fn (string $key, $default) => $key === 'app_install_overwrite' ? ['dropdemo'] : $default,
		);
		$this->service->nextcloudVersion = '33.0.0.1';
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.0.0', '<nextcloud min-version="30" max-version="32"/>');

		$this->assertTrue($this->installZip($zip)['success']);

		$this->service->phpVersion = '8.5.12';
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.0.1', '<php max-version="8.4"/>');
		$this->assertInstallRejected($zip, 'PHP');

		$this->removeDir($appsDir);
	}

	public function testRejectsDowngradeOfAnInstalledApp(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0-rc.12');
		$this->pinDbVersion('1.0.0-rc.12');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0-rc.12');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '0.1.0');

		$this->assertRejectedUntouched($appsDir, $zip, 'downgrade', '1.0.0-rc.12', '0.1.0');

		$this->removeDir($appsDir);
	}

	public function testRejectsDowngradeAgainstTheOnDiskVersionWhenTheDbKnowsNone(): void {
		// files present but never registered (or the DB read came back empty)
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir);
		$this->makeExistingApp($appsDir, 'dropdemo', '1.1.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.0.0');
		$this->appManager->expects($this->never())->method('upgradeApp');

		$this->assertInstallRejected($zip, 'downgrade');

		$this->assertFileExists($appsDir . '/dropdemo/marker-1.1.0.txt');
		$this->assertFileDoesNotExist($appsDir . '/dropdemo/marker-1.0.0.txt');
		$this->assertSame([], glob($appsDir . '/dropdemo_backup_*'));

		$this->removeDir($appsDir);
	}

	public function testComparesTheSamePhpVersionStringNextcloudDoes(): void {
		// Nextcloud checks phpversion(), suffix included; anything else can pass
		// the preflight and still be refused after the files were swapped.
		$real = new AppInstallService($this->pathResolver, $this->tempManager, $this->appManager, $this->config, $this->upgrader, $this->logger);

		$this->assertSame(PHP_VERSION, (new \ReflectionMethod(AppInstallService::class, 'currentPhpVersion'))->invoke($real));
	}

	#[DataProvider('versionComparisonProvider')]
	public function testCompareVersionsMirrorsNextcloudPrecision(string $actual, string $operator, string $required, bool $expected): void {
		$this->assertSame($expected, AppInstallService::compareVersions($actual, $required, $operator));
	}

	public static function versionComparisonProvider(): array {
		return [
			'PHP 8.4.9 is not above max 8.4' => ['8.4.9', '>', '8.4', false],
			'PHP 8.5.12 is above max 8.4' => ['8.5.12', '>', '8.4', true],
			'PHP 8.4.9 is above max 8.4.0' => ['8.4.9', '>', '8.4.0', true],
			'PHP 8.1.0 is not below min 8.1' => ['8.1.0', '<', '8.1', false],
			'PHP 8.0.30 is below min 8.1' => ['8.0.30', '<', '8.1', true],
			'NC 32.0.2.1 is not above max 32' => ['32.0.2.1', '>', '32', false],
			'NC 33.0.0.1 is above max 32' => ['33.0.0.1', '>', '32', true],
			'NC 31.0.9.1 is below min 32' => ['31.0.9.1', '<', '32', true],
			'NC 30.0.0.1 is not below min 30' => ['30.0.0.1', '<', '30', false],
			// PHP_VERSION keeps distro / pre-release suffixes, as Nextcloud's phpversion() does
			'PHP 8.1.0-dev is below min 8.1.0' => ['8.1.0-dev', '<', '8.1.0', true],
			'PHP 8.1.0-1ubuntu is not below min 8.1' => ['8.1.0-1ubuntu', '<', '8.1', false],
			'suffixed PHP 8.3.6 is above max 8.3.6' => ['8.3.6-1+ubuntu22.04.1+deb.sury.org+1', '>', '8.3.6', true],
			'suffixed PHP 8.3.6 is not above max 8.3' => ['8.3.6-1+ubuntu22.04.1+deb.sury.org+1', '>', '8.3', false],
		];
	}

	public function testReuploadingSameVersionDoesNotUpgrade(): void {
		$appsDir = $this->makeAppsDir();
		$this->wireInstall($appsDir, '1.0.0');
		$this->makeExistingApp($appsDir, 'dropdemo', '1.0.0');
		$zip = $this->makeAppZip($appsDir, 'dropdemo', '1.0.0');

		$this->appManager->expects($this->never())->method('upgradeApp');
		$this->appManager->expects($this->once())->method('enableApp')->with('dropdemo');

		$result = $this->service->install(['name' => 'dropdemo.zip', 'tmp_name' => $zip, 'error' => UPLOAD_ERR_OK]);

		$this->assertTrue($result['isUpdate']);

		$this->removeDir($appsDir);
	}
}
