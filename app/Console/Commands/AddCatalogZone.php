<?php

namespace App\Console\Commands;

use App\Dns\TsigKey;
use App\Models\CatalogZone;
use App\Models\Contact;
use App\Models\Registrar;
use App\Models\Tld;
use App\Support\Idn;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('tinytld:catalog:add
    {name : Catalog zone name, e.g. catalog.invalid}
    {--tld= : TLD the member zones belong to}
    {--primary= : Primary server (IP or host name) to transfer zones from}
    {--port=53 : Primary server TCP port}
    {--registrant= : Handle of the contact used as registrant of imported domains}
    {--registrar= : Handle of the sponsoring registrar of imported domains}
    {--tsig-name= : TSIG key name}
    {--tsig-algorithm=hmac-sha256 : TSIG algorithm}
    {--tsig-secret= : TSIG secret (base64)}
    {--interval=3600 : Refresh interval in seconds}
    {--update : Update the catalog if it already exists}')]
#[Description('Configure a catalog zone whose member zones are imported via AXFR')]
class AddCatalogZone extends Command
{
    public function handle(): int
    {
        $name = strtolower(rtrim(trim((string) $this->argument('name')), '.'));
        $catalog = CatalogZone::query()->where('name', $name)->first();

        if ($catalog !== null && ! $this->option('update')) {
            $this->error("Catalog zone [{$name}] already exists; use --update to change it.");

            return self::FAILURE;
        }

        $catalog ??= new CatalogZone(['name' => $name]);

        if (! Idn::isValidHostName($name)) {
            $this->error("Invalid catalog zone name [{$name}].");

            return self::FAILURE;
        }

        if (($tldName = $this->option('tld')) !== null) {
            $tld = Idn::isValidHostName((string) $tldName) ? Tld::query()->whereHostName((string) $tldName)->first() : null;

            if ($tld === null) {
                $this->error("Unknown TLD [{$tldName}].");

                return self::FAILURE;
            }

            $catalog->tld_id = $tld->id;
        }

        if (($handle = $this->option('registrant')) !== null) {
            $contact = Contact::query()->where('handle', $handle)->first();

            if ($contact === null) {
                $this->error("Unknown contact [{$handle}].");

                return self::FAILURE;
            }

            $catalog->registrant_id = $contact->id;
        }

        if (($handle = $this->option('registrar')) !== null) {
            $registrar = $handle === '' ? null : Registrar::query()->where('handle', $handle)->first();

            if ($handle !== '' && $registrar === null) {
                $this->error("Unknown registrar [{$handle}].");

                return self::FAILURE;
            }

            $catalog->registrar_id = $registrar?->id;
        }

        if (($primary = $this->option('primary')) !== null) {
            $catalog->primary_host = (string) $primary;
        }

        if (! $catalog->exists || $this->input->hasParameterOption('--port')) {
            $catalog->primary_port = (int) $this->option('port');
        }

        if (! $catalog->exists || $this->input->hasParameterOption('--interval')) {
            $catalog->refresh_interval = max(60, (int) $this->option('interval'));
        }

        if (($tsigName = $this->option('tsig-name')) !== null) {
            $catalog->tsig_name = $tsigName === '' ? null : (string) $tsigName;
            $catalog->tsig_algorithm = $tsigName === '' ? null : (string) $this->option('tsig-algorithm');
            $catalog->tsig_secret = $tsigName === '' ? null : $this->option('tsig-secret');
        }

        foreach (['tld_id' => '--tld', 'registrant_id' => '--registrant', 'primary_host' => '--primary'] as $attribute => $option) {
            if (empty($catalog->{$attribute})) {
                $this->error("The {$option} option is required.");

                return self::FAILURE;
            }
        }

        if ($catalog->tsig_name !== null) {
            try {
                TsigKey::fromBase64($catalog->tsig_name, (string) $catalog->tsig_algorithm, (string) $catalog->tsig_secret);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        $catalog->save();

        $this->info("Catalog zone [{$catalog->name}] saved; run tinytld:catalog:sync to import it now.");

        return self::SUCCESS;
    }
}
