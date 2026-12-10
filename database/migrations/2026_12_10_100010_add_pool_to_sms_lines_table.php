<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which lines share the sending (4.33.0).
 *
 *   pool_codes   login codes and other application texts rotate across these
 *   pool_bulk    campaigns may rotate across these (used by a later release)
 *   daily_cap    this line's own daily ceiling; NULL = `messaging.pool.daily_cap`
 *
 * All three are written by Services\Sms\SmsLinePool::configure() and by
 * nothing else; SmsLine refuses them through mass assignment. Every existing
 * line starts outside both pools, so an installation that never flags a line
 * sends exactly as it did.
 *
 * Guarded column by column, so a partial earlier run is finished rather than
 * repeated.
 */
return new class extends Migration {
    public function up(): void
    {
        $table = $this->table();

        if (! Schema::hasTable($table)) {
            return;
        }

        if (! Schema::hasColumn($table, 'pool_codes')) {
            Schema::table($table, function (Blueprint $t) {
                $t->boolean('pool_codes')->default(false);
            });
        }

        if (! Schema::hasColumn($table, 'pool_bulk')) {
            Schema::table($table, function (Blueprint $t) {
                $t->boolean('pool_bulk')->default(false);
            });
        }

        if (! Schema::hasColumn($table, 'daily_cap')) {
            Schema::table($table, function (Blueprint $t) {
                $t->unsignedInteger('daily_cap')->nullable();
            });
        }
    }

    public function down(): void
    {
        $table = $this->table();

        if (! Schema::hasTable($table)) {
            return;
        }

        foreach (['pool_codes', 'pool_bulk', 'daily_cap'] as $column) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, function (Blueprint $t) use ($column) {
                    $t->dropColumn($column);
                });
            }
        }
    }

    private function table(): string
    {
        return (string) config('visns-packages.messaging.tables.lines', 'sms_lines');
    }
};
