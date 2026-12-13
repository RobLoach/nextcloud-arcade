<?php

declare(strict_types=1);

namespace OCA\Arcade\Tests\Unit;

use OCA\Arcade\Db\PlayMapper;
use OCA\Arcade\Service\LibraryService;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\ITypedQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * What the play records drop of games that are gone: a chunk of ids per
 * query, so no list outgrows what Oracle takes in one.
 */
class PlayMapperTest extends TestCase {
	/** The file ids each delete was given, one list per query run. */
	private array $deleted = [];

	public function testRemovingFewFilesIsOneDelete(): void {
		$this->mapper()->removeFiles('alice', 1, 2, 3);

		$this->assertSame([[1, 2, 3]], $this->deleted);
	}

	public function testRemovingNothingRunsNoQuery(): void {
		$this->mapper()->removeFiles('alice');

		$this->assertSame([], $this->deleted);
	}

	public function testRemovingAWholeLibraryIsChunked(): void {
		$ids = range(1, LibraryService::ID_CHUNK * 2 + 1);

		$this->mapper()->removeFiles('alice', ...$ids);

		$this->assertCount(3, $this->deleted);
		foreach ($this->deleted as $chunk) {
			$this->assertLessThanOrEqual(LibraryService::ID_CHUNK, count($chunk));
		}
		// Every id still goes, and each only once.
		$this->assertSame($ids, array_merge(...$this->deleted));
	}

	private function mapper(): PlayMapper {
		$db = $this->createStub(IDBConnection::class);
		$db->method('getTypedQueryBuilder')->willReturnCallback(
			fn (): ITypedQueryBuilder => $this->queryBuilder(),
		);
		return new PlayMapper($db);
	}

	/**
	 * A builder that remembers the id list it was handed, and hands it
	 * over as deleted once the statement runs.
	 */
	private function queryBuilder(): ITypedQueryBuilder {
		$ids = null;
		$qb = $this->createStub(ITypedQueryBuilder::class);
		$qb->method('expr')->willReturn($this->createStub(IExpressionBuilder::class));
		$qb->method('delete')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('createNamedParameter')->willReturnCallback(
			function (mixed $value, mixed $type = IQueryBuilder::PARAM_STR) use (&$ids): string {
				if ($type === IQueryBuilder::PARAM_INT_ARRAY) {
					$ids = $value;
				}
				return ':param';
			},
		);
		$qb->method('executeStatement')->willReturnCallback(
			function () use (&$ids): int {
				$this->deleted[] = $ids;
				return count($ids);
			},
		);
		return $qb;
	}
}
