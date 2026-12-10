<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The text of a system message (4.35.0).
 *
 * Until now a login code's row kept no text at all, so the only place its
 * wording ever landed was a thread, when Zoom's phone.sms_sent was not
 * recognised as ours. The owner decided (2026-12-11) that keeping the text is
 * fine as long as it lives HERE, in the codes archive, and never in a
 * conversation: SmsSystemSender writes it with the row, and the webhook fills
 * it from Zoom's notice on a row that has none. Never logged.
 */
return new class extends Migration {
    public function up(): void
    {
        $table = $this->table();

        if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'body')) {
            Schema::table($table, function (Blueprint $t) {
                $t->text('body')->nullable();
            });
        }
    }

    public function down(): void
    {
        $table = $this->table();

        if (Schema::hasTable($table) && Schema::hasColumn($table, 'body')) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('body');
            });
        }
    }

    private function table(): string
    {
        return (string) config('visns-packages.messaging.tables.system_messages', 'sms_system_messages');
    }
};
