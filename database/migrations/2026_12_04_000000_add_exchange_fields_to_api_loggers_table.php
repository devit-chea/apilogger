<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data-exchange metadata, outbound calls and the audit hash chain (gdi/apilogger 2.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'direction'          => fn (Blueprint $t) => $t->string('direction', 10)->default('inbound')->index(),
            'parent_log_id'      => fn (Blueprint $t) => $t->string('parent_log_id')->nullable()->index(),
            'correlation_id'     => fn (Blueprint $t) => $t->string('correlation_id', 100)->nullable()->index(),
            'message_id'         => fn (Blueprint $t) => $t->string('message_id', 100)->nullable()->index(),
            'client'             => fn (Blueprint $t) => $t->string('client')->nullable()->index(),
            'service'            => fn (Blueprint $t) => $t->string('service')->nullable()->index(),
            'exchange_user'      => fn (Blueprint $t) => $t->string('exchange_user')->nullable(),
            'represented_party'  => fn (Blueprint $t) => $t->string('represented_party')->nullable(),
            'xroad_request_hash' => fn (Blueprint $t) => $t->string('xroad_request_hash')->nullable(),
            'request_hash'       => fn (Blueprint $t) => $t->char('request_hash', 64)->nullable(),
            'response_hash'      => fn (Blueprint $t) => $t->char('response_hash', 64)->nullable(),
            'previous_hash'      => fn (Blueprint $t) => $t->char('previous_hash', 64)->nullable(),
            'entry_hash'         => fn (Blueprint $t) => $t->char('entry_hash', 64)->nullable(),
        ];

        foreach ($columns as $name => $add) {
            if (!Schema::hasColumn('api_loggers', $name)) {
                Schema::table('api_loggers', fn (Blueprint $table) => $add($table));
            }
        }

        if (!Schema::hasTable('api_logger_chain')) {
            Schema::create('api_logger_chain', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary(); // a single row, id 1
                $table->string('last_log_id')->nullable();
                $table->char('last_hash', 64)->nullable();
                $table->unsignedBigInteger('entries')->default(0);
                $table->timestamp('updated_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('api_logger_chain');

        $columns = array_filter(
            ['direction', 'parent_log_id', 'correlation_id', 'message_id', 'client', 'service', 'exchange_user',
             'represented_party', 'xroad_request_hash', 'request_hash', 'response_hash', 'previous_hash', 'entry_hash'],
            fn ($c) => Schema::hasColumn('api_loggers', $c)
        );
        foreach ($columns as $column) {
            Schema::table('api_loggers', function (Blueprint $table) use ($column) {
                if (in_array($column, ['direction', 'parent_log_id', 'correlation_id', 'message_id', 'client', 'service'], true)) {
                    $table->dropIndex([$column]);
                }
                $table->dropColumn($column);
            });
        }
    }
};
