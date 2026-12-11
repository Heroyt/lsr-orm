<?php

declare(strict_types=1);

namespace Mocks\Batch;

use Lsr\Orm\Attributes\PrimaryKey;
use Lsr\Orm\Model;

#[PrimaryKey('id_batch_user')]
class BatchUser extends Model
{
    public const string TABLE = 'batch_users';

    public string $nickname;
}
