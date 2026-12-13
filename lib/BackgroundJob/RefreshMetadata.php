<?php

declare(strict_types=1);

namespace OCA\Arcade\BackgroundJob;

use OCA\Arcade\Listener\MetadataListener;
use OCA\Arcade\Service\Folders;
use OCA\Arcade\Service\LibraryService;
use OCA\Arcade\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\Files\IRootFolder;
use OCP\FilesMetadata\IFilesMetadataManager;
use Psr\Log\LoggerInterface;

/**
 * Reads what a ROM says about itself for the games that have never been
 * asked.
 *
 * Nextcloud only reads a file's metadata when the file is written, so a
 * library that was already there when the app arrived is never looked at.
 * Rescanning the library folder asks for this job, which walks the games a
 * batch at a time and hands each one to Nextcloud as though it had just
 * been written: the cheap part is done at once, and the reading of the file
 * itself is queued behind it, one job per game.
 *
 * The games are walked in order of id, and a job that puts itself back
 * carries the last id it handed over, so the next one carries on from
 * there. A game nothing can name a system for -- a zip in a folder that
 * names none, a .bin whose first bytes say nothing -- stays as unknown as
 * it was, and counted by what is known alone the same batch of them came
 * round on every run: the job put itself back for ever, and the games
 * after them were never reached.
 *
 * @psalm-suppress UnusedClass
 */
class RefreshMetadata extends QueuedJob {
	/**
	 * Games handed over in one run. Each one only queues a job of its own
	 * -- the file is opened there, not here -- while working out which are
	 * left asks after the whole library, so the batch is big enough that
	 * the asking is not the bulk of the work.
	 */
	public const BATCH = 200;

	public function __construct(
		ITimeFactory $time,
		private SettingsService $settingsService,
		private LibraryService $libraryService,
		private IFilesMetadataManager $metadataManager,
		private IRootFolder $rootFolder,
		private IJobList $jobList,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * @param mixed $argument
	 */
	protected function run($argument): void {
		$userId = is_array($argument) ? (string)($argument['userId'] ?? '') : '';
		if ($userId === '') {
			return;
		}
		// A job queued before the walk carried its place starts at the
		// beginning, as a fresh one does.
		$after = is_array($argument) ? (int)($argument['after'] ?? 0) : 0;
		try {
			$this->refreshFor($userId, $after);
		} catch (\Throwable $e) {
			$this->logger->error('Could not read what the ROMs say about themselves', ['exception' => $e]);
		}
	}

	/**
	 * Whether a rescan of this user's library is waiting or under way. The
	 * job that started it is asked for by the user alone; the ones that
	 * carry it on also carry their place, so those are looked for one by
	 * one.
	 */
	public static function isQueuedFor(IJobList $jobList, string $userId): bool {
		if ($jobList->has(self::class, ['userId' => $userId])) {
			return true;
		}
		foreach ($jobList->getJobsIterator(self::class, null, 0) as $job) {
			$argument = $job->getArgument();
			if (is_array($argument) && ($argument['userId'] ?? null) === $userId) {
				return true;
			}
		}
		return false;
	}

	private function refreshFor(string $userId, int $after): void {
		$missing = $this->missing($userId, $after);
		if ($missing === []) {
			return;
		}

		$userFolder = $this->rootFolder->getUserFolder($userId);
		foreach ($missing as $id) {
			$node = $userFolder->getFirstNodeById($id);
			if ($node === null) {
				continue;
			}
			// Live, so that only the naming of the system is done here and
			// the reading of the file is left to a job of its own.
			$this->metadataManager->refreshMetadata($node, IFilesMetadataManager::PROCESS_LIVE);
		}

		// A full batch means the looking stopped early, so there is more,
		// and it lies after the last game handed over this time.
		if (count($missing) >= self::BATCH) {
			$this->jobList->add(self::class, ['userId' => $userId, 'after' => $missing[count($missing) - 1]]);
		}
	}

	/**
	 * The ids of the games nothing is known about yet, past $after and in
	 * order of id, up to a batch of them: the library is walked a chunk at
	 * a time and the walking stops as soon as there is enough to be getting
	 * on with.
	 *
	 * @return list<int>
	 */
	private function missing(string $userId, int $after): array {
		$settings = $this->settingsService->getUserSettings($userId);
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$folder = Folders::folderAt($userFolder, $settings['library_folder']);
		if ($folder === null) {
			return [];
		}

		$games = $this->libraryService->getGames(
			$userId,
			$folder,
			$userFolder,
			$settings['library_folder'],
			$settings,
			false,
		);
		$ids = array_values(array_filter(
			array_map('intval', array_column($games, 'id')),
			static fn (int $id): bool => $id > $after,
		));
		sort($ids);

		$missing = [];
		foreach (array_chunk($ids, LibraryService::ID_CHUNK) as $chunk) {
			$known = [];
			foreach ($this->metadataManager->getMetadataForFiles($chunk) as $id => $metadata) {
				// The system is set the moment a game is looked at, so a
				// game without it has never been looked at -- unless the
				// file was read and still named nothing, which reading it
				// again will not change.
				//
				// Asked for a key it has never carried, a file's metadata
				// raises rather than answering empty -- and a ROM can hold
				// a row that no part of this app wrote, since anything on
				// the instance may file something against a file. Without
				// the guard, one of those in a chunk carried off the whole
				// search for work to do: run() logs it, but every run ends
				// the same way, so the library is never indexed and the
				// log is the only sign of it.
				if ($metadata->hasKey(MetadataListener::READ)
					|| ($metadata->hasKey(MetadataListener::SYSTEM)
						&& $metadata->getString(MetadataListener::SYSTEM) !== '')) {
					$known[(int)$id] = true;
				}
			}
			foreach ($chunk as $id) {
				if (!isset($known[$id])) {
					$missing[] = $id;
				}
			}
			if (count($missing) >= self::BATCH) {
				return array_slice($missing, 0, self::BATCH);
			}
		}
		return $missing;
	}
}
