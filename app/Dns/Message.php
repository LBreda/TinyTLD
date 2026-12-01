<?php

namespace App\Dns;

/**
 * Minimal DNS message codec (RFC 1035) for queries and zone transfer responses.
 */
final readonly class Message
{
    public const int HEADER_SIZE = 12;

    public const int FLAG_QR = 0x8000;

    /**
     * @param  list<ResourceRecord>  $answers
     * @param  list<ResourceRecord>  $authority
     * @param  list<ResourceRecord>  $additional
     * @param  int|null  $tsigOffset  byte offset of the trailing TSIG RR, when present
     */
    public function __construct(
        public int $id,
        public int $flags,
        public array $answers,
        public array $authority = [],
        public array $additional = [],
        public ?ResourceRecord $tsig = null,
        public ?int $tsigOffset = null,
    ) {}

    public function isResponse(): bool
    {
        return ($this->flags & self::FLAG_QR) !== 0;
    }

    public function rcode(): int
    {
        return $this->flags & 0x000F;
    }

    /**
     * Build a query message in wire format.
     */
    public static function query(int $id, string $name, int $type, int $class = RecordType::CLASS_IN): string
    {
        return self::header($id, 0, 1, 0, 0, 0)
            .self::encodeName($name)
            .pack('nn', $type, $class);
    }

    /**
     * Read a big-endian 16-bit integer.
     */
    public static function uint16(string $wire, int $offset = 0): int
    {
        return self::unpack('nvalue', $wire, $offset, 2)['value'];
    }

    public static function header(int $id, int $flags, int $qd, int $an, int $ns, int $ar): string
    {
        return pack('nnnnnn', $id, $flags, $qd, $an, $ns, $ar);
    }

    /**
     * Encode a resource record (uncompressed).
     */
    public static function encodeRecord(string $name, int $type, int $class, int $ttl, string $rdata): string
    {
        return self::encodeName($name).pack('nnNn', $type, $class, $ttl, strlen($rdata)).$rdata;
    }

    /**
     * Encode a domain name in uncompressed wire format.
     */
    public static function encodeName(string $name): string
    {
        $name = rtrim(trim($name), '.');
        $wire = '';

        if ($name !== '') {
            foreach (explode('.', $name) as $label) {
                if ($label === '' || strlen($label) > 63) {
                    throw new ZoneTransferException("Invalid domain name [{$name}].");
                }

                $wire .= chr(strlen($label)).$label;
            }
        }

        if (strlen($wire) + 1 > 255) {
            throw new ZoneTransferException("Domain name too long [{$name}].");
        }

        return $wire."\0";
    }

    /**
     * Decode a (possibly compressed) domain name, advancing $offset past it.
     */
    public static function decodeName(string $wire, int &$offset): string
    {
        $labels = [];
        $position = $offset;
        $jumped = false;
        $hops = 0;
        $length = strlen($wire);

        while (true) {
            if ($position >= $length) {
                throw new ZoneTransferException('Truncated domain name.');
            }

            $byte = ord($wire[$position]);

            if ($byte === 0) {
                $position++;

                break;
            }

            if (($byte & 0xC0) === 0xC0) {
                if ($position + 1 >= $length || ++$hops > 127) {
                    throw new ZoneTransferException('Invalid compression pointer.');
                }

                if (! $jumped) {
                    $offset = $position + 2;
                    $jumped = true;
                }

                $position = (($byte & 0x3F) << 8) | ord($wire[$position + 1]);

                continue;
            }

            if (($byte & 0xC0) !== 0 || $position + 1 + $byte > $length) {
                throw new ZoneTransferException('Invalid label.');
            }

            $labels[] = substr($wire, $position + 1, $byte);
            $position += 1 + $byte;
        }

        if (! $jumped) {
            $offset = $position;
        }

        return strtolower(implode('.', $labels));
    }

    /**
     * Parse a message in wire format.
     */
    public static function parse(string $wire): self
    {
        if (strlen($wire) < self::HEADER_SIZE) {
            throw new ZoneTransferException('Truncated DNS message.');
        }

        /** @var array{id: int, flags: int, qd: int, an: int, ns: int, ar: int} $h */
        $h = unpack('nid/nflags/nqd/nan/nns/nar', $wire);
        $offset = self::HEADER_SIZE;

        for ($i = 0; $i < $h['qd']; $i++) {
            self::decodeName($wire, $offset);
            $offset += 4;
        }

        $sections = [];

        foreach (['an', 'ns', 'ar'] as $section) {
            $sections[$section] = [];

            for ($i = 0; $i < $h[$section]; $i++) {
                $start = $offset;
                $sections[$section][] = [$start, self::parseRecord($wire, $offset)];
            }
        }

        $tsig = null;
        $tsigOffset = null;
        $last = end($sections['ar']);

        if ($last !== false && $last[1]->type === RecordType::TSIG) {
            [$tsigOffset, $tsig] = $last;
            array_pop($sections['ar']);
        }

        $records = fn (string $section) => array_map(fn (array $entry) => $entry[1], $sections[$section]);

        return new self($h['id'], $h['flags'], $records('an'), $records('ns'), $records('ar'), $tsig, $tsigOffset);
    }

    private static function parseRecord(string $wire, int &$offset): ResourceRecord
    {
        $name = self::decodeName($wire, $offset);

        if ($offset + 10 > strlen($wire)) {
            throw new ZoneTransferException('Truncated resource record.');
        }

        /** @var array{type: int, class: int, ttl: int, length: int} $f */
        $f = unpack('ntype/nclass/Nttl/nlength', $wire, $offset);
        $offset += 10;

        if ($offset + $f['length'] > strlen($wire)) {
            throw new ZoneTransferException('Truncated RDATA.');
        }

        $rdata = substr($wire, $offset, $f['length']);
        $data = self::decodeRdata($wire, $offset, $f['length'], $f['type']);
        $offset += $f['length'];

        return new ResourceRecord($name, $f['type'], $f['class'], $f['ttl'], $rdata, $data);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeRdata(string $wire, int $offset, int $length, int $type): array
    {
        $rdata = substr($wire, $offset, $length);
        $cursor = $offset;

        switch ($type) {
            case RecordType::NS:
            case RecordType::PTR:
            case RecordType::CNAME:
            case RecordType::DNAME:
                return ['target' => self::decodeName($wire, $cursor)];

            case RecordType::SOA:
                $mname = self::decodeName($wire, $cursor);
                $rname = self::decodeName($wire, $cursor);
                /** @var array{serial: int, refresh: int, retry: int, expire: int, minimum: int} $soa */
                $soa = self::unpack('Nserial/Nrefresh/Nretry/Nexpire/Nminimum', $wire, $cursor, 20);

                return ['mname' => $mname, 'rname' => $rname, ...$soa];

            case RecordType::A:
            case RecordType::AAAA:
                $ip = strlen($rdata) === ($type === RecordType::A ? 4 : 16) ? inet_ntop($rdata) : false;

                return $ip === false ? [] : ['ip' => $ip];

            case RecordType::TXT:
                $strings = [];

                for ($i = 0; $i < $length;) {
                    $size = ord($rdata[$i]);
                    $strings[] = substr($rdata, $i + 1, $size);
                    $i += 1 + $size;
                }

                return ['strings' => $strings];

            case RecordType::DS:
            case RecordType::CDS:
                if ($length < 4) {
                    return [];
                }

                /** @var array{keyTag: int, algorithm: int, digestType: int} $ds */
                $ds = unpack('nkeyTag/Calgorithm/CdigestType', $rdata);

                return [...$ds, 'digest' => strtoupper(bin2hex(substr($rdata, 4)))];

            case RecordType::DNSKEY:
            case RecordType::CDNSKEY:
                if ($length < 4) {
                    return [];
                }

                /** @var array{flags: int, protocol: int, algorithm: int} $key */
                $key = unpack('nflags/Cprotocol/Calgorithm', $rdata);

                return [...$key, 'publicKey' => base64_encode(substr($rdata, 4))];

            case RecordType::TSIG:
                $algorithm = self::decodeName($wire, $cursor);
                /** @var array{hi: int, lo: int, fudge: int, macSize: int} $t */
                $t = self::unpack('nhi/Nlo/nfudge/nmacSize', $wire, $cursor, 10);
                $cursor += 10;
                $mac = substr($wire, $cursor, $t['macSize']);
                $cursor += $t['macSize'];
                /** @var array{originalId: int, error: int, otherLength: int} $tail */
                $tail = self::unpack('noriginalId/nerror/notherLength', $wire, $cursor, 6);
                $cursor += 6;

                return [
                    'algorithm' => $algorithm,
                    'timeSigned' => ($t['hi'] << 32) | $t['lo'],
                    'fudge' => $t['fudge'],
                    'mac' => $mac,
                    'originalId' => $tail['originalId'],
                    'error' => $tail['error'],
                    'other' => substr($wire, $cursor, $tail['otherLength']),
                ];
        }

        return [];
    }

    /**
     * @return array<string, int>
     */
    private static function unpack(string $format, string $wire, int $offset, int $size): array
    {
        $values = $offset + $size <= strlen($wire) ? unpack($format, $wire, $offset) : false;

        if ($values === false) {
            throw new ZoneTransferException('Truncated RDATA.');
        }

        /** @var array<string, int> $values */
        return $values;
    }
}
