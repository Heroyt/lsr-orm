<?php

declare(strict_types=1);

namespace Mocks\Batch;

use Lsr\Orm\Attributes\Factory;
use Lsr\Orm\Attributes\PrimaryKey;
use Lsr\Orm\Model;

#[PrimaryKey('id_batch_region'), Factory(BatchRegionFactory::class)]
class BatchRegion extends Model
{
    public const string TABLE = 'batch_regions';

    public string $name;
}
