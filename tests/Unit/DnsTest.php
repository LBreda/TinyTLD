<?php

namespace Tests\Unit;

use App\Dns\AxfrClient;
use App\Dns\CatalogZoneParser;
use App\Dns\Delegation;
use App\Dns\Dnssec;
use App\Dns\Message;
use App\Dns\RecordType;
use App\Dns\TransferSource;
use App\Dns\TsigKey;
use App\Dns\ZoneTransferException;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeZoneTransferClient as Z;

class DnsTest extends TestCase
{
    /**
     * RFC 4034 §5.4 example key (flags 256, algorithm 5), owner dskey.example.com.
     */
    private const string RFC_KEY = 'AQOeiiR0GOMYkDshWoSKz9XzfwJr1AYtsmx3TGkJaNXVbfi/2pHm822aJ5iI9BMzNXxeYCmZDRD99WYwYqUSdjMmmAphXdvxegXd/M5+X7OrzKBaMbCVdFLUUh6DhweJBjEVv5f2wwjM9XzcnOf+EPbtG9DMBmADjFDc2w/rljwvFw==';

    private const string RFC_SHA1 = '2BB183AF5F22588179A53B0A98631FAD1A292118';

    private const string RFC_SHA256 = 'D4B7D520E7BB5F0F67674A0CCEB1E3E0614B93C4F9E99B8383F6A1E4469DA50A';

    /** @var resource|null */
    private $server = null;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        parent::tearDown();
    }

    public function test_names_are_decoded_with_compression_pointers(): void
    {
        $wire = Message::header(7, Message::FLAG_QR, 0, 1, 0, 0)
            .Message::encodeName('Example.TEST')
            .pack('nnNn', RecordType::NS, 1, 60, 6)
            ."\x03ns1\xC0\x0C";

        $message = Message::parse($wire);

        $this->assertSame(7, $message->id);
        $this->assertSame('example.test', $message->answers[0]->name);
        $this->assertSame('ns1.example.test', $message->answers[0]->data['target']);

        $loop = Message::header(1, 0, 0, 1, 0, 0)."\xC0\x0C";
        $this->expectException(ZoneTransferException::class);
        Message::parse($loop);
    }

    public function test_key_tag_and_ds_digests_match_rfc_vectors(): void
    {
        [, , $rdata] = Z::dnskey('dskey.example.com', 256, 5, self::RFC_KEY);

        $this->assertSame(60485, Dnssec::keyTag($rdata));
        $this->assertSame(self::RFC_SHA1, Dnssec::digest('DSKEY.example.com.', $rdata, 1));
        $this->assertSame(self::RFC_SHA256, Dnssec::digest('dskey.example.com', $rdata, 2));
    }

    public function test_catalog_members_are_parsed(): void
    {
        $catalog = 'catalog.invalid';
        $records = Z::records([
            [$catalog, RecordType::SOA, Z::soa($catalog, 1)],
            Z::txt('version.'.$catalog, '2'),
            Z::ptr('aaa.zones.'.$catalog, 'one.test'),
            Z::ptr('bbb.zones.'.$catalog, 'two.test'),
            Z::ptr('coo.bbb.zones.'.$catalog, 'other-catalog.invalid'),
            Z::ptr('ccc.zones.'.$catalog, 'broken.test'),
            Z::ptr('ccc.zones.'.$catalog, 'broken2.test'),
            Z::ptr('ddd.zones.'.$catalog, 'one.test'),
        ]);

        $this->assertSame(['one.test' => 'aaa', 'two.test' => 'bbb'], (new CatalogZoneParser)->members($catalog, $records));

        $this->expectException(ZoneTransferException::class);
        (new CatalogZoneParser)->members($catalog, Z::records([Z::txt('version.'.$catalog, '1')]));
    }

    public function test_delegation_uses_sep_dnskeys_and_in_zone_glue(): void
    {
        $zone = 'dskey.example.com';
        $delegation = Delegation::fromZone($zone, Z::records([
            [$zone, RecordType::SOA, Z::soa($zone, 42)],
            Z::ns($zone, 'ns1.'.$zone),
            Z::ns($zone, 'ns.provider.net'),
            Z::address('ns1.'.$zone, '192.0.2.1'),
            Z::address('ns.provider.net', '198.51.100.1'),
            Z::dnskey($zone, 256, 5, self::RFC_KEY),
            Z::dnskey($zone, 257 | Dnssec::FLAG_REVOKE, 5, 'AwEAAd0='),
        ]));

        $this->assertSame(42, $delegation->serial);
        $this->assertSame(['ns.provider.net', 'ns1.dskey.example.com'], $delegation->nameservers);
        $this->assertSame(['ns1.dskey.example.com' => ['192.0.2.1']], $delegation->glue);
        $this->assertSame('dnskey', $delegation->dnssecSource);
        // Without SEP keys every (non revoked) zone key is used.
        $this->assertSame([['key_tag' => 60485, 'algorithm' => 5, 'digest_type' => 2, 'digest' => self::RFC_SHA256]], $delegation->dsRecords);

        $ksk = Z::dnskey($zone, 257, 13, 'mdsswUyr3DPW132mOi8V9xESWE8jTo0dxCjjnopKl+GqJxpVXckHAeF+KkxLbxILfDLUT0rAK9iUzy1L53eKGQ==');
        $withKsk = Delegation::fromZone($zone, Z::records([
            [$zone, RecordType::SOA, Z::soa($zone, 43)],
            Z::ns($zone, 'ns.provider.net'),
            Z::dnskey($zone, 256, 5, self::RFC_KEY),
            $ksk,
        ]));

        $this->assertCount(1, $withKsk->dsRecords);
        $this->assertSame(Dnssec::keyTag($ksk[2]), $withKsk->dsRecords[0]['key_tag']);
        $this->assertSame(13, $withKsk->dsRecords[0]['algorithm']);
        $this->assertSame(Dnssec::digest($zone, $ksk[2], 2), $withKsk->dsRecords[0]['digest']);
    }

    public function test_delegation_prefers_cds_then_cdnskey_and_honours_delete(): void
    {
        $zone = 'dskey.example.com';
        $base = [[$zone, RecordType::SOA, Z::soa($zone, 1)], Z::ns($zone, 'ns.provider.net'), Z::dnskey($zone, 256, 5, self::RFC_KEY)];

        $cds = Delegation::fromZone($zone, Z::records([...$base, Z::cds($zone, 60485, 5, 1, self::RFC_SHA1)]));
        $this->assertSame('cds', $cds->dnssecSource);
        $this->assertSame([['key_tag' => 60485, 'algorithm' => 5, 'digest_type' => 1, 'digest' => self::RFC_SHA1]], $cds->dsRecords);

        $cdnskey = Delegation::fromZone($zone, Z::records([...$base, Z::dnskey($zone, 256, 5, self::RFC_KEY, RecordType::CDNSKEY)]));
        $this->assertSame('cdnskey', $cdnskey->dnssecSource);
        $this->assertSame(self::RFC_SHA256, $cdnskey->dsRecords[0]['digest']);

        $delete = Delegation::fromZone($zone, Z::records([...$base, Z::cds($zone, 0, 0, 0, '00')]));
        $this->assertSame('delete', $delete->dnssecSource);
        $this->assertSame([], $delete->dsRecords);

        $unsigned = Delegation::fromZone($zone, Z::records([$base[0], $base[1]]));
        $this->assertSame('unsigned', $unsigned->dnssecSource);

        $this->expectException(ZoneTransferException::class);
        Delegation::fromZone($zone, Z::records([...$base, Z::cds($zone, 60485, 5, 2, str_repeat('AB', 32))]));
    }

    public function test_axfr_over_tcp_without_tsig(): void
    {
        $source = new TransferSource('127.0.0.1', $this->startServer());
        $client = new AxfrClient;

        $this->assertSame(2026101301, $client->serial($source, 'dskey.example.com.'));

        $records = $client->transfer($source, 'DSKEY.example.com');
        $this->assertCount(7, $records);
        $this->assertSame(RecordType::SOA, $records[0]->type);
        $this->assertSame(RecordType::A, end($records)->type);

        $delegation = Delegation::fromZone('dskey.example.com', $records);
        $this->assertSame(self::RFC_SHA256, $delegation->dsRecords[0]['digest']);
        $this->assertSame(['192.0.2.1', '2001:db8::1'], $delegation->glue['ns1.dskey.example.com']);

        try {
            $client->transfer($source, 'other.example.com');
            $this->fail('Expected a NOTAUTH error.');
        } catch (ZoneTransferException $e) {
            $this->assertStringContainsString('NOTAUTH', $e->getMessage());
        }
    }

    public function test_axfr_with_tsig_verifies_multi_message_signatures(): void
    {
        $secret = base64_encode(random_bytes(32));
        $port = $this->startServer('xfr-key', $secret);

        $client = new AxfrClient;
        $signed = new TransferSource('127.0.0.1', $port, TsigKey::fromBase64('xfr-key.', 'HMAC-SHA256', $secret));

        $this->assertSame(2026101301, $client->serial($signed, 'dskey.example.com'));
        $this->assertCount(7, $client->transfer($signed, 'dskey.example.com'));

        $wrong = new TransferSource('127.0.0.1', $port, TsigKey::fromBase64('xfr-key', 'hmac-sha256', base64_encode(random_bytes(32))));

        try {
            $client->transfer($wrong, 'dskey.example.com');
            $this->fail('Expected a TSIG failure.');
        } catch (ZoneTransferException $e) {
            $this->assertStringContainsString('BADSIG', $e->getMessage());
        }

        $this->expectException(ZoneTransferException::class);
        $this->expectExceptionMessage('not TSIG signed');
        $client->transfer(new TransferSource('127.0.0.1', $this->startServer(), $signed->key), 'dskey.example.com');
    }

    private function startServer(string ...$tsig): int
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        $command = [PHP_BINARY, __DIR__.'/../Fixtures/fake-axfr-server.php', ...$tsig];
        $this->server = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($this->server);

        $port = (int) trim((string) fgets($pipes[1]));

        if ($port === 0) {
            $this->fail('Fake DNS server did not start: '.stream_get_contents($pipes[2]));
        }

        return $port;
    }
}
