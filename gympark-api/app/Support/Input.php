<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

/**
 * JSON body binding with the rules and messages of the former ASP.NET Core request records:
 * property names are case-insensitive, unknown fields are ignored, missing values take the type default.
 */
final class Input
{
    private array $errors = [];

    private function __construct(private array $data, private string $prefix = '') {}

    public static function json(Request $request): self
    {
        if (! preg_match('#^application/([\w.+-]*\+)?json\b#i', (string) $request->headers->get('Content-Type'))) {
            throw new UnsupportedMediaTypeHttpException;
        }
        $body = json_decode($request->getContent(), false, 32, JSON_BIGINT_AS_STRING);
        if (! $body instanceof \stdClass) {
            throw new ValidationProblem(['$' => ['The input does not contain any valid JSON tokens.'], 'input' => ['The input field is required.']]);
        }

        return new self(array_change_key_case((array) $body));
    }

    public function check(): void
    {
        if ($this->errors !== []) {
            throw new ValidationProblem($this->errors);
        }
    }

    private function error(string $name, string $message): void
    {
        $this->errors[$this->prefix.$name][] = $message;
    }

    private function raw(string $name): mixed
    {
        return $this->data[strtolower($name)] ?? null;
    }

    private function has(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->data);
    }

    private function mismatch(string $name): never
    {
        // The former JSON reader stopped at the first value it could not convert.
        throw new ValidationProblem([
            '$.'.lcfirst($this->prefix.$name) => ['The JSON value could not be converted to the expected type.'],
            'input' => ['The input field is required.'],
        ]);
    }

    /**
     * $required = explicit [Required] (rejects blank strings); $implicit = non-nullable reference type
     * (only rejects null).
     */
    public function string(string $name, bool $required = false, bool $implicit = false, ?int $max = null, ?int $min = null, bool $email = false, ?string $regex = null): ?string
    {
        $value = $this->raw($name);
        if ($value !== null && ! is_string($value)) {
            $this->mismatch($name);
        }
        if (($required && Str::blank($value)) || ($implicit && $value === null)) {
            $this->error($name, "The $name field is required.");

            return null;
        }
        if ($value === null) {
            return null;
        }
        if ($email) {
            $at = strpos($value, '@');
            if ($at === false || $at === 0 || $at === strlen($value) - 1 || $at !== strrpos($value, '@') || preg_match('/[\r\n]/', $value)) {
                $this->error($name, "The $name field is not a valid e-mail address.");
            }
        }
        if ($min !== null && mb_strlen($value) < $min) {
            $this->error($name, "The field $name must be a string or array type with a minimum length of '$min'.");
        }
        if ($max !== null && mb_strlen($value) > $max) {
            $this->error($name, "The field $name must be a string or array type with a maximum length of '$max'.");
        }
        if ($regex !== null && $value !== '' && ! preg_match("/^(?:$regex)$/D", $value)) {
            $this->error($name, "The field $name must match the regular expression '$regex'.");
        }

        return $value;
    }

    public function int(string $name, int $default = 0, ?int $min = null, ?int $max = null): int
    {
        $value = $this->has($name) ? $this->raw($name) : $default;
        if (is_string($value) && preg_match('/^-?\d+$/D', $value)) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < -2147483648 || $value > 2147483647) {
            $this->mismatch($name);
        }
        if (($min !== null && $value < $min) || ($max !== null && $value > $max)) {
            $this->error($name, "The field $name must be between $min and ".($max ?? 2147483647).'.');
        }

        return $value;
    }

    public function decimal(string $name, ?float $min = null, ?float $max = null): float
    {
        $value = $this->has($name) ? $this->raw($name) : 0;
        if (is_string($value) && is_numeric($value)) {
            $value = $value + 0;
        }
        if (! is_int($value) && ! is_float($value)) {
            $this->mismatch($name);
        }
        if (($min !== null && $value < $min) || ($max !== null && $value > $max)) {
            $this->error($name, "The field $name must be between $min and $max.");
        }

        return (float) $value;
    }

    /** Positive TND amount with at most three decimals, as a "123.456" string. */
    public function money(string $name): string
    {
        $value = $this->has($name) ? $this->raw($name) : null;
        $amount = \App\Support\Money::parse($value);
        if ($amount === null) {
            $this->error($name, 'Le montant doit être strictement positif, avec au plus trois décimales.');

            return '0.000';
        }

        return $amount;
    }

    public function bool(string $name, bool $default = false): bool
    {
        $value = $this->has($name) ? $this->raw($name) : $default;
        if (! is_bool($value)) {
            $this->mismatch($name);
        }

        return $value;
    }

    public function guid(string $name): string
    {
        return $this->optionalGuid($name, Guid::EMPTY);
    }

    public function optionalGuid(string $name, ?string $default = null): ?string
    {
        $value = $this->raw($name);
        if ($value === null) {
            return $default;
        }
        if (! Guid::valid($value)) {
            $this->mismatch($name);
        }

        return strtolower($value);
    }

    public function date(string $name): string
    {
        return $this->optionalDate($name) ?? '0001-01-01';
    }

    public function optionalDate(string $name): ?string
    {
        $value = $this->raw($name);
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $this->mismatch($name);
        }

        return $value;
    }

    /** TimeOnly: HH:mm:ss[.fraction] (seconds required), returned as HH:mm:ss. */
    public function time(string $name): string
    {
        $value = $this->has($name) ? $this->raw($name) : '00:00:00';
        if (! is_string($value) || ! preg_match('/^([01]\d|2[0-3]):([0-5]\d):([0-5]\d)(?:\.\d{1,7})?$/D', $value, $m)) {
            $this->mismatch($name);
        }

        return sprintf('%s:%s:%s', $m[1], $m[2], $m[3]);
    }

    /** DateTimeOffset: ISO 8601, a value without offset is UTC (server time zone). */
    public function instant(string $name): \Carbon\CarbonImmutable
    {
        $value = $this->has($name) ? $this->raw($name) : '0001-01-01T00:00:00Z';
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d{1,7})?)?(Z|[+-]\d{2}:\d{2})?)?$/D', $value)) {
            $this->mismatch($name);
        }

        return \Carbon\CarbonImmutable::parse($value, 'UTC')->utc();
    }

    /** @return int[] */
    public function intList(string $name): array
    {
        $value = $this->raw($name);
        if ($value === null) {
            $this->error($name, "The $name field is required.");

            return [];
        }
        if (! is_array($value) || array_filter($value, fn ($v) => ! is_int($v)) !== []) {
            $this->mismatch($name);
        }

        return $value;
    }

    /** List of nested records. */
    public function objects(string $name, callable $bind, ?int $min = null): array
    {
        $value = $this->raw($name);
        if ($value === null) {
            $this->error($name, "The $name field is required.");

            return [];
        }
        if (! is_array($value)) {
            $this->mismatch($name);
        }
        if ($min !== null && count($value) < $min) {
            $this->error($name, "The field $name must be a string or array type with a minimum length of '$min'.");
        }
        if (count($value) > 5000) {
            $this->error($name, "The field $name is too long.");

            return [];
        }
        $items = [];
        foreach ($value as $index => $entry) {
            if (! $entry instanceof \stdClass) {
                $this->mismatch("{$name}[$index]");
            }
            $child = new self(array_change_key_case((array) $entry), $this->prefix."{$name}[$index].");
            $items[] = $bind($child);
            $this->errors = array_merge($this->errors, $child->errors);
        }

        return $items;
    }
}
