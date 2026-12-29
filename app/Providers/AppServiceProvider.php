<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace App\Providers;

use App\Database\PostgresQueryGrammar;
use App\Database\PostgresSchemaGrammar;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app['events']->listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
            $connection = $event->connection;
            if ($connection instanceof PostgresConnection) {
                $connection->setSchemaGrammar(new PostgresSchemaGrammar($connection));
                $connection->setQueryGrammar(new PostgresQueryGrammar($connection));
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);
        Model::preventLazyLoading(! app()->isProduction());

        DB::prohibitDestructiveCommands($this->app->isProduction());
        RollbackCommand::prohibit(false);
    }
}
