<?php

namespace App\Console\Commands;

use App\Models\CatalogZone;
use App\Services\CatalogSyncReport;
use App\Services\CatalogZoneSynchronizer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tinytld:catalog:sync
    {catalog?* : Catalog zone names; defaults to every enabled catalog whose refresh interval elapsed}
    {--force : Transfer every zone even when its SOA serial did not change}')]
#[Description('Import member zones from catalog zones via AXFR and refresh their NS and DNSSEC data')]
class SyncCatalogZones extends Command
{
    public function handle(CatalogZoneSynchronizer $synchronizer): int
    {
        /** @var list<string> $names */
        $names = array_map(fn (string $n) => strtolower(rtrim(trim($n), '.')), (array) $this->argument('catalog'));
        $force = (bool) $this->option('force');

        if ($names !== []) {
            $catalogs = CatalogZone::query()->whereIn('name', $names)->orderBy('name')->get();
            $missing = array_diff($names, $catalogs->pluck('name')->all());

            if ($missing !== []) {
                $this->error('Unknown catalog zone(s): '.implode(', ', $missing).'.');

                return self::FAILURE;
            }
        } else {
            $catalogs = CatalogZone::query()->where('enabled', true)->orderBy('name')->get()
                ->filter(fn (CatalogZone $catalog) => $force || $catalog->isDue());
        }

        $status = self::SUCCESS;

        foreach ($catalogs as $catalog) {
            $report = $synchronizer->sync($catalog, $force);
            $this->render($catalog, $report);

            if (! $report->successful()) {
                $status = self::FAILURE;
            }
        }

        return $status;
    }

    private function render(CatalogZone $catalog, CatalogSyncReport $report): void
    {
        if ($report->error !== null) {
            $this->error("[{$catalog->name}] {$report->error}");

            return;
        }

        $this->info(sprintf(
            '[%s] serial %d%s: %d created, %d adopted, %d reactivated, %d dismissed, %d updated, %d unchanged, %d skipped, %d failed.',
            $catalog->name,
            $report->serial,
            $report->catalogTransferred ? ' (transferred)' : ' (unchanged)',
            count($report->created),
            count($report->adopted),
            count($report->reactivated),
            count($report->dismissed),
            count($report->updated),
            count($report->unchanged),
            count($report->skipped),
            count($report->failed),
        ));

        foreach (['created', 'adopted', 'reactivated', 'dismissed', 'updated'] as $kind) {
            foreach ($report->{$kind} as $name) {
                $this->line("  {$kind}: {$name}", verbosity: 'v');
            }
        }

        foreach ($report->skipped as $name => $reason) {
            $this->warn("  skipped {$name}: {$reason}");
        }

        foreach ($report->failed as $name => $error) {
            $this->error("  failed {$name}: {$error}");
        }
    }
}
