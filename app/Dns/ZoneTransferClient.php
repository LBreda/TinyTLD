<?php

namespace App\Dns;

interface ZoneTransferClient
{
    /**
     * Current SOA serial of the zone on the source server.
     *
     * @throws ZoneTransferException
     */
    public function serial(TransferSource $source, string $zone): int;

    /**
     * Full zone transfer (AXFR). The leading SOA is the first record;
     * the trailing duplicate SOA is removed.
     *
     * @return list<ResourceRecord>
     *
     * @throws ZoneTransferException
     */
    public function transfer(TransferSource $source, string $zone): array;
}
