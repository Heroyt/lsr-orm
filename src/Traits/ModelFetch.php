<?php

declare(strict_types=1);

namespace Lsr\Orm\Traits;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Dibi\Row;
use Lsr\Db\DB;
use Lsr\Helpers\Tools\Strings;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Lsr\Orm\Attributes\JsonExclude;
use Lsr\Orm\Attributes\NoDB;
use Lsr\Orm\Attributes\Relations\ManyToMany;
use Lsr\Orm\Attributes\Relations\ManyToOne;
use Lsr\Orm\Attributes\Relations\OneToMany;
use Lsr\Orm\Attributes\Relations\OneToOne;
use Lsr\Orm\Attributes\Relations\Translations;
use Lsr\Orm\Attributes\Transform;
use Lsr\Orm\Config\ModelConfig;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Orm\Exceptions\UndefinedPropertyException;
use Lsr\Orm\Exceptions\ValidationException;
use Lsr\Orm\Interfaces\InsertExtendInterface;
use Lsr\Orm\LazyBatch;
use Lsr\Orm\Lifecycle\ModelLifecycleEvent;
use Lsr\Orm\LoadingType;
use Lsr\Orm\Model;
use Lsr\Orm\ModelCollection;
use Lsr\Orm\ModelRepository;
use Lsr\Orm\TranslationCollection;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use RuntimeException;
use Throwable;

/**
 * @phpstan-import-type RelationConfig from ModelConfig
 * @phpstan-import-type PropertyConfig from ModelConfig
 */
trait ModelFetch
{
    /** @var array<string, mixed> */
    #[NoDB, JsonExclude]
    public protected(set) array $originalValues = [];

    /** @var array<string, string> Snake-case column name of each camelCase property name, computed once */
    private static array $snakeCaseColumnNames = [];

    /** @var array<class-string, ReflectionClass<Model>|ReflectionClass<ModelCollection<Model>>> Reflections used to create lazy relation proxies */
    private static array $lazyProxyReflections = [];

    /**
     * Fetch model's data from DB
     *
     * @param  bool  $refresh
     *
     * @throws DirectoryCreationException
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function fetch(bool $refresh = false): void {
        if ( ! isset($this->id) || $this->id <= 0) {
            throw new RuntimeException('Id needs to be set before fetching model\'s data.');
        }
        $querying = $refresh || ! isset($this->row);
        $scope = $querying
            ? ModelRepository::beginLifecycle(
                ModelLifecycleEvent::QUERY,
                ModelLifecycleEvent::FETCH,
                $this::class,
            )
            : null;
        try {
            if ($querying) {
                /** @var Row|null $row */
                $row = DB::select([$this::TABLE, 'a'], '*')
                    ->where('%n = %i', $this::getPrimaryKey(), $this->id)
                    ->cacheTags(...$this->getCacheTags())
                    ->fetch();
                $this->row = $row;
            }
            if ( ! isset($this->row)) {
                throw new ModelNotFoundException(get_class($this) . ' model of ID ' . $this->id . ' was not found.');
            }
            $this->fillFromRow();
        } catch (Throwable $exception) {
            if ($querying) {
                ModelRepository::completeLifecycle(
                    $scope,
                    ModelLifecycleEvent::ERROR,
                    errorType: $exception::class,
                );
            }
            throw $exception;
        }
        if ($querying) {
            ModelRepository::completeLifecycle(
                $scope,
                ModelLifecycleEvent::SUCCESS,
                1,
            );
        }
    }

    /**
     * @return void
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    protected function fillFromRow(): void {
        $scope = ModelRepository::beginLifecycle(
            ModelLifecycleEvent::HYDRATION,
            ModelLifecycleEvent::HYDRATE,
            $this::class,
        );
        try {
            $this->hydrateFromRow();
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
            1,
        );
    }

    private function hydrateFromRow(): void {
        if ( ! isset($this->row)) {
            return;
        }

        $row = $this->row->toArray();
        foreach ($this::getProperties() as $name => $property) {
            if ($property['isExtend']) {
                /** @var class-string<InsertExtendInterface> $class */
                $class = $property['type'];
                $reflection = new ReflectionClass($class);

                $this->$name = $reflection->newLazyProxy(
                    function (InsertExtendInterface $proxy) use ($class, $name) {
                        $data = $this->row !== null ?
                            ($class::parseRow($this->row) ?? $proxy)
                            : $proxy;

                        $this->originalValues[$name] = [];
                        $data->addQueryData($this->originalValues[$name]);

                        return $data;
                    },
                );
                continue;
            }

            if (isset($property['relation'])) {
                $this->processRelation($name, $property['relation'], $property);
                continue;
            }

            if (array_key_exists($name, $row)) {
                $val = $row[$name];
            } else {
                $snakeName = self::$snakeCaseColumnNames[$name] ??= Strings::toSnakeCase($name);
                if ( ! array_key_exists($snakeName, $row)) {
                    // TODO: Maybe throw an exception
                    continue;
                }
                $val = $row[$snakeName];
            }

            if ($property['isPrimaryKey']) {
                assert(is_int($val) || $val === null);
                $this->id = $val;
                continue;
            }

            $this->setProperty($name, $val, $property);
        }
    }


    /**
     * @param  string  $propertyName
     * @param  RelationConfig  $relation
     * @param  PropertyConfig|null  $property
     *
     * @return void
     * @throws ModelNotFoundException
     */
    protected function processRelation(string $propertyName, array $relation, ?array $property = null): void {
        if ( ! isset($property)) {
            $property = $this::getProperties()[$propertyName] ?? null;
            if ( ! isset($property)) {
                throw new UndefinedPropertyException('Undefined property ' . $this::class . '::$' . $propertyName);
            }
        }
        if ($relation['type'] === Translations::class) {
            $this->$propertyName = new TranslationCollection($this, $relation);
            return;
        }


        /** @var class-string<Model> $className */
        $className = $relation['class'];
        $factory = $className::getFactory();

        $foreignKey = $relation['foreignKey'];
        $localKey = $relation['localKey'];

        switch ($relation['type']) {
            case ManyToOne::class:
            case OneToOne::class:
                /** @var int|null $id */
                $id = $this->row?->$localKey;

                $this->originalValues[$propertyName] = $id;

                if ($id !== null) {
                    $this->relationIds[$propertyName] = $id;
                }

                if ($relation['factoryMethod'] !== null) {
                    $method = $relation['factoryMethod'];
                    /**
                     * @return Model|null
                     */
                    $factoryClosure = function () use ($method, $propertyName, $relation, $property) {
                        $batched = $this->resolveLazyRelation($propertyName, $relation, $property);
                        return $batched !== false ? $batched : $this->$method();
                    };
                } else {
                    // Check for nullable relations before constructing the ID-based loader.
                    if ($id === null) {
                        if ( ! $property['allowsNull']) {
                            throw new ValidationException('Cannot assign null to a non nullable relation');
                        }
                        $this->$propertyName = null;
                        break;
                    }
                    /**
                     * @return Model|null
                     * @throws ModelNotFoundException
                     */
                    $factoryClosure = function () use ($factory, $id, $className, $property, $propertyName, $relation) {
                        $batched = $this->resolveLazyRelation(
                            $propertyName,
                            $relation,
                            $property,
                            isset($factory) ? null : $className,
                            $id,
                        );
                        if ($batched instanceof Model) {
                            return $batched;
                        }
                        if ($batched === null) {
                            // The batch did not find the related model
                            if ( ! $property['allowsNull']) {
                                throw new ModelNotFoundException(
                                    $className . ' model of ID ' . $id . ' was not found.',
                                );
                            }
                            return null;
                        }
                        try {
                            return isset($factory) ?
                                $factory->factoryClass::getById($id, $factory->defaultOptions)
                                : $className::get($id);
                        } catch (ModelNotFoundException $e) {
                            if ( ! $property['allowsNull']) {
                                throw $e;
                            }
                        }

                        // Default
                        return null;
                    };
                }

                if ($relation['loadingType'] === LoadingType::LAZY) {
                    $reflection = self::$lazyProxyReflections[$className] ??= new ReflectionClass($className);
                    /** @phpstan-ignore argument.type */
                    $this->$propertyName = $reflection->newLazyProxy($factoryClosure);
                    break;
                }

                // Get the relation
                $this->$propertyName = $factoryClosure();
                break;

            case OneToMany::class:
                $id = $this->id;
                /** @var class-string<ModelCollection<Model>> $collectionClass */ // @phpstan-ignore varTag.nativeType
                $collectionClass = ModelCollection::class;
                if (
                    $property['type'] !== $collectionClass
                    && class_exists($property['type'])
                ) {
                    if ( ! is_subclass_of($property['type'], ModelCollection::class)) {
                        throw new RuntimeException(
                            sprintf(
                                'Invalid property type %s for relation type %s on %s::$%s (must extend %s)',
                                $property['type'],
                                $relation['type'],
                                $this::class,
                                $propertyName,
                                ModelCollection::class,
                            ),
                        );
                    }
                    $collectionClass = $property['type'];
                }

                if ($id === null) {
                    $this->$propertyName = new $collectionClass();
                    $this->originalValues[$propertyName] = [];
                    break;
                }

                if ($relation['factoryMethod'] !== null) {
                    $method = $relation['factoryMethod'];
                    /**
                     * @return ModelCollection<Model>
                     */
                    $factoryClosure = function () use ($method, $propertyName, $relation, $property, $collectionClass) {
                        $batched = $this->resolveLazyRelation($propertyName, $relation, $property);
                        /** @var ModelCollection<Model> $entities */
                        $entities = $batched !== false
                            ? $this->toRelationCollection($batched, $collectionClass)
                            : $this->$method();
                        $this->originalValues[$propertyName] = $entities->map(fn (Model $m) => $m->id);
                        return $entities;
                    };
                } else {
                    /**
                     * @return ModelCollection<Model>
                     */
                    $factoryClosure = function () use ($className, $id, $collectionClass, $foreignKey, $propertyName, $relation, $property) {
                        $batched = $this->resolveLazyRelation($propertyName, $relation, $property);
                        /** @var ModelCollection<Model> $entities */
                        $entities = $batched !== false
                            ? $this->toRelationCollection($batched, $collectionClass)
                            : new $collectionClass(
                                $className::query()
                                    ->where('%n = %i', $foreignKey, $id)
                                    ->cacheTags($this::TABLE . '/' . $this->id . '/relations')
                                    ->get(),
                            );
                        $this->originalValues[$propertyName] = $entities->map(fn (Model $m) => $m->id);
                        return $entities;
                    };
                }

                if ($relation['loadingType'] === LoadingType::LAZY) {
                    /** @phpstan-ignore assign.propertyType (custom collection classes come from the property type) */
                    $reflection = self::$lazyProxyReflections[$collectionClass] ??= new ReflectionClass($collectionClass);
                    /** @phpstan-ignore argument.type */
                    $this->$propertyName = $reflection->newLazyProxy($factoryClosure);
                    break;
                }
                $this->$propertyName = $factoryClosure();
                break;
            case ManyToMany::class:
                $id = $this->id;
                /** @var class-string<ModelCollection<Model>> $collectionClass */  // @phpstan-ignore varTag.nativeType
                $collectionClass = ModelCollection::class;
                if (
                    $property['type'] !== $collectionClass
                    && class_exists($property['type'])
                ) {
                    if ( ! is_subclass_of($property['type'], $collectionClass)) {
                        throw new RuntimeException(
                            sprintf(
                                'Invalid property type %s for relation type %s on %s::$%s (must extend %s)',
                                $property['type'],
                                $relation['type'],
                                $this::class,
                                $propertyName,
                                ModelCollection::class,
                            ),
                        );
                    }
                    $collectionClass = $property['type'];
                }
                if ($id === null) {
                    $this->$propertyName = new $collectionClass();
                    $this->originalValues[$propertyName] = [];
                    break;
                }

                if ($relation['factoryMethod'] !== null) {
                    $method = $relation['factoryMethod'];
                    /**
                     * @return ModelCollection<Model>
                     */
                    $factoryClosure = function () use ($method, $propertyName, $relation, $property, $collectionClass) {
                        $batched = $this->resolveLazyRelation($propertyName, $relation, $property);
                        /** @var ModelCollection<Model> $entities */
                        $entities = $batched !== false
                            ? $this->toRelationCollection($batched, $collectionClass)
                            : $this->$method();
                        $this->originalValues[$propertyName] = $entities->map(fn (Model $m) => $m->id);
                        return $entities;
                    };
                } else {
                    /** @var ManyToMany $attributeClass */
                    $attributeClass = unserialize($relation['instance'], ['allowedClasses' => [ManyToMany::class]]);
                    $connectionQuery = $attributeClass->getConnectionQuery($id, $className, $this);

                    /**
                     * @return ModelCollection<Model>
                     */
                    $factoryClosure = function () use ($className, $collectionClass, $propertyName, $connectionQuery, $relation, $property) {
                        $batched = $this->resolveLazyRelation($propertyName, $relation, $property);
                        /** @var ModelCollection<Model> $entities */
                        $entities = $batched !== false
                            ? $this->toRelationCollection($batched, $collectionClass)
                            : new $collectionClass(
                                $className::query()
                                    ->where('%n IN %sql', $className::getPrimaryKey(), $connectionQuery)
                                    ->cacheTags($this::TABLE . '/' . $this->id . '/relations')
                                    ->get(),
                            );
                        $this->originalValues[$propertyName] = $entities->map(fn (Model $m) => $m->id);
                        return $entities;
                    };
                }

                if ($relation['loadingType'] === LoadingType::LAZY) {
                    $reflection = self::$lazyProxyReflections[$collectionClass] ??= new ReflectionClass($collectionClass);
                    /** @phpstan-ignore argument.type */
                    $this->$propertyName = $reflection->newLazyProxy($factoryClosure);
                    break;
                }
                $this->$propertyName = $factoryClosure();
                break;
        }
    }

    /**
     * Set property value from the database
     *
     * @param  string  $name
     * @param  mixed  $value
     * @param  PropertyConfig|null  $property
     *
     * @return void
     */
    protected function setProperty(string $name, mixed $value, ?array $property = null): void {
        if (empty($property)) {
            $property = $this::getProperties()[$name] ?? null;
            if ( ! isset($property)) {
                throw new UndefinedPropertyException('Undefined property ' . $this::class . '::$' . $name);
            }
        }

        // A declared column type owns the whole conversion of its column
        if ($property['hasColumnType'] ?? false) {
            $columnType = $this::getColumnType($name);
            assert($columnType !== null);
            $value = $this->applyLoadTransforms($name, $columnType->fromDatabase($value, $this), $property);
            $this->$name = $value;
            $this->originalValues[$name] = $value;
            return;
        }

        // Handle null values for nullable properties
        if ($value === null && $property['allowsNull']) {
            $this->$name = null;
            $this->originalValues[$name] = null;
            return;
        }

        if ( ! $property['isBuiltin']) {
            if ($property['isDateTime']) {
                /**
                 * @var class-string<DateTimeInterface> $dateType
                 * @phpstan-ignore varTag.nativeType
                 */
                $dateType = $property['type'] === DateTimeInterface::class ? DateTimeImmutable::class :
                    $property['type'];
                if ($value instanceof DateInterval) {
                    $value = new $dateType($value->format('%H:%i:%s'));
                } elseif ( ! ($value instanceof DateTimeInterface)) {
                    $valueType = gettype($value);
                    $value = match ($valueType) {
                        'integer', 'string' => new $dateType($value),
                        'NULL'  => $property['allowsNull'] ? null : throw new RuntimeException(
                            sprintf(
                                'Cannot assign type "%s" to a non-nullable DateTime property (%s::%s)',
                                $valueType,
                                $this::class,
                                $name,
                            ),
                        ),
                        default => throw new RuntimeException(
                            sprintf(
                                'Cannot assign type "%s" to a DateTime property (%s::%s)',
                                $valueType,
                                $this::class,
                                $name,
                            ),
                        ),
                    };
                }
            }
            if ($property['isEnum']) {
                $enum = $property['type'];
                $value = $enum::tryFrom($value);
            }
        }

        if ($value === null && $property['isBuiltin'] && ! $property['allowsNull']) {
            switch ($property['type']) {
                case 'int':
                    $value = 0;
                    break;
                case 'string':
                    $value = '';
                    break;
                case 'bool':
                    $value = false;
                    break;
            }
        }

        // Type cast for basic types
        if ($property['isBuiltin']) {
            switch ($property['type']) {
                case 'int':
                    assert(is_numeric($value) || $value === null);
                    $value = (int) $value;
                    break;
                case 'float':
                    assert(is_numeric($value));
                    $value = (float) $value;
                    break;
                case 'string':
                    /** @phpstan-ignore cast.string */
                    $value = (string) $value;
                    break;
                case 'bool':
                    $value = (bool) $value;
                    break;
            }
        }

        $value = $this->applyLoadTransforms($name, $value, $property);

        $this->$name = $value;
        $this->originalValues[$name] = $value;
    }

    /**
     * Run the property's transform attributes on a value loaded from the database
     *
     * @param  PropertyConfig  $property
     */
    private function applyLoadTransforms(string $name, mixed $value, array $property): mixed {
        if ( ! ($property['hasTransform'] ?? false)) {
            return $value;
        }
        $propertyReflection = $this::getReflection()->getProperty($name);
        $transformAttributes = $propertyReflection->getAttributes(Transform::class, ReflectionAttribute::IS_INSTANCEOF);
        foreach ($transformAttributes as $attribute) {
            $value = $attribute->newInstance()->transformLoad($value, $this);
        }
        return $value;
    }

    /**
     * @param  non-empty-string  $property
     * @throws ReflectionException
     */
    public function hasChanged(string $property): bool {
        $reflection = new ReflectionClass($this);
        $propertyReflection = $reflection->getProperty($property);
        if ( ! $propertyReflection->isInitialized($this)) {
            return false;
        }

        $currentValue = $propertyReflection->getValue($this);
        if (
            is_object($currentValue)
            && new ReflectionClass(get_class($currentValue))->isUninitializedLazyObject($currentValue)
        ) {
            return false; // Lazy properties are not considered changed
        }
        if ( ! array_key_exists($property, $this->originalValues)) {
            return true; // Property was never set, so it is considered changed
        }

        return $this->checkChange($this->originalValues[$property], $currentValue);
    }

    protected function checkChange(mixed $originalValue, mixed $currentValue): bool {
        // Check for models
        if ($currentValue instanceof Model) {
            if ($originalValue instanceof Model) {
                return $originalValue->id !== $currentValue->id; // Compare IDs for models
            }
            if (is_int($originalValue)) {
                return $originalValue !== $currentValue->id; // Compare ID with integer
            }
            return true; // Original value is not a model, so they are different
        }

        // Check collections
        if ($currentValue instanceof ModelCollection) {
            if ( ! is_array($originalValue) && ! $originalValue instanceof ModelCollection) {
                return true; // Original value is not a collection, so they are different
            }

            if (count($originalValue) !== count($currentValue)) {
                return true; // Collection size has changed
            }

            // Make sure that original value is an array
            if ($originalValue instanceof ModelCollection) {
                $originalValue = $originalValue->toArray();
            }

            // Make sure the original value contains only models or integers
            if ( ! array_all($originalValue, static fn ($m) => $m instanceof Model || is_int($m))) {
                return true; // Original value contains invalid items
            }

            /** @var array<Model|numeric> $originalValue */

            // Compare IDs of models in the collection
            $originalIds = array_map(
                static fn ($m) => $m instanceof Model ? $m->id : (int)$m,
                $originalValue,
            );
            $currentIds = $currentValue->map(fn (Model $m) => $m->id);

            sort($originalIds);
            sort($currentIds);

            return $originalIds !== $currentIds;
        }

        // Check insert extend interfaces
        if ($currentValue instanceof InsertExtendInterface) {
            if ( ! is_array($originalValue) && ! $originalValue instanceof InsertExtendInterface) {
                return true; // Original value is not an extend interface, so they are different
            }
            $currentData = [];
            $currentValue->addQueryData($currentData);
            $originalData = [];
            if (is_array($originalValue)) {
                $originalData = $originalValue;
            } else {
                $originalValue->addQueryData($originalData);
            }
            return $originalData !== $currentData; // Compare query data
        }

        // Check other values
        return $originalValue !== $currentValue;
    }

    /**
     * Id of the model that a to-one relation pointed to when this model was hydrated.
     *
     * @internal Used by relation batching.
     */
    public function getRelationKey(string $property): ?int {
        return $this->relationIds[$property] ?? null;
    }

    /**
     * Assign an already loaded relation value and mark it unchanged.
     *
     * @param  Model|ModelCollection<Model>|null  $value
     * @internal Used by relation batching and `ModelQuery::with()`.
     */
    public function setLoadedRelation(string $property, Model | ModelCollection | null $value): void {
        $this->$property = $value;
        $this->originalValues[$property] = $value instanceof ModelCollection
            ? $value->map(static fn (Model $m) => $m->id)
            : $value?->id;
    }

    /**
     * Serve a lazy relation from the batch of the result set this model was loaded with.
     *
     * Also reports a lazy relation that is going to run its own query when lazy loading is prevented.
     *
     * @param  RelationConfig  $relation
     * @param  PropertyConfig  $property
     * @param  class-string<Model>|null  $targetClass  Class of a to-one target that is loaded by its id,
     *     which needs no query when it is already loaded
     *
     * @return Model|ModelCollection<Model>|array<int, Model>|null|false `false` when the relation has to load itself
     */
    private function resolveLazyRelation(
        string  $propertyName,
        array   $relation,
        array   $property,
        ?string $targetClass = null,
        ?int    $targetId = null,
    ): Model | ModelCollection | array | null | false {
        if ($relation['loadingType'] !== LoadingType::LAZY) {
            return false;
        }
        $batched = LazyBatch::resolve($this, $propertyName, $relation, $property);
        if (
            $batched === false
            && ModelRepository::isPreventingLazyLoading()
            && ! ($targetClass !== null && $targetId !== null && ModelRepository::getInstance($targetClass, $targetId) !== null)
        ) {
            ModelRepository::lazyLoadingViolation($this, $propertyName);
        }
        return $batched;
    }

    /**
     * @param  Model|ModelCollection<Model>|array<int, Model>|null  $batched
     * @param  class-string<ModelCollection<Model>>  $collectionClass
     * @return ModelCollection<Model>
     */
    private function toRelationCollection(Model | ModelCollection | array | null $batched, string $collectionClass): ModelCollection {
        return $batched instanceof ModelCollection ? $batched : new $collectionClass(is_array($batched) ? $batched : []);
    }

    /**
     * Instantiate properties that have the Instantiate attribute
     *
     * Can instantiate only properties that have an installable class as its type.
     *
     * @return void
     */
    protected function instantiateProperties(): void {
        $properties = $this::getProperties();
        foreach ($properties as $propertyName => $property) {
            // If the property does not have the Instantiate attribute - skip
            // If the property already has a value - skip
            if ( ! $property['instantiate'] || isset($this->$propertyName)) {
                continue;
            }
            if (($property['relation']['type'] ?? null) === Translations::class) {
                $this->$propertyName = new TranslationCollection($this, $property['relation']);
                continue;
            }

            // Check type
            if ( ! $property['type']) {
                throw new RuntimeException(
                    'Cannot initialize property ' . static::class . '::' . $propertyName . ' with no type.',
                );
            }
            $className = $property['type'];
            if ($property['isBuiltin'] || ! class_exists($className)) {
                // Built in types are not supported - string, int, float,...
                // Non-built in types can also be interfaces or traits, which is invalid. The type needs to be an instantiable class.
                throw new RuntimeException(
                    'Cannot initialize property ' . static::class . '::' . $propertyName . ' with type ' . $property['type'] . '.',
                );
            }
            $this->$propertyName = new $className();
        }
    }
}
