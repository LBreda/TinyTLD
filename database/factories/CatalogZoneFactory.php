<?php

namespace Database\Factories;

use App\Models\CatalogZone;
use App\Models\Contact;
use App\Models\Tld;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CatalogZone>
 */
class CatalogZoneFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->lexify('catalog-????').'.invalid',
            'tld_id' => Tld::factory(),
            'primary_host' => '192.0.2.53',
            'primary_port' => 53,
            'registrant_id' => Contact::factory(),
            'registrar_id' => null,
            'refresh_interval' => 3600,
            'enabled' => true,
        ];
    }
}
