<?php

declare(strict_types=1);

namespace Mocks\Batch;

use Lsr\Orm\Attributes\PrimaryKey;
use Lsr\Orm\Attributes\Relations\ManyToMany;
use Lsr\Orm\Attributes\Relations\ManyToOne;
use Lsr\Orm\Attributes\Relations\OneToMany;
use Lsr\Orm\Interfaces\BatchRelationLoader;
use Lsr\Orm\Model;
use Lsr\Orm\ModelCollection;

#[PrimaryKey('id_batch_game')]
class BatchGame extends Model implements BatchRelationLoader
{
    public const string TABLE = 'batch_games';

    public static int $findTopPlayersCalls = 0;
    public static int $findOtherPlayersCalls = 0;
    /** @var list<string> */
    public static array $loadManyCalls = [];

    public string $code;

    #[ManyToOne]
    public ?BatchArena $arena = null;

    /** Same column as $arena, batched even when the global switch is off */
    #[ManyToOne(localKey: 'id_batch_arena', batch: true)]
    public ?BatchArena $batchedArena = null;

    /** Same column as $arena, never batched */
    #[ManyToOne(localKey: 'id_batch_arena', batch: false)]
    public ?BatchArena $soloArena = null;

    /** @var ModelCollection<BatchPlayer> */
    #[OneToMany(class: BatchPlayer::class)]
    public ModelCollection $players;

    /** @var ModelCollection<BatchPlayer> */
    #[OneToMany(class: BatchPlayer::class, batch: true)]
    public ModelCollection $batchedPlayers;

    /** @var ModelCollection<BatchPlayer> */
    #[OneToMany(class: BatchPlayer::class, batch: false)]
    public ModelCollection $soloPlayers;

    /** @var ModelCollection<BatchTag> */
    #[ManyToMany('batch_games_tags', class: BatchTag::class)]
    public ModelCollection $tags;

    /** @var ModelCollection<BatchPlayer> Factory method relation with the batch hook */
    #[OneToMany(class: BatchPlayer::class, factoryMethod: 'findTopPlayers')]
    public ModelCollection $topPlayers;

    /** @var ModelCollection<BatchPlayer> Factory method relation that the batch hook does not handle */
    #[OneToMany(class: BatchPlayer::class, factoryMethod: 'findOtherPlayers')]
    public ModelCollection $otherPlayers;

    public static function resetCounters(): void {
        self::$findTopPlayersCalls = 0;
        self::$findOtherPlayersCalls = 0;
        self::$loadManyCalls = [];
    }

    /**
     * @return ModelCollection<BatchPlayer>
     */
    public function findTopPlayers(): ModelCollection {
        self::$findTopPlayersCalls++;
        /** @var array<int, BatchPlayer> $players */
        $players = BatchPlayer::query()->where('id_batch_game = %i AND score >= 10', $this->id)->get();
        return new ModelCollection($players);
    }

    /**
     * @return ModelCollection<BatchPlayer>
     */
    public function findOtherPlayers(): ModelCollection {
        self::$findOtherPlayersCalls++;
        /** @var array<int, BatchPlayer> $players */
        $players = BatchPlayer::query()->where('id_batch_game = %i AND score < 10', $this->id)->get();
        return new ModelCollection($players);
    }

    public static function loadMany(string $property, array $parents): ?array {
        self::$loadManyCalls[] = $property;
        if ($property !== 'topPlayers') {
            return null;
        }
        $ids = array_map(static fn (Model $game): int => (int) $game->id, $parents);
        $values = array_fill_keys($ids, []);
        foreach (BatchPlayer::query()->where('id_batch_game IN %in AND score >= 10', $ids)->get() as $player) {
            $values[(int) $player->getRelationKey('game')][(int) $player->id] = $player;
        }
        return $values;
    }
}
