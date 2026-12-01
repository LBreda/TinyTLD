<?php

namespace App\Dns;

/**
 * DNS RR TYPE codes used by the zone transfer client.
 */
final class RecordType
{
    public const int A = 1;

    public const int NS = 2;

    public const int CNAME = 5;

    public const int SOA = 6;

    public const int PTR = 12;

    public const int TXT = 16;

    public const int AAAA = 28;

    public const int DNAME = 39;

    public const int DS = 43;

    public const int RRSIG = 46;

    public const int DNSKEY = 48;

    public const int CDS = 59;

    public const int CDNSKEY = 60;

    public const int TSIG = 250;

    public const int AXFR = 252;

    public const int CLASS_IN = 1;

    public const int CLASS_ANY = 255;
}
