<?php

namespace App\Services;

class CompanyNames
{
    public static function code(string $name): ?string
    {
        $key = self::key($name);
        $aliases = config('company_names.aliases', []);

        return $aliases[$key] ?? null;
    }

    public static function display(string $name): ?string
    {
        $code = self::code($name);

        return $code === null ? null : self::displayForCode($code);
    }

    public static function displayForCode(string $code): string
    {
        $display = config('company_names.display', []);
        $code = strtoupper(trim($code));

        return $display[$code] ?? $code;
    }

    public static function folderCode(string $folder): string
    {
        $folder = strtoupper(trim($folder));
        $aliases = config('company_names.folder_aliases', []);

        return $aliases[$folder] ?? $folder;
    }

    private static function key(string $name): string
    {
        $name = trim((string) preg_replace('/^\s*\d+\s+/', '', $name));
        $key = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $name)));

        return (string) preg_replace('/\s+/', ' ', $key);
    }
}
