<?php

namespace App\Services;

use Closure;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SpreadsheetCsv
{
    public static function download(string $filename, Closure $write): StreamedResponse
    {
        return response()->streamDownload(function () use ($write): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            try {
                $write($output);
            } finally {
                fclose($output);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public static function row($output, array $row): void
    {
        $safe = array_map(static function (mixed $value): string {
            $text = (string) $value;
            $formula = preg_match('/^(?:[\p{Z}\p{C}]*[=+\-@＝＋－＠]|[\t\r\n])/u', $text);

            return $formula ? "'".$text : $text;
        }, $row);

        fputcsv($output, $safe, ',', '"', '');
    }
}
