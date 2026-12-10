<?php

namespace Visnsstudio\VisnsPackages\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Visnsstudio\VisnsPackages\Support\ModuleConfig;
use Visnsstudio\VisnsPackages\Support\PhoneNumber;
use Visnsstudio\VisnsPackages\Support\SchemaColumns;

/**
 * One SMS-capable number the organisation sends and receives on.
 *
 * The pivot to users is this module's entire visibility model, so it lives on
 * the model as a scope (`visibleTo`) rather than being restated in each
 * controller method - every read path goes through it and a miss is a 404.
 *
 * ## The house and its clients (4.19.0)
 *
 * A line has an owner. `client_id` NULL is the HOUSE - the application's own
 * numbers, which is every line that existed before 4.19.0 - and an id is one of
 * the host application's clients, texting from their own Zoom tenant on their
 * own user-level connection (`oauth_connection_id`). Staff work house lines
 * only: `visibleTo` is house-only whatever permission is held, because a
 * client's line is the client's conversations, reached through whatever screen
 * the host builds for that client and never through the practice's inbox.
 */
class SmsLine extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    /**
     * The pool columns (4.33.0), which only Services\Sms\SmsLinePool::configure()
     * writes - with forceFill(). Refused through mass assignment because the
     * settings controller and any host screen that fills a line from a request
     * would otherwise let a posted `pool_codes` put a number into the login
     * code rotation.
     */
    public const POOL_COLUMNS = ['pool_codes', 'pool_bulk', 'daily_cap'];

    protected $casts = [
        'active' => 'boolean',
        'settings' => 'array',
        'pool_codes' => 'boolean',
        'pool_bulk' => 'boolean',
        'daily_cap' => 'integer',
    ];

    /**
     * Everything stays mass assignable (`$guarded = []`) EXCEPT the pool
     * columns.
     *
     * Done here rather than by listing them in `$guarded`: a non-empty
     * `$guarded` makes Eloquent check every filled key against the table's
     * column listing (cached per class for the life of the process), which
     * would silently drop any key it does not find - a behaviour change for
     * every caller that fills a line, for the sake of three columns.
     */
    public function isGuarded($key)
    {
        if (in_array(strtolower((string) $key), self::POOL_COLUMNS, true)) {
            return true;
        }

        return parent::isGuarded($key);
    }

    /**
     * Resolved here rather than in the constructor so static query builders see
     * the configured name too.
     */
    public function getTable()
    {
        return ModuleConfig::get('messaging.tables.lines', 'sms_lines');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function users()
    {
        return $this->belongsToMany(
            ModuleConfig::userModel('messaging'),
            ModuleConfig::get('messaging.tables.line_user', 'sms_line_user'),
            'line_id',
            'user_id'
        )->withPivot('notify')->withTimestamps();
    }

    /**
     * A client line's own Zoom connection. Null on a house line, which sends on
     * the house connection (or the Server-to-Server app) exactly as it always
     * has - see Services\Zoom\ZoomSmsClient.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function connection()
    {
        return $this->belongsTo(OAuthConnection::class, 'oauth_connection_id');
    }

    /**
     * Is this one of the house's own lines?
     */
    public function isHouse(): bool
    {
        return $this->client_id === null;
    }

    /**
     * The house's lines: the ones staff work and the ones the application's own
     * texts (login codes, reminders) may go out on.
     *
     * Before the 4.19.0 migration has run there is no `client_id` to read and
     * every line is the house's, which is what this answers - see
     * Support\SchemaColumns.
     */
    public function scopeHouse(Builder $query): Builder
    {
        if (! SchemaColumns::has($this->getTable(), 'client_id')) {
            return $query;
        }

        return $query->whereNull($this->qualifyColumn('client_id'));
    }

    /**
     * One client's lines.
     */
    public function scopeForClient(Builder $query, int $clientId): Builder
    {
        if (! SchemaColumns::has($this->getTable(), 'client_id')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($this->qualifyColumn('client_id'), $clientId);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function threads()
    {
        return $this->hasMany(SmsThread::class, 'line_id');
    }

    /**
     * The lines this user may work.
     *
     * Attached staff see their own lines; a holder of the manage permission sees
     * every HOUSE line, because somebody has to be able to set them up and to
     * answer the number nobody is attached to.
     *
     * House only, manage or not. A client's line is that client's business and
     * its conversations are theirs; "Messaging Manage" is an administrative
     * grant over the practice's numbers, not a key to every client's.
     */
    public function scopeVisibleTo(Builder $query, $user, bool $manages = false): Builder
    {
        $query->house();

        if ($manages) {
            return $query;
        }

        $id = is_object($user) ? ($user->id ?? null) : $user;

        if ($id === null) {
            // Not a user at all: sees nothing. whereRaw(0) rather than an empty
            // whereIn so the intent survives a later refactor.
            return $query->whereRaw('1 = 0');
        }

        $pivot = ModuleConfig::get('messaging.tables.line_user', 'sms_line_user');

        return $query->whereExists(function ($q) use ($pivot, $id) {
            $q->selectRaw('1')
                ->from($pivot)
                ->whereColumn($pivot . '.line_id', $this->getTable() . '.id')
                ->where($pivot . '.user_id', $id);
        });
    }

    /**
     * The number as a human reads it ("0412 345 678"), computed rather than
     * stored so a change of formatting never needs a data migration.
     */
    public function getDisplayNumberAttribute(): string
    {
        return PhoneNumber::toLocal(
            $this->phone_number,
            (string) ModuleConfig::get('messaging.default_country', 'AU')
        );
    }

    /**
     * The line one E.164 number belongs to, or null.
     *
     * The single join between "what Zoom sent" and "which inbox this is", used
     * by the webhook and by every send.
     *
     * Across EVERY owner, house and client alike: an inbound text from a
     * client's tenant has to find the client's line, and a number is unique
     * across the table, so there is never a question of which one was meant.
     */
    public static function findByNumber(?string $number): ?self
    {
        $country = (string) ModuleConfig::get('messaging.default_country', 'AU');
        $e164 = PhoneNumber::toE164((string) $number, $country);

        if ($e164 === null) {
            return null;
        }

        return static::query()->where('phone_number', $e164)->first();
    }
}
