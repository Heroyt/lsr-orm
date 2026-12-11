<?php

declare(strict_types=1);

/**
 * @author Tomáš Vojík <xvojik00@stud.fit.vutbr.cz>, <vojik@wboy.cz>
 */

namespace Lsr\Orm;

use InvalidArgumentException;
use Lsr\Db\DB;
use Lsr\Db\Dibi\Fluent;
use Lsr\Orm\Attributes\Relations\Translations;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Orm\Exceptions\ValidationException;
use Lsr\Orm\Interfaces\LoadedModel;
use Lsr\Orm\Lifecycle\ModelLifecycleEvent;
use Throwable;

/**
 * @template T of Model
 */
class ModelQuery
{
    protected Fluent $query;

    /** @var array<string, list<string>> */
    private array $translationLocales = [];

    /** @var list<string> Relation paths to load together with the models */
    private array $with = [];

    /**
     * Eager-load relations of the queried models, one query per relation level.
     *
     * Paths may be nested with dots, e.g. `'players.user'`. Works for `get()` and `first()`, independently of the
     * lazy batching switch. Relations that are already loaded are kept as they are.
     *
     * @param  non-empty-string  ...$paths  Relation property names, optionally nested (`players.user`)
     * @return $this
     */
    public function with(string ...$paths): static {
        $properties = $this->className::getModelConfig()->properties;
        foreach ($paths as $path) {
            $segments = explode('.', $path);
            $relation = $properties[$segments[0]]['relation'] ?? null;
            if ($relation === null || $relation['type'] === Translations::class) {
                throw new InvalidArgumentException(
                    $this->className . '::$' . $segments[0] . ' is not a relation that can be loaded with with().',
                );
            }
            if (in_array('', $segments, true)) {
                throw new InvalidArgumentException('Invalid relation path "' . $path . '".');
            }
            $this->with[] = $path;
        }
        return $this;
    }

    /**
     * Preload a locale-keyed relation without changing parent filtering or pagination.
     *
     * @param list<string> $locales
     * @return $this
     */
    public function withTranslations(array $locales, string $property = 'translations'): static {
        TranslationCollection::validateLocales($locales);
        $relation = $this->className::getModelConfig()->properties[$property]['relation'] ?? null;
        if (($relation['type'] ?? null) !== Translations::class) {
            throw new InvalidArgumentException('The requested property is not a Translations relation.');
        }
        $this->translationLocales[$property] = array_values(array_unique([
            ...($this->translationLocales[$property] ?? []),
            ...$locales,
        ]));
        return $this;
    }

    /** @param array<int, T&LoadedModel> $models */
    private function preloadTranslations(array $models): void {
        foreach ($this->translationLocales as $property => $locales) {
            $collections = [];
            foreach ($models as $model) {
                $collection = $model->$property;
                assert($collection instanceof TranslationCollection);
                $collections[] = $collection;
            }
            TranslationCollection::preload($collections, $locales);
        }
    }

    /**
     * @param  class-string<T>  $className
     */
    public function __construct(
        protected string $className,
    ) {
        $this->query = DB::select([$this->className::TABLE, 'a'], 'a.*')
            ->cacheTags(
                'models',
                $this->className::TABLE,
                $this->className::TABLE . '/query',
                ...$this->className::CACHE_TAGS,
            );
    }

    /**
     * @param  non-empty-string  ...$tags
     * @return $this
     */
    public function cacheTags(string ...$tags): static {
        $this->query->cacheTags(...$tags);
        return $this;
    }

    /**
     * @param  mixed  ...$cond
     *
     * @return $this
     */
    public function where(...$cond): ModelQuery {
        $this->query->where(...$cond);
        return $this;
    }

    /**
     * @param  int  $limit
     *
     * @return $this
     */
    public function limit(int $limit): ModelQuery {
        $this->query->limit($limit);
        return $this;
    }

    /**
     * @param  int  $offset
     *
     * @return $this
     */
    public function offset(int $offset): ModelQuery {
        $this->query->offset($offset);
        return $this;
    }

    /**
     * @param  mixed  ...$table
     *
     * @return $this
     */
    public function join(...$table): ModelQuery {
        $this->query->join(...$table);
        return $this;
    }

    /**
     * @param  mixed  ...$table
     *
     * @return $this
     */
    public function leftJoin(...$table): ModelQuery {
        $this->query->leftJoin(...$table);
        return $this;
    }

    /**
     * @param  mixed  ...$table
     *
     * @return $this
     */
    public function rightJoin(...$table): ModelQuery {
        $this->query->rightJoin(...$table);
        return $this;
    }

    /**
     * @param  mixed  ...$cond
     *
     * @return $this
     */
    public function on(...$cond): ModelQuery {
        $this->query->on(...$cond);
        return $this;
    }

    /**
     * @return $this
     */
    public function asc(): ModelQuery {
        $this->query->asc();
        return $this;
    }

    /**
     * @return $this
     */
    public function desc(): ModelQuery {
        $this->query->desc();
        return $this;
    }

    /**
     * @param  mixed  ...$field
     *
     * @return $this
     */
    public function orderBy(...$field): ModelQuery {
        $this->query->orderBy(...$field);
        return $this;
    }

    public function count(bool $cache = true): int {
        $scope = ModelRepository::beginLifecycle(
            ModelLifecycleEvent::QUERY,
            ModelLifecycleEvent::COUNT,
            $this->className,
        );
        try {
            $count = $this->query->count(cache: $cache);
        } catch (Throwable $exception) {
            ModelRepository::completeLifecycle(
                $scope,
                ModelLifecycleEvent::ERROR,
                errorType: $exception::class,
            );
            throw $exception;
        }
        ModelRepository::completeLifecycle(
            $scope,
            ModelLifecycleEvent::SUCCESS,
            $count,
        );
        return $count;
    }

    /**
     * @return (T&LoadedModel)|null
     */
    public function first(bool $cache = true): ?Model {
        $scope = ModelRepository::beginLifecycle(
            ModelLifecycleEvent::QUERY,
            ModelLifecycleEvent::FIRST,
            $this->className,
        );
        try {
            $row = $this->query->fetch(cache: $cache);
            if ( ! isset($row)) {
                $model = null;
            } else {
                /** @var class-string<T&LoadedModel> $className */
                $className = $this->className;
                $model = new $className($row->{$this->className::getPrimaryKey()}, $row);
                $this->preloadTranslations([$model]);
                if ($this->with !== []) {
                    EagerLoader::load([$model], $this->with, $cache);
                }
            }
        } catch (Throwable $exception) {
            ModelRepository::completeLifecycle(
                $scope,
                ModelLifecycleEvent::ERROR,
                errorType: $exception::class,
            );
            throw $exception;
        }
        ModelRepository::completeLifecycle(
            $scope,
            ModelLifecycleEvent::SUCCESS,
            $model === null ? 0 : 1,
        );
        return $model;
    }

    /**
     * @return array<int,T&LoadedModel>
     * @throws ValidationException
     */
    public function get(bool $cache = true): array {
        return $this->fetchModels($cache)[0];
    }

    /**
     * Get the models grouped by the value of a column of the queried table.
     *
     * @param  string  $column  Column of the queried table, e.g. a foreign key
     *
     * @return array<int|string, array<int, T&LoadedModel>> Models keyed by the column value and then by their id
     * @throws ValidationException
     * @internal Used by relation batching.
     */
    public function getGrouped(string $column, bool $cache = true): array {
        return $this->fetchModels($cache, $column)[1];
    }

    /**
     * @param  string|null  $groupBy
     * @return array{0: array<int, T&LoadedModel>, 1: array<int|string, array<int, T&LoadedModel>>}
     */
    private function fetchModels(bool $cache, ?string $groupBy = null): array {
        $scope = ModelRepository::beginLifecycle(
            ModelLifecycleEvent::QUERY,
            ModelLifecycleEvent::GET,
            $this->className,
        );
        try {
            $pk = $this->className::getPrimaryKey();
            $rows = $this->query->fetchAll(cache: $cache);
            /** @var class-string<T&LoadedModel> $className */
            $className = $this->className;
            /** @var array<int, T&LoadedModel> $models */
            $models = [];
            /** @var array<int|string, array<int, T&LoadedModel>> $groups */
            $groups = [];
            foreach ($rows as $row) {
                assert(is_int($row->$pk));
                try {
                    $model = $className::get($row->$pk, $row);
                    $models[$row->{$pk}] = $model;
                    if ($groupBy !== null) {
                        $key = $row->$groupBy;
                        assert(is_int($key) || is_string($key));
                        $groups[$key][$row->{$pk}] = $model;
                    }
                } catch (ModelNotFoundException) {
                }
            }
            if (LazyBatch::isPossible($className)) {
                LazyBatch::attach($models);
            }
            $this->preloadTranslations($models);
            if ($this->with !== []) {
                EagerLoader::load(array_values($models), $this->with, $cache);
            }
        } catch (Throwable $exception) {
            ModelRepository::completeLifecycle(
                $scope,
                ModelLifecycleEvent::ERROR,
                errorType: $exception::class,
            );
            throw $exception;
        }
        ModelRepository::completeLifecycle(
            $scope,
            ModelLifecycleEvent::SUCCESS,
            count($models),
        );
        return [$models, $groups];
    }
}
