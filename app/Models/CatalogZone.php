<?php

namespace App\Models;

use App\Dns\TransferSource;
use App\Dns\TsigKey;
use App\Models\Concerns\LogsRegistryActivity;
use Carbon\CarbonInterface;
use Database\Factories\CatalogZoneFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A catalog zone (RFC 9432) whose member zones are imported as domains of a TLD.
 *
 * @property int $id
 * @property string $name
 * @property int $tld_id
 * @property string $primary_host
 * @property int $primary_port
 * @property string|null $tsig_name
 * @property string|null $tsig_algorithm
 * @property string|null $tsig_secret base64
 * @property int $registrant_id
 * @property int|null $registrar_id
 * @property int $refresh_interval seconds
 * @property bool $enabled
 * @property int|null $last_serial
 * @property CarbonInterface|null $last_checked_at
 * @property CarbonInterface|null $last_synced_at
 * @property string|null $last_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Tld $tld
 * @property-read Contact $registrant
 * @property-read Registrar|null $registrar
 */
#[Fillable([
    'name', 'tld_id', 'primary_host', 'primary_port', 'tsig_name', 'tsig_algorithm',
    'tsig_secret', 'registrant_id', 'registrar_id', 'refresh_interval', 'enabled',
])]
#[Hidden(['tsig_secret'])]
class CatalogZone extends Model
{
    /** @use HasFactory<CatalogZoneFactory> */
    use HasFactory, LogsRegistryActivity;

    protected static function booted(): void
    {
        static::saving(function (self $catalog) {
            $catalog->name = strtolower(rtrim(trim($catalog->name), '.'));
        });
    }

    protected function casts(): array
    {
        return [
            'tsig_secret' => 'encrypted',
            'primary_port' => 'integer',
            'refresh_interval' => 'integer',
            'enabled' => 'boolean',
            'last_serial' => 'integer',
            'last_checked_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Tld, $this>
     */
    public function tld(): BelongsTo
    {
        return $this->belongsTo(Tld::class);
    }

    /**
     * Contact used as registrant of the domains created from the catalog.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function registrant(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'registrant_id');
    }

    /**
     * Sponsoring registrar of the domains created from the catalog, if any.
     *
     * @return BelongsTo<Registrar, $this>
     */
    public function registrar(): BelongsTo
    {
        return $this->belongsTo(Registrar::class);
    }

    /**
     * @return HasMany<Domain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    public function transferSource(): TransferSource
    {
        $key = $this->tsig_name && $this->tsig_secret
            ? TsigKey::fromBase64($this->tsig_name, $this->tsig_algorithm ?: 'hmac-sha256', $this->tsig_secret)
            : null;

        return new TransferSource($this->primary_host, $this->primary_port, $key, (float) config('catalog.timeout', 10));
    }

    /**
     * Whether the refresh interval has elapsed since the last check.
     */
    public function isDue(): bool
    {
        return $this->last_checked_at === null
            || $this->last_checked_at->copy()->addSeconds($this->refresh_interval)->lessThanOrEqualTo(now());
    }
}
