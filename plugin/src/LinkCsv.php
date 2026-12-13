<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Error;

final class LinkCsv
{
    public const MAX_BYTES = 2 * MB_IN_BYTES;
    private const REQUIRED = ['post_id', 'url', 'new_url'];

    public static function write(mixed $stream, iterable $rows): void
    {
        if (fwrite($stream, "\xEF\xBB\xBF")!==3 ||
            fputcsv($stream, ['post_id', 'post_title', 'url', 'new_url', 'anchor', 'rel', 'target', 'status', 'http_code'], ',', '"', '', "\r\n")===false) {
            throw new \RuntimeException('Não foi possível iniciar o CSV.');
        }
        foreach ($rows as $row) {
            $fields = [$row['source_id'], $row['post_title'], $row['url'], '', $row['anchor'], $row['rel'],
                $row['link_target'], LinkAudit::STATUSES[$row['status']] ?? $row['status'], $row['http_code'] ?: ''];
            if (fputcsv($stream, array_map(self::spreadsheetText(...), $fields), ',', '"', '', "\r\n")===false) {
                throw new \RuntimeException('Não foi possível finalizar o CSV.');
            }
        }
    }

    public static function spreadsheetText(string|int $value): string|int
    {
        return is_string($value) && preg_match('/^(?:[\t\r\n]|[\p{Z}\x00-\x20\x7f]*[=+@\-＝＋＠－])/u', $value)
            ? "'" . $value : $value;
    }

    public static function parse(string $csv): array|WP_Error
    {
        if ($csv === '' || strlen($csv) > self::MAX_BYTES || !preg_match('//u', $csv) || str_contains($csv, "\0")) {
            return new WP_Error('csv_encoding', 'Use um CSV UTF-8 de até 2 MiB.');
        }
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $csv);
        try {
            foreach ([',', ';'] as $separator) {
                rewind($stream);
                $header = fgetcsv($stream, null, $separator, '"', '');
                if (is_array($header)) {
                    $header = array_map(static fn ($name): string => strtolower(trim((string) $name)), $header);
                    if (!array_diff(self::REQUIRED, $header)) {
                        if (count(array_unique($header)) !== count($header)
                            || !self::validRecord(substr($csv, 0, ftell($stream)), $separator)) {
                            break;
                        }
                        return self::records($stream, $csv, $separator, $header);
                    }
                }
            }
            return new WP_Error('csv_header', 'Use um cabeçalho CSV válido com post_id, url e new_url, sem colunas repetidas.');
        } finally {
            fclose($stream);
        }
    }

    private static function records(mixed $stream, string $csv, string $separator, array $header): array|WP_Error
    {
        $rules = [];
        $positions = [];
        $errors = [];
        $number = 1;
        while (true) {
            $start = ftell($stream);
            $fields = fgetcsv($stream, null, $separator, '"', '');
            if ($fields === false) {
                break;
            }
            if (++$number > 10001) {
                return new WP_Error('csv_rows', 'Divida o CSV em arquivos de até 10.000 registros.');
            }
            if ($fields === [null]) {
                continue;
            }
            if (count($fields) !== count($header) || !self::validRecord(substr($csv, $start, ftell($stream) - $start), $separator)) {
                $errors[] = "Registro $number: estrutura CSV inválida.";
                continue;
            }
            $data = array_combine($header, $fields);
            if (trim($data['new_url']) === '') {
                continue;
            }
            $id = filter_var(trim($data['post_id']), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $from = Settings::url($data['url']);
            $to = Settings::url($data['new_url']);
            if ($id === false || $from === '' || $to === '' || $from === $to) {
                $errors[] = "Registro $number: informe um ID positivo e duas URLs HTTP ou HTTPS diferentes, sem fragmento.";
            } elseif (isset($rules[$id][$from]) && $rules[$id][$from] !== $to) {
                $errors[] = "Registros {$positions[$id][$from]} e $number: destinos conflitantes para o mesmo conteúdo e URL.";
            } else {
                $rules[$id][$from] = $to;
                $positions[$id][$from] ??= $number;
            }
        }
        if ($errors) {
            return new WP_Error('csv_records', implode("\n", array_slice($errors, 0, 50))
                . (count($errors) > 50 ? "\nMais registros inválidos: " . (count($errors) - 50) . '.' : ''));
        }
        return $rules ?: new WP_Error('csv_empty', 'Preencha a coluna new_url em pelo menos um registro.');
    }

    private static function validRecord(string $record, string $separator): bool
    {
        $field = '(?:"(?:[^"]++|"")*+"|[^"\r\n' . $separator . ']*+)';
        return strlen($record) <= 65536 && preg_match('~\A' . $field . '(?:' . $separator . $field . ')*(?:\r\n|\n|\r)?\z~D', $record) === 1;
    }
}
