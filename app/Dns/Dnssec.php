<?php

namespace App\Dns;

/**
 * DNSSEC helpers: key tags (RFC 4034 Appendix B) and DS digests (RFC 4034 §5.1.4, RFC 4509, RFC 6605).
 */
final class Dnssec
{
    public const int FLAG_ZONE = 0x0100;

    public const int FLAG_REVOKE = 0x0080;

    public const int FLAG_SEP = 0x0001;

    /**
     * DS digest types mapped to PHP hash algorithms.
     */
    public const array DIGESTS = [1 => 'sha1', 2 => 'sha256', 4 => 'sha384'];

    public const int DEFAULT_DIGEST = 2;

    /**
     * Key tag of a DNSKEY given its RDATA.
     */
    public static function keyTag(string $rdata): int
    {
        $ac = 0;
        $length = strlen($rdata);

        for ($i = 0; $i < $length; $i++) {
            $ac += ($i & 1) ? ord($rdata[$i]) : ord($rdata[$i]) << 8;
        }

        $ac += ($ac >> 16) & 0xFFFF;

        return $ac & 0xFFFF;
    }

    /**
     * Uppercase hex digest of the DS record for a DNSKEY.
     */
    public static function digest(string $owner, string $dnskeyRdata, int $digestType): string
    {
        $algorithm = self::DIGESTS[$digestType] ?? throw new ZoneTransferException("Unsupported DS digest type [{$digestType}].");

        return strtoupper(hash($algorithm, Message::encodeName(strtolower($owner)).$dnskeyRdata));
    }
}
