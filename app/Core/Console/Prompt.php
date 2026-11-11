<?php

declare(strict_types=1);

namespace App\Core\Console;

/**
 * Interactieve vragen voor CLI-scripts. Vragen gaan naar STDERR zodat STDOUT (bv. gegenereerde
 * SQL) naar een bestand kan worden omgeleid.
 */
final class Prompt
{
    public static function ask(string $question, ?string $default = null): string
    {
        fwrite(STDERR, $question . ($default !== null ? " [$default]" : '') . ': ');
        $answer = trim((string) fgets(STDIN));

        return $answer === '' && $default !== null ? $default : $answer;
    }

    /** Verborgen invoer (wachtwoorden). Valt terug op zichtbare invoer als stty ontbreekt. */
    public static function secret(string $question): string
    {
        fwrite(STDERR, $question . ': ');
        $canHide = DIRECTORY_SEPARATOR === '/' && function_exists('posix_isatty') && posix_isatty(STDIN);
        if ($canHide) {
            shell_exec('stty -echo');
        }
        $answer = rtrim((string) fgets(STDIN), "\r\n");
        if ($canHide) {
            shell_exec('stty echo');
            fwrite(STDERR, PHP_EOL);
        }

        return $answer;
    }

    public static function info(string $message): void
    {
        fwrite(STDERR, $message . PHP_EOL);
    }
}
