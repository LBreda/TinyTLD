<?php

namespace App\Dns;

use Closure;

/**
 * Signs a request and verifies the (possibly multi-message) response
 * stream of a TSIG-authenticated exchange (RFC 8945).
 */
final class TsigSession
{
    public const int FUDGE = 300;

    /**
     * RFC 8945 §5.3.1: at most 99 unsigned messages may follow a signed one.
     */
    private const int MAX_UNSIGNED = 99;

    private const array ERRORS = [16 => 'BADSIG', 17 => 'BADKEY', 18 => 'BADTIME', 22 => 'BADTRUNC'];

    private ?string $requestMac = null;

    private ?string $priorMac = null;

    private string $pending = '';

    private int $unsigned = 0;

    /**
     * @var Closure(): int
     */
    private Closure $clock;

    /**
     * @param  (Closure(): int)|null  $clock
     */
    public function __construct(private readonly TsigKey $key, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): int => time();
    }

    /**
     * Append a TSIG record to a query in wire format.
     */
    public function sign(string $wire): string
    {
        $time = ($this->clock)();
        $id = Message::uint16($wire);
        $mac = $this->key->mac($wire.self::variables($this->key, $time, self::FUDGE));
        $this->requestMac = $mac;

        return self::appendRecord($wire, self::record($this->key, $time, self::FUDGE, $mac, $id));
    }

    /**
     * Verify one response message of the stream.
     *
     * @throws ZoneTransferException
     */
    public function verify(string $wire, Message $message): void
    {
        if ($this->requestMac === null) {
            throw new ZoneTransferException('TSIG request was not signed.');
        }

        if ($message->tsig === null || $message->tsigOffset === null) {
            if ($this->priorMac === null) {
                throw new ZoneTransferException('Response is not TSIG signed.');
            }

            if (++$this->unsigned > self::MAX_UNSIGNED) {
                throw new ZoneTransferException('Too many unsigned messages in TSIG stream.');
            }

            $this->pending .= $wire;

            return;
        }

        $tsig = $message->tsig;
        /** @var array{algorithm: string, timeSigned: int, fudge: int, mac: string, originalId: int, error: int, other: string} $data */
        $data = $tsig->data;

        if ($tsig->name !== $this->key->name || $data['algorithm'] !== $this->key->algorithm) {
            throw new ZoneTransferException('TSIG response uses an unexpected key.');
        }

        if ($data['error'] !== 0) {
            throw new ZoneTransferException('TSIG error '.(self::ERRORS[$data['error']] ?? $data['error']).'.');
        }

        $unsignedWire = self::strip($wire, $message->tsigOffset, $data['originalId']);

        if ($this->priorMac === null) {
            $digest = pack('n', strlen($this->requestMac)).$this->requestMac
                .$unsignedWire
                .self::variables($this->key, $data['timeSigned'], $data['fudge'], $data['error'], $data['other']);
        } else {
            $digest = pack('n', strlen($this->priorMac)).$this->priorMac
                .$this->pending
                .$unsignedWire
                .self::timers($data['timeSigned'], $data['fudge']);
        }

        $expected = $this->key->mac($digest);
        $mac = $data['mac'];

        if (strlen($mac) < max(10, intdiv(strlen($expected), 2)) || ! hash_equals(substr($expected, 0, strlen($mac)), $mac)) {
            throw new ZoneTransferException('TSIG signature verification failed (BADSIG).');
        }

        if (abs(($this->clock)() - $data['timeSigned']) > $data['fudge']) {
            throw new ZoneTransferException('TSIG signature time is outside the allowed window (BADTIME).');
        }

        $this->priorMac = $mac;
        $this->pending = '';
        $this->unsigned = 0;
    }

    /**
     * The last message of a stream must be signed.
     */
    public function finish(): void
    {
        if ($this->priorMac === null || $this->unsigned > 0) {
            throw new ZoneTransferException('The last message of the TSIG stream is not signed.');
        }
    }

    /**
     * TSIG variables covered by the MAC of a request or first response.
     */
    public static function variables(TsigKey $key, int $time, int $fudge, int $error = 0, string $other = ''): string
    {
        return Message::encodeName($key->name)
            .pack('nN', RecordType::CLASS_ANY, 0)
            .Message::encodeName($key->algorithm)
            .self::timers($time, $fudge)
            .pack('nn', $error, strlen($other)).$other;
    }

    public static function timers(int $time, int $fudge): string
    {
        return pack('nNn', ($time >> 32) & 0xFFFF, $time & 0xFFFFFFFF, $fudge);
    }

    /**
     * Encode a complete TSIG resource record.
     */
    public static function record(TsigKey $key, int $time, int $fudge, string $mac, int $originalId, int $error = 0, string $other = ''): string
    {
        $rdata = Message::encodeName($key->algorithm)
            .self::timers($time, $fudge)
            .pack('n', strlen($mac)).$mac
            .pack('nnn', $originalId, $error, strlen($other)).$other;

        return Message::encodeRecord($key->name, RecordType::TSIG, RecordType::CLASS_ANY, 0, $rdata);
    }

    /**
     * Append a TSIG record to a message, incrementing ARCOUNT.
     */
    public static function appendRecord(string $wire, string $record): string
    {
        $arcount = Message::uint16($wire, 10);

        return substr_replace($wire, pack('n', $arcount + 1), 10, 2).$record;
    }

    /**
     * Remove the TSIG record and restore the original ID and ARCOUNT.
     */
    private static function strip(string $wire, int $tsigOffset, int $originalId): string
    {
        $arcount = Message::uint16($wire, 10);
        $wire = substr($wire, 0, $tsigOffset);
        $wire = substr_replace($wire, pack('n', $originalId), 0, 2);

        return substr_replace($wire, pack('n', $arcount - 1), 10, 2);
    }
}
