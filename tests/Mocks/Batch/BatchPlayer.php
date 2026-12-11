<?php

declare(strict_types=1);

namespace Mocks\Batch;

use Lsr\Orm\Attributes\PrimaryKey;
use Lsr\Orm\Attributes\Relations\ManyToOne;
use Lsr\Orm\Model;

#[PrimaryKey('id_batch_player')]
class BatchPlayer extends Model
{
    public const string TABLE = 'batch_players';

    public string $name;
    public int $score = 0;

    #[ManyToOne]
    public BatchGame $game;

    #[ManyToOne]
    public ?BatchUser $user = null;
}
