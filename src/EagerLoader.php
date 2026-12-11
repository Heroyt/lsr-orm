<?php

declare(strict_types=1);

namespace Lsr\Orm;

use InvalidArgumentException;
use Lsr\Orm\Attributes\Relations\ManyToMany;
use Lsr\Orm\Attributes\Relations\OneToMany;
use Lsr\Orm\Attributes\Relations\Translations;
use Lsr\Orm\Config\ModelConfig;

/**
 * Loads relations of models up front for `ModelQuery::with()`: one query per relation and level.
 *
 * Relations that are already loaded (eager relations, or lazy ones that were initialized) are kept untouched.
 * Relations that cannot be batched (a factory method or `#[Factory]` without a batch hook) are loaded per model.
 *
 * @internal
 * @phpstan-import-type RelationConfig from ModelConfig
 * @phpstan-import-type PropertyConfig from ModelConfig
 */
final class EagerLoader
{
    /**
     * @param  list<Model>  $models  Models of one class
     * @param  list<string>  $paths  Relation paths, nested ones separated by dots, e.g. `players.user`
     */
    public static function load(array $models, array $paths, bool $cache = true): void {
        $tree = [];
        foreach ($paths as $path) {
            $tree = self::addPath($tree, explode('.', $path));
        }
        self::loadTree($models, $tree, $cache);
    }

    /**
     * @param  array<string, array<mixed>>  $tree
     * @param  list<string>  $segments
     * @return array<string, array<mixed>>
     */
    private static function addPath(array $tree, array $segments): array {
        $segment = array_shift($segments);
        if ($segment === null) {
            return $tree;
        }
        /** @var array<string, array<mixed>> $children */
        $children = $tree[$segment] ?? [];
        $tree[$segment] = self::addPath($children, $segments);
        return $tree;
    }

    /**
     * @param  list<Model>  $models
     * @param  array<string, array<mixed>>  $tree
     */
    private static function loadTree(array $models, array $tree, bool $cache): void {
        /** @var array<class-string<Model>, non-empty-list<Model>> $byClass */
        $byClass = [];
        foreach ($models as $model) {
            if ($model->id !== null) {
                $byClass[$model::class][] = $model;
            }
        }
        foreach ($byClass as $class => $classModels) {
            $properties = $class::getModelConfig()->properties;
            foreach ($tree as $property => $children) {
                $propertyConfig = $properties[$property] ?? null;
                $relation = $propertyConfig['relation'] ?? null;
                if ($propertyConfig === null || $relation === null || $relation['type'] === Translations::class) {
                    throw new InvalidArgumentException($class . '::$' . $property . ' is not a relation that can be loaded with with().');
                }
                /** @var array<array<mixed>> $children */
                $related = self::loadRelation($classModels, (string) $property, $relation, $propertyConfig, $cache);
                if ($children !== [] && $related !== []) {
                    /** @var array<string, array<mixed>> $children */
                    self::loadTree($related, $children, $cache);
                }
            }
        }
    }

    /**
     * @param  non-empty-list<Model>  $models
     * @param  RelationConfig  $relation
     * @param  PropertyConfig  $propertyConfig
     *
     * @return list<Model> The related models of all the models
     */
    private static function loadRelation(array $models, string $property, array $relation, array $propertyConfig, bool $cache): array {
        /** @var array<int, Model> $related */
        $related = [];
        /** @var list<Model> $pending */
        $pending = [];
        foreach ($models as $model) {
            $value = $model->$property ?? null;
            if (self::isUninitialized($value)) {
                $pending[] = $model;
            } else {
                self::collect($value, $related);
            }
        }

        if ($pending !== []) {
            $values = RelationLoader::load($property, $relation, $propertyConfig, $pending, $cache);
            $toMany = $relation['type'] === OneToMany::class || $relation['type'] === ManyToMany::class;
            foreach ($pending as $model) {
                assert($model->id !== null);
                if ( ! array_key_exists($model->id, $values)) {
                    // Could not be batched: load it on its own
                    $value = $model->$property;
                    self::collect(is_object($value) ? LazyBatch::initialize($value) : $value, $related);
                    continue;
                }
                $value = $values[$model->id];
                if ($toMany) {
                    $value = self::toCollection($value, $propertyConfig['type']);
                } elseif ($value === null && ! $propertyConfig['allowsNull']) {
                    // The related model does not exist: keep failing lazily, as without with()
                    continue;
                }
                assert($value instanceof Model || $value instanceof ModelCollection || $value === null);
                $model->setLoadedRelation($property, $value);
                self::collect($value, $related);
            }
        }
        return array_values($related);
    }

    private static function isUninitialized(mixed $value): bool {
        return LazyBatch::isUninitialized($value);
    }

    /**
     * @param  array<int, Model>|ModelCollection<Model>|Model|null  $value
     * @param  class-string|string  $propertyType
     * @return ModelCollection<Model>
     */
    private static function toCollection(mixed $value, string $propertyType): ModelCollection {
        if ($value instanceof ModelCollection) {
            return $value;
        }
        /** @var class-string<ModelCollection<Model>> $class */
        $class = is_subclass_of($propertyType, ModelCollection::class) ? $propertyType : ModelCollection::class;
        return new $class(is_array($value) ? $value : []);
    }

    /**
     * @param  array<int, Model>  $related  Collected models keyed by the object id
     */
    private static function collect(mixed $value, array &$related): void {
        if ($value instanceof Model) {
            $related[spl_object_id($value)] = $value;
        } elseif ($value instanceof ModelCollection) {
            foreach ($value->models as $model) {
                $related[spl_object_id($model)] = $model;
            }
        }
    }
}
