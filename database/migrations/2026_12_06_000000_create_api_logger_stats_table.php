<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hourly summary of api_loggers for the Statistics page, filled by `php artisan apilogger:rollup`:
 * one row per hour, direction and service (dimension = service) or consumer (dimension = client).
 * b0..b16 count calls per duration range (GDI\ApiLogger\Support\StatsAggregate::BOUNDS: 16 bounds, plus
 * one for longer calls), for the 95th percentile. Self-contained, so a published copy keeps working.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('api_logger_stats')) {
            return;
        }

        Schema::create('api_logger_stats', function (Blueprint $table) {
            $table->id();
            $table->dateTime('hour');
            $table->string('direction', 10);
            $table->string('dimension', 10)->comment('service or client');
            $table->string('label')->nullable();
            $table->unsignedInteger('calls')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->unsignedInteger('duration_count')->default(0);
            $table->double('duration_sum')->default(0);
            $table->double('duration_max')->nullable();
            foreach (range(0, 16) as $i) {
                $table->unsignedInteger("b{$i}")->default(0);
            }
            $table->index(['dimension', 'hour'], 'api_logger_stats_dimension_hour_index');
            $table->index('hour', 'api_logger_stats_hour_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_logger_stats');
    }
};
