<?php

namespace App\Support\Geo;

use Illuminate\Support\Str;

/**
 * The cities and municipalities of each province in PhProvinces, so a visitor picks one instead of spelling it.
 * One file, public/data/ph-cities.json, serves both the form (plan-origin-city.js) and this check.
 *
 * Source: the Philippine Standard Geographic Code as published at psgc.gitlab.io (August 2022), with the changes since then: Maguindanao
 * split in two and Carmona, Cavite a city. "City of X" is written the way people say it, "X City". Independent cities are under the province
 * they lie in (Davao City under Davao del Sur).
 */
final class PhCities
{
    private static ?array $data = null;

    /** @return list<string> */
    public static function of(string $province): array
    {
        return self::data()['provinces'][$province] ?? [];
    }

    /** The listed name for what was typed ("davao city", "Davao", "City of Davao" => "Davao City"), or null when the province has no such place. */
    public static function match(string $province, ?string $typed): ?string
    {
        $key = self::key((string) $typed);
        if ($key === '') {
            return null;
        }
        $key = self::key(self::data()['aliases'][$key] ?? $key);
        foreach (self::of($province) as $name) {
            if (self::key($name) === $key) {
                return $name;
            }
        }

        return null;
    }

    private static function key(string $name): string
    {
        $key = trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($name))) ?? '');
        $key = preg_replace(['/\bsto\b/', '/\bsta\b/'], ['santo', 'santa'], $key) ?? $key;

        return preg_replace('/^city of | city$/', '', $key) ?? $key;
    }

    private static function data(): array
    {
        return self::$data ??= json_decode((string) @file_get_contents(public_path('data/ph-cities.json')), true) ?: ['aliases' => [], 'provinces' => []];
    }
}
