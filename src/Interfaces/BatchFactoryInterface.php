<?php

declare(strict_types=1);

namespace Lsr\Orm\Interfaces;

use Lsr\Orm\Model;

/**
 * Opt-in extension of a model factory that can load many models at once.
 *
 * A model with the `#[Factory]` attribute is normally loaded through {@see FactoryInterface::getById()}, one call
 * per model, so relations that point to it cannot be batched. When the factory class implements this interface,
 * lazy-relation batching and `ModelQuery::with()` load all the related models with one {@see self::getByIds()} call.
 *
 * @template T of Model
 * @extends FactoryInterface<T>
 */
interface BatchFactoryInterface extends FactoryInterface
{
    /**
     * @param  list<int>  $ids  Distinct ids of the requested models
     * @param  array<string, mixed>  $options  The default options of the `#[Factory]` attribute
     *
     * @return array<int, T> Found models keyed by their id. Ids that are not present are loaded by `getById()`.
     */
    public static function getByIds(array $ids, array $options = []): array;
}
