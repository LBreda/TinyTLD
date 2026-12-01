<?php

namespace App\Dns;

use InvalidArgumentException;

/**
 * Shared secret used to authenticate zone transfers (RFC 8945).
 */
final readonly class TsigKey
{
    /**
     * TSIG algorithm names mapped to PHP hash algorithms.
     */
    public const array ALGORITHMS = [
        'hmac-md5.sig-alg.reg.int' => 'md5',
        'hmac-sha1' => 'sha1',
        'hmac-sha224' => 'sha224',
        'hmac-sha256' => 'sha256',
        'hmac-sha384' => 'sha384',
        'hmac-sha512' => 'sha512',
    ];

    public string $name;

    public string $algorithm;

    public function __construct(string $name, string $algorithm, public string $secret)
    {
        $this->name = strtolower(rtrim(trim($name), '.'));
        $this->algorithm = self::normalizeAlgorithm($algorithm);

        if ($this->name === '' || $secret === '') {
            throw new InvalidArgumentException('TSIG key name and secret are required.');
        }
    }

    /**
     * Build a key from the base64 secret found in BIND/Knot/PowerDNS key files.
     */
    public static function fromBase64(string $name, string $algorithm, string $secret): self
    {
        $decoded = base64_decode(trim($secret), true);

        if ($decoded === false || $decoded === '') {
            throw new InvalidArgumentException('The TSIG secret must be valid base64.');
        }

        return new self($name, $algorithm, $decoded);
    }

    public static function normalizeAlgorithm(string $algorithm): string
    {
        $algorithm = strtolower(rtrim(trim($algorithm), '.'));
        $algorithm = $algorithm === 'hmac-md5' ? 'hmac-md5.sig-alg.reg.int' : $algorithm;

        if (! array_key_exists($algorithm, self::ALGORITHMS)) {
            throw new InvalidArgumentException("Unsupported TSIG algorithm [{$algorithm}].");
        }

        return $algorithm;
    }

    public function mac(string $data): string
    {
        return hash_hmac(self::ALGORITHMS[$this->algorithm], $data, $this->secret, true);
    }
}
