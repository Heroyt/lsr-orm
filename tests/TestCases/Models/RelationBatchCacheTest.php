<?php

declare(strict_types=1);

namespace TestCases\Models;

use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Mocks\Batch\BatchGame;
use Nette\Caching\Storages\FileStorage;
use Nette\Caching\Storages\SQLiteJournal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batch queries have to be invalidated by the same cache tags as the queries of single models.
 */
class RelationBatchCacheTest extends TestCase
{
    use BatchSchema;

    private Cache $batchCache;

    protected function setUp(): void {
        parent::setUp();
        $directory = ROOT . 'tests/tmp/batch-cache/';
        if ( ! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        $this->batchCache = new Cache(new FileStorage($directory, new SQLiteJournal($directory . 'journal.s3db')));
        ModelRepository::setLazyBatching(false);
        $this->initBatchDb('dbBatchCache', $this->batchCache);
    }

    protected function tearDown(): void {
        ModelRepository::setLazyBatching(false);
        ModelRepository::clearInstances();
        $this->batchCache->clean([Cache::All => true]);
        $this->cleanupDb();
        parent::tearDown();
    }

    /**
     * @return array<int, int> Number of players of each game
     */
    private function playerCounts(): array {
        ModelRepository::clearInstances();
        $counts = [];
        foreach (BatchGame::query()->get() as $game) {
            $counts[(int) $game->id] = $game->players->count();
        }
        return $counts;
    }

    /** @return iterable<string, array{bool}> */
    public static function batching(): iterable {
        yield 'per model' => [false];
        yield 'batched' => [true];
    }

    #[DataProvider('batching')]
    public function test_relations_are_cached_until_their_tags_are_cleared(bool $batching): void {
        ModelRepository::setLazyBatching($batching);
        $expected = [1 => 3, 2 => 2, 3 => 0, 4 => 1, 5 => 2, 6 => 1];
        self::assertSame($expected, $this->playerCounts());

        $selects = $this->selectsOf(fn () => $this->playerCounts());
        self::assertSame(0, $selects, 'everything is served from the cache');

        // A player appears behind the cache's back
        DB::insert('batch_players', ['name' => 'new', 'score' => 1, 'id_batch_game' => 1]);
        self::assertSame($expected, $this->playerCounts(), 'stale until invalidated');

        // The tag of the relations of one game
        $this->batchCache->clean([Cache::Tags => ['batch_games/1/relations']]);
        $selects = $this->selectsOf(function () use (&$counts): void {
            $counts = $this->playerCounts();
        });
        self::assertSame([1 => 4] + $expected, $counts);
        self::assertSame(1, $selects, 'only the invalidated relation query runs again');
    }

    #[DataProvider('batching')]
    public function test_relations_are_invalidated_by_the_tags_of_the_related_table(bool $batching): void {
        ModelRepository::setLazyBatching($batching);
        $this->playerCounts();
        DB::insert('batch_players', ['name' => 'new', 'score' => 1, 'id_batch_game' => 3]);

        $this->batchCache->clean([Cache::Tags => ['batch_players']]);

        self::assertSame([1 => 3, 2 => 2, 3 => 1, 4 => 1, 5 => 2, 6 => 1], $this->playerCounts());
    }

    #[DataProvider('batching')]
    public function test_many_to_many_relations_are_invalidated_by_the_relation_tag(bool $batching): void {
        ModelRepository::setLazyBatching($batching);
        $tags = function (): array {
            ModelRepository::clearInstances();
            $counts = [];
            foreach (BatchGame::query()->get() as $game) {
                $counts[(int) $game->id] = $game->tags->count();
            }
            return $counts;
        };
        $expected = [1 => 3, 2 => 1, 3 => 0, 4 => 2, 5 => 1, 6 => 1];
        self::assertSame($expected, $tags());
        DB::insert('batch_games_tags', ['id_batch_game' => 3, 'id_batch_tag' => 2]);
        self::assertSame($expected, $tags());

        $this->batchCache->clean([Cache::Tags => ['batch_games/3/relations']]);

        self::assertSame(array_replace($expected, [3 => 1]), $tags());
    }

    public function test_to_one_relations_are_invalidated_by_the_tag_of_the_related_model(): void {
        ModelRepository::setLazyBatching(true);
        $arenaNames = function (): array {
            ModelRepository::clearInstances();
            $names = [];
            foreach (BatchGame::query()->get() as $game) {
                $names[(int) $game->id] = $game->arena?->name;
            }
            return $names;
        };
        $before = $arenaNames();
        DB::update('batch_arenas', ['name' => 'Renamed'], ['id_batch_arena = %i', 2]);
        self::assertSame($before, $arenaNames());

        $this->batchCache->clean([Cache::Tags => ['batch_arenas/2']]);

        $after = $arenaNames();
        self::assertSame('Renamed', $after[3]);
        self::assertSame('Arena 1', $after[1]);
    }
}
