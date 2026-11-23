<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use RuntimeException;

/**
 * Minimale ZIP-schrijver (zonder compressie, "stored"), zodat het archief niet afhangt van de
 * zip-extensie op de hosting. Bestanden worden vanuit een stream toegevoegd; het geheel komt in
 * een tijdelijk bestand.
 */
final class ZipWriter
{
    /** @var resource */
    private $out;
    /** @var list<array{name: string, crc: int, size: int, offset: int, time: int, date: int}> */
    private array $entries = [];

    public function __construct(private string $path)
    {
        $fp = fopen($path, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Kan het archief niet aanmaken.');
        }
        $this->out = $fp;
    }

    public function addString(string $name, string $data): void
    {
        $tmp = fopen('php://temp/maxmemory:1048576', 'w+b');
        fwrite($tmp, $data);
        $this->addStream($name, $tmp);
        fclose($tmp);
    }

    /** @param resource $stream (wordt vanaf het begin gelezen) */
    public function addStream(string $name, $stream): void
    {
        rewind($stream);
        $ctx = hash_init('crc32b');
        $size = 0;
        while (!feof($stream)) {
            $chunk = (string) fread($stream, 65536);
            hash_update($ctx, $chunk);
            $size += strlen($chunk);
        }
        $crc = (int) hexdec(hash_final($ctx));
        [$time, $date] = self::dos(time());
        $offset = (int) ftell($this->out);
        fwrite($this->out, pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $size, $size, strlen($name), 0) . $name);
        rewind($stream);
        while (!feof($stream)) {
            fwrite($this->out, (string) fread($stream, 65536));
        }
        $this->entries[] = ['name' => $name, 'crc' => $crc, 'size' => $size, 'offset' => $offset, 'time' => $time, 'date' => $date];
    }

    public function close(): string
    {
        $start = (int) ftell($this->out);
        foreach ($this->entries as $e) {
            fwrite($this->out, pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $e['time'], $e['date'], $e['crc'], $e['size'], $e['size'],
                strlen($e['name']), 0, 0, 0, 0, 0, $e['offset']) . $e['name']);
        }
        $size = (int) ftell($this->out) - $start;
        fwrite($this->out, pack('VvvvvVVv', 0x06054b50, 0, 0, count($this->entries), count($this->entries), $size, $start, 0));
        fclose($this->out);

        return $this->path;
    }

    /** @return array{0: int, 1: int} DOS-tijd en -datum */
    private static function dos(int $ts): array
    {
        $d = getdate($ts);

        return [($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2), (($d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday']];
    }
}
