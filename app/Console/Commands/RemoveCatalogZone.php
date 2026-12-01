<?php

namespace App\Console\Commands;

use App\Models\CatalogZone;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tinytld:catalog:remove {name : Catalog zone name}')]
#[Description('Stop importing a catalog zone; its domains are kept and become manually managed')]
class RemoveCatalogZone extends Command
{
    public function handle(): int
    {
        $name = strtolower(rtrim(trim((string) $this->argument('name')), '.'));
        $catalog = CatalogZone::query()->where('name', $name)->first();

        if ($catalog === null) {
            $this->error("Unknown catalog zone [{$name}].");

            return self::FAILURE;
        }

        $catalog->delete();

        $this->info("Catalog zone [{$name}] removed.");

        return self::SUCCESS;
    }
}
