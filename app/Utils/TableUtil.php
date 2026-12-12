<?php

namespace App\Utils;

class TableUtil
{
    public static function setTableHeader($key, $label, $sortable = true, $searchable = true)
    {
        return [
            'key' => $key,
            'label' => $label,
            'sortable' => $sortable,
            'searchable' => $searchable,
        ];
    }

    public static function apply($query, $search, $sortColumn, $sortDirection, $headers = [])
    {
        $query->when($search, function ($q) use ($search, $headers) {
            $q->where(function ($subQ) use ($search, $headers) {
                foreach ($headers as $header) {
                    if ($header['searchable'] ?? false) {
                        $key = $header['key'];
                        if (str_contains($key, '.')) {
                            [$relation, $column] = self::splitRelationKey($key);

                            $subQ->orWhereHas($relation, function ($relQ) use ($column, $search) {
                                $relQ->where($column, 'like', '%' . $search . '%');
                            });
                        } else {
                            $subQ->orWhere($key, 'like', '%' . $search . '%');
                        }
                    }
                }
            });
        });

        // Only sort if column exists in headers and is sortable
        $canSort = false;
        if ($sortColumn) {
            foreach ($headers as $header) {
                if ($header['key'] === $sortColumn && ($header['sortable'] ?? true)) {
                    $canSort = true;
                    break;
                }
            }
        }

        $query->when($canSort, function ($q) use ($sortColumn, $sortDirection) {
            self::applyOrderBy($q, $sortColumn, $sortDirection);
        });

        return $query;
    }

    /**
     * Apply ordering for both regular columns and relation columns.
     *
     * A dotted sort key (e.g. "customer.nama_pelanggan") is a relation, not a
     * real column. Passing it straight to orderBy() generates invalid SQL
     * ("Unknown column 'customer.nama_pelanggan'"). Instead we order using a
     * correlated subquery against the related table.
     */
    private static function applyOrderBy($query, $sortColumn, $sortDirection)
    {
        if (str_contains($sortColumn, '.')) {
            [$relationName, $column] = self::splitRelationKey($sortColumn);

            $model = $query->getModel();

            if (! method_exists($model, $relationName)) {
                return; // Unknown relation: skip sorting instead of throwing a 500.
            }

            $relation = $model->{$relationName}();

            if ($relation instanceof \Illuminate\Database\Eloquent\Relations\BelongsTo) {
                $related = $relation->getRelated();

                $subQuery = $related->newQuery()
                    ->select($related->qualifyColumn($column))
                    ->whereColumn(
                        $related->qualifyColumn($relation->getOwnerKeyName()),
                        $model->qualifyColumn($relation->getForeignKeyName())
                    )
                    ->limit(1);

                $query->orderBy($subQuery->toBase(), $sortDirection);

                return;
            }

            if ($relation instanceof \Illuminate\Database\Eloquent\Relations\HasOne) {
                $related = $relation->getRelated();

                $subQuery = $related->newQuery()
                    ->select($related->qualifyColumn($column))
                    ->whereColumn(
                        $related->qualifyColumn($relation->getForeignKeyName()),
                        $model->qualifyColumn($relation->getLocalKeyName())
                    )
                    ->limit(1);

                $query->orderBy($subQuery->toBase(), $sortDirection);

                return;
            }

            return; // Unsupported relation type: skip sorting to keep the page working.
        }

        $query->orderBy($sortColumn, $sortDirection);
    }

    private static function splitRelationKey($key)
    {
        $lastDot = strrpos($key, '.');

        return [substr($key, 0, $lastDot), substr($key, $lastDot + 1)];
    }

    public static function paginate($component, $query, $headers = [], $perPage = 10)
    {
        self::apply(
            $query,
            $component->search ?? null,
            $component->sortBy ?? null,
            $component->sortDirection ?? 'asc',
            $headers
        );

        return $query->paginate($perPage);
    }
}
