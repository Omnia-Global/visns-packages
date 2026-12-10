<?php

namespace Visnsstudio\VisnsPackages\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Visnsstudio\VisnsPackages\Models\OAuthConnection;
use Visnsstudio\VisnsPackages\Models\SmsLine;
use Visnsstudio\VisnsPackages\Services\Zoom\ZoomSmsClient;

/**
 * Which Zoom users the SMS app is connected as, and which lines send on each.
 *
 * Once the house can connect several Zoom users (4.33.0) "who is this number
 * sending as?" stops having an obvious answer, and the wrong answer is a send
 * Zoom refuses with 7639. This lists every `zoom_sms` connection of one owner
 * with the Zoom user it belongs to and the numbers that would send on it -
 * resolved by ZoomSmsClient's own rule, not a restatement of it - and can
 * switch one connection off.
 *
 *     php artisan sms:connections
 *     php artisan sms:connections --client=7
 *     php artisan sms:connections --deactivate=12 [--force]
 *
 * Prints no token, ever.
 */
class SmsConnectionsCommand extends Command
{
    protected $signature = 'sms:connections
        {--client= : A client id; the house when left out}
        {--deactivate= : Deactivate this connection id}
        {--force : Deactivate without asking}';

    protected $description = 'List the Zoom SMS connections (house or one client) and the lines that send on each';

    public function handle(): int
    {
        $client = $this->option('client');

        if ($client !== null && ! ctype_digit((string) $client)) {
            $this->error('--client must be a client id.');

            return self::FAILURE;
        }

        $clientId = $client !== null ? (int) $client : null;

        if ($this->option('deactivate') !== null) {
            return $this->deactivate($clientId, (string) $this->option('deactivate'));
        }

        $connections = OAuthConnection::query()
            ->forClient($clientId)
            ->where('provider', ZoomSmsClient::USER_PROVIDER)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $owner = $clientId === null ? 'the house' : 'client ' . $clientId;

        if ($connections->isEmpty()) {
            $this->info('No Zoom SMS connections for ' . $owner . '.');

            return self::SUCCESS;
        }

        $numbers = $this->linesByConnection($clientId);

        $this->table(
            ['Id', 'Zoom user', 'Zoom user id', 'Active', 'Expires', 'Sends for'],
            $connections->map(function (OAuthConnection $connection) use ($numbers) {
                $user = (array) Arr::get((array) ($connection->metadata ?? []), 'token_user', []);
                $email = trim((string) ($user['email'] ?? ''));
                $id = trim((string) ($user['id'] ?? ''));

                return [
                    $connection->id,
                    $email !== '' ? $email : 'unknown',
                    $id !== '' ? $id : 'unknown',
                    $connection->is_active ? 'yes' : 'no',
                    $connection->expires_at?->toDateTimeString() ?? '-',
                    implode(', ', $numbers[(int) $connection->id] ?? []) ?: '-',
                ];
            })->all()
        );

        $unassigned = $numbers[0] ?? [];

        if ($unassigned !== []) {
            $this->line(($clientId === null
                ? 'On the Server-to-Server app (no user connection): '
                : 'Not connected: ') . implode(', ', $unassigned));
        }

        return self::SUCCESS;
    }

    /**
     * connection id => the numbers of the owner's active lines that would
     * send on it; key 0 holds the lines that resolve to no connection.
     *
     * @return array<int, array<int, string>>
     */
    private function linesByConnection(?int $clientId): array
    {
        $client = app(ZoomSmsClient::class);
        $query = SmsLine::query();

        $clientId === null ? $query->house() : $query->forClient($clientId);

        $out = [];

        foreach ($query->where('active', true)->orderBy('id')->get() as $line) {
            $connection = $client->sendingConnectionFor($line);

            $out[$connection !== null ? (int) $connection->id : 0][] = (string) $line->phone_number;
        }

        return $out;
    }

    private function deactivate(?int $clientId, string $id): int
    {
        if (! ctype_digit($id)) {
            $this->error('--deactivate must be a connection id.');

            return self::FAILURE;
        }

        // Within the owner asked about: a house listing never switches off a
        // client's connection by a mistyped id, nor the reverse.
        $connection = OAuthConnection::query()
            ->forClient($clientId)
            ->where('provider', ZoomSmsClient::USER_PROVIDER)
            ->whereKey((int) $id)
            ->first();

        if ($connection === null) {
            $this->error(sprintf(
                'No Zoom SMS connection %s for %s.',
                $id,
                $clientId === null ? 'the house' : 'client ' . $clientId
            ));

            return self::FAILURE;
        }

        if (! $connection->is_active) {
            $this->info('Connection ' . $connection->id . ' is already inactive.');

            return self::SUCCESS;
        }

        $email = trim((string) Arr::get((array) ($connection->metadata ?? []), 'token_user.email', ''));
        $label = 'connection ' . $connection->id . ($email !== '' ? ' (' . $email . ')' : '');

        if (! $this->option('force') && ! $this->confirm('Deactivate ' . $label . '? Lines sending on it will move to another connection.')) {
            $this->info('Nothing changed.');

            return self::SUCCESS;
        }

        $connection->deactivate();

        $this->info('Deactivated ' . $label . '.');

        return self::SUCCESS;
    }
}
