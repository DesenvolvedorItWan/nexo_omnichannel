<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use ZipArchive;

final class AudienceFile
{
    public static function phone(string $value): ?string
    {
        $raw = trim($value);
        if (! preg_match('/^\+?[1-9][0-9 ().-]+$/D', $raw)) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $raw);
        if (strlen($digits) > 15) {
            return null;
        }
        $util = PhoneNumberUtil::getInstance();
        try {
            $p = $util->parse('+'.$digits);

            return $util->isValidNumber($p) && $util->format($p, PhoneNumberFormat::E164) === '+'.$digits ? $digits : null;
        } catch (NumberParseException) {
            return null;
        }
    }

    public static function manual(string $text): array
    {
        abort_if(strlen($text) > 250000, 422, 'Lista acima de 250 KB.');
        $rows = [];
        foreach (preg_split('/[;\r\n]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            foreach (self::phone($part) ? [$part] : preg_split('/\s+/', $part) as $value) {
                $rows[] = ['telefone' => $value];
                abort_if(count($rows) > config('nexo.audience_limit'), 422, 'Limite de destinatários excedido.');
            }
        }

        return $rows;
    }

    private static function xlsx(string $path): \Generator
    {
        abort_unless(class_exists(ZipArchive::class), 422, 'Habilite ext-zip ou use CSV UTF-8.');
        $zip = new ZipArchive;
        abort_unless($zip->open($path) === true, 422, 'XLSX inválido.');
        try {
            $size = 0;
            abort_if($zip->numFiles > 300, 422, 'Planilha muito complexa.');
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $part = $zip->statIndex($i);
                $name = $part['name'];
                $size += $part['size'];
                abort_if($size > 24000000 || preg_match('~\.\.|\\\\|^/|externalLinks|vbaProject|embeddings|\.bin$~i', $name), 422, 'XLSX acima do limite ou com conteúdo externo.');
                if (! preg_match('/\.(xml|rels)$/i', $name)) {
                    continue;
                }
                $xml = $zip->getFromIndex($i);
                abort_if(! is_string($xml) || str_contains($xml, "\0") || preg_match('/<!DOCTYPE|<!ENTITY|<(?:\w+:)?(?:f|formula|hyperlink)\b|TargetMode\s*=\s*["\']External|(?:file|javascript|data):\/\//i', $xml), 422, 'Remova fórmulas, links e referências externas do XLSX.');
                $reader = new \XMLReader;
                abort_unless($reader->XML($xml, 'UTF-8', LIBXML_NONET), 422);
                while ($reader->read()) {
                    if ($reader->nodeType !== \XMLReader::ELEMENT) {
                        continue;
                    }
                    abort_if(in_array($reader->localName, ['f', 'hyperlink', 'formula']) || strcasecmp((string) $reader->getAttribute('TargetMode'), 'External') === 0, 422, 'Referência externa não permitida.');
                    if ($reader->localName === 'row') {
                        abort_if((int) $reader->getAttribute('r') > config('nexo.audience_limit') + 1, 422, 'Limite de linhas excedido.');
                    }
                    if ($reader->localName === 'c') {
                        abort_if(! preg_match('/^(?:[A-Z]|A[A-N])\d+$/D', (string) $reader->getAttribute('r')), 422, 'Máximo de 40 colunas.');
                    }
                }
                $reader->close();
            }
        } finally {
            $zip->close();
        }
        $book = new Reader;
        try {
            $book->open($path);
            $seen = false;
            foreach ($book->getSheetIterator() as $sheet) {
                abort_if($seen, 422, 'Use uma única aba.');
                $seen = true;
                foreach ($sheet->getRowIterator() as $row) {
                    yield $row->toArray();
                }
            }
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable) {
            abort(422, 'Não foi possível ler esta planilha. Exporte como CSV UTF-8.');
        } finally {
            $book->close();
        }
    }

    private static function csv(string $path): \Generator
    {
        $fp = fopen($path, 'rb');
        try {
            if (fread($fp, 3) !== "\xef\xbb\xbf") {
                rewind($fp);
            }
            while (($row = fgetcsv($fp, 0, ';', '"', '')) !== false) {
                yield $row;
            }
        } finally {
            fclose($fp);
        }
    }

    public static function parse(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        abort_unless($file->isValid() && $file->getSize() <= 5000000 && in_array($ext, ['xlsx', 'csv']), 422, 'Use CSV ou XLSX de até 5 MB.');
        app(UploadScanner::class)->file($file->path());
        $stream = $ext === 'xlsx' ? self::xlsx($file->path()) : self::csv($file->path());
        $headers = [];
        $rows = [];
        $line = 0;
        $size = 0;
        foreach ($stream as $cells) {
            $line++;
            abort_if($line > config('nexo.audience_limit') + 1, 422, 'Limite de linhas excedido.');
            $values = [];
            foreach ($cells as $v) {
                if ($v instanceof \DateTimeInterface) {
                    $v = $v->format('d/m/Y');
                }
                abort_if(! is_scalar($v) && $v !== null, 422, "Célula inválida na linha $line.");
                $v = trim((string) $v);
                $size += strlen($v);
                abort_if($size > 5000000, 422, 'Dados acima de 5 MB.');
                $values[] = $v;
            }
            if ($line === 1) {
                $headers = array_map(fn ($v) => Str::ascii(mb_strtolower($v)), $values);
                abort_if(count($headers) > 40 || array_filter($headers, fn ($h) => ! preg_match('/^[a-z][a-z0-9_ ]{0,49}$/D', $h)) || count(array_unique($headers)) !== count($headers) || ! array_intersect(['codigo', 'telefone'], $headers), 422, 'Use cabeçalhos únicos, com telefone ou codigo.');

                continue;
            }
            if (! array_filter($values, 'strlen')) {
                continue;
            }
            if (count($values) > count($headers) || array_filter($values, fn ($v) => ! mb_check_encoding($v, 'UTF-8') || mb_strlen($v) > 200 || preg_match('~^(?:[=@]|[+-](?!\d+$)|(?:javascript|file|data|https?):)~i', $v))) {
                $rows[] = ['_line' => $line, '_error' => 'Colunas, fórmula, link ou valor inválido (até 200 caracteres).'];

                continue;
            }
            $rows[] = ['_line' => $line] + array_combine($headers, array_pad($values, count($headers), ''));
        }

        return $rows;
    }
}
