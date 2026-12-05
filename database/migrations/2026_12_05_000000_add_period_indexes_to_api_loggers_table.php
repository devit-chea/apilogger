<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the dashboard's usual queries, which always combine a column with a date range:
 * statistics (logged_at >= ? [and direction = ?], per client/service p95) and the client/service filters.
 * Each new index starts with the column of a single-column index, so it replaces that index
 * (direction, client, service). Safe to run twice.
 */
return new class extends Migration
{
    /** @var array<string, string[]> new index name => columns */
    protected array $indexes = [
        'api_loggers_direction_logged_at_index' => ['direction', 'logged_at'],
        'api_loggers_client_logged_at_index'    => ['client', 'logged_at'],
        'api_loggers_service_logged_at_index'   => ['service', 'logged_at'],
    ];

    /** @var array<string, string> replaced single-column index => column */
    protected array $replaced = [
        'api_loggers_direction_index' => 'direction',
        'api_loggers_client_index'    => 'client',
        'api_loggers_service_index'   => 'service',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('api_loggers')) {
            return;
        }

        foreach ($this->indexes as $name => $columns) {
            if (!$this->hasIndex($name) && Schema::hasColumns('api_loggers', $columns)) {
                Schema::table('api_loggers', fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
        foreach ($this->replaced as $name => $column) {
            if ($this->hasIndex($name)) {
                Schema::table('api_loggers', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('api_loggers')) {
            return;
        }

        foreach ($this->replaced as $name => $column) {
            if (!$this->hasIndex($name) && Schema::hasColumn('api_loggers', $column)) {
                Schema::table('api_loggers', fn (Blueprint $table) => $table->index($column, $name));
            }
        }
        foreach (array_keys($this->indexes) as $name) {
            if ($this->hasIndex($name)) {
                Schema::table('api_loggers', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }

    /** Schema::getIndexes() exists from Laravel 10.34; older versions fall back to the platform's index list. */
    protected function hasIndex(string $name): bool
    {
        $builder = Schema::getFacadeRoot();
        if (method_exists($builder, 'getIndexes')) {
            return in_array(strtolower($name), array_map(fn ($index) => strtolower($index['name']), $builder->getIndexes('api_loggers')), true);
        }

        $connection = Schema::getConnection();
        if (method_exists($connection, 'getDoctrineSchemaManager')) {
            return array_key_exists(strtolower($name), $connection->getDoctrineSchemaManager()->listTableIndexes($connection->getTablePrefix() . 'api_loggers'));
        }

        return false;
    }
};
