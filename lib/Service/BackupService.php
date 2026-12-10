<?php

/**
 * SPDX-FileCopyrightText: 2026 CDNTV
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\AppDrop\Service;

use Psr\Log\LoggerInterface;

/**
 * Manages backups created during app updates.
 * Backup dirs follow the pattern: {appId}_backup_{YYYYMMDD_HHiiss}
 */
class BackupService {
	private const BACKUP_PATTERN = '/^([a-z0-9_]{3,64})_backup_(\d{8}_\d{6})$/';

	public function __construct(
		private readonly AppPathResolver $pathResolver,
		private readonly AppUpgradeService $upgrader,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * List all backup directories.
	 *
	 * @return array<array{appId: string, date: string, dirName: string}>
	 */
	public function listBackups(): array {
		$basePath = $this->pathResolver->resolveWritablePath();
		$backups = [];

		if (!is_dir($basePath)) {
			return $backups;
		}

		$entries = new \DirectoryIterator($basePath);
		foreach ($entries as $entry) {
			if ($entry->isDot() || !$entry->isDir()) {
				continue;
			}

			$dirName = $entry->getFilename();
			if (preg_match(self::BACKUP_PATTERN, $dirName, $m)) {
				$dateStr = $m[2]; // YYYYMMDD_HHiiss
				$formatted = substr($dateStr, 0, 4) . '-' . substr($dateStr, 4, 2) . '-' . substr($dateStr, 6, 2)
					. ' ' . substr($dateStr, 9, 2) . ':' . substr($dateStr, 11, 2) . ':' . substr($dateStr, 13, 2);

				$backups[] = [
					'appId' => $m[1],
					'date' => $formatted,
					'dirName' => $dirName,
				];
			}
		}

		usort($backups, fn (array $a, array $b) => strcmp($b['date'], $a['date']));

		return $backups;
	}

	/**
	 * Backup path for $appPath that does not exist yet. Names have 1 s
	 * resolution, so a second backup in the same second waits for the next one
	 * instead of colliding (rename onto a non-empty dir fails).
	 */
	public static function freeBackupPath(string $appPath): string {
		// ponytail: sleeps up to ~1 s per collision; switch to a suffix if BACKUP_PATTERN ever allows one
		while (file_exists($path = $appPath . '_backup_' . date('Ymd_His'))) {
			usleep(200_000);
		}
		return $path;
	}

	/**
	 * Exclusive lock for a request that swaps the app folder $appPath (install,
	 * update, restore): two of them interleaved delete each other's only copy
	 * of the previous version. Release with fclose().
	 *
	 * @return resource
	 * @throws AppInstallException when another request holds it
	 */
	public static function lockApp(string $appPath) {
		// shortcut: flock in the local temp dir only serialises requests of one web node;
		// switch to ILockingProvider if the apps folder is shared between nodes
		$handle = fopen(sys_get_temp_dir() . '/appdrop-' . md5($appPath) . '.lock', 'c');
		if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
			if ($handle !== false) {
				fclose($handle);
			}
			throw new AppInstallException(
				"Another install, update or restore of '" . basename($appPath) . "' is in progress. Try again when it has finished.",
			);
		}
		return $handle;
	}

	/**
	 * Restore a backup: rename backup dir → app dir.
	 */
	public function restore(string $dirName): void {
		$this->validateDirName($dirName);

		$basePath = $this->pathResolver->resolveWritablePath();
		$backupPath = $basePath . '/' . $dirName;

		if (!is_dir($backupPath)) {
			throw new AppInstallException("Backup directory '{$dirName}' not found.");
		}

		preg_match(self::BACKUP_PATTERN, $dirName, $m);
		$appId = $m[1];
		$appPath = $basePath . '/' . $appId;

		$lock = self::lockApp($appPath);
		try {
			$newBackup = null;
			// If current app exists, back it up first
			if (is_dir($appPath)) {
				$newBackup = self::freeBackupPath($appPath);
				if (!rename($appPath, $newBackup)) {
					throw new AppInstallException("Could not back up current app '{$appId}' before restoring.");
				}
				$this->logger->info("[AppDrop] Backed up current '{$appId}' to '{$newBackup}' before restore.");
			}

			if (!rename($backupPath, $appPath)) {
				throw new AppInstallException("Could not restore backup '{$dirName}'.");
			}

			$this->logger->info("[AppDrop] Restored backup '{$dirName}' to '{$appPath}'.");

			// The restored code is (usually) an older version than the DB records.
			try {
				$this->upgrader->reconcile($appId, $appPath);
			} catch (\Throwable $e) {
				if ($this->upgrader->upgradeStarted()) {
					throw $e; // the database may already match the restored code
				}
				// Database untouched: leaving the restored code in place would mean 503.
				$this->logger->error('[AppDrop] Restore refused before any database change; undoing it', [
					'app' => 'appdrop',
					'appId' => $appId,
					'backup' => $dirName,
					'exception' => $e,
				]);
				$undone = rename($appPath, $backupPath) && ($newBackup === null || rename($newBackup, $appPath));
				throw new AppInstallException(
					"Backup '{$dirName}' was not restored: " . rtrim($e->getMessage(), '.') . '. '
					. ($undone
						? 'The current version is still active.'
						: "The previous state could not be put back automatically; check the '{$appId}' folders in the apps folder."),
				);
			}
		} finally {
			fclose($lock);
		}
	}

	/**
	 * Delete a backup directory.
	 */
	public function delete(string $dirName): void {
		$this->validateDirName($dirName);

		$basePath = $this->pathResolver->resolveWritablePath();
		$backupPath = $basePath . '/' . $dirName;

		if (!is_dir($backupPath)) {
			throw new AppInstallException("Backup directory '{$dirName}' not found.");
		}

		$this->removeDirectory($backupPath);
		$this->logger->info("[AppDrop] Deleted backup '{$dirName}'.");
	}

	/**
	 * Validate backup dir name against regex (prevents directory traversal).
	 */
	private function validateDirName(string $dirName): void {
		if (preg_match(self::BACKUP_PATTERN, $dirName) !== 1) {
			throw new AppInstallException("Invalid backup directory name '{$dirName}'.");
		}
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
}
