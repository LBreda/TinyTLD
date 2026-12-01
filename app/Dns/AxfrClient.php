<?php

namespace App\Dns;

/**
 * DNS over TCP client for SOA queries and AXFR (RFC 5936), with optional TSIG.
 */
class AxfrClient implements ZoneTransferClient
{
    private const array RCODES = [
        1 => 'FORMERR', 2 => 'SERVFAIL', 3 => 'NXDOMAIN', 4 => 'NOTIMP',
        5 => 'REFUSED', 9 => 'NOTAUTH', 10 => 'NOTZONE',
    ];

    /**
     * Upper bound for records accepted in a single transfer.
     */
    public int $maxRecords = 1_000_000;

    public function serial(TransferSource $source, string $zone): int
    {
        $zone = $this->normalize($zone);

        foreach ($this->exchange($source, $zone, RecordType::SOA) as $message) {
            foreach ($message->answers as $record) {
                if ($record->type === RecordType::SOA && $record->name === $zone && isset($record->data['serial'])) {
                    return (int) $record->data['serial'];
                }
            }
        }

        throw new ZoneTransferException("No SOA record returned for [{$zone}].");
    }

    public function transfer(TransferSource $source, string $zone): array
    {
        $zone = $this->normalize($zone);
        $records = [];

        foreach ($this->exchange($source, $zone, RecordType::AXFR) as $message) {
            foreach ($message->answers as $record) {
                $records[] = $record;
            }
        }

        $first = $records[0] ?? null;
        $last = end($records);

        if ($first === null || $first->type !== RecordType::SOA || $first->name !== $zone) {
            throw new ZoneTransferException("Transfer of [{$zone}] does not start with its SOA record.");
        }

        if (count($records) < 2 || $last === false || $last->type !== RecordType::SOA) {
            throw new ZoneTransferException("Transfer of [{$zone}] is incomplete.");
        }

        array_pop($records);

        return $records;
    }

    /**
     * Send the query and read the response stream.
     *
     * @return list<Message>
     */
    private function exchange(TransferSource $source, string $zone, int $type): array
    {
        $messages = [];
        $errno = 0;
        $error = '';
        $stream = @stream_socket_client($source->address(), $errno, $error, $source->timeout);

        if ($stream === false) {
            throw new ZoneTransferException("Unable to connect to {$source->host}:{$source->port}: {$error}");
        }

        try {
            stream_set_timeout($stream, (int) ceil($source->timeout));

            $id = random_int(0, 0xFFFF);
            $session = $source->key !== null ? new TsigSession($source->key) : null;
            $query = Message::query($id, $zone, $type);
            $query = $session?->sign($query) ?? $query;

            $this->write($stream, pack('n', strlen($query)).$query);

            $soaCount = 0;
            $total = 0;

            while (true) {
                $length = Message::uint16($this->read($stream, 2));
                $wire = $this->read($stream, $length);
                $message = Message::parse($wire);

                if ($message->id !== $id || ! $message->isResponse()) {
                    throw new ZoneTransferException('Unexpected DNS message received.');
                }

                if ($message->rcode() !== 0) {
                    $rcode = self::RCODES[$message->rcode()] ?? (string) $message->rcode();

                    throw new ZoneTransferException("Server answered {$rcode} for [{$zone}].");
                }

                $session?->verify($wire, $message);

                $messages[] = $message;

                if ($type !== RecordType::AXFR) {
                    break;
                }

                foreach ($message->answers as $record) {
                    $soaCount += $record->type === RecordType::SOA ? 1 : 0;
                }

                $total += count($message->answers);

                if ($total > $this->maxRecords) {
                    throw new ZoneTransferException("Transfer of [{$zone}] exceeds {$this->maxRecords} records.");
                }

                if ($soaCount >= 2 || ($message->answers === [] && $total === 0)) {
                    break;
                }
            }

            $session?->finish();
        } finally {
            fclose($stream);
        }

        return $messages;
    }

    /**
     * @param  resource  $stream
     */
    private function write($stream, string $data): void
    {
        while ($data !== '') {
            $written = @fwrite($stream, $data);

            if ($written === false || $written === 0) {
                throw new ZoneTransferException('Unable to send the DNS query.');
            }

            $data = substr($data, $written);
        }
    }

    /**
     * @param  resource  $stream
     */
    private function read($stream, int $length): string
    {
        $buffer = '';

        while (strlen($buffer) < $length) {
            $chunk = @fread($stream, max(1, $length - strlen($buffer)));

            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($stream);

                throw new ZoneTransferException($meta['timed_out'] ? 'Timed out reading from the server.' : 'Connection closed by the server.');
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }

    private function normalize(string $zone): string
    {
        return strtolower(rtrim(trim($zone), '.'));
    }
}
