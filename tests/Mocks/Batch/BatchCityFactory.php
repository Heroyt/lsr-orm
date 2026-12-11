<?php

declare(strict_types=1);

namespace Mocks\Batch;

use Lsr\Orm\Interfaces\FactoryInterface;
use Lsr\Orm\Model;

/**
 * A factory without the batch hook.
 *
 * @implements FactoryInterface<Model>
 */
class BatchCityFactory implements FactoryInterface
{
    public static int $getByIdCalls = 0;

    public static function getAll(array $options = []): array {
        return BatchCity::getAll();
    }

    public static function getById(int $id, array $options = []): ?BatchCity {
        self::$getByIdCalls++;
        return BatchCity::get($id);
    }
}
