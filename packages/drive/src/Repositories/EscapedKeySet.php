<?php

declare(strict_types=1);

namespace Vaulter\Drive\Repositories;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Packman\Attributes\Internal;

/**
 * An IN predicate with driver-escaped values and no bind parameters.
 * Escaping happens when the query compiles, using that query's grammar/connection.
 */
#[Internal]
final readonly class EscapedKeySet implements Expression
{
    public const int BIND_LIMIT = 900;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>              $query
     * @param  array<array-key, int|string> $ids
     * @return Builder<TModel>
     */
    public static function whereKey(Builder $query, array $ids): Builder
    {
        return self::whereIn($query, $query->getModel()->getQualifiedKeyName(), $ids);
    }

    /**
     * Bound the entire list's contribution to the statement. OR-ing bound
     * chunks would still send one parameter per ID. Let whereIn handle empty sets.
     *
     * @template TBuilder of Builder<*>|QueryBuilder
     *
     * @param  TBuilder                     $query
     * @param  array<array-key, int|string> $ids
     * @return TBuilder
     */
    public static function whereIn(Builder|QueryBuilder $query, string $column, array $ids): Builder|QueryBuilder
    {
        if (count($ids) <= self::BIND_LIMIT) {
            $query->whereIn($column, $ids);
        } else {
            $query->whereRaw(new self($column, array_values($ids)));
        }

        return $query;
    }

    /**
     * @param list<int|string> $ids
     */
    public function __construct(
        private string $column,
        private array $ids,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        $column = $grammar->wrap($this->column);
        $groups = [];
        foreach (array_chunk($this->ids, self::BIND_LIMIT) as $chunk) {
            $literals = array_map(static fn (int|string $id): string => $grammar->escape($id), $chunk);
            $groups[] = $column.' in ('.implode(', ', $literals).')';
        }

        // Keep every OR inside the surrounding scope and tenant predicates.
        return $groups === [] ? '0 = 1' : '('.implode(' or ', $groups).')';
    }
}
