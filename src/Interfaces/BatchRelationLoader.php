<?php

declare(strict_types=1);

namespace Lsr\Orm\Interfaces;

use Lsr\Orm\Model;
use Lsr\Orm\ModelCollection;

/**
 * Opt-in hook for relations that use a `factoryMethod`, so that they can be batched.
 *
 * A relation with `factoryMethod` is loaded by an arbitrary instance method, which the ORM cannot merge into one
 * query. A model class that implements this interface can load such a relation for many models at once.
 * Lazy-relation batching and `ModelQuery::with()` call {@see self::loadMany()} instead of the factory method of each
 * model. Relations that are not handled here keep loading per model.
 */
interface BatchRelationLoader
{
    /**
     * @param  non-empty-string  $property  Name of the relation property
     * @param  non-empty-list<Model>  $parents  Models of the implementing class (with an id) that need the relation
     *
     * @return array<int, Model|ModelCollection<Model>|array<int, Model>|null>|null Loaded value of every parent keyed
     *     by the parent's id: a model or `null` for a to-one relation, a collection or an array of models keyed by
     *     their id for a to-many relation. A parent without an entry is loaded by its factory method. `null` means
     *     that the property is not handled by this loader.
     */
    public static function loadMany(string $property, array $parents): ?array;
}
