<?php

declare(strict_types=1);

namespace TestCases\Models;

use Dibi\Event;
use Lsr\Caching\Cache;
use Lsr\Db\Connection;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use Mocks\Batch\BatchCityFactory;
use Mocks\Batch\BatchGame;
use Mocks\Batch\BatchRegionFactory;

/**
 * Schema and data of the relation batching tests.
 *
 * Regions 1-2, one city, arenas 1-3 and games 1-6:
 *
 * | game | arena | players (score)      | tags    |
 * |------|-------|----------------------|---------|
 * | 1    | 1     | 3: 5, 12, 20         | 1, 2, 3 |
 * | 2    | 1     | 2: 1, 15             | 1       |
 * | 3    | 2     | 0                    |         |
 * | 4    | 2     | 1: 2                 | 2, 3    |
 * | 5    | 3     | 2: 30, 31            | 1       |
 * | 6    | none  | 1: 4                 | 3       |
 */
trait BatchSchema
{
    use DbHelpers;

    private int $selects = 0;

    private const array BATCH_TABLES = [
        'batch_regions'    => 'CREATE TABLE batch_regions (id_batch_region INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name TEXT NOT NULL)',
        'batch_cities'     => 'CREATE TABLE batch_cities (id_batch_city INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name TEXT NOT NULL)',
        'batch_arenas'     => 'CREATE TABLE batch_arenas (id_batch_arena INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name TEXT NOT NULL, id_batch_region INTEGER DEFAULT NULL, id_batch_city INTEGER DEFAULT NULL)',
        'batch_games'      => 'CREATE TABLE batch_games (id_batch_game INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code TEXT NOT NULL, id_batch_arena INTEGER DEFAULT NULL)',
        'batch_users'      => 'CREATE TABLE batch_users (id_batch_user INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, nickname TEXT NOT NULL)',
        'batch_players'    => 'CREATE TABLE batch_players (id_batch_player INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name TEXT NOT NULL, score INTEGER NOT NULL DEFAULT 0, id_batch_game INTEGER NOT NULL, id_batch_user INTEGER DEFAULT NULL)',
        'batch_tags'       => 'CREATE TABLE batch_tags (id_batch_tag INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name TEXT NOT NULL)',
        'batch_games_tags' => 'CREATE TABLE batch_games_tags (id_batch_game INTEGER NOT NULL, id_batch_tag INTEGER NOT NULL, PRIMARY KEY (id_batch_game, id_batch_tag))',
    ];

    /** @var array<string, list<array<string, mixed>>> */
    private const array BATCH_DATA = [
        'batch_regions'    => [
            ['id_batch_region' => 1, 'name' => 'North'],
            ['id_batch_region' => 2, 'name' => 'South'],
        ],
        'batch_cities'     => [
            ['id_batch_city' => 1, 'name' => 'Brno'],
        ],
        'batch_arenas'     => [
            ['id_batch_arena' => 1, 'name' => 'Arena 1', 'id_batch_region' => 1, 'id_batch_city' => 1],
            ['id_batch_arena' => 2, 'name' => 'Arena 2', 'id_batch_region' => 1, 'id_batch_city' => 1],
            ['id_batch_arena' => 3, 'name' => 'Arena 3', 'id_batch_region' => 2, 'id_batch_city' => null],
        ],
        'batch_games'      => [
            ['id_batch_game' => 1, 'code' => 'g1', 'id_batch_arena' => 1],
            ['id_batch_game' => 2, 'code' => 'g2', 'id_batch_arena' => 1],
            ['id_batch_game' => 3, 'code' => 'g3', 'id_batch_arena' => 2],
            ['id_batch_game' => 4, 'code' => 'g4', 'id_batch_arena' => 2],
            ['id_batch_game' => 5, 'code' => 'g5', 'id_batch_arena' => 3],
            ['id_batch_game' => 6, 'code' => 'g6', 'id_batch_arena' => null],
        ],
        'batch_users'      => [
            ['id_batch_user' => 1, 'nickname' => 'alice'],
            ['id_batch_user' => 2, 'nickname' => 'bob'],
        ],
        'batch_players'    => [
            ['id_batch_player' => 1, 'name' => 'p1', 'score' => 5, 'id_batch_game' => 1, 'id_batch_user' => 1],
            ['id_batch_player' => 2, 'name' => 'p2', 'score' => 12, 'id_batch_game' => 1, 'id_batch_user' => 2],
            ['id_batch_player' => 3, 'name' => 'p3', 'score' => 20, 'id_batch_game' => 1, 'id_batch_user' => null],
            ['id_batch_player' => 4, 'name' => 'p4', 'score' => 1, 'id_batch_game' => 2, 'id_batch_user' => 1],
            ['id_batch_player' => 5, 'name' => 'p5', 'score' => 15, 'id_batch_game' => 2, 'id_batch_user' => 1],
            ['id_batch_player' => 6, 'name' => 'p6', 'score' => 2, 'id_batch_game' => 4, 'id_batch_user' => 2],
            ['id_batch_player' => 7, 'name' => 'p7', 'score' => 30, 'id_batch_game' => 5, 'id_batch_user' => 2],
            ['id_batch_player' => 8, 'name' => 'p8', 'score' => 31, 'id_batch_game' => 5, 'id_batch_user' => null],
            ['id_batch_player' => 9, 'name' => 'p9', 'score' => 4, 'id_batch_game' => 6, 'id_batch_user' => 1],
        ],
        'batch_tags'       => [
            ['id_batch_tag' => 1, 'name' => 't1'],
            ['id_batch_tag' => 2, 'name' => 't2'],
            ['id_batch_tag' => 3, 'name' => 't3'],
        ],
        'batch_games_tags' => [
            ['id_batch_game' => 1, 'id_batch_tag' => 1],
            ['id_batch_game' => 1, 'id_batch_tag' => 2],
            ['id_batch_game' => 1, 'id_batch_tag' => 3],
            ['id_batch_game' => 2, 'id_batch_tag' => 1],
            ['id_batch_game' => 4, 'id_batch_tag' => 2],
            ['id_batch_game' => 4, 'id_batch_tag' => 3],
            ['id_batch_game' => 5, 'id_batch_tag' => 1],
            ['id_batch_game' => 6, 'id_batch_tag' => 3],
        ],
    ];

    /**
     * Connect to a fresh SQLite database with the batching schema and count its selects.
     */
    private function initBatchDb(string $name, Cache $cache): void {
        DB::init(
            new Connection(
                $cache,
                $this->mapper,
                [
                    'driver'   => 'sqlite',
                    'database' => ROOT . "tests/tmp/{$name}.db",
                    'prefix'   => '',
                ],
            ),
        );
        $this->clearModelConfigs();
        foreach (self::BATCH_TABLES as $table => $sql) {
            DB::getConnection()->query('DROP TABLE IF EXISTS ' . $table);
            DB::getConnection()->query($sql);
            foreach (self::BATCH_DATA[$table] as $row) {
                DB::insert($table, $row);
            }
        }
        $cache->clean([$cache::All => true]);
        ModelRepository::clearInstances();
        BatchGame::resetCounters();
        BatchRegionFactory::$getByIdCalls = 0;
        BatchRegionFactory::$getByIdsCalls = 0;
        BatchCityFactory::$getByIdCalls = 0;
        $this->selects = 0;
        DB::getConnection()->connection->onEvent[] = function (Event $event): void {
            if ($event->type === Event::SELECT) {
                $this->selects++;
            }
        };
    }

    /**
     * @param  callable(): mixed  $callback
     * @return int Number of select queries that the callback ran
     */
    private function selectsOf(callable $callback): int {
        $before = $this->selects;
        $callback();
        return $this->selects - $before;
    }

    /**
     * Everything the batching can load, as plain data.
     *
     * @param  iterable<BatchGame>  $games
     * @return array<int, array<string, mixed>>
     */
    private function snapshotGames(iterable $games): array {
        $data = [];
        foreach ($games as $game) {
            $data[(int) $game->id] = [
                'arena'    => $game->arena?->name,
                'region'   => $game->arena?->region?->name,
                'players'  => $game->players->map(static fn ($player) => $player->name),
                'users'    => $game->players->map(static fn ($player) => $player->user?->nickname),
                'tags'     => $game->tags->map(static fn ($tag) => $tag->name),
            ];
        }
        return $data;
    }
}
