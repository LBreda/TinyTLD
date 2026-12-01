<?php

namespace Tests\Feature;

use App\Dns\Dnssec;
use App\Dns\ZoneTransferClient;
use App\Enums\DomainStatus;
use App\Models\CatalogZone;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Nameserver;
use App\Models\Registrar;
use App\Models\Tld;
use App\Services\CatalogSyncReport;
use App\Services\CatalogZoneSynchronizer;
use App\Services\ZoneFileGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeZoneTransferClient as Z;
use Tests\TestCase;

class CatalogZoneSyncTest extends TestCase
{
    use RefreshDatabase;

    private const string CATALOG = 'catalog.invalid';

    private const string KSK = 'mdsswUyr3DPW132mOi8V9xESWE8jTo0dxCjjnopKl+GqJxpVXckHAeF+KkxLbxILfDLUT0rAK9iUzy1L53eKGQ==';

    private const string NEW_KSK = 'oJMRESz5E4gYzS/q6XDrvU1qMPYIjCWzJaOau8XNEZeqCYKD5ar0IRd8KqXXFJkqmVfRvMGPmM1x8fGAa2XhSA==';

    private Tld $tld;

    private CatalogZone $catalog;

    private Z $dns;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tld = Tld::factory()->create(['name' => 'test']);
        $this->catalog = CatalogZone::factory()->create([
            'name' => self::CATALOG.'.',
            'tld_id' => $this->tld->id,
            'registrar_id' => Registrar::factory()->create()->id,
        ]);
        $this->dns = new Z;
        $this->app->instance(ZoneTransferClient::class, $this->dns);
    }

    /**
     * @param  array<string, string>  $members  id => zone
     */
    private function publishCatalog(int $serial, array $members): void
    {
        $records = [Z::ns(self::CATALOG, 'invalid'), Z::txt('version.'.self::CATALOG, '2')];

        foreach ($members as $id => $zone) {
            $records[] = Z::ptr("{$id}.zones.".self::CATALOG, $zone);
        }

        $this->dns->publish(self::CATALOG, $serial, $records);
    }

    /**
     * @param  list<array{0: string, 1: int, 2: string}>  $extra
     */
    private function publishMember(string $zone, int $serial, array $extra = []): void
    {
        $this->dns->publish($zone, $serial, [
            Z::ns($zone, "ns1.{$zone}"),
            Z::ns($zone, 'ns.provider.net'),
            Z::address("ns1.{$zone}", '192.0.2.10'),
            Z::address("ns1.{$zone}", '2001:db8::10'),
            ...$extra,
        ]);
    }

    private function sync(bool $force = false): CatalogSyncReport
    {
        return app(CatalogZoneSynchronizer::class)->sync($this->catalog->fresh(), $force);
    }

    /**
     * @return list<string>
     */
    private function ds(string $domain): array
    {
        return Domain::query()->whereHostName($domain)->firstOrFail()->dsRecords()->orderBy('key_tag')->get()
            ->map(fn ($ds) => "{$ds->key_tag} {$ds->algorithm} {$ds->digest_type} {$ds->digest}")
            ->all();
    }

    private function expectedDs(string $zone, string $key, int $algorithm = 13): string
    {
        [, , $rdata] = Z::dnskey($zone, 257, $algorithm, $key);

        return sprintf('%d %d 2 %s', Dnssec::keyTag($rdata), $algorithm, Dnssec::digest($zone, $rdata, 2));
    }

    public function test_new_member_zones_are_imported_with_nameservers_glue_and_ds(): void
    {
        $this->publishCatalog(1, ['m1' => 'alpha.test', 'm2' => 'beta.test', 'm3' => 'deep.sub.test', 'm4' => 'other.example']);
        $this->publishMember('alpha.test', 10, [Z::dnskey('alpha.test', 257, 13, self::KSK), Z::dnskey('alpha.test', 256, 13, self::NEW_KSK)]);
        $this->publishMember('beta.test', 20);

        $report = $this->sync();

        $this->assertTrue($report->successful());
        $this->assertSame(['alpha.test', 'beta.test'], $report->created);
        $this->assertSame(['deep.sub.test', 'other.example'], array_keys($report->skipped));
        $this->assertSame(['alpha.test', 'beta.test'], $report->updated);

        $alpha = Domain::query()->whereHostName('alpha.test')->firstOrFail();
        $this->assertSame($this->catalog->id, $alpha->catalog_zone_id);
        $this->assertSame('m1', $alpha->catalog_member_id);
        $this->assertSame($this->catalog->registrant_id, $alpha->registrant_id);
        $this->assertSame($this->catalog->registrar_id, $alpha->registrar_id);
        $this->assertSame(10, $alpha->zone_serial);
        $this->assertSame(['ns.provider.net', 'ns1.alpha.test'], $alpha->nameservers()->orderBy('name')->pluck('name')->all());
        $this->assertEqualsCanonicalizing(
            ['192.0.2.10', '2001:db8::10'],
            Nameserver::query()->whereHostName('ns1.alpha.test')->firstOrFail()->addresses()->pluck('ip')->all(),
        );
        $this->assertSame([$this->expectedDs('alpha.test', self::KSK)], $this->ds('alpha.test'));
        $this->assertSame([], $this->ds('beta.test'));

        $catalog = $this->catalog->fresh();
        $this->assertSame(1, $catalog->last_serial);
        $this->assertNotNull($catalog->last_synced_at);
        $this->assertNull($catalog->last_error);

        $zone = app(ZoneFileGenerator::class)->generate($this->tld->fresh());
        $this->assertStringContainsString('alpha.test.', $zone);
        $this->assertMatchesRegularExpression('/alpha\.test\.\s+IN DS\s+\d+ 13 2 [0-9A-F]{64}/', $zone);
        $this->assertMatchesRegularExpression('/ns1\.alpha\.test\.\s+IN AAAA\s+2001:db8::10/', $zone);
    }

    public function test_unchanged_serials_skip_transfers_and_key_rollover_updates_ds(): void
    {
        $this->publishCatalog(1, ['m1' => 'alpha.test']);
        $this->publishMember('alpha.test', 10, [Z::dnskey('alpha.test', 257, 13, self::KSK)]);
        $this->sync();
        $this->dns->transfers = [];

        $report = $this->sync();
        $this->assertFalse($report->catalogTransferred);
        $this->assertSame(['alpha.test'], $report->unchanged);
        $this->assertSame([], $this->dns->transfers);

        // Rollover: the child publishes the new KSK and signals it with CDS.
        [, , $newKey] = Z::dnskey('alpha.test', 257, 13, self::NEW_KSK);
        $this->publishMember('alpha.test', 11, [
            Z::dnskey('alpha.test', 257, 13, self::KSK),
            Z::dnskey('alpha.test', 257, 13, self::NEW_KSK),
            Z::cds('alpha.test', Dnssec::keyTag($newKey), 13, 2, Dnssec::digest('alpha.test', $newKey, 2)),
        ]);

        $report = $this->sync();
        $this->assertSame(['alpha.test'], $report->updated);
        $this->assertSame(['alpha.test'], $this->dns->transfers);
        $this->assertSame([$this->expectedDs('alpha.test', self::NEW_KSK)], $this->ds('alpha.test'));

        // CDS "delete" removes the delegation signer records.
        $this->publishMember('alpha.test', 12, [Z::dnskey('alpha.test', 257, 13, self::NEW_KSK), Z::cds('alpha.test', 0, 0, 0, '00')]);
        $this->sync();
        $this->assertSame([], $this->ds('alpha.test'));
    }

    public function test_removed_members_are_put_on_hold_and_reactivated_when_back(): void
    {
        $this->publishCatalog(1, ['m1' => 'alpha.test', 'm2' => 'beta.test']);
        $this->publishMember('alpha.test', 10);
        $this->publishMember('beta.test', 10);
        $this->sync();

        $this->publishCatalog(2, ['m1' => 'alpha.test']);
        $report = $this->sync();

        $this->assertSame(['beta.test'], $report->dismissed);
        $beta = Domain::query()->whereHostName('beta.test')->firstOrFail();
        $this->assertTrue($beta->hasStatus(DomainStatus::ServerHold));
        $this->assertNotNull($beta->catalog_removed_at);
        $this->assertStringNotContainsString('beta.test', app(ZoneFileGenerator::class)->generate($this->tld->fresh()));
        $this->assertNotContains('beta.test', [...$report->updated, ...$report->unchanged]);

        $this->publishCatalog(3, ['m1' => 'alpha.test', 'm9' => 'beta.test']);
        $report = $this->sync();

        $this->assertSame(['beta.test'], $report->reactivated);
        $beta->refresh();
        $this->assertFalse($beta->hasStatus(DomainStatus::ServerHold));
        $this->assertNull($beta->catalog_removed_at);
        $this->assertSame('m9', $beta->catalog_member_id);
        $this->assertStringContainsString('beta.test', app(ZoneFileGenerator::class)->generate($this->tld->fresh()));
    }

    public function test_existing_domains_are_adopted_unless_owned_by_another_catalog(): void
    {
        $registrant = Contact::factory()->create();
        $manual = Domain::factory()->create(['tld_id' => $this->tld->id, 'name' => 'manual.test', 'registrant_id' => $registrant->id]);
        $other = CatalogZone::factory()->create(['tld_id' => $this->tld->id]);
        $foreign = Domain::factory()->create(['tld_id' => $this->tld->id, 'name' => 'foreign.test']);
        $foreign->forceFill(['catalog_zone_id' => $other->id])->save();

        $this->publishCatalog(1, ['a' => 'manual.test', 'b' => 'foreign.test']);
        $this->publishMember('manual.test', 5);
        $this->publishMember('foreign.test', 5);

        $report = $this->sync();

        $this->assertSame(['manual.test'], $report->adopted);
        $this->assertSame(['foreign.test' => 'managed by another catalog zone'], $report->skipped);
        $manual->refresh();
        $this->assertSame($this->catalog->id, $manual->catalog_zone_id);
        $this->assertSame($registrant->id, $manual->registrant_id);
        $this->assertSame($other->id, $foreign->fresh()->catalog_zone_id);
        $this->assertNotContains('foreign.test', $this->dns->transfers);
    }

    public function test_transfer_failures_are_recorded(): void
    {
        $this->dns->failures[self::CATALOG] = 'Server answered REFUSED for [catalog.invalid].';

        $report = $this->sync();

        $this->assertFalse($report->successful());
        $this->assertSame('Server answered REFUSED for [catalog.invalid].', $this->catalog->fresh()->last_error);
        $this->assertSame(0, Domain::query()->count());

        unset($this->dns->failures[self::CATALOG]);
        $this->publishCatalog(1, ['m1' => 'alpha.test', 'm2' => 'beta.test']);
        $this->publishMember('alpha.test', 1);

        $report = $this->sync();

        $this->assertSame(['alpha.test', 'beta.test'], $report->created);
        $this->assertSame(['beta.test'], array_keys($report->failed));
        $this->assertStringContainsString('beta.test', (string) $this->catalog->fresh()->last_error);
        $this->assertSame(2, Domain::query()->whereHostName('alpha.test')->firstOrFail()->nameservers()->count());
    }

    public function test_catalog_commands(): void
    {
        $contact = Contact::factory()->create(['handle' => 'C-IMPORT']);
        $secret = base64_encode('0123456789abcdef0123456789abcdef');

        $this->artisan('tinytld:catalog:add', ['name' => 'hosted.invalid', '--tld' => 'test', '--primary' => '2001:db8::53', '--registrant' => 'C-IMPORT', '--tsig-name' => 'xfr', '--tsig-secret' => $secret, '--interval' => 600])
            ->assertSuccessful();

        $catalog = CatalogZone::query()->where('name', 'hosted.invalid')->firstOrFail();
        $this->assertSame($contact->id, $catalog->registrant_id);
        $this->assertSame(600, $catalog->refresh_interval);
        $this->assertSame('tcp://[2001:db8::53]:53', $catalog->transferSource()->address());
        $this->assertSame('hmac-sha256', $catalog->transferSource()->key?->algorithm);

        $this->artisan('tinytld:catalog:add', ['name' => 'hosted.invalid', '--tld' => 'test'])->assertFailed();
        $this->artisan('tinytld:catalog:add', ['name' => 'bad.invalid', '--tld' => 'test', '--primary' => 'x', '--registrant' => 'C-IMPORT', '--tsig-name' => 'k', '--tsig-secret' => '!!'])->assertFailed();
        $this->artisan('tinytld:catalog:add', ['name' => 'hosted.invalid', '--update' => true, '--primary' => '192.0.2.1'])->assertSuccessful();
        $this->assertSame('192.0.2.1', $catalog->fresh()->primary_host);
        $this->assertSame(600, $catalog->fresh()->refresh_interval);

        $this->artisan('tinytld:catalog:list')->expectsOutputToContain('hosted.invalid')->assertSuccessful();

        // Scheduled run: only due catalogs are synchronised.
        $this->publishCatalog(1, ['m1' => 'alpha.test']);
        $this->publishMember('alpha.test', 1);
        $this->catalog->forceFill(['last_checked_at' => now()])->save();
        $catalog->forceFill(['enabled' => false])->save();

        $this->artisan('tinytld:catalog:sync')->assertSuccessful();
        $this->assertSame(0, Domain::query()->count());

        $this->travel(2)->hours();
        $this->artisan('tinytld:catalog:sync')->expectsOutputToContain('1 created')->assertSuccessful();
        $this->assertSame(1, Domain::query()->count());

        $this->artisan('tinytld:catalog:sync', ['catalog' => ['hosted.invalid']])->assertFailed();
        $this->artisan('tinytld:catalog:sync', ['catalog' => ['nope.invalid']])->assertFailed();

        $this->artisan('tinytld:catalog:remove', ['name' => self::CATALOG])->assertSuccessful();
        $this->assertNull(Domain::query()->firstOrFail()->catalog_zone_id);
    }
}
