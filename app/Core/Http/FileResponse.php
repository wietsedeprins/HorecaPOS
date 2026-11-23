<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Download van een (tijdelijk) bestand zonder het in het geheugen te laden; het bestand wordt na
 * het versturen verwijderd als $deleteAfter.
 */
final class FileResponse extends Response
{
    public function __construct(private string $path, string $filename, string $contentType, private bool $deleteAfter = true)
    {
        parent::__construct('', 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"',
            'Content-Length' => (string) filesize($path),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Inhoud (alleen voor tests en kleine bestanden). */
    public function content(): string
    {
        return (string) file_get_contents($this->path);
    }

    public function send(): void
    {
        $this->content = '';
        if (!headers_sent()) {
            header_remove('X-Powered-By');
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }
        $fp = fopen($this->path, 'rb');
        if ($fp !== false) {
            while (!feof($fp)) {
                echo fread($fp, 65536);
            }
            fclose($fp);
        }
        if ($this->deleteAfter) {
            @unlink($this->path);
        }
    }

    public function __destruct()
    {
        if ($this->deleteAfter && is_file($this->path) && PHP_SAPI === 'cli') {
            @unlink($this->path); // tests: nooit tijdelijke bestanden laten staan
        }
    }
}
