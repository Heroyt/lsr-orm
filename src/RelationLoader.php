<?php

declare(strict_types=1);

namespace Lsr\Orm;

use Lsr\Db\DB;
use Lsr\Orm\Attributes\Relations\ManyToMany;
use Lsr\Orm\Attributes\Relations\ManyToOne;
use Lsr\Orm\Attributes\Relations\OneToMany;
use Lsr\Orm\Attributes\Relations\OneToOne;
use Lsr\Orm\Config\ModelConfig;
use Lsr\Orm\Interfaces\BatchFactoryInterface;
use Lsr\Orm\Interfaces\BatchRelationLoader;

/**
 * Loads one relation for many models with a constant number of queries (the `IN (...)` strategy).
 *
 * Shared by lazy-relation batching ({@see LazyBatch}) and `ModelQuery::with()` ({@see EagerLoader}).
 *
 * @internal
 * @phpstan-import-type RelationConfig from ModelConfig
 * @phpstan-import-type PropertyConfig from ModelConfig
 */
final class RelationLoader
{
    /**
     * @param  RelationConfig  $relation
     * @param  PropertyConfig  $propertyConfig
     * @param  non-empty-list<Model>  $parents  Saved models of one class
     *
     * @return array<int, Model|ModelCollection<Model>|array<int, Model>|null> Loaded value keyed by the parent's id.
     *     A to-one relation has a model or `null` when the related model does not exist. Parents that are not
     *     in the result could not be loaded in a batch and have to load the relation on their own.
     */
    public static function load(
        string $property,
        array  $relation,
        array  $propertyConfig,
        array  $parents,
        bool   $cache = true,
    ): array {
        if ($relation['factoryMethod'] !== null) {
            return self::viaHook($property, $parents);
        }
        return match ($relation['type']) {
            ManyToOne::class, OneToOne::class => self::toOne($property, $relation, $parents, $cache),
            OneToMany::class                  => self::oneToMany($relation, $parents, $cache),
            ManyToMany::class                 => self::manyToMany($relation, $parents, $cache),
            default                           => [],
        };
    }

    /**
     * @param  non-empty-list<Model>  $parents
     * @return array<int, Model|ModelCollection<Model>|array<int, Model>|null>
     */
    private static function viaHook(string $property, array $parents): array {
        $class = $parents[0]::class;
        if ( ! is_subclass_of($class, BatchRelationLoader::class)) {
            return [];
        }
        return $class::loadMany($property, $parents) ?? [];
    }

    /**
     * @param  RelationConfig  $relation
     * @param  non-empty-list<Model>  $parents
     * @return array<int, Model|null>
     */
    private static function toOne(string $property, array $relation, array $parents, bool $cache): array {
        $target = $relation['class'];
        /** @var array<int, int> $keys Related id of each parent id */
        $keys = [];
        foreach ($parents as $parent) {
            $key = $parent->getRelationKey($property);
            if ($key !== null && $parent->id !== null) {
                $keys[$parent->id] = $key;
            }
        }
        if ($keys === []) {
            return [];
        }
        $ids = array_values(array_unique($keys));

        $factory = $target::getFactory();
        /** @var array<int, Model> $found */
        $found = [];
        if ($factory !== null) {
            $factoryClass = $factory->factoryClass;
            if ( ! is_subclass_of($factoryClass, BatchFactoryInterface::class)) {
                return [];
            }
            $found = $factoryClass::getByIds($ids, $factory->defaultOptions);
        } else {
            $missing = array_values(
                array_filter($ids, static fn (int $id) => ModelRepository::getInstance($target, $id) === null),
            );
            if ($missing !== []) {
                $target::query()
                    ->where('%n IN %in', $target::getPrimaryKey(), $missing)
                    ->cacheTags(...array_map(static fn (int $id) => $target::TABLE . '/' . $id, $missing))
                    ->get($cache);
            }
            foreach ($ids as $id) {
                $instance = ModelRepository::getInstance($target, $id);
                if ($instance !== null) {
                    $found[$id] = $instance;
                }
            }
        }

        $values = [];
        foreach ($keys as $parentId => $key) {
            if (isset($found[$key])) {
                $values[$parentId] = $found[$key];
            } elseif ($factory === null) {
                // The related model does not exist
                $values[$parentId] = null;
            }
        }
        return $values;
    }

    /**
     * @param  RelationConfig  $relation
     * @param  non-empty-list<Model>  $parents
     * @return array<int, array<int, Model>>
     */
    private static function oneToMany(array $relation, array $parents, bool $cache): array {
        $ids = self::ids($parents);
        $groups = $relation['class']::query()
            ->where('%n IN %in', $relation['foreignKey'], $ids)
            ->cacheTags(...self::relationTags($parents))
            ->getGrouped($relation['foreignKey'], $cache);
        $values = [];
        foreach ($ids as $id) {
            $values[$id] = $groups[$id] ?? [];
        }
        return $values;
    }

    /**
     * @param  RelationConfig  $relation
     * @param  non-empty-list<Model>  $parents
     * @return array<int, array<int, Model>>
     */
    private static function manyToMany(array $relation, array $parents, bool $cache): array {
        $target = $relation['class'];
        $parentClass = $parents[0]::class;
        $ids = self::ids($parents);
        $tags = self::relationTags($parents);

        $attribute = unserialize($relation['instance'], ['allowedClasses' => [ManyToMany::class]]);
        assert($attribute instanceof ManyToMany);
        $rows = DB::select(
            $attribute->getThroughTableName($target, $parentClass),
            '%n as parent_id, %n as child_id',
            $relation['localKey'],
            $relation['foreignKey'],
        )
            ->where('%n IN %in', $relation['localKey'], $ids)
            ->cacheTags('models', ...$tags)
            ->fetchAll(cache: $cache);

        /** @var array<int, list<int>> $parentsOfChild */
        $parentsOfChild = [];
        foreach ($rows as $row) {
            /** @var int|numeric-string $childId */
            $childId = $row->child_id;
            /** @var int|numeric-string $parentId */
            $parentId = $row->parent_id;
            $parentsOfChild[(int) $childId][] = (int) $parentId;
        }

        $values = array_fill_keys($ids, []);
        if ($parentsOfChild === []) {
            return $values;
        }
        $children = $target::query()
            ->where('%n IN %in', $target::getPrimaryKey(), array_keys($parentsOfChild))
            ->cacheTags(...$tags)
            ->get($cache);
        foreach ($children as $childId => $child) {
            foreach ($parentsOfChild[$childId] ?? [] as $parentId) {
                $values[$parentId][$childId] = $child;
            }
        }
        return $values;
    }

    /**
     * @param  non-empty-list<Model>  $parents
     * @return non-empty-list<int>
     */
    private static function ids(array $parents): array {
        $ids = [];
        foreach ($parents as $parent) {
            assert($parent->id !== null);
            $ids[] = $parent->id;
        }
        return $ids;
    }

    /**
     * The tags that the lookup of a relation of each parent has, so that clearing them invalidates the batch too.
     *
     * @param  non-empty-list<Model>  $parents
     * @return non-empty-list<non-empty-string>
     */
    private static function relationTags(array $parents): array {
        $tags = [];
        foreach ($parents as $parent) {
            $tags[] = $parent::TABLE . '/' . $parent->id . '/relations';
        }
        return $tags;
    }
}
