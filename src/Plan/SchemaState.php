<?php

declare(strict_types=1);

namespace Nandan108\AttrecordMigrations\Plan;

/**
 * Names for the pieces of schema state one change can rely on another to bring about.
 *
 * A change lists what it `needs`, and what it leaves `unsettled` for as long as it has not run; the
 * two meet as equal strings in {@see Plan::heldBack()}. Split by *aspect* rather than kept as one
 * name per column, because most pending changes to a column get in nobody's way: a `NOT NULL`
 * tightening waiting for opt-in is no reason to withhold a foreign key over that column, while a
 * pending type change is.
 *
 * @internal
 */
final class SchemaState
{
    /** The column is there, under its declared name. */
    public static function column(string $table, string $column): string
    {
        return "column {$table}.{$column}";
    }

    /** The column's type is one a foreign key can pair with its counterpart. */
    public static function keyType(string $table, string $column): string
    {
        return "key type {$table}.{$column}";
    }

    /** The column's type is one an index or an expression can be built over. */
    public static function usableType(string $table, string $column): string
    {
        return "usable type {$table}.{$column}";
    }

    /** The generated column computes its declared expression. */
    public static function expression(string $table, string $column): string
    {
        return "expression {$table}.{$column}";
    }

    /**
     * The table has a key over exactly these columns, for a foreign key to reference.
     *
     * @param list<string> $columns
     */
    public static function key(string $table, array $columns): string
    {
        return "key {$table}(".implode(', ', $columns).')';
    }

    /**
     * Everything about a column that does not exist yet.
     *
     * @return list<string>
     */
    public static function wholeColumn(string $table, string $column): array
    {
        return [self::column($table, $column), self::keyType($table, $column), self::usableType($table, $column)];
    }
}
