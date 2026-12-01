<?php

namespace App\Console\Commands;

use App\Models\CatalogZone;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tinytld:catalog:list')]
#[Description('List the configured catalog zones and their synchronisation state')]
class ListCatalogZones extends Command
{
    public function handle(): int
    {
        $rows = CatalogZone::query()->with('tld')->withCount('domains')->orderBy('name')->get()
            ->map(fn (CatalogZone $c) => [
                $c->name,
                $c->tld->name,
                "{$c->primary_host}:{$c->primary_port}",
                $c->tsig_name ?? '—',
                $c->enabled ? 'yes' : 'no',
                $c->refresh_interval,
                $c->last_serial ?? '—',
                $c->last_synced_at?->toDateTimeString() ?? '—',
                $c->getAttribute('domains_count'),
                $c->last_error ?? '',
            ]);

        $this->table(['Catalog', 'TLD', 'Primary', 'TSIG key', 'Enabled', 'Interval', 'Serial', 'Last sync', 'Domains', 'Last error'], $rows);

        return self::SUCCESS;
    }
}
