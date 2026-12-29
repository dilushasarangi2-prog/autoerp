<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace App\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;

final class PostgresSchemaGrammar extends PostgresGrammar
{
    private const MAX_UNSIGNED = [
        'tinyInteger' => 255,
        'smallInteger' => 65535,
        'mediumInteger' => 16777215,
        'integer' => 4294967295,
    ];

    protected function getColumn(Blueprint $blueprint, $column): string
    {
        if (! $column->unsigned) {
            return parent::getColumn($blueprint, $column);
        }

        // Widen the storage type without changing the migration's column definition.
        $storage = clone $column;
        $storage->type = match ($column->type) {
            'smallInteger' => 'integer',
            'integer' => 'bigInteger',
            default => $column->type,
        };

        $name = $this->wrap($column->name);
        $maximum = self::MAX_UNSIGNED[$column->type] ?? null;
        $range = $maximum === null ? '>= 0' : 'between 0 and '.$maximum;

        return parent::getColumn($blueprint, $storage)." check ({$name} {$range})";
    }
}
