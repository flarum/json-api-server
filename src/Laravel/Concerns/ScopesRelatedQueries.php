<?php

namespace Tobyz\JsonApiServer\Laravel\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Laravel\EloquentResource;
use Tobyz\JsonApiServer\Schema\Field\Relationship;

/**
 * @internal
 */
trait ScopesRelatedQueries
{
    /**
     * @return array<class-string<Model>, EloquentResource>
     */
    private static function relatedResources(Relationship $relationship, Context $context): array
    {
        $resources = [];

        foreach ($relationship->collections as $name) {
            $types = ($context->api->collections[$name] ?? null)?->resources() ?? [];

            foreach ($types as $type) {
                $resource = $context->api->resources[$type] ?? null;

                if ($resource instanceof EloquentResource) {
                    $resources[get_class($resource->newModel($context))] ??= $resource;
                }
            }
        }

        return $resources;
    }

    /**
     * @param array<class-string<Model>, EloquentResource> $resources
     */
    private static function scopeRelatedQuery(
        array $resources,
        Builder $query,
        Context $context,
    ): void {
        if (!$resources) {
            return;
        }

        if ($resource = self::resourceForModel($resources, $query->getModel())) {
            self::applyScope($query, fn() => $resource->scope($query, $context));
        } else {
            // No scope is known for this model, so don't expose any of its rows.
            $query->whereKey([]);
        }
    }

    private static function resourceForModel(array $resources, Model $model): ?EloquentResource
    {
        // The serializer picks the first match too, so a model is scoped by the
        // resource it will be represented by.
        foreach ($resources as $class => $resource) {
            if ($model instanceof $class) {
                return $resource;
            }
        }

        foreach ($resources as $class => $resource) {
            if (is_subclass_of($class, get_class($model))) {
                return $resource;
            }
        }

        return null;
    }

    /**
     * Groups the conditions a scope adds, so that an orWhere() can't bypass the others.
     */
    private static function applyScope(Builder $query, Closure $scope): void
    {
        (fn() => $this->callScope(function () use ($scope) {
            $scope();
        }))->call($query);
    }
}
