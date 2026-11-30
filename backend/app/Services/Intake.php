<?php

namespace App\Services;

use App\Models\Service;

/**
 * The rules of a service's intake form: which questions and documents apply, given the answers so far and the kind
 * of client. The portal (assets/intake.js) runs the same rules in the browser; this is the version that counts.
 */
class Intake
{
    /** Does one item (field or document) apply? */
    public static function applies(array $item, array $answers, ?string $clientType): bool
    {
        $types = $item['client_types'] ?? null;
        if ($types && (! $clientType || ! in_array($clientType, $types, true))) {
            return false;
        }
        foreach ($item['show_if'] ?? [] as $rule) {
            if (! self::holds($rule, $answers)) {
                return false;
            }
        }

        return true;
    }

    public static function holds(array $rule, array $answers): bool
    {
        [$field, $op, $value] = [$rule['field'] ?? $rule[0] ?? null, $rule['op'] ?? $rule[1] ?? 'is', $rule['value'] ?? $rule[2] ?? null];
        $have = $answers[$field] ?? null;
        $list = is_array($have) ? array_map('strval', $have) : null;

        return match ($op) {
            'is' => $list !== null ? in_array((string) $value, $list, true) : (string) $have === (string) $value,
            'not' => $list !== null ? ! in_array((string) $value, $list, true) : (string) $have !== (string) $value,
            'in' => $list !== null ? (bool) array_intersect($list, array_map('strval', (array) $value)) : in_array((string) $have, array_map('strval', (array) $value), true),
            'filled' => $have !== null && $have !== '' && $have !== [],
            'empty' => $have === null || $have === '' || $have === [],
            'gt' => is_numeric($have) && (float) $have > (float) $value,
            'lt' => is_numeric($have) && (float) $have < (float) $value,
            default => true,
        };
    }

    /** The fields that apply, as arrays. */
    public static function fields(Service $service, array $answers, ?string $clientType): array
    {
        return $service->fields->map->toArray()->filter(fn ($f) => self::applies($f, $answers, $clientType))->values()->all();
    }

    public static function documents(Service $service, array $answers, ?string $clientType): array
    {
        return $service->documents->map->toArray()->filter(fn ($d) => self::applies($d, $answers, $clientType))->values()->all();
    }

    /**
     * Checks the answers: required fields filled, values of the right kind. Returns [clean answers, errors by key].
     * Answers to questions that no longer apply are dropped.
     */
    public static function validate(Service $service, array $answers, ?string $clientType): array
    {
        $clean = [];
        $errors = [];
        // Rules can depend on answers given earlier, so settle which fields apply first, then check them.
        foreach (self::fields($service, $answers, $clientType) as $f) {
            $k = $f['key'];
            $v = $answers[$k] ?? null;
            if (is_string($v)) {
                $v = trim($v);
            }
            $empty = $v === null || $v === '' || $v === [];
            if ($empty) {
                if ($f['required'] && $f['type'] !== 'consultant') {
                    $errors[$k] = 'Please answer: '.$f['label'];
                }

                continue;
            }
            $opts = $f['options'] ?? [];
            $bad = match ($f['type']) {
                'money', 'number' => ! is_numeric(str_replace([' ', ','], '', (string) $v)),
                'email' => ! filter_var($v, FILTER_VALIDATE_EMAIL),
                'phone' => strlen(preg_replace('/\D/', '', (string) $v)) < 9,
                'date' => strtotime((string) $v) === false,
                'id_number' => strlen((string) $v) < 6 || strlen((string) $v) > 20 || ! self::saIdValid(preg_replace('/\s/', '', (string) $v)),
                'select', 'radio', 'yesno' => $opts && ! in_array((string) $v, array_map('strval', $opts), true),
                'checkbox' => ! is_array($v) || ($opts && array_diff(array_map('strval', $v), array_map('strval', $opts))),
                'consultant' => ! is_numeric($v),
                default => is_array($v) || mb_strlen((string) $v) > 2000,
            };
            if ($bad) {
                $errors[$k] = 'Please check: '.$f['label'];

                continue;
            }
            $clean[$k] = in_array($f['type'], ['money', 'number'], true) ? (float) str_replace([' ', ','], '', (string) $v) : $v;
        }

        return [$clean, $errors];
    }

    /** A South African ID number's own check digit (Luhn). Passport numbers pass through. */
    public static function saIdValid(string $id): bool
    {
        if (! preg_match('/^\d{13}$/', $id)) {
            return true;
        }
        $sum = 0;
        foreach (array_reverse(str_split($id)) as $i => $d) {
            $d = (int) $d;
            if ($i % 2) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        return $sum % 10 === 0;
    }
}
