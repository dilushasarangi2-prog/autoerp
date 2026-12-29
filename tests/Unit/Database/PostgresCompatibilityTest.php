<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Tests\Unit\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PostgresCompatibilityTest extends TestCase
{
    private function compiler(): Connection
    {
        config(['database.connections.compiler' => ['driver' => 'pgsql', 'database' => 'offline']]);
        $connection = DB::connection('compiler');
        $connection->setPdo(static fn () => throw new \LogicException('Offline compilation only.'));

        return $connection;
    }

    public function test_search_preserves_case_insensitive_defaults_and_explicit_case_sensitive_matching(): void
    {
        $query = $this->compiler()->query()->from('customers')
            ->where('name', 'like', '%Ab%')
            ->orWhere('code', 'not like', 'X%')
            ->whereLike('name', 'Ab%', caseSensitive: true);

        self::assertStringContainsString('"name"::text ilike ? or "code"::text not ilike ? and "name"::text like ?', $query->toSql());
        self::assertSame(['%Ab%', 'X%', 'Ab%'], $query->getBindings());
    }

    public function test_baseline_compiles_offline_with_unsigned_ranges_and_portable_names(): void
    {
        $files = array_merge(glob(database_path('migrations/*.php')), glob(app_path('Modules/*/Database/Migrations/*.php')));
        self::assertNotEmpty($files);
        $connection = $this->compiler();
        $queries = DB::usingConnection('compiler', fn () => $connection->pretend(static function () use ($files): void {
            foreach ($files as $file) {
                (require $file)->up();
            }
        }));
        $sql = implode("\n", array_column($queries, 'query'));
        self::assertSame(count($files), substr_count($sql, 'create table '));
        self::assertStringContainsString('"port" integer null check ("port" between 0 and 65535)', $sql);
        self::assertStringContainsString('"row_version" bigint not null default \'1\' check ("row_version" >= 0)', $sql);
        self::assertStringContainsString('between 0 and 4294967295', $sql);
        self::assertDoesNotMatchRegularExpression('/"[a-zA-Z0-9_]{64,}"/', $sql);
    }
}
