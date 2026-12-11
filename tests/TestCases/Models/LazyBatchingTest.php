<?php

declare(strict_types=1);

namespace TestCases\Models;

use InvalidArgumentException;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\DI\OrmExtension;
use Lsr\Orm\Exceptions\LazyLoadingViolationException;
use Lsr\Orm\Model;
use Lsr\Orm\ModelCollection;
use Lsr\Orm\ModelRepository;
use Mocks\Batch\BatchArena;
use Mocks\Batch\BatchCityFactory;
use Mocks\Batch\BatchGame;
use Mocks\Batch\BatchRegionFactory;
use Nette\Caching\Storages\DevNullStorage;
use Nette\DI\Compiler;
use Nette\DI\ContainerLoader;
use PHPUnit\Framework\TestCase;
use WeakReference;

class LazyBatchingTest extends TestCase
{
    use BatchSchema;

    protected function setUp(): void {
        parent::setUp();
        ModelRepository::setLazyBatching(false);
        ModelRepository::preventLazyLoading(false);
        $this->initBatchDb('dbLazyBatching', new Cache(new DevNullStorage()));
    }

    protected function tearDown(): void {
        ModelRepository::setLazyBatching(false);
        ModelRepository::preventLazyLoading(false);
        ModelRepository::clearInstances();
        $this->cleanupDb();
        parent::tearDown();
    }

    // Without any switch the queries are exactly as before

    public function test_lazy_relations_load_one_query_per_model_by_default(): void {
        $games = BatchGame::query()->get();

        self::assertSame(3, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->arena?->name;
            }
        }), 'one query per distinct arena');
        self::assertSame(6, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->players->count();
            }
        }), 'one query per game');
        self::assertSame(6, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->tags->count();
            }
        }), 'one query per game');
    }

    // Global switch

    public function test_global_switch_batches_to_one_relations(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->get();

        self::assertSame(1, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->arena?->name;
            }
        }));
        self::assertSame('Arena 3', $games[5]->arena?->name);
        self::assertNull($games[6]->arena);
    }

    public function test_global_switch_batches_to_many_relations_keyed_by_id(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->get();

        self::assertSame(1, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->players->count();
            }
        }));
        self::assertSame([1 => 'p1', 2 => 'p2', 3 => 'p3'], $games[1]->players->map(static fn ($p) => $p->name));
        self::assertSame([4 => 'p4', 5 => 'p5'], $games[2]->players->map(static fn ($p) => $p->name));
        self::assertCount(0, $games[3]->players);
        self::assertSame([7 => 'p7', 8 => 'p8'], $games[5]->players->map(static fn ($p) => $p->name));
        self::assertInstanceOf(ModelCollection::class, $games[3]->players);
    }

    public function test_global_switch_batches_many_to_many_relations(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->get();

        self::assertSame(2, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->tags->count();
            }
        }), 'one query for the links, one for the tags');
        self::assertSame([1 => 't1', 2 => 't2', 3 => 't3'], $games[1]->tags->map(static fn ($t) => $t->name));
        self::assertSame([2 => 't2', 3 => 't3'], $games[4]->tags->map(static fn ($t) => $t->name));
        self::assertCount(0, $games[3]->tags);
    }

    public function test_batched_data_is_identical_to_data_loaded_per_model(): void {
        $perModel = $this->snapshotGames(BatchGame::query()->get());
        ModelRepository::clearInstances();
        BatchRegionFactory::$getByIdCalls = 0;

        ModelRepository::setLazyBatching(true);
        $batched = [];
        $batchedSelects = $this->selectsOf(function () use (&$batched): void {
            $batched = $this->snapshotGames(BatchGame::query()->get());
        });

        self::assertSame($perModel, $batched);
        // games, arenas, regions (batch factory), players, users, links and tags
        self::assertSame(7, $batchedSelects);
        self::assertSame(1, BatchRegionFactory::$getByIdsCalls);
        self::assertSame(0, BatchRegionFactory::$getByIdCalls);
    }

    public function test_first_initialization_loads_the_relation_for_the_whole_set(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->get();

        self::assertSame(1, $this->selectsOf(static fn () => $games[1]->players->count()));
        self::assertSame(0, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->players->count();
            }
        }));
    }

    public function test_models_of_a_single_row_result_are_not_batched(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->where('id_batch_game IN %in', [1, 2])->get();
        self::assertCount(2, $games);
        $one = BatchGame::query()->where('id_batch_game = %i', 3)->get();

        self::assertSame(1, $this->selectsOf(static fn () => $one[3]->players->count()));
        self::assertSame(1, $this->selectsOf(static fn () => $games[1]->players->count()));
    }

    // Per relation switch

    public function test_relation_attribute_can_enable_batching_without_the_global_switch(): void {
        $games = BatchGame::query()->get();

        self::assertSame(1, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->batchedArena?->name;
            }
        }));
        ModelRepository::clearInstances();
        $games = BatchGame::query()->get();
        self::assertSame(1, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->batchedPlayers->count();
            }
        }));
        ModelRepository::clearInstances();
        $games = BatchGame::query()->get();
        self::assertSame(3, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->arena?->name;
            }
        }), 'relations without the argument stay unbatched');
    }

    public function test_relation_attribute_can_opt_out_of_the_global_switch(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->get();

        self::assertSame(3, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->soloArena?->name;
            }
        }));
        self::assertSame(6, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->soloPlayers->count();
            }
        }));
    }

    public function test_large_result_sets_are_loaded_in_chunks(): void {
        for ($i = 7; $i <= 1200; $i++) {
            DB::insert('batch_games', ['id_batch_game' => $i, 'code' => 'g' . $i, 'id_batch_arena' => 1]);
        }
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->get();
        self::assertCount(1200, $games);

        self::assertSame(3, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->players->count();
            }
        }), '1200 games in chunks of 500');
        self::assertCount(2, $games[5]->players);
    }

    public function test_batch_does_not_keep_models_alive(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->get();
        $reference = WeakReference::create($games[2]);
        unset($games);
        ModelRepository::clearInstances();
        gc_collect_cycles();

        self::assertNull($reference->get());
    }

    // with()

    public function test_with_loads_nested_relations_with_one_query_per_level(): void {
        $games = [];
        $selects = $this->selectsOf(static function () use (&$games): void {
            $games = BatchGame::query()->with('players.user', 'arena.region', 'tags')->get();
        });
        // games, players, users, arenas, regions (batch factory), links, tags
        self::assertSame(7, $selects);

        $reference = $this->selectsOf(function () use ($games, &$loaded): void {
            $loaded = $this->snapshotGames($games);
        });
        self::assertSame(0, $reference, 'everything was loaded already');

        ModelRepository::clearInstances();
        self::assertSame($this->snapshotGames(BatchGame::query()->get()), $loaded);
    }

    public function test_with_works_for_first(): void {
        $game = null;
        $selects = $this->selectsOf(static function () use (&$game): void {
            $game = BatchGame::query()->where('id_batch_game = %i', 1)->with('players.user')->first();
        });
        self::assertInstanceOf(BatchGame::class, $game);
        self::assertSame(3, $selects);

        self::assertSame(0, $this->selectsOf(static function () use ($game): void {
            foreach ($game->players as $player) {
                $player->user?->nickname;
            }
        }));
        self::assertSame([1 => 'alice', 2 => 'bob', 3 => null], $game->players->map(static fn ($p) => $p->user?->nickname));
    }

    public function test_with_is_independent_of_the_global_switch(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->with('arena')->get();
        self::assertSame(0, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->arena?->name;
            }
        }));
        self::assertSame(6, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->soloPlayers->count();
            }
        }), 'relations that were not requested follow their own batching rules');
    }

    public function test_with_keeps_relations_that_are_already_initialized(): void {
        $games = BatchGame::query()->get();
        $players = $games[1]->players;
        $players->count();

        $again = BatchGame::query()->with('players')->get();

        self::assertSame($games[1], $again[1]);
        self::assertSame($players, $again[1]->players);
        self::assertCount(2, $again[2]->players);
    }

    public function test_with_marks_loaded_relations_as_unchanged(): void {
        $games = BatchGame::query()->with('arena', 'players', 'tags')->get();

        self::assertFalse($games[1]->hasChanged('arena'));
        self::assertFalse($games[1]->hasChanged('players'));
        self::assertFalse($games[1]->hasChanged('tags'));
    }

    public function test_with_sets_a_missing_nullable_target_to_null(): void {
        DB::insert('batch_games', ['id_batch_game' => 7, 'code' => 'g7', 'id_batch_arena' => 99]);

        $games = BatchGame::query()->where('id_batch_game = %i', 7)->with('arena')->get();

        self::assertNull($games[7]->arena);
    }

    public function test_with_rejects_unknown_paths(): void {
        $this->expectException(InvalidArgumentException::class);
        BatchGame::query()->with('code');
    }

    public function test_with_rejects_unknown_nested_paths(): void {
        $this->expectException(InvalidArgumentException::class);
        BatchGame::query()->with('players.nothing')->get();
    }

    // Factory relations

    public function test_batch_factory_loads_related_models_at_once(): void {
        ModelRepository::setLazyBatching(true);
        $arenas = BatchArena::query()->get();

        self::assertSame(1, $this->selectsOf(static function () use ($arenas): void {
            foreach ($arenas as $arena) {
                $arena->region?->name;
            }
        }));
        self::assertSame(1, BatchRegionFactory::$getByIdsCalls);
        self::assertSame(0, BatchRegionFactory::$getByIdCalls);
        self::assertSame('South', $arenas[3]->region?->name);
    }

    public function test_factory_without_the_batch_hook_loads_per_model(): void {
        ModelRepository::setLazyBatching(true);
        $arenas = BatchArena::query()->get();
        foreach ($arenas as $arena) {
            $arena->city?->name;
        }

        self::assertSame(2, BatchCityFactory::$getByIdCalls);
        self::assertSame('Brno', $arenas[1]->city?->name);
    }

    public function test_with_uses_the_batch_factory_and_loads_other_factories_per_model(): void {
        $arenas = BatchArena::query()->with('region', 'city')->get();

        self::assertSame(1, BatchRegionFactory::$getByIdsCalls);
        self::assertSame(0, BatchRegionFactory::$getByIdCalls);
        self::assertSame(2, BatchCityFactory::$getByIdCalls);
        self::assertSame('Brno', $arenas[2]->city?->name);
        self::assertNull($arenas[3]->city);
    }

    public function test_relation_loader_hook_batches_factory_method_relations(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->get();

        self::assertSame(1, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->topPlayers->count();
            }
        }));
        self::assertSame(['topPlayers'], BatchGame::$loadManyCalls);
        self::assertSame(0, BatchGame::$findTopPlayersCalls);
        self::assertSame([2 => 'p2', 3 => 'p3'], $games[1]->topPlayers->map(static fn ($p) => $p->name));
        self::assertCount(0, $games[3]->topPlayers);
    }

    public function test_factory_method_relations_without_the_hook_load_per_model(): void {
        ModelRepository::setLazyBatching(true);
        $games = BatchGame::query()->get();
        foreach ($games as $game) {
            $game->otherPlayers->count();
        }

        self::assertSame(['otherPlayers'], BatchGame::$loadManyCalls, 'the hook is asked once');
        self::assertSame(6, BatchGame::$findOtherPlayersCalls);
        self::assertSame([1 => 'p1'], $games[1]->otherPlayers->map(static fn ($p) => $p->name));
    }

    public function test_factory_method_relations_stay_per_model_without_batching(): void {
        $games = BatchGame::query()->get();
        foreach ($games as $game) {
            $game->topPlayers->count();
        }

        self::assertSame([], BatchGame::$loadManyCalls);
        self::assertSame(6, BatchGame::$findTopPlayersCalls);
    }

    public function test_with_uses_the_relation_loader_hook(): void {
        $games = BatchGame::query()->with('topPlayers')->get();

        self::assertSame(['topPlayers'], BatchGame::$loadManyCalls);
        self::assertSame(0, BatchGame::$findTopPlayersCalls);
        self::assertSame([2 => 'p2', 3 => 'p3'], $games[1]->topPlayers->map(static fn ($p) => $p->name));
    }

    public function test_with_loads_factory_method_relations_per_model_without_the_hook(): void {
        $games = BatchGame::query()->with('otherPlayers')->get();

        self::assertSame(6, BatchGame::$findOtherPlayersCalls);
        self::assertSame(0, $this->selectsOf(static function () use ($games): void {
            foreach ($games as $game) {
                $game->otherPlayers->count();
            }
        }));
    }

    // Lazy loading detector

    public function test_prevented_lazy_loading_throws_for_a_relation_that_needs_its_own_query(): void {
        ModelRepository::preventLazyLoading();

        $game = BatchGame::get(1);
        try {
            $game->arena?->name;
            self::fail('Lazy loading should have been prevented.');
        } catch (LazyLoadingViolationException $e) {
            self::assertSame(BatchGame::class, $e->modelClass);
            self::assertSame('arena', $e->property);
        }
        $this->expectException(LazyLoadingViolationException::class);
        $game->players->count();
    }

    public function test_prevented_lazy_loading_allows_batches_and_with(): void {
        ModelRepository::preventLazyLoading();

        $withed = BatchGame::query()->with('players.user')->get();
        foreach ($withed as $game) {
            foreach ($game->players as $player) {
                $player->user?->nickname;
            }
        }

        ModelRepository::clearInstances();
        ModelRepository::setLazyBatching(true);
        foreach (BatchGame::query()->get() as $game) {
            $game->arena?->name;
            $game->tags->count();
        }
        self::assertTrue(ModelRepository::isPreventingLazyLoading());
    }

    public function test_prevented_lazy_loading_throws_for_a_set_without_batching(): void {
        ModelRepository::preventLazyLoading();
        $games = BatchGame::query()->get();

        $this->expectException(LazyLoadingViolationException::class);
        $games[1]->players->count();
    }

    public function test_prevented_lazy_loading_throws_for_a_relation_that_opted_out_of_batching(): void {
        ModelRepository::setLazyBatching(true);
        ModelRepository::preventLazyLoading();
        $games = BatchGame::query()->get();

        $this->expectException(LazyLoadingViolationException::class);
        $games[1]->soloPlayers->count();
    }

    public function test_prevented_lazy_loading_allows_a_model_that_is_already_loaded(): void {
        BatchArena::get(1);
        ModelRepository::preventLazyLoading();

        self::assertSame('Arena 1', BatchGame::get(1)->arena?->name);
    }

    public function test_prevented_lazy_loading_can_be_reported_instead_of_thrown(): void {
        $seen = [];
        ModelRepository::preventLazyLoading(true, static function (Model $model, string $property) use (&$seen): void {
            $seen[] = [$model::class, $property];
        });

        $game = BatchGame::get(1);

        self::assertSame('Arena 1', $game->arena?->name);
        self::assertSame([[BatchGame::class, 'arena']], $seen);
    }

    public function test_lazy_loading_is_allowed_again_when_prevention_is_turned_off(): void {
        ModelRepository::preventLazyLoading();
        ModelRepository::preventLazyLoading(false);

        self::assertSame('Arena 1', BatchGame::get(1)->arena?->name);
    }

    // Configuration

    public function test_di_extension_configures_lazy_batching(): void {
        $directory = ROOT . 'tests/tmp/batching-di';
        if ( ! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        foreach ([false, true] as $enabled) {
            ModelRepository::setLazyBatching( ! $enabled);
            $loader = new ContainerLoader($directory, true);
            $class = $loader->load(static function (Compiler $compiler) use ($enabled): void {
                $compiler->addExtension('orm', new OrmExtension());
                $compiler->addConfig(['orm' => ['commands' => false, 'lazyBatching' => $enabled]]);
            }, 'lazy-batching-' . ($enabled ? 'on' : 'off'));
            $container = new $class();
            $container->initialize();

            self::assertSame($enabled, ModelRepository::isLazyBatching());
        }
    }

    public function test_lazy_batching_is_off_by_default_in_di(): void {
        $directory = ROOT . 'tests/tmp/batching-di';
        if ( ! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        ModelRepository::setLazyBatching(true);
        $loader = new ContainerLoader($directory, true);
        $class = $loader->load(static function (Compiler $compiler): void {
            $compiler->addExtension('orm', new OrmExtension());
            $compiler->addConfig(['orm' => ['commands' => false]]);
        }, 'lazy-batching-default');
        $container = new $class();
        $container->initialize();

        self::assertFalse(ModelRepository::isLazyBatching());
    }
}
