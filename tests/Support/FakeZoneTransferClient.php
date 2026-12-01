<?php

namespace Tests\Support;

use App\Dns\Message;
use App\Dns\RecordType;
use App\Dns\ResourceRecord;
use App\Dns\TransferSource;
use App\Dns\ZoneTransferClient;
use App\Dns\ZoneTransferException;

/**
 * In-memory primary server for catalog synchronisation tests.
 */
class FakeZoneTransferClient implements ZoneTransferClient
{
    /** @var array<string, list<ResourceRecord>> */
    public array $zones = [];

    /** @var array<string, string> zone => error message */
    public array $failures = [];

    /** @var list<string> zones fully transferred, in order */
    public array $transfers = [];

    /**
     * Publish a zone. Records are [owner, type, rdata] tuples; the SOA is added automatically.
     *
     * @param  list<array{0: string, 1: int, 2: string}>  $records
     */
    public function publish(string $zone, int $serial, array $records): void
    {
        $this->zones[$zone] = self::records([[$zone, RecordType::SOA, self::soa($zone, $serial)], ...$records]);
    }

    public function serial(TransferSource $source, string $zone): int
    {
        return (int) $this->zone($zone)[0]->data['serial'];
    }

    public function transfer(TransferSource $source, string $zone): array
    {
        $records = $this->zone($zone);
        $this->transfers[] = $zone;

        return $records;
    }

    /**
     * @return list<ResourceRecord>
     */
    private function zone(string $zone): array
    {
        if (isset($this->failures[$zone])) {
            throw new ZoneTransferException($this->failures[$zone]);
        }

        return $this->zones[$zone] ?? throw new ZoneTransferException("Server answered NOTAUTH for [{$zone}].");
    }

    /**
     * Encode the tuples in a DNS message and decode them back with the real parser.
     *
     * @param  list<array{0: string, 1: int, 2: string}>  $records
     * @return list<ResourceRecord>
     */
    public static function records(array $records): array
    {
        $wire = Message::header(1, Message::FLAG_QR, 0, count($records), 0, 0);

        foreach ($records as [$owner, $type, $rdata]) {
            $wire .= Message::encodeRecord($owner, $type, RecordType::CLASS_IN, 3600, $rdata);
        }

        return Message::parse($wire)->answers;
    }

    public static function soa(string $zone, int $serial): string
    {
        return Message::encodeName('ns1.'.$zone).Message::encodeName('hostmaster.'.$zone).pack('NNNNN', $serial, 7200, 3600, 1209600, 300);
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    public static function ns(string $owner, string $host): array
    {
        return [$owner, RecordType::NS, Message::encodeName($host)];
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    public static function ptr(string $owner, string $target): array
    {
        return [$owner, RecordType::PTR, Message::encodeName($target)];
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    public static function txt(string $owner, string $text): array
    {
        return [$owner, RecordType::TXT, chr(strlen($text)).$text];
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    public static function address(string $owner, string $ip): array
    {
        return [$owner, str_contains($ip, ':') ? RecordType::AAAA : RecordType::A, (string) inet_pton($ip)];
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    public static function dnskey(string $owner, int $flags, int $algorithm, string $publicKey, int $type = RecordType::DNSKEY): array
    {
        return [$owner, $type, pack('nCC', $flags, 3, $algorithm).base64_decode($publicKey)];
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    public static function cds(string $owner, int $keyTag, int $algorithm, int $digestType, string $digest): array
    {
        return [$owner, RecordType::CDS, pack('nCC', $keyTag, $algorithm, $digestType).hex2bin($digest)];
    }
}
