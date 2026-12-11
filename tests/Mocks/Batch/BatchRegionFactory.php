<?php

declare(strict_types=1);

namespace Mocks\Batch;

use Lsr\Orm\Interfaces\BatchFactoryInterface;
use Lsr\Orm\Model;

/**
 * @implements BatchFactoryInterface<Model>
 */
class BatchRegionFactory implements BatchFactoryInterface
{
    public static int $getByIdCalls = 0;
    public static int $getByIdsCalls = 0;

    public static function getAll(array $options = []): array {
        return BatchRegion::getAll();
    }

    public static function getById(int $id, array $options = []): ?BatchRegion {
        self::$getByIdCalls++;
        return BatchRegion::get($id);
    }

    public static function getByIds(array $ids, array $options = []): array {
        self::$getByIdsCalls++;
        return BatchRegion::query()->where('%n IN %in', BatchRegion::getPrimaryKey(), $ids)->get();
    }
}
