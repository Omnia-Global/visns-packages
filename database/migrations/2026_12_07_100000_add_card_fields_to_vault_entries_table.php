<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let a vault entry hold a payment card instead of a login.
 *
 * `type` is 'login' (every existing row) or 'card'. The two secrets a card
 * adds - the full number and the CVV - are TEXT for the same reason
 * `password` is: they hold Laravel's encrypted envelope, not the digits, and
 * the model's casts encrypt them with APP_KEY like the other three secret
 * columns (see the vault threat model in VaultEntry).
 *
 * The rest is plaintext on purpose, the same trade the login columns make:
 * the cardholder, brand, last four and expiry are what the list shows and
 * sorts on, and none of them lets anyone pay with the card. `card_last4` is
 * derived from the number on every write and never accepted from a client.
 *
 * Idempotent: a table that already has `type` is left as it is.
 */
return new class extends Migration
{
    private function table(): string
    {
        return (string) config('visns-packages.vault.tables.entries', 'vault_entries');
    }

    public function up(): void
    {
        $table = $this->table();

        if (!Schema::hasTable($table) || Schema::hasColumn($table, 'type')) {
            return;
        }

        Schema::table($table, function (Blueprint $t) {
            $t->string('type', 16)->default('login')->after('title')->index();

            $t->string('card_holder', 191)->nullable();
            $t->string('card_brand', 16)->nullable();
            $t->string('card_last4', 4)->nullable();
            // Normalised to MM/YY by the controller.
            $t->string('card_expiry', 5)->nullable();

            // Encrypted at rest by the model's casts.
            $t->text('card_number')->nullable();
            $t->text('card_cvv')->nullable();
        });
    }

    public function down(): void
    {
        $table = $this->table();

        $columns = [
            'type', 'card_holder', 'card_brand', 'card_last4',
            'card_expiry', 'card_number', 'card_cvv',
        ];

        foreach ($columns as $column) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                // The index on `type` must go before the column on SQLite.
                if ($column === 'type') {
                    Schema::table($table, fn(Blueprint $t) => $t->dropIndex([$column]));
                }

                Schema::table($table, fn(Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
