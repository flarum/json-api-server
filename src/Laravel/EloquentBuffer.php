<?php

namespace Tobyz\JsonApiServer\Laravel;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Laravel\Concerns\ScopesRelatedQueries;
use Tobyz\JsonApiServer\Laravel\Field\ToMany;
use Tobyz\JsonApiServer\Laravel\Field\ToOne;
use Tobyz\JsonApiServer\Schema\Field\Relationship;

abstract class EloquentBuffer
{
    use ScopesRelatedQueries;

    private static array $buffer = [];

    public static function add(Model $model, string $relationName): void
    {
        static::$buffer[get_class($model)][$relationName][] = $model;
    }

    public static function load(
        Model $model,
        string $relationName,
        Relationship $relationship,
        Context $context,
    ): void {
        if (!($models = static::$buffer[get_class($model)][$relationName] ?? null)) {
            return;
        }

        Collection::make($models)->load([
            $relationName => function ($relation) use (
                $model,
                $relationName,
                $relationship,
                $context,
            ) {
                $resources = self::relatedResources($relationship, $context);

                $applyRelationshipScope = function () use ($relationship, $relation, $context) {
                    if (
                        ($relationship instanceof ToMany || $relationship instanceof ToOne) &&
                        $relationship->scope
                    ) {
                        self::applyScope(
                            $relation->getQuery(),
                            fn() => ($relationship->scope)($relation, $context),
                        );
                    }
                };

                if ($relation instanceof MorphTo) {
                    // MorphTo copies its conditions to the query for each type
                    // before running that type's callback.
                    $applyRelationshipScope();
                    self::scopeMorphTo($relation, $resources, $context);
                } else {
                    self::scopeRelatedQuery($resources, $relation->getQuery(), $context);
                    $applyRelationshipScope();
                }
            },
        ]);

        static::$buffer[get_class($model)][$relationName] = [];
    }

    private static function scopeMorphTo(
        MorphTo $relation,
        array $resources,
        Context $context,
    ): void {
        // constrain() replaces the callback for a class, which would drop the
        // constraints the model's own relationship method defines.
        $existing = (fn() => $this->morphableConstraints)->call($relation);

        $constraints = [];

        foreach (array_keys($relation->getDictionary()) as $type) {
            $class = get_class($relation->createModelByType($type));

            $constraints[$class] = function ($query) use ($existing, $class, $resources, $context) {
                if ($constraint = $existing[$class] ?? null) {
                    self::applyScope($query, fn() => $constraint($query));
                }

                self::scopeRelatedQuery($resources, $query, $context);
            };
        }

        $relation->constrain($constraints);
    }
}
