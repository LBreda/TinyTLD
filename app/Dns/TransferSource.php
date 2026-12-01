<?php

namespace App\Dns;

/**
 * A primary server zones are transferred from.
 */
final readonly class TransferSource
{
    public function __construct(
        public string $host,
        public int $port = 53,
        public ?TsigKey $key = null,
        public float $timeout = 10.0,
    ) {}

    public function address(): string
    {
        $host = filter_var($this->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$this->host}]" : $this->host;

        return "tcp://{$host}:{$this->port}";
    }
}
