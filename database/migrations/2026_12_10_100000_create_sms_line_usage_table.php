<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many texts each line sent each day (4.33.0).
 *
 * Zoom caps every Zoom Phone user at about a thousand texts a day and says
 * nothing until the cap is hit, so the only way to spread sends across several
 * numbers before that happens is to count them ourselves. One row per line per
 * day, incremented by Services\Sms\SmsLineUsage at the moment Zoom accepts a
 * send (and for a text sent from the Zoom app, which counts against the same
 * cap). `day` is the date in the application's timezone.
 *
 * No foreign key on `line_id`: a line is soft deleted, never removed, and a
 * counter must never be what stops a line being deleted by a host that does.
 *
 * Idempotent: an application that already owns this table is left as it is.
 */
return new class extends Migration {
    public function up(): void
    {
        $table = $this->table();

        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('line_id');
            $t->date('day');
            $t->unsignedInteger('sent')->default(0);
            $t->timestamps();

            // Named: the default name from a configurable table can pass
            // MySQL's 64-character limit. Also the key the increment's
            // insert-or-update race resolves on.
            $t->unique(['line_id', 'day'], 'sms_line_usage_line_day_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('visns-packages.messaging.tables.line_usage', 'sms_line_usage');
    }
};
