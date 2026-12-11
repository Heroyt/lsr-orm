<?php

declare(strict_types=1);

namespace Mocks\Batch;

use Lsr\Orm\Attributes\PrimaryKey;
use Lsr\Orm\Model;

#[PrimaryKey('id_batch_tag')]
class BatchTag extends Model
{
    public const string TABLE = 'batch_tags';

    public string $name;
}
