<?php

declare(strict_types=1);

namespace Mocks\Batch;

use Lsr\Orm\Attributes\Factory;
use Lsr\Orm\Attributes\PrimaryKey;
use Lsr\Orm\Model;

#[PrimaryKey('id_batch_city'), Factory(BatchCityFactory::class)]
class BatchCity extends Model
{
    public const string TABLE = 'batch_cities';

    public string $name;
}
