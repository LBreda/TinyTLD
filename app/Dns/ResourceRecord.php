<?php

namespace App\Dns;

/**
 * A decoded resource record. Owner names are lowercase, without trailing dot.
 *
 * `data` holds the decoded RDATA fields, depending on the type:
 *  - NS/PTR/CNAME/DNAME: target
 *  - SOA: mname, rname, serial, refresh, retry, expire, minimum
 *  - A/AAAA: ip
 *  - TXT: strings
 *  - DS/CDS: keyTag, algorithm, digestType, digest (uppercase hex)
 *  - DNSKEY/CDNSKEY: flags, protocol, algorithm, publicKey (base64)
 *  - TSIG: algorithm, timeSigned, fudge, mac, originalId, error, other
 */
final readonly class ResourceRecord
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public string $name,
        public int $type,
        public int $class,
        public int $ttl,
        public string $rdata,
        public array $data = [],
    ) {}
}
