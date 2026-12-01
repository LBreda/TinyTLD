<?php

namespace App\Services;

use App\Dns\CatalogZoneParser;
use App\Dns\Delegation;
use App\Dns\TransferSource;
use App\Dns\ZoneTransferClient;
use App\Dns\ZoneTransferException;
use App\Enums\DomainStatus;
use App\Models\CatalogZone;
use App\Models\Domain;
use App\Models\DsRecord;
use App\Models\Nameserver;
use App\Models\NameserverAddress;
use App\Support\Idn;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Imports the member zones of a catalog zone as domains of a TLD:
 *  - new members are registered as domains,
 *  - members removed from the catalog are put on serverHold,
 *  - NS, in-zone glue and DS records are refreshed from a transfer of each member zone.
 */
class CatalogZoneSynchronizer
{
    public function __construct(
        private readonly ZoneTransferClient $client,
        private readonly CatalogZoneParser $parser,
    ) {}

    public function sync(CatalogZone $catalog, bool $force = false): CatalogSyncReport
    {
        $report = new CatalogSyncReport;
        $catalog->last_checked_at = now();

        try {
            $source = $catalog->transferSource();
            $serial = $this->client->serial($source, $catalog->name);

            if ($force || $catalog->last_serial !== $serial) {
                $records = $this->client->transfer($source, $catalog->name);
                $serial = (int) ($records[0]->data['serial'] ?? $serial);

                $this->applyMembership($catalog, $this->parser->members($catalog->name, $records), $report);

                $catalog->last_serial = $serial;
                $report->catalogTransferred = true;
            }

            $report->serial = $serial;
        } catch (ZoneTransferException|InvalidArgumentException $e) {
            $report->error = $e->getMessage();
            $catalog->last_error = $e->getMessage();
            $catalog->save();

            return $report;
        }

        $domains = $catalog->domains()->whereNull('catalog_removed_at')->orderBy('name')->get();

        foreach ($domains as $domain) {
            try {
                $this->syncDomain($source, $domain, $force, $report);
            } catch (ZoneTransferException|InvalidArgumentException $e) {
                $report->failed[$domain->name] = $e->getMessage();
            }
        }

        $catalog->last_synced_at = now();
        $catalog->last_error = $report->failed === []
            ? null
            : sprintf('%d member zone(s) failed: %s', count($report->failed), implode(', ', array_keys($report->failed)));
        $catalog->save();

        return $report;
    }

    /**
     * Create, adopt, reactivate or dismiss domains to match the catalog members.
     *
     * @param  array<string, string>  $members  member zone => unique ID
     */
    private function applyMembership(CatalogZone $catalog, array $members, CatalogSyncReport $report): void
    {
        $tld = $catalog->tld;
        $wanted = [];

        foreach ($members as $zone => $id) {
            if (! Idn::isValidHostName($zone)) {
                $report->skipped[$zone] = 'invalid domain name';

                continue;
            }

            $name = Idn::toAscii($zone);
            $label = str_ends_with($name, '.'.$tld->name) ? substr($name, 0, -strlen('.'.$tld->name)) : '';

            if ($label === '' || str_contains($label, '.')) {
                $report->skipped[$zone] = "not a second-level domain of .{$tld->name}";

                continue;
            }

            $wanted[$name] = $id;
        }

        DB::transaction(function () use ($catalog, $tld, $wanted, $report) {
            $existing = Domain::query()->whereIn('name', array_keys($wanted))->get()->keyBy('name');

            foreach ($wanted as $name => $id) {
                /** @var Domain|null $domain */
                $domain = $existing->get($name);

                if ($domain === null) {
                    $domain = new Domain([
                        'tld_id' => $tld->id,
                        'name' => $name,
                        'registrant_id' => $catalog->registrant_id,
                        'registrar_id' => $catalog->registrar_id,
                        'statuses' => [],
                        'registered_at' => now(),
                    ]);
                    $domain->forceFill(['catalog_zone_id' => $catalog->id, 'catalog_member_id' => $id])->save();
                    $report->created[] = $name;

                    continue;
                }

                if ($domain->catalog_zone_id !== null && $domain->catalog_zone_id !== $catalog->id) {
                    $report->skipped[$name] = 'managed by another catalog zone';

                    continue;
                }

                if ($domain->catalog_zone_id === null) {
                    $domain->zone_serial = null;
                    $report->adopted[] = $name;
                }

                if ($domain->catalog_removed_at !== null) {
                    $domain->statuses = ($domain->statuses ?? collect())
                        ->reject(fn (DomainStatus $s) => $s === DomainStatus::ServerHold)
                        ->values();
                    $domain->catalog_removed_at = null;
                    $domain->zone_serial = null;
                    $report->reactivated[] = $name;
                }

                $domain->forceFill(['catalog_zone_id' => $catalog->id, 'catalog_member_id' => $id])->save();
            }

            $gone = $catalog->domains()
                ->whereNull('catalog_removed_at')
                ->whereNotIn('name', array_keys($wanted))
                ->get();

            foreach ($gone as $domain) {
                $statuses = $domain->statuses ?? collect();

                if (! $statuses->contains(DomainStatus::ServerHold)) {
                    $statuses = $statuses->push(DomainStatus::ServerHold);
                }

                $domain->statuses = $statuses->values();
                $domain->forceFill(['catalog_removed_at' => now(), 'zone_serial' => null])->save();
                $report->dismissed[] = $domain->name;
            }
        });
    }

    /**
     * Refresh NS, glue and DS of a domain from its zone, when its serial changed.
     */
    private function syncDomain(TransferSource $source, Domain $domain, bool $force, CatalogSyncReport $report): void
    {
        $serial = $this->client->serial($source, $domain->name);

        if (! $force && $domain->zone_serial === $serial) {
            $report->unchanged[] = $domain->name;

            return;
        }

        $delegation = Delegation::fromZone($domain->name, $this->client->transfer($source, $domain->name));

        $changed = DB::transaction(function () use ($domain, $delegation) {
            $changed = $this->applyDelegation($domain, $delegation);

            $domain->forceFill(['zone_serial' => $delegation->serial, 'zone_synced_at' => now()])->save();

            return $changed;
        });

        if ($changed) {
            $report->updated[] = $domain->name;
        } else {
            $report->unchanged[] = $domain->name;
        }
    }

    private function applyDelegation(Domain $domain, Delegation $delegation): bool
    {
        $changed = false;
        $ids = [];

        foreach ($delegation->nameservers as $host) {
            $nameserver = Nameserver::query()->whereHostName($host)->first()
                ?? Nameserver::query()->create(['name' => $host]);

            if (isset($delegation->glue[$host])) {
                $changed = $this->syncAddresses($nameserver, $delegation->glue[$host]) || $changed;
            }

            $ids[] = $nameserver->id;
        }

        $result = $domain->nameservers()->sync($ids);
        $changed = $changed || $result['attached'] !== [] || $result['detached'] !== [];

        $key = fn (array $ds) => sprintf('%d %d %d %s', $ds['key_tag'], $ds['algorithm'], $ds['digest_type'], strtoupper($ds['digest']));

        $current = $domain->dsRecords()->get()
            ->map(fn (DsRecord $ds) => $key($ds->only(['key_tag', 'algorithm', 'digest_type', 'digest'])))
            ->sort()
            ->values()
            ->all();
        $desired = collect($delegation->dsRecords)->map($key)->sort()->values()->all();

        if ($current !== $desired) {
            $domain->dsRecords()->delete();
            $domain->dsRecords()->createMany($delegation->dsRecords);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Replace the addresses of an in-zone nameserver with the ones published in the zone.
     *
     * @param  list<string>  $ips
     */
    private function syncAddresses(Nameserver $nameserver, array $ips): bool
    {
        $normalize = fn (string $ip) => ($packed = @inet_pton($ip)) === false ? $ip : (string) inet_ntop($packed);
        $wanted = array_map($normalize, $ips);
        $changed = false;
        $present = [];

        foreach ($nameserver->addresses()->get() as $address) {
            /** @var NameserverAddress $address */
            $ip = $normalize($address->ip);

            if (! in_array($ip, $wanted, true) || in_array($ip, $present, true)) {
                $address->delete();
                $changed = true;

                continue;
            }

            $present[] = $ip;
        }

        foreach (array_diff($wanted, $present) as $ip) {
            $nameserver->addresses()->create(['ip' => $ip]);
            $changed = true;
        }

        return $changed;
    }
}
