<?php

namespace App\Support;

/**
 * Reads an uploaded CSV whatever Excel saved it as: comma, semicolon (South African regional settings) or tab
 * separated, with or without a UTF-8 BOM, Windows / Mac line endings, and quoted values containing line breaks.
 */
class Csv
{
    /** @return array<int, array<int, string>> rows including the header row */
    public static function rows(string $path): array
    {
        $text = (string) file_get_contents($path);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252'); // older Excel exports
        }
        $first = strtok($text, "\r\n") ?: '';
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $text);
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($row === [null] || implode('', array_map('trim', $row)) === '') {
                continue; // blank line
            }
            $rows[] = array_map(fn ($v) => trim((string) $v), $row);
        }
        fclose($handle);

        return $rows;
    }
}
