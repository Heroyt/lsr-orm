<?php

declare(strict_types=1);

namespace Mocks\Batch;

use Lsr\Orm\Attributes\PrimaryKey;
use Lsr\Orm\Attributes\Relations\ManyToOne;
use Lsr\Orm\Attributes\Relations\OneToMany;
use Lsr\Orm\Model;
use Lsr\Orm\ModelCollection;

#[PrimaryKey('id_batch_arena')]
class BatchArena extends Model
{
    public const string TABLE = 'batch_arenas';

    public string $name;

    /** Target with a batch-capable factory */
    #[ManyToOne]
    public ?BatchRegion $region = null;

    /** Target with a factory without the batch hook */
    #[ManyToOne]
    public ?BatchCity $city = null;

    /** @var ModelCollection<BatchGame> */
    #[OneToMany(class: BatchGame::class)]
    public ModelCollection $games;
}
