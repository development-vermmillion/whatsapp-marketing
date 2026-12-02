<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\ContactImport;
use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

/** Resumable, chunked CSV importer (safe for shared hosting time limits). */
class ContactImporter
{
    public static function key(string $header): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($header))), '_');
    }

    public function process(ContactImport $imp, int $maxSeconds = 40): ContactImport
    {
        $deadline = microtime(true) + $maxSeconds;
        $chunkRows = max(100, (int) Setting::get('import_chunk_rows'));

        $path = Storage::disk('local')->path($imp->file_path);
        if (! is_file($path) || ! ($h = fopen($path, 'r'))) {
            return $this->fail($imp, 'Uploaded file could not be found.');
        }

        $first = (string) fgets($h);
        rewind($h);
        $delimiter = $this->delimiter($first);

        $headers = $imp->headers;
        if (! $headers) {
            $line = fgetcsv($h, 0, $delimiter) ?: [];
            $headers = array_map(fn ($x) => trim((string) $x), $line);
            if (isset($headers[0])) {
                $headers[0] = ltrim($headers[0], "\xEF\xBB\xBF");
            }
            $imp->headers = $headers;
            $imp->byte_offset = ftell($h);
        }

        [$phoneIdx, $nameIdx] = $this->columns($headers, $imp);
        if ($phoneIdx === null) {
            fclose($h);

            return $this->fail($imp, 'No phone column found. Name it "phone" (or "mobile", "whatsapp", "number") or set the column name in the import form.');
        }

        fseek($h, (int) $imp->byte_offset);
        $imp->status = 'processing';

        $keys = array_map(fn ($x) => self::key($x), $headers);
        $errors = $imp->errors ?? [];
        $batch = [];
        $total = $imported = $invalid = 0;
        $done = false;

        while (true) {
            if ($total >= $chunkRows || microtime(true) > $deadline) {
                break;
            }
            $row = fgetcsv($h, 0, $delimiter);
            if ($row === false) {
                $done = true;
                break;
            }
            if ($row === [null]) {
                continue;
            }
            $total++;

            $phone = PhoneNormalizer::normalize($row[$phoneIdx] ?? '', $imp->default_country_code);
            if (! $phone) {
                $invalid++;
                if (count($errors) < 100) {
                    $errors[] = 'Row '.($imp->total_rows + $total + 1).": invalid phone '".($row[$phoneIdx] ?? '')."'";
                }

                continue;
            }

            $custom = [];
            foreach ($keys as $i => $k) {
                if ($i === $phoneIdx || $i === $nameIdx || $k === '') {
                    continue;
                }
                $v = trim((string) ($row[$i] ?? ''));
                if ($v !== '') {
                    $custom[$k] = $v;
                }
            }

            $batch[$phone] = [
                'client_id' => $imp->client_id,
                'audience_id' => $imp->audience_id,
                'name' => $nameIdx !== null ? (trim((string) ($row[$nameIdx] ?? '')) ?: null) : null,
                'phone' => $phone,
                'custom_fields' => $custom ? json_encode($custom, JSON_UNESCAPED_UNICODE) : null,
                'status' => 'subscribed',
                'source' => 'csv',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (count($batch) >= 500) {
                $imported += $this->flush($batch);
                $batch = [];
            }
        }

        $imported += $this->flush($batch);

        $imp->byte_offset = ftell($h);
        fclose($h);

        $imp->total_rows += $total;
        $imp->imported_rows += $imported;
        $imp->invalid_rows += $invalid;
        $imp->errors = $errors ?: null;
        if ($done) {
            $imp->status = 'completed';
            Storage::disk('local')->delete($imp->file_path);
        }
        $imp->save();

        return $imp;
    }

    private function flush(array $batch): int
    {
        if (! $batch) {
            return 0;
        }
        Contact::withoutGlobalScopes()->upsert(array_values($batch), ['audience_id', 'phone'], ['name', 'custom_fields', 'updated_at']);

        return count($batch);
    }

    private function fail(ContactImport $imp, string $message): ContactImport
    {
        $imp->status = 'failed';
        $imp->message = $message;
        $imp->save();

        return $imp;
    }

    private function delimiter(string $line): string
    {
        $best = ',';
        $max = -1;
        foreach ([',', ';', "\t", '|'] as $d) {
            $c = substr_count($line, $d);
            if ($c > $max) {
                $max = $c;
                $best = $d;
            }
        }

        return $best;
    }

    private function columns(array $headers, ContactImport $imp): array
    {
        $norm = array_map(fn ($x) => self::key($x), $headers);
        $find = function (?string $wanted, array $candidates) use ($norm) {
            if ($wanted) {
                $i = array_search(self::key($wanted), $norm, true);
                if ($i !== false) {
                    return $i;
                }
            }
            foreach ($norm as $i => $n) {
                if (in_array($n, $candidates, true)) {
                    return $i;
                }
            }

            return null;
        };

        return [
            $find($imp->phone_column, ['phone', 'mobile', 'mobile_no', 'mobile_number', 'phone_number', 'phone_no', 'whatsapp', 'whatsapp_number', 'whatsapp_no', 'number', 'contact', 'contact_number']),
            $find($imp->name_column, ['name', 'full_name', 'customer_name', 'first_name', 'contact_name']),
        ];
    }
}
