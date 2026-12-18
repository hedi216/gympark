<?php

namespace App\Http\Controllers;

use App\Support\ValidationProblem;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function account(Request $request): object
    {
        return $request->attributes->get('account');
    }

    private function query(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function invalid(string $name, string $value): never
    {
        throw new ValidationProblem([$name => ["The value '$value' is not valid."]]);
    }

    protected function queryString(Request $request, string $name): ?string
    {
        return $this->query($request, $name);
    }

    protected function queryInt(Request $request, string $name, int $default): int
    {
        $value = $this->query($request, $name);
        if ($value === null) {
            return $default;
        }

        return preg_match('/^-?\d{1,9}$/D', $value) ? (int) $value : $this->invalid($name, $value);
    }

    protected function queryBool(Request $request, string $name): ?bool
    {
        $value = $this->query($request, $name);

        return match ($value === null ? null : strtolower($value)) {
            null => null, 'true' => true, 'false' => false, default => $this->invalid($name, $value),
        };
    }

    protected function queryDate(Request $request, string $name): ?string
    {
        $value = $this->query($request, $name);
        if ($value === null) {
            return null;
        }
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);

        return $valid ? $value : $this->invalid($name, $value);
    }

    /** ProblemDetails produced by ControllerBase.NotFound(). */
    protected function notFound()
    {
        return response()->json(['type' => 'https://tools.ietf.org/html/rfc9110#section-15.5.5', 'title' => 'Not Found', 'status' => 404], 404, ['Content-Type' => 'application/problem+json']);
    }
}
