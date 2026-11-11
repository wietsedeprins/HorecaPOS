<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Kleine invoervalidator. Verzamelt fouten per veld en gooit één ValidationException.
 *
 *   $in = new Input($request->all());
 *   $name = $in->string('display_name', required: true, max: 50);
 *   $in->validate();
 */
final class Input
{
    /** @var array<string, string> */
    private array $errors = [];

    /** @param array<string, mixed> $data */
    public function __construct(private array $data)
    {
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function string(string $key, bool $required = false, int $max = 255, int $min = 0): ?string
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) {
                $this->errors[$key] = 'Verplicht veld.';
            }
            return null;
        }
        if (!is_string($value)) {
            $this->errors[$key] = 'Moet tekst zijn.';
            return null;
        }
        $value = trim($value);
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            $this->errors[$key] = 'Bevat ongeldige tekens.';
            return null;
        }
        $length = mb_strlen($value);
        if ($length > $max) {
            $this->errors[$key] = "Maximaal $max tekens.";
            return null;
        }
        if ($length < $min) {
            $this->errors[$key] = "Minimaal $min tekens.";
            return null;
        }

        return $value;
    }

    /** Wachtwoorden/PIN's: niet trimmen. */
    public function secret(string $key, bool $required = false, int $max = 200): ?string
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || $value === '') {
            if ($required) {
                $this->errors[$key] = 'Verplicht veld.';
            }
            return null;
        }
        if (!is_string($value) || strlen($value) > $max) {
            $this->errors[$key] = 'Ongeldige waarde.';
            return null;
        }

        return $value;
    }

    public function email(string $key, bool $required = false): ?string
    {
        $value = $this->string($key, $required, 191);
        if ($value === null) {
            return null;
        }
        $value = mb_strtolower($value);
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->errors[$key] = 'Ongeldig e-mailadres.';
            return null;
        }

        return $value;
    }

    public function int(string $key, bool $required = false, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): ?int
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || $value === '') {
            if ($required) {
                $this->errors[$key] = 'Verplicht veld.';
            }
            return null;
        }
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d{1,18}$/', $value))) {
            $int = (int) $value;
            if ($int < $min || $int > $max) {
                $this->errors[$key] = "Moet tussen $min en $max liggen.";
                return null;
            }
            return $int;
        }
        $this->errors[$key] = 'Moet een geheel getal zijn.';

        return null;
    }

    /** @param list<string> $allowed */
    public function oneOf(string $key, array $allowed, bool $required = false): ?string
    {
        $value = $this->string($key, $required, 64);
        if ($value !== null && !in_array($value, $allowed, true)) {
            $this->errors[$key] = 'Ongeldige keuze.';
            return null;
        }

        return $value;
    }

    /** @return list<mixed>|null */
    public function list(string $key, bool $required = false, int $max = 100): ?array
    {
        $value = $this->data[$key] ?? null;
        if ($value === null) {
            if ($required) {
                $this->errors[$key] = 'Verplicht veld.';
            }
            return null;
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > $max) {
            $this->errors[$key] = 'Moet een lijst zijn.';
            return null;
        }

        return $value;
    }

    public function addError(string $key, string $message): void
    {
        $this->errors[$key] = $message;
    }

    /** @throws ValidationException */
    public function validate(): void
    {
        if ($this->errors !== []) {
            throw new ValidationException($this->errors);
        }
    }
}
