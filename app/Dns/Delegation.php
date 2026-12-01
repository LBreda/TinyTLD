<?php

namespace App\Dns;

/**
 * Delegation data (NS, glue, DS) the parent zone needs for a child zone,
 * derived from a full transfer of the child.
 */
final readonly class Delegation
{
    /**
     * @param  list<string>  $nameservers  apex NS targets, sorted
     * @param  array<string, list<string>>  $glue  in-zone host => addresses
     * @param  list<array{key_tag: int, algorithm: int, digest_type: int, digest: string}>  $dsRecords  sorted
     * @param  string  $dnssecSource  cds|cdnskey|dnskey|unsigned|delete
     */
    public function __construct(
        public int $serial,
        public array $nameservers,
        public array $glue,
        public array $dsRecords,
        public string $dnssecSource,
    ) {}

    /**
     * @param  list<ResourceRecord>  $records
     *
     * @throws ZoneTransferException
     */
    public static function fromZone(string $zone, array $records): self
    {
        $zone = strtolower(rtrim(trim($zone), '.'));
        $serial = null;
        $nameservers = [];
        /** @var array<string, list<string>> $addresses */
        $addresses = [];
        $dnskeys = [];
        $cds = [];
        $cdnskeys = [];

        foreach ($records as $record) {
            if ($record->name === $zone) {
                match ($record->type) {
                    RecordType::SOA => $serial ??= (int) ($record->data['serial'] ?? 0),
                    RecordType::NS => $nameservers[] = (string) $record->data['target'],
                    RecordType::DNSKEY => $dnskeys[] = $record,
                    RecordType::CDS => $cds[] = $record,
                    RecordType::CDNSKEY => $cdnskeys[] = $record,
                    default => null,
                };
            }

            if (in_array($record->type, [RecordType::A, RecordType::AAAA], true) && isset($record->data['ip'])) {
                $addresses[$record->name][] = (string) $record->data['ip'];
            }
        }

        if ($serial === null) {
            throw new ZoneTransferException("Zone [{$zone}] has no SOA record.");
        }

        $nameservers = array_values(array_unique($nameservers));
        sort($nameservers, SORT_STRING);

        if ($nameservers === []) {
            throw new ZoneTransferException("Zone [{$zone}] has no apex NS records.");
        }

        $glue = [];

        foreach ($nameservers as $host) {
            if (($host === $zone || str_ends_with($host, '.'.$zone)) && isset($addresses[$host])) {
                $ips = array_values(array_unique($addresses[$host]));
                sort($ips, SORT_STRING);
                $glue[$host] = $ips;
            }
        }

        [$source, $ds] = self::dsRecords($zone, $dnskeys, $cds, $cdnskeys);

        return new self($serial, $nameservers, $glue, $ds, $source);
    }

    /**
     * Pick the DS set: CDS, then CDNSKEY (RFC 7344, RFC 8078), then the zone's SEP keys.
     *
     * @param  list<ResourceRecord>  $dnskeys
     * @param  list<ResourceRecord>  $cds
     * @param  list<ResourceRecord>  $cdnskeys
     * @return array{0: string, 1: list<array{key_tag: int, algorithm: int, digest_type: int, digest: string}>}
     */
    private static function dsRecords(string $zone, array $dnskeys, array $cds, array $cdnskeys): array
    {
        $keys = array_values(array_filter($dnskeys, fn (ResourceRecord $k) => isset($k->data['flags'])
            && ($k->data['flags'] & Dnssec::FLAG_ZONE)
            && ! ($k->data['flags'] & Dnssec::FLAG_REVOKE)
            && $k->data['protocol'] === 3));

        if ($cds !== []) {
            $live = array_values(array_filter($cds, fn (ResourceRecord $r) => ($r->data['algorithm'] ?? 0) !== 0));

            if ($live === []) {
                return ['delete', []];
            }

            $ds = [];

            foreach ($live as $record) {
                $entry = [
                    'key_tag' => (int) $record->data['keyTag'],
                    'algorithm' => (int) $record->data['algorithm'],
                    'digest_type' => (int) $record->data['digestType'],
                    'digest' => (string) $record->data['digest'],
                ];

                if (! self::matchesKey($zone, $entry, $keys)) {
                    throw new ZoneTransferException("CDS {$entry['key_tag']} of [{$zone}] does not match any DNSKEY.");
                }

                $ds[] = $entry;
            }

            return ['cds', self::sorted($ds)];
        }

        if ($cdnskeys !== []) {
            $live = array_values(array_filter($cdnskeys, fn (ResourceRecord $r) => ($r->data['algorithm'] ?? 0) !== 0));

            if ($live === []) {
                return ['delete', []];
            }

            $published = array_map(fn (ResourceRecord $k) => $k->rdata, $keys);

            foreach ($live as $record) {
                if (! in_array($record->rdata, $published, true)) {
                    throw new ZoneTransferException("CDNSKEY of [{$zone}] does not match any DNSKEY.");
                }
            }

            return ['cdnskey', self::fromKeys($zone, $live)];
        }

        if ($keys === []) {
            return ['unsigned', []];
        }

        $sep = array_values(array_filter($keys, fn (ResourceRecord $k) => (bool) ($k->data['flags'] & Dnssec::FLAG_SEP)));

        return ['dnskey', self::fromKeys($zone, $sep !== [] ? $sep : $keys)];
    }

    /**
     * @param  list<ResourceRecord>  $keys
     * @return list<array{key_tag: int, algorithm: int, digest_type: int, digest: string}>
     */
    private static function fromKeys(string $zone, array $keys): array
    {
        $ds = array_map(fn (ResourceRecord $key) => [
            'key_tag' => Dnssec::keyTag($key->rdata),
            'algorithm' => (int) $key->data['algorithm'],
            'digest_type' => Dnssec::DEFAULT_DIGEST,
            'digest' => Dnssec::digest($zone, $key->rdata, Dnssec::DEFAULT_DIGEST),
        ], $keys);

        return self::sorted($ds);
    }

    /**
     * @param  array{key_tag: int, algorithm: int, digest_type: int, digest: string}  $ds
     * @param  list<ResourceRecord>  $keys
     */
    private static function matchesKey(string $zone, array $ds, array $keys): bool
    {
        foreach ($keys as $key) {
            if (Dnssec::keyTag($key->rdata) !== $ds['key_tag'] || $key->data['algorithm'] !== $ds['algorithm']) {
                continue;
            }

            // Digest types we cannot compute are accepted on key tag and algorithm alone.
            if (! isset(Dnssec::DIGESTS[$ds['digest_type']])
                || hash_equals(Dnssec::digest($zone, $key->rdata, $ds['digest_type']), $ds['digest'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{key_tag: int, algorithm: int, digest_type: int, digest: string}>  $ds
     * @return list<array{key_tag: int, algorithm: int, digest_type: int, digest: string}>
     */
    private static function sorted(array $ds): array
    {
        $unique = [];

        foreach ($ds as $entry) {
            $unique[implode(' ', $entry)] = $entry;
        }

        usort($unique, fn (array $a, array $b) => [$a['key_tag'], $a['algorithm'], $a['digest_type'], $a['digest']]
            <=> [$b['key_tag'], $b['algorithm'], $b['digest_type'], $b['digest']]);

        return $unique;
    }
}
