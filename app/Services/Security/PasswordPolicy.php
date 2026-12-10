<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Core\Http\ValidationException;

/**
 * Sprint 18 (B8): regels voor wachtwoorden: minstens 12 tekens en niet een van de meest
 * gebruikte wachtwoorden (ook niet met enkel cijfers of tekens erachter, zoals "password1234").
 * De lijst staat in data/common-passwords.txt (zxcvbn, MIT-licentie); er gaat niets naar buiten.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 12;

    /** @var array<string, true>|null */
    private static ?array $common = null;

    /** @throws ValidationException */
    public static function assertStrong(string $password, string $field = 'password'): void
    {
        $problem = self::problem($password);
        if ($problem !== null) {
            throw ValidationException::field($field, $problem);
        }
    }

    /** Uitleg waarom het wachtwoord niet goed is, of null. */
    public static function problem(string $password): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return 'Minimaal ' . self::MIN_LENGTH . ' tekens.';
        }
        if (self::isCommon($password)) {
            return 'Dit wachtwoord wordt te vaak gebruikt en is snel te raden. Kies een ander, bv. drie of vier losse woorden.';
        }

        return null;
    }

    public static function isCommon(string $password): bool
    {
        $p = mb_strtolower($password);
        $list = self::list();
        if (isset($list[$p])) {
            return true;
        }
        // Eén teken herhaald of een reeks cijfers ("aaaaaaaaaaaa", "123456789012").
        if (count(array_unique(mb_str_split($p))) <= 2 || preg_match('/^\d+$/', $p) === 1) {
            return true;
        }
        // Bekend wachtwoord met enkel cijfers of leestekens ervoor of erachter.
        $base = (string) preg_replace('/^[\d\W_]+|[\d\W_]+$/u', '', $p);

        return mb_strlen($base) >= 4 && isset($list[$base]);
    }

    /** @return array<string, true> */
    private static function list(): array
    {
        if (self::$common === null) {
            $lines = file(__DIR__ . '/data/common-passwords.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::$common = array_fill_keys($lines !== false ? $lines : [], true);
        }

        return self::$common;
    }
}
