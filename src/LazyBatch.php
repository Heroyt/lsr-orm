<?php

declare(strict_types=1);

namespace Lsr\Orm;

use Lsr\Orm\Config\ModelConfig;
use ReflectionClass;
use WeakMap;
use WeakReference;

/**
 * Automatic batching of lazy relations.
 *
 * The models hydrated by one `ModelQuery::get()` form a batch. The first lazy relation that is initialized on one
 * of them loads that relation for the whole set with one `IN (...)` query instead of one query per model. The other
 * models then take their value from the batch without a query.
 *
 * The batch holds the models only weakly and loads a relation only for models that still have it uninitialized.
 *
 * @internal
 * @phpstan-import-type RelationConfig from ModelConfig
 * @phpstan-import-type PropertyConfig from ModelConfig
 */
final class LazyBatch
{
    /** Models that are loaded at once at most, to keep `IN` lists and cache tag lists bounded. */
    private const int CHUNK_SIZE = 500;

    /** @var WeakMap<Model, LazyBatch>|null */
    private static ?WeakMap $membership = null;

    /** @var array<class-string, ReflectionClass<object>> */
    private static array $reflections = [];

    /** @var array<class-string<Model>, bool> */
    private static array $explicit = [];

    /** @var array<int, WeakReference<Model>> Members keyed by their id in the order of the result set */
    private array $members = [];

    /** @var array<string, array<int, true>> Ids of the members that were handed to a loader, per property */
    private array $handled = [];

    /** @var array<string, array<int, Model|ModelCollection<Model>|array<int, Model>|null>> Loaded values waiting for their model, per property and model id */
    private array $results = [];

    /**
     * Whether models of the class may be batched: globally enabled or at least one relation asks for it.
     *
     * @param  class-string<Model>  $class
     */
    public static function isPossible(string $class): bool {
        if (ModelRepository::isLazyBatching()) {
            return true;
        }
        return self::$explicit[$class] ??= self::hasBatchedRelation($class);
    }

    /**
     * @param  class-string<Model>  $class
     */
    private static function hasBatchedRelation(string $class): bool {
        foreach ($class::getModelConfig()->properties as $property) {
            if (($property['relation']['batch'] ?? null) === true) {
                return true;
            }
        }
        return false;
    }

    /**
     * Make the models one batch.
     *
     * @param  array<int, Model>  $models  Models of one result set. Models that already are in a batch stay there.
     */
    public static function attach(array $models): void {
        if (count($models) < 2) {
            return;
        }
        if (self::$membership === null) {
            /** @var WeakMap<Model, LazyBatch> $map */
            $map = new WeakMap();
            self::$membership = $map;
        }
        $batch = new self();
        foreach ($models as $model) {
            if ($model->id === null || isset(self::$membership[$model])) {
                continue;
            }
            $batch->members[$model->id] = WeakReference::create($model);
            self::$membership[$model] = $batch;
        }
    }

    /**
     * Value of a lazy relation of a model from the batch of its result set.
     *
     * @param  RelationConfig  $relation
     * @param  PropertyConfig  $propertyConfig
     *
     * @return Model|ModelCollection<Model>|array<int, Model>|null|false `false` if the relation is not batched and has
     *     to load itself. A to-one relation gives `null` when the related model does not exist.
     */
    public static function resolve(Model $model, string $property, array $relation, array $propertyConfig): Model | ModelCollection | array | null | false {
        if (self::$membership === null || ! isset(self::$membership[$model])) {
            return false;
        }
        if ( ! ($relation['batch'] ?? ModelRepository::isLazyBatching())) {
            return false;
        }
        return self::$membership[$model]->loadFor($model, $property, $relation, $propertyConfig);
    }

    /**
     * Whether the value is a lazy object that was not yet initialized.
     */
    public static function isUninitialized(mixed $value): bool {
        return is_object($value)
            && (self::$reflections[$value::class] ??= new ReflectionClass($value))->isUninitializedLazyObject($value);
    }

    /**
     * Initialize a lazy object and get the real instance (or the object itself if it is not lazy).
     */
    public static function initialize(object $value): object {
        return (self::$reflections[$value::class] ??= new ReflectionClass($value))->initializeLazyObject($value);
    }

    /**
     * @param  RelationConfig  $relation
     * @param  PropertyConfig  $propertyConfig
     *
     * @return Model|ModelCollection<Model>|array<int, Model>|null|false
     */
    private function loadFor(Model $trigger, string $property, array $relation, array $propertyConfig): Model | ModelCollection | array | null | false {
        assert($trigger->id !== null);
        $id = $trigger->id;
        if (array_key_exists($id, $this->results[$property] ?? [])) {
            /** @var Model|ModelCollection<Model>|array<int, Model>|null $value */
            $value = $this->results[$property][$id];
            unset($this->results[$property][$id]);
            return $value;
        }
        if (isset($this->handled[$property][$id])) {
            return false;
        }

        // Models that still wait for the relation, in the order of the result set
        $parents = [];
        $position = 0;
        foreach ($this->members as $memberId => $reference) {
            $member = $reference->get();
            if ($member === null) {
                unset($this->members[$memberId]);
                continue;
            }
            if ($memberId === $id) {
                $position = count($parents);
                $parents[] = $member;
                continue;
            }
            if (isset($this->handled[$property][$memberId]) || ! self::isUninitialized($member->$property ?? null)) {
                continue;
            }
            $parents[] = $member;
        }
        if (count($parents) > self::CHUNK_SIZE) {
            $parents = array_slice($parents, intdiv($position, self::CHUNK_SIZE) * self::CHUNK_SIZE, self::CHUNK_SIZE);
        }
        foreach ($parents as $parent) {
            assert($parent->id !== null);
            $this->handled[$property][$parent->id] = true;
        }
        if ($parents === []) {
            return false;
        }

        $values = RelationLoader::load($property, $relation, $propertyConfig, $parents);
        $value = false;
        foreach ($values as $parentId => $parentValue) {
            if ($parentId === $id) {
                $value = $parentValue;
                continue;
            }
            $this->results[$property][$parentId] = $parentValue;
        }
        return $value;
    }
}
