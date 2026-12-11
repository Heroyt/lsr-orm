<?php

declare(strict_types=1);

namespace Lsr\Orm\Exceptions;

use LogicException;
use Lsr\Orm\Model;
use Lsr\Orm\ModelRepository;

/**
 * A lazy relation would run its own query while lazy loading is prevented.
 *
 * @see ModelRepository::preventLazyLoading()
 */
class LazyLoadingViolationException extends LogicException
{
    /**
     * @param  class-string<Model>  $modelClass
     */
    public function __construct(
        public readonly string $modelClass,
        public readonly string $property,
    ) {
        parent::__construct(
            sprintf(
                'Lazy loading of %s::$%s would issue its own query (N+1). '
                . 'Load it with ModelQuery::with(\'%s\') or enable lazy batching.',
                $modelClass,
                $property,
                $property,
            ),
        );
    }
}
