<?php

declare(strict_types=1);

namespace OCA\Arcade\Service;

use OCA\Arcade\Db\GameMapper;
use OCA\Arcade\Db\PlayMapper;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUserManager;

/**
 * Removes save states whose game or user is gone.
 *
 * The listeners take care of that as it happens, but a folder full of games
 * deleted in one go, or anything removed while the app was disabled, leaves
 * states behind that nothing points at any more. The same sweep answers to
 * `occ arcade:cleanup` and to the weekly background job.
 *
 * The weekly job also puts the Cloud Sync manifests right, which is the
 * other thing that drifts while nobody is looking.
 */
class CleanupService {
	public function __construct(
		private StateService $stateService,
		private GameMapper $gameMapper,
		private PlayMapper $playMapper,
		private IUserManager $userManager,
		private IRootFolder $rootFolder,
		private UserFilesystems $userFilesystems,
		private LegacyAppDataSaves $legacy,
	) {
	}

	/**
	 * Walk everything the app stores and remove what belongs to games and
	 * users that no longer exist. Each removal is told to $report as it
	 * happens; with $dryRun nothing is removed, only reported and counted.
	 *
	 * With $legacy, what versions before 0.48.8 left in the app data goes
	 * too, all of it: nothing reads it any more.
	 *
	 * @param ?\Closure(string): void $report told about each removal
	 * @return array{users: int, games: int, plays: int, appData: array{files: int, bytes: int}, appDataRemoved: int}
	 *         appData is what is left there afterwards
	 */
	public function sweep(bool $dryRun = false, ?\Closure $report = null, bool $legacy = false): array {
		$report ??= static function (string $line): void {
		};

		// The folders are named after the user they belong to, so the users
		// there are tell which folders are still spoken for. Only a user who
		// has signed in at least once -- "seen", answered from the local
		// database -- can have a folder, where callForAllUsers would also ask
		// every backend (an LDAP one at length) about users who cannot.
		$keys = [];
		$this->userManager->callForSeenUsers(function ($user) use (&$keys): void {
			$keys[LegacyAppDataSaves::keyOf($user->getUID())] = $user->getUID();
		});

		// Not being seen is no proof of being gone, though: a backend that
		// is down for the moment, or one that never enumerates its users,
		// leaves out users who are very much still there. So everybody the
		// registry or the play counts name who was not seen is asked after
		// one by one, and only those the user manager says do not exist go.
		// A user who does turn out to exist is swept like any other.
		$registry = array_map('strval', array_keys($this->gameMapper->countsByUser()));
		$played = array_map('strval', array_keys($this->playMapper->totalsByUser()));
		$gone = [];
		foreach (array_unique([...$registry, ...$played]) as $userId) {
			$key = LegacyAppDataSaves::keyOf($userId);
			if (isset($keys[$key])) {
				continue;
			}
			if ($this->userManager->userExists($userId)) {
				$keys[$key] = $userId;
			} else {
				$gone[$key] = $userId;
			}
		}

		// Counted once each, however many places they are removed from.
		$removed = [];
		$games = 0;
		$cleaned = [];
		foreach ($this->legacy->userFolders() as $key => $folder) {
			$userId = $keys[$key] ?? null;
			if ($userId === null) {
				// The folder is named after a hash, so a user nothing else
				// names cannot be asked after, and is left be rather than
				// taken for gone. All of it goes with --legacy anyway.
				if (!isset($gone[$key])) {
					continue;
				}
				$report("Removing the states of a user that no longer exists ({$gone[$key]})");
				if (!$dryRun) {
					$folder->delete();
				}
				$removed[$gone[$key]] = true;
				continue;
			}
			$cleaned[$userId] = true;
			$games += $this->cleanUser($userId, $dryRun, $report);
		}

		// A user whose saves live in their own saves folder leaves nothing
		// in the app data; the registry is what still names them.
		$existing = array_flip($keys);
		foreach ($registry as $userId) {
			if (isset($cleaned[$userId])) {
				continue;
			}
			if (!isset($existing[$userId])) {
				$report("Removing the states of a user that no longer exists ($userId)");
				if (!$dryRun) {
					$this->stateService->deleteAllForUser($userId);
				}
				$cleaned[$userId] = true;
				$removed[$userId] = true;
				continue;
			}
			$games += $this->cleanUser($userId, $dryRun, $report);
		}

		// What was played of a game goes with it too: a row per game ever
		// played, read whole each time the library is drawn.
		$plays = 0;
		foreach ($played as $userId) {
			if (!isset($existing[$userId])) {
				$report("Removing what a user that no longer exists played ($userId)");
				if (!$dryRun) {
					$this->playMapper->deleteAllForUser($userId);
				}
				$removed[$userId] = true;
				continue;
			}
			$plays += $this->userFilesystems->forUser($userId, fn (): int => $this->cleanPlaysOf($userId, $dryRun, $report));
		}

		$appData = $this->legacy->count();
		$appDataRemoved = 0;
		if ($legacy && $appData['files'] > 0) {
			$report("Removing the {$appData['files']} save files earlier versions left in the app data");
			if (!$dryRun) {
				$appDataRemoved = $this->legacy->deleteAll();
				$appData = $this->legacy->count();
			}
		}

		return [
			'users' => count($removed),
			'games' => $games,
			'plays' => $plays,
			'appData' => $appData,
			'appDataRemoved' => $appDataRemoved,
		];
	}

	/**
	 * Bring the Cloud Sync manifest of every user with a saves folder, or
	 * of the one named, in line with what the folder holds: the files that
	 * got there some other way than through the player are recorded, and
	 * the ones that are gone recorded as deleted.
	 *
	 * @param ?string $userId the one user, or null for everybody seen
	 * @param bool $full whether to hash every file, not only the new ones
	 * @param ?\Closure(string): void $report told about each user put right
	 * @return array{users: int, recorded: int, removed: int}
	 */
	public function reconcileManifests(?string $userId = null, bool $full = false, ?\Closure $report = null): array {
		$report ??= static function (string $line): void {
		};
		$userIds = [];
		if ($userId !== null) {
			$userIds[] = $userId;
		} else {
			$this->userManager->callForSeenUsers(function ($user) use (&$userIds): void {
				$userIds[] = $user->getUID();
			});
		}

		$totals = ['users' => 0, 'recorded' => 0, 'removed' => 0];
		foreach ($userIds as $each) {
			try {
				$counts = $this->userFilesystems->forUser($each, fn () => $this->stateService->reconcile($each, $full));
			} catch (\Throwable $e) {
				// One user's broken manifest is theirs to sort out, and no
				// reason to leave everybody else's as it is.
				$report("Could not put the Cloud Sync manifest of $each right: {$e->getMessage()}");
				continue;
			}
			if ($counts === null || ($counts['recorded'] === 0 && $counts['removed'] === 0)) {
				continue;
			}
			$report("Recorded {$counts['recorded']} and marked {$counts['removed']} as deleted in the Cloud Sync manifest of $each");
			$totals['users']++;
			$totals['recorded'] += $counts['recorded'];
			$totals['removed'] += $counts['removed'];
		}
		return $totals;
	}

	/**
	 * @param \Closure(string): void $report
	 */
	private function cleanUser(string $userId, bool $dryRun, \Closure $report): int {
		// One user's files held at a time, however many users there are.
		return $this->userFilesystems->forUser($userId, fn (): int => $this->cleanFilesOf($userId, $dryRun, $report));
	}

	/**
	 * Forget what was played of the games that are gone. As with the
	 * states, a game in the trash can come back, and keeps its count.
	 *
	 * @param \Closure(string): void $report
	 */
	private function cleanPlaysOf(string $userId, bool $dryRun, \Closure $report): int {
		$gone = [];
		foreach (array_keys($this->playMapper->statsOf($userId)) as $fileId) {
			if (!Folders::stillAround($this->rootFolder, $userId, $fileId)) {
				$gone[] = $fileId;
			}
		}
		if ($gone !== []) {
			$report('Removing what ' . $userId . ' played of ' . count($gone) . ' games that no longer exist');
			if (!$dryRun) {
				$this->playMapper->removeFiles($userId, ...$gone);
			}
		}
		return count($gone);
	}

	/**
	 * @param \Closure(string): void $report
	 */
	private function cleanFilesOf(string $userId, bool $dryRun, \Closure $report): int {
		try {
			$userFolder = $this->rootFolder->getUserFolder($userId);
		} catch (NotFoundException|\Throwable) {
			return 0;
		}
		$removed = 0;
		foreach ($this->stateService->gamesOf($userId) as $key => $path) {
			if ($userFolder->nodeExists($path)) {
				continue;
			}
			// A game in the trash can come back; only one that is nowhere in
			// the user's storage at all is truly gone. The keys are the file
			// id, except for games that never had one.
			if (ctype_digit((string)$key) && Folders::stillAround($this->rootFolder, $userId, (int)$key)) {
				continue;
			}
			$report("Removing the states of $userId for $path");
			if (!$dryRun) {
				$this->stateService->deleteAllForGame($userId, $path);
			}
			$removed++;
		}
		return $removed;
	}
}
