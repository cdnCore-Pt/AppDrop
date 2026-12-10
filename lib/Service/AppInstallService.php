<?php

/**
 * SPDX-FileCopyrightText: 2026 CDNTV
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\AppDrop\Service;

use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * Handles app package upload, validation and installation.
 *
 * The app ID is auto-detected from info.xml inside the zip.
 * If the app already exists, it is backed up and replaced.
 * Safety checks prevent installing a zip whose app ID does not match
 * the existing installation (prevents accidental overwrites).
 */
class AppInstallService {
	private const APP_ID = 'appdrop';
	private const DEFAULT_MAX_SIZE_MB = 20;
	private const APPID_PATTERN = '/^[a-z0-9_]{3,64}$/';
	private const ALLOWED_MIME_TYPES = [
		'application/zip',
		'application/x-zip',
		'application/x-zip-compressed',
		'application/octet-stream',
	];

	public function __construct(
		private readonly AppPathResolver $pathResolver,
		private readonly ITempManager $tempManager,
		private readonly IAppManager $appManager,
		private readonly IConfig $config,
		private readonly AppUpgradeService $upgrader,
		private readonly LoggerInterface $logger,
	) {
	}

	private function getMaxSizeBytes(): int {
		$mb = (int)$this->config->getAppValue(self::APP_ID, 'max_upload_size_mb', (string)self::DEFAULT_MAX_SIZE_MB);
		return max(1, $mb) * 1024 * 1024;
	}

	/**
	 * Install or update an app from an uploaded zip file.
	 *
	 * @param array $file $_FILES-style array from IRequest::getUploadedFile()
	 * @return array{success: bool, message: string, appId: string, version: string, name: string, isUpdate: bool, previousVersion: ?string}
	 */
	public function install(array $file, bool $autoEnable = true): array {
		$this->validateUploadedFile($file);
		$tempPath = $this->storeToTemp($file);
		$lock = null;

		try {
			// Validate zip structure + extract app metadata from info.xml
			$zipInfo = $this->validateAndAnalyzeZip($tempPath);
			$appId = $zipInfo['appId'];

			// Prevent self-update: installing appdrop over itself can corrupt the running app
			if ($appId === self::APP_ID) {
				throw new AppInstallException(
					'Cannot update AppDrop through itself. '
					. 'Please update via occ, the Nextcloud app store, or by replacing the files manually.',
				);
			}

			$basePath = $this->pathResolver->resolveWritablePath();
			$targetPath = $basePath . '/' . $appId;
			$lock = BackupService::lockApp($targetPath);

			// Check for existing installation
			$isUpdate = is_dir($targetPath);
			$previousVersion = null;
			$previousMtime = $isUpdate ? (int)@filemtime($targetPath . '/appinfo/info.xml') : 0;

			if ($isUpdate) {
				$existing = $this->readInfoXmlSafe($targetPath . '/appinfo/info.xml');
				$previousVersion = $existing['version'];

				// Safety: prevent overwriting a different app
				if ($existing['appId'] !== '' && $existing['appId'] !== $appId) {
					throw new AppInstallException(
						"Safety check failed: the target directory already contains app '{$existing['appId']}' "
						. "but the uploaded zip contains app '{$appId}'. "
						. 'App IDs must match for updates.',
					);
				}
			}

			// Nextcloud only checks these after the files are swapped, and then
			// leaves the instance answering 503 "upgrade needed".
			$this->assertCanRunHere($zipInfo, $previousVersion);
			$backupPath = $isUpdate ? $this->backupDirectory($targetPath) : null;

			$reconcileCalled = false;
			try {
				$this->extractZip($tempPath, $targetPath, $zipInfo['topLevelPrefix']);
				// Nextcloud caches the parsed info.xml by mtime (1 s resolution): an
				// update in the same second as the previous one would be upgraded
				// "to" the old version and leave the instance in upgrade-needed 503.
				touch($targetPath . '/appinfo/info.xml', max(time(), $previousMtime + 1));
				$this->ensureAppIcon($targetPath, $appId);
				$this->chmodRecursive($targetPath);
				// Update, or re-install after a remove (neither AppDrop nor `occ app:remove`
				// clears installed_version): bring the DB in line with the new code.
				$reconcileCalled = true; // upgradeStarted() is stale until reconcile() resets it
				$this->upgrader->reconcile($appId, $targetPath);
			} catch (\Throwable $e) {
				throw $this->recoverFailedSwap($e, $appId, $targetPath, $backupPath, $reconcileCalled);
			}
			if ($autoEnable) {
				$this->upgrader->enable($appId);
			}
		} finally {
			if ($lock !== null) {
				fclose($lock);
			}
			if (file_exists($tempPath)) {
				@unlink($tempPath);
			}
		}

		$message = $isUpdate
			? "App '{$zipInfo['name']}' updated successfully (v{$previousVersion} → v{$zipInfo['version']})."
			: "App '{$zipInfo['name']}' (v{$zipInfo['version']}) installed" . ($autoEnable ? ' and enabled' : '') . ' successfully.';

		return [
			'success' => true,
			'message' => $message,
			'appId' => $appId,
			'version' => $zipInfo['version'],
			'name' => $zipInfo['name'],
			'isUpdate' => $isUpdate,
			'previousVersion' => $previousVersion,
		];
	}

	// =========================================================================
	// File validation
	// =========================================================================

	private function validateUploadedFile(array $file): void {
		if (isset($file['error']) && $file['error'] !== UPLOAD_ERR_OK) {
			throw new AppInstallException('File upload error (code ' . $file['error'] . ').');
		}

		$name = $file['name'] ?? '';
		if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
			throw new AppInstallException('Only .zip files are accepted.');
		}

		$tmpPath = $file['tmp_name'] ?? '';
		if (!is_file($tmpPath)) {
			throw new AppInstallException('Uploaded temporary file not found.');
		}

		$maxBytes = $this->getMaxSizeBytes();
		$size = filesize($tmpPath);
		if ($size === false || $size > $maxBytes) {
			throw new AppInstallException(
				sprintf('File too large. Maximum permitted size is %d MB.', $maxBytes / 1024 / 1024),
			);
		}

		$finfo = new \finfo(FILEINFO_MIME_TYPE);
		$mime = $finfo->file($tmpPath);
		if ($mime === false || !in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
			throw new AppInstallException("Invalid file type (detected: '{$mime}'). Only zip archives are accepted.");
		}
	}

	// =========================================================================
	// Temp storage
	// =========================================================================

	private function storeToTemp(array $file): string {
		$tmpPath = $this->tempManager->getTemporaryFile('.zip');
		if ($tmpPath === false || $tmpPath === null) {
			throw new AppInstallException('Could not create a temporary file.');
		}

		if (!move_uploaded_file($file['tmp_name'], $tmpPath)) {
			if (!copy($file['tmp_name'], $tmpPath)) {
				throw new AppInstallException('Failed to store uploaded file.');
			}
		}

		return $tmpPath;
	}

	// =========================================================================
	// Zip analysis + validation (combined for single-pass efficiency)
	// =========================================================================

	/**
	 * Validate all zip entries (Zip Slip protection) and extract app info
	 * from the embedded appinfo/info.xml.
	 *
	 * @return array{appId: string, version: string, name: string, topLevelPrefix: string}
	 */
	private function validateAndAnalyzeZip(string $zipPath): array {
		$zip = new \ZipArchive();
		if ($zip->open($zipPath) !== true) {
			throw new AppInstallException('Cannot open the zip archive.');
		}

		$topLevelPrefix = '';
		$infoXmlContent = null;
		$seen = [];

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = $zip->getNameIndex($i);
			if ($name === false) {
				$zip->close();
				throw new AppInstallException("Could not read entry #{$i} from zip.");
			}

			$normalised = str_replace('\\', '/', $name);

			// Zip Slip: reject absolute paths
			if (str_starts_with($normalised, '/')) {
				$zip->close();
				throw new AppInstallException("Security violation: absolute path in zip entry '{$name}'.");
			}

			// Zip Slip: reject directory traversal
			foreach (explode('/', $normalised) as $part) {
				if ($part === '..') {
					$zip->close();
					throw new AppInstallException("Security violation: directory traversal in zip entry '{$name}'.");
				}
			}

			if ($i === 0) {
				$topLevelPrefix = self::detectTopLevelPrefix($zip);
			}

			// Compute relative path (stripping top-level wrapper if present)
			$relativePath = $normalised;
			if ($topLevelPrefix !== '' && str_starts_with($normalised, $topLevelPrefix)) {
				$relativePath = substr($normalised, strlen($topLevelPrefix));
			}

			$problem = self::ambiguousPathProblem($relativePath, $seen);
			if ($problem !== null) {
				$zip->close();
				throw new AppInstallException($problem);
			}

			if ($relativePath === 'appinfo/info.xml') {
				$infoXmlContent = $zip->getFromIndex($i);
			}
		}

		$zip->close();

		if ($infoXmlContent === false || $infoXmlContent === null) {
			throw new AppInstallException(
				"The zip does not contain 'appinfo/info.xml'. This is not a valid Nextcloud app package.",
			);
		}

		$info = $this->parseInfoXml($infoXmlContent);
		$info['topLevelPrefix'] = $topLevelPrefix;

		return $info;
	}

	/**
	 * Extraction reads entries by name, analysis by index, so two entries that
	 * land on the same file ("a/b" twice, or "a/b" next to "./a/b" / "a//b")
	 * would let them disagree about appinfo/info.xml; and a path used both as
	 * a file and as a folder aborts the extraction half-way. Returns the
	 * reason to reject $relativePath, or null; records paths in $seen.
	 *
	 * @param array<string, true> $seen
	 */
	public static function ambiguousPathProblem(string $relativePath, array &$seen): ?string {
		if ($relativePath === '') {
			return null;
		}
		$isFolder = str_ends_with($relativePath, '/');
		$segments = explode('/', rtrim($relativePath, '/'));
		if (in_array('', $segments, true) || in_array('.', $segments, true)) {
			return "Invalid package: entry '{$relativePath}' has an empty or '.' path segment.";
		}

		// Folders are keyed with a trailing '/', files without.
		$file = $isFolder ? null : implode('/', $segments);
		$folders = [];
		$path = '';
		foreach ($isFolder ? $segments : array_slice($segments, 0, -1) as $segment) {
			$path .= ($path === '' ? '' : '/') . $segment;
			$folders[] = $path;
		}
		foreach ($folders as $folder) {
			if (isset($seen[$folder])) {
				return "Invalid package: '{$folder}' is both a file and a folder in the zip.";
			}
		}
		if ($file !== null && isset($seen[$file . '/'])) {
			return "Invalid package: '{$file}' is both a file and a folder in the zip.";
		}
		if ($file !== null && isset($seen[$file])) {
			return "Invalid package: '{$file}' appears more than once in the zip.";
		}

		foreach ($folders as $folder) {
			$seen[$folder . '/'] = true; // folder entries may repeat harmlessly
		}
		if ($file !== null) {
			$seen[$file] = true;
		}
		return null;
	}

	/**
	 * Top-level wrapper directory ("myapp/") of a zip, or '' for a flat zip.
	 *
	 * The wrapper is the first path segment of the first entry, provided it
	 * holds appinfo/info.xml and the zip root does not. This does not rely on
	 * folder entries: many tools (ZipArchive::addFromString, `zip -D`, Python
	 * zipfile, Windows Compress-Archive) write none, and in a flat zip made
	 * with `zip -r` the first entry is just the app's own "lib/" folder.
	 */
	public static function detectTopLevelPrefix(\ZipArchive $zip): string {
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = str_replace('\\', '/', (string)$zip->getNameIndex($i));
		}
		// Flat app: whatever comes first ("lib/", "css/x.css") is app content.
		if (in_array('appinfo/info.xml', $names, true)) {
			return '';
		}
		$slash = strpos($names[0] ?? '', '/');
		if ($slash === false) {
			return '';
		}
		$prefix = substr($names[0], 0, $slash + 1);
		if (in_array($prefix, ['/', './', '../'], true) || !in_array($prefix . 'appinfo/info.xml', $names, true)) {
			return '';
		}
		return $prefix;
	}

	// =========================================================================
	// info.xml parsing
	// =========================================================================

	/**
	 * Parse info.xml content and extract app ID, version and name.
	 */
	private function parseInfoXml(string $content): array {
		libxml_use_internal_errors(true);
		$xml = simplexml_load_string($content);
		if ($xml === false) {
			throw new AppInstallException('Could not parse info.xml from the zip archive.');
		}

		$appId = trim((string)($xml->id ?? ''));
		if ($appId === '') {
			throw new AppInstallException('info.xml is missing the required <id> element.');
		}

		if (preg_match(self::APPID_PATTERN, $appId) !== 1) {
			throw new AppInstallException(
				"Invalid app ID '{$appId}' in info.xml. Only lowercase letters, digits and underscores (3–64 chars).",
			);
		}

		return [
			'appId' => $appId,
			'version' => trim((string)($xml->version ?? '0.0.0')),
			'name' => trim((string)($xml->name ?? $appId)),
			'phpMin' => trim((string)($xml->dependencies->php['min-version'] ?? '')),
			'phpMax' => trim((string)($xml->dependencies->php['max-version'] ?? '')),
			// same fallback order as Nextcloud's DependencyAnalyzer::analyzeServerVersion()
			'nextcloudMin' => trim((string)($xml->dependencies->nextcloud['min-version']
				?? $xml->dependencies->owncloud['min-version'] ?? $xml->requiremin ?? $xml->require ?? '')),
			'nextcloudMax' => trim((string)($xml->dependencies->nextcloud['max-version']
				?? $xml->dependencies->owncloud['max-version'] ?? $xml->requiremax ?? '')),
		];
	}

	// =========================================================================
	// Preflight: can the package run here?
	// =========================================================================

	/**
	 * Refuse, before anything is touched, what Nextcloud would refuse after the
	 * files are swapped (PHP / Nextcloud version range) and downgrades, which
	 * Nextcloud would "upgrade" without migrating the database back.
	 */
	private function assertCanRunHere(array $zipInfo, ?string $previousVersion): void {
		$label = "'{$zipInfo['name']}' v{$zipInfo['version']}";

		// Like Nextcloud, `app_install_overwrite` lifts the Nextcloud max-version only.
		$overwrite = (array)$this->config->getSystemValue('app_install_overwrite', []);
		$nextcloudMax = in_array($zipInfo['appId'], $overwrite, true) ? '' : $zipInfo['nextcloudMax'];
		$requirements = [
			'PHP' => [$zipInfo['phpMin'], $zipInfo['phpMax']],
			'Nextcloud' => [$zipInfo['nextcloudMin'], $nextcloudMax],
		];
		foreach ($requirements as $platform => [$min, $max]) {
			if ($min === '' && $max === '') {
				continue; // the Nextcloud version is only read when needed
			}
			$current = $platform === 'PHP' ? $this->currentPhpVersion() : $this->currentNextcloudVersion();
			if (($min !== '' && self::compareVersions($current, $min, '<'))
				|| ($max !== '' && self::compareVersions($current, $max, '>'))) {
				$range = match (true) {
					$min === '' => "{$max} or older",
					$max === '' => "{$min} or newer",
					default => "{$min} to {$max}",
				};
				throw new AppInstallException(
					"{$label} requires {$platform} {$range}, but this server runs {$platform} {$current}. Nothing was changed.",
				);
			}
		}

		// The DB still knows the app after a remove, so check it even without files.
		// shortcut: raw version_compare rejects "1.0" over "1.0.0" and "v1.2.0"/"+build" spellings;
		// normalise only if a real package needs it.
		foreach ([$this->upgrader->installedVersion($zipInfo['appId']), $previousVersion] as $installed) {
			if ($installed !== null && $installed !== '' && $installed !== 'unknown'
				&& version_compare($zipInfo['version'], $installed, '<')) {
				throw new AppInstallException(
					"Refusing to downgrade '{$zipInfo['name']}' from v{$installed} to v{$zipInfo['version']}: "
					. "Nextcloud cannot migrate an app's database back to an older version. Nothing was changed. "
					. "Upload v{$installed} or newer.",
				);
			}
		}
	}

	/**
	 * Compare like Nextcloud's DependencyAnalyzer: both versions are cut to the
	 * shorter one's precision first, so PHP 8.4.9 is not "> 8.4" but is "> 8.4.0".
	 *
	 * @param '<'|'>' $operator
	 */
	public static function compareVersions(string $actual, string $required, string $operator): bool {
		$a = explode('.', $actual);
		$r = explode('.', $required);
		$length = min(count($a), count($r));
		return version_compare(
			implode('.', array_slice($a, 0, $length)),
			implode('.', array_slice($r, 0, $length)),
			$operator,
		);
	}

	protected function currentPhpVersion(): string {
		// the exact string Nextcloud compares (phpversion()), suffix included, so both reach the same verdict
		return PHP_VERSION;
	}

	protected function currentNextcloudVersion(): string {
		// the code version Nextcloud checks against (system config 'version' is the DB's);
		// OCP\ServerVersion would be the non-deprecated API but only exists since 31
		return implode('.', \OCP\Util::getVersion());
	}

	/**
	 * Read info.xml from an existing installed app (non-throwing).
	 */
	private function readInfoXmlSafe(string $path): array {
		if (!file_exists($path)) {
			return ['appId' => '', 'version' => 'unknown', 'name' => ''];
		}

		$content = file_get_contents($path);
		if ($content === false) {
			return ['appId' => '', 'version' => 'unknown', 'name' => ''];
		}

		try {
			return $this->parseInfoXml($content);
		} catch (AppInstallException) {
			return ['appId' => '', 'version' => 'unknown', 'name' => ''];
		}
	}

	// =========================================================================
	// Backup
	// =========================================================================

	private function backupDirectory(string $path): string {
		$backup = BackupService::freeBackupPath($path);
		$this->logger->info("[AppDrop] Backing up '{$path}' to '{$backup}'.");

		if (!rename($path, $backup)) {
			$this->logger->warning("[AppDrop] Could not move '{$path}' to '{$backup}'; update aborted.");
			throw new AppInstallException(
				"Could not move the current version of '" . basename($path) . "' aside as a backup "
				. '(is the apps folder writable?). Nothing was changed.',
			);
		}
		return $backup;
	}

	/**
	 * Something failed after the old version was moved aside. While the
	 * database is provably untouched, put the old version back; once the
	 * upgrade routine ran, the schema may already match the new code, so keep
	 * it and the backup and point at `occ upgrade`.
	 */
	private function recoverFailedSwap(\Throwable $e, string $appId, string $targetPath, ?string $backupPath, bool $reconcileCalled): AppInstallException {
		$context = ['app' => self::APP_ID, 'appId' => $appId, 'backup' => $backupPath, 'exception' => $e];
		$kept = $backupPath === null ? '' : ' The previous version is kept as backup \'' . basename($backupPath) . '\'.';

		if ($reconcileCalled && $this->upgrader->upgradeStarted()) {
			$this->logger->error('[AppDrop] Upgrade failed after the new files were in place; not rolling back', $context);
			// reconcile() usually already says what failed and how to finish (`occ upgrade`)
			$hint = str_contains($e->getMessage(), 'occ upgrade') ? '' : ' Run `occ upgrade` to finish the update.';
			$reference = $kept === '' ? '' : rtrim($kept, '.') . ' for reference only: do not restore it over the possibly migrated database.';
			return new AppInstallException(rtrim($e->getMessage(), '.') . '.' . $hint . $reference);
		}
		$reason = rtrim($e->getMessage(), '.') . '.';

		$this->logger->error('[AppDrop] Install failed before any database change; rolling back the files', $context);
		$failedMtime = (int)@filemtime($targetPath . '/appinfo/info.xml');
		try {
			$this->removeDirectory($targetPath);
			$restored = !is_dir($targetPath) && ($backupPath === null || rename($backupPath, $targetPath));
			if ($restored && $backupPath !== null) {
				// Nextcloud caches the parsed info.xml by path + mtime: keep the failed
				// upload's mtime from ever being reused by a retry in the same second.
				@touch($targetPath . '/appinfo/info.xml', max(time(), $failedMtime + 1));
			}
		} catch (\Throwable $rollbackError) {
			$restored = false;
			$context['exception'] = $rollbackError;
		}
		if (!$restored) {
			$this->logger->critical('[AppDrop] Rollback failed: the previous app folder could not be put back', $context);
			return new AppInstallException(
				"Installing '{$appId}' failed: {$reason} The previous state could not be restored automatically."
				. ($kept === '' ? " Remove the folder '{$appId}' from the apps folder." : $kept . ' Restore it from the Backups tab.'),
			);
		}

		return new AppInstallException(
			"Installing '{$appId}' failed: {$reason} All changes were rolled back"
			. ($backupPath === null ? '.' : '; the previous version is active again.'),
		);
	}

	private function removeDirectory(string $path): void {
		// never getRealPath(): it resolves symlinks, deleting their targets outside the app
		if (is_link($path)) {
			unlink($path);
			return;
		}
		if (!is_dir($path)) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);

		foreach ($items as $item) {
			if ($item->isDir() && !$item->isLink()) {
				rmdir($item->getPathname());
			} else {
				unlink($item->getPathname());
			}
		}

		rmdir($path);
	}

	// =========================================================================
	// Extraction
	// =========================================================================

	private function extractZip(string $zipPath, string $targetPath, string $topLevelPrefix): void {
		$zip = new \ZipArchive();
		if ($zip->open($zipPath) !== true) {
			throw new AppInstallException('Failed to reopen zip for extraction.');
		}

		if (!is_dir($targetPath) && !mkdir($targetPath, 0750, true)) {
			$zip->close();
			throw new AppInstallException("Could not create directory '{$targetPath}'.");
		}

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = $zip->getNameIndex($i);
			if ($name === false) {
				continue;
			}

			$normalised = str_replace('\\', '/', $name);
			$relative = $normalised;

			if ($topLevelPrefix !== '' && str_starts_with($normalised, $topLevelPrefix)) {
				$relative = substr($normalised, strlen($topLevelPrefix));
			}

			if ($relative === '' || $relative === '/') {
				continue;
			}

			// Defence-in-depth
			if (in_array('..', explode('/', $relative), true)) {
				$zip->close();
				throw new AppInstallException("Traversal in entry '{$name}'.");
			}

			$dest = $targetPath . '/' . $relative;

			if (str_ends_with($relative, '/')) {
				if (!is_dir($dest) && !mkdir($dest, 0750, true)) {
					$zip->close();
					throw new AppInstallException("Could not create directory '{$dest}'.");
				}
			} else {
				$parent = dirname($dest);
				if (!is_dir($parent) && !mkdir($parent, 0750, true)) {
					$zip->close();
					throw new AppInstallException("Could not create directory '{$parent}'.");
				}

				$stream = $zip->getStream($name);
				if ($stream === false) {
					$zip->close();
					throw new AppInstallException("Could not read entry '{$name}'.");
				}

				$written = file_put_contents($dest, $stream);
				fclose($stream);

				if ($written === false) {
					$zip->close();
					throw new AppInstallException("Could not write '{$dest}'.");
				}
			}
		}

		$zip->close();
	}

	// =========================================================================
	// Icon generation
	// =========================================================================

	/**
	 * If the app has no icon (img/app.svg or img/app.png), generate a
	 * placeholder SVG with the first letter of the app ID.
	 */
	private function ensureAppIcon(string $appPath, string $appId): void {
		$imgDir = $appPath . '/img';
		$iconFiles = ['app.svg', 'app.png', 'app.jpg', 'app.jpeg', 'app.gif'];

		foreach ($iconFiles as $iconFile) {
			if (file_exists($imgDir . '/' . $iconFile)) {
				return; // Icon already exists
			}
		}

		// Generate a placeholder SVG
		if (!is_dir($imgDir)) {
			@mkdir($imgDir, 0750, true);
		}

		$letter = strtoupper(substr($appId, 0, 1));
		$hue = (crc32($appId) % 360 + 360) % 360;
		$svg = <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" width="32" height="32">
  <rect width="32" height="32" rx="6" fill="hsl({$hue}, 50%, 45%)"/>
  <text x="16" y="22" text-anchor="middle" fill="#fff" font-family="sans-serif" font-size="18" font-weight="700">{$letter}</text>
</svg>
SVG;

		@file_put_contents($imgDir . '/app.svg', $svg);
		$this->logger->info("[AppDrop] Generated placeholder icon for '{$appId}'.");
	}

	// =========================================================================
	// Permissions
	// =========================================================================

	private function chmodRecursive(string $path): void {
		if (is_dir($path)) {
			@chmod($path, 0750);
			$items = new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS);
			foreach ($items as $item) {
				$this->chmodRecursive($item->getPathname());
			}
		} else {
			@chmod($path, 0640);
		}
	}
}
