<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Throwable;

abstract class Controller
{
    /**
     * Cache daftar kolom per tabel agar Schema::getColumnListing tidak dipanggil berulang.
     *
     * @var array<string, array<int, string>>
     */
    protected static array $tableColumnCache = [];

    /**
     * Terapkan sorting server-side yang aman (whitelist aliases + kolom schema).
     *
     * @param  EloquentBuilder|QueryBuilder  $query
     * @param  array<string, string>  $aliases  Map nama kolom frontend => kolom/ekspresi SQL
     * @return EloquentBuilder|QueryBuilder
     */
    protected function applyTableSort(
        $query,
        Request $request,
        string $defaultColumn = 'id',
        string $defaultDirection = 'desc',
        ?string $table = null,
        array $aliases = [],
    ) {
        $rawDirection = $request->query('direction', 'desc');
        $direction = (is_string($rawDirection) && strtolower($rawDirection) === 'asc') ? 'asc' : 'desc';

        $sort = $request->query('sort');
        if (is_string($sort) && $sort !== '') {
            if (array_key_exists($sort, $aliases)) {
                return $query->orderBy($aliases[$sort], $direction);
            }

            $resolvedTable = ($table === null || $table === '') ? $this->resolveTableName($query) : $table;
            if ($resolvedTable !== null) {
                $columns = $this->getTableColumns($resolvedTable);
                if (in_array($sort, $columns, true)) {
                    return $query->orderBy($resolvedTable.'.'.$sort, $direction);
                }
            }
        }

        if ($defaultColumn !== '') {
            $normalizedDefaultDirection = strtolower($defaultDirection) === 'asc' ? 'asc' : 'desc';

            if (array_key_exists($defaultColumn, $aliases)) {
                $column = $aliases[$defaultColumn];
            } else {
                $resolvedTable = ($table === null || $table === '') ? $this->resolveTableName($query) : $table;
                $column = $defaultColumn;
                if (! str_contains($column, '.') && $resolvedTable !== null) {
                    $column = $resolvedTable.'.'.$column;
                }
            }

            return $query->orderBy($column, $normalizedDefaultDirection);
        }

        return $query;
    }

    /**
     * Infer nama tabel utama dari Eloquent Builder atau Query Builder.
     *
     * @param  EloquentBuilder|QueryBuilder  $query
     */
    protected function resolveTableName($query): ?string
    {
        if ($query instanceof EloquentBuilder) {
            return $query->getModel()->getTable();
        }

        if ($query instanceof QueryBuilder) {
            $from = $query->from;

            return (is_string($from) && $from !== '') ? $from : null;
        }

        return null;
    }

    /**
     * Ambil daftar kolom tabel dengan cache; kegagalan schema menghasilkan array kosong.
     *
     * @return array<int, string>
     */
    protected function getTableColumns(string $table): array
    {
        if (! array_key_exists($table, static::$tableColumnCache)) {
            try {
                $columns = Schema::getColumnListing($table);
                static::$tableColumnCache[$table] = is_array($columns) ? array_values($columns) : [];
            } catch (Throwable $e) {
                static::$tableColumnCache[$table] = [];
            }
        }

        return static::$tableColumnCache[$table];
    }
}
