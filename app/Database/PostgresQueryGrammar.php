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

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

final class PostgresQueryGrammar extends PostgresGrammar
{
    protected function whereBasic(Builder $query, $where): string
    {
        // Existing searches rely on case-insensitive LIKE. Respect explicit whereLike options.
        if (! ($where['caseSensitive'] ?? false)) {
            $where['operator'] = match (strtolower($where['operator'])) {
                'like' => 'ilike',
                'not like' => 'not ilike',
                default => $where['operator'],
            };
        }

        return parent::whereBasic($query, $where);
    }
}
