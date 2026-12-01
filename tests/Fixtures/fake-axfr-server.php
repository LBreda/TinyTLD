<?php

/**
 * Minimal authoritative server used by the AXFR client tests.
 *
 * Usage: php fake-axfr-server.php [tsig-name tsig-secret-base64]
 * Prints the TCP port it listens on, then serves SOA and AXFR queries for
 * "dskey.example.com" until killed. The AXFR answer is split over three
 * messages; with TSIG the middle one is left unsigned (RFC 8945 §5.3.1).
 */

use App\Dns\Message;
use App\Dns\RecordType;
use App\Dns\TsigKey;
use App\Dns\TsigSession;

require __DIR__.'/../../vendor/autoload.php';

$zone = 'dskey.example.com';
$key = isset($argv[2]) ? TsigKey::fromBase64($argv[1], 'hmac-sha256', $argv[2]) : null;

$soa = Message::encodeName('ns1.'.$zone).Message::encodeName('hostmaster.'.$zone).pack('NNNNN', 2026101301, 7200, 3600, 1209600, 300);
$dnskey = pack('nCC', 256, 3, 5).base64_decode(
    'AQOeiiR0GOMYkDshWoSKz9XzfwJr1AYtsmx3TGkJaNXVbfi/2pHm822aJ5iI9BMzNXxeYCmZDRD99WYwYqUSdjMmmAphXdvxegXd/M5+X7OrzKBaMbCVdFLUUh6DhweJBjEVv5f2wwjM9XzcnOf+EPbtG9DMBmADjFDc2w/rljwvFw=='
);

$batches = [
    [
        [$zone, RecordType::SOA, $soa],
        [$zone, RecordType::NS, Message::encodeName('ns1.'.$zone)],
        [$zone, RecordType::NS, Message::encodeName('ns.provider.net')],
    ],
    [
        ['ns1.'.$zone, RecordType::A, inet_pton('192.0.2.1')],
        ['ns1.'.$zone, RecordType::AAAA, inet_pton('2001:db8::1')],
        [$zone, RecordType::DNSKEY, $dnskey],
    ],
    [
        ['www.'.$zone, RecordType::A, inet_pton('192.0.2.80')],
        [$zone, RecordType::SOA, $soa],
    ],
];

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

if ($server === false) {
    fwrite(STDERR, $error);
    exit(1);
}

fwrite(STDOUT, explode(':', stream_socket_get_name($server, false))[1]."\n");
fflush(STDOUT);

function readExactly($stream, int $length): ?string
{
    $buffer = '';

    while (strlen($buffer) < $length) {
        $chunk = fread($stream, $length - strlen($buffer));

        if ($chunk === false || $chunk === '') {
            return null;
        }

        $buffer .= $chunk;
    }

    return $buffer;
}

while ($client = @stream_socket_accept($server, -1)) {
    $length = readExactly($client, 2);
    $query = $length === null ? null : readExactly($client, unpack('n', $length)[1]);

    if ($query === null) {
        fclose($client);

        continue;
    }

    $id = unpack('n', $query)[1];
    $offset = 12;
    $qname = Message::decodeName($query, $offset);
    $qtype = unpack('n', $query, $offset)[1];
    $question = substr($query, 12, $offset + 4 - 12);
    $parsed = Message::parse($query);
    $requestMac = $parsed->tsig?->data['mac'];

    $responses = [];

    if ($qname !== $zone) {
        $responses[] = Message::header($id, 0x8000 | 9, 1, 0, 0, 0).$question;
    } elseif ($qtype === RecordType::SOA) {
        $responses[] = [[$zone, RecordType::SOA, $soa]];
    } else {
        $responses = $batches;
    }

    $priorMac = null;
    $pending = '';

    foreach ($responses as $index => $records) {
        if (is_string($records)) {
            $wire = $records;
        } else {
            $wire = Message::header($id, 0x8400, 1, count($records), 0, 0).$question;

            foreach ($records as [$owner, $type, $rdata]) {
                $wire .= Message::encodeRecord($owner, $type, RecordType::CLASS_IN, 300, $rdata);
            }
        }

        $sign = $key !== null && $requestMac !== null && ($index !== 1 || count($responses) < 3);

        if ($sign) {
            $time = time();
            $digest = $priorMac === null
                ? pack('n', strlen($requestMac)).$requestMac.$wire.TsigSession::variables($key, $time, 300)
                : pack('n', strlen($priorMac)).$priorMac.$pending.$wire.TsigSession::timers($time, 300);
            $priorMac = $key->mac($digest);
            $pending = '';
            $wire = TsigSession::appendRecord($wire, TsigSession::record($key, $time, 300, $priorMac, $id));
        } else {
            $pending .= $wire;
        }

        fwrite($client, pack('n', strlen($wire)).$wire);
    }

    fclose($client);
}
