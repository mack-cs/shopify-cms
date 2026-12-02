<?php

namespace App\Services\GoogleSheets;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

final class GoogleSheetsClient
{
    private const API = 'https://sheets.googleapis.com/v4/spreadsheets';

    // Read through the widest historical layout so a layout upgrade can retain
    // values before removing obsolete columns.
    private const DATA_COLUMNS = 'A:AN';

    public function __construct(private readonly GoogleServiceAccountTokenProvider $tokens) {}

    /** @return array<int,array<int,mixed>> */
    public function values(string $tab): array
    {
        return $this->rangeValues($this->range($tab, self::DATA_COLUMNS));
    }

    public function rangeValues(string $range, ?string $spreadsheetId = null, array $options = []): array
    {
        $response = $this->request()->get($this->baseUrl($spreadsheetId).'/values/'.rawurlencode($range), $options);
        $this->ensureSuccess($response->successful(), $response->body(), 'read');

        return (array) $response->json('values', []);
    }

    /** @param array<int,array{range:string,values:array<int,array<int,mixed>>}> $data */
    public function batchUpdateValues(array $data, ?string $spreadsheetId = null): void
    {
        foreach (array_chunk($data, 500) as $chunk) {
            $response = $this->request()->post($this->baseUrl($spreadsheetId).'/values:batchUpdate', [
                'valueInputOption' => 'RAW',
                'data' => $chunk,
            ]);
            $this->ensureSuccess($response->successful(), $response->body(), 'write');
        }
    }

    /** @param array<int,array<int,mixed>> $rows */
    public function append(string $tab, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $url = $this->valuesUrl($this->range($tab, self::DATA_COLUMNS)).':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS';
        $response = $this->request()->post($url, ['values' => $rows]);
        $this->ensureSuccess($response->successful(), $response->body(), 'append');
    }

    public function ensureTab(string $tab): void
    {
        $metadata = $this->request()->get($this->baseUrl(), ['fields' => 'sheets.properties.title']);
        $this->ensureSuccess($metadata->successful(), $metadata->body(), 'metadata');
        $exists = collect((array) $metadata->json('sheets', []))->contains(
            fn (array $item): bool => data_get($item, 'properties.title') === $tab
        );
        if ($exists) {
            return;
        }

        $response = $this->request()->post($this->baseUrl().':batchUpdate', [
            'requests' => [['addSheet' => ['properties' => ['title' => $tab]]]],
        ]);
        $this->ensureSuccess($response->successful(), $response->body(), 'create Change Log tab');
    }

    /** @param array<int,array<int,mixed>> $rows */
    public function replaceBody(string $tab, array $rows, int $existingRowCount): void
    {
        if ($rows !== []) {
            $lastColumn = $this->columnName(max(0, max(array_map('count', $rows)) - 1));
            $this->batchUpdateValues([[
                'range' => $this->range($tab, 'A2:'.$lastColumn.(count($rows) + 1)),
                'values' => $rows,
            ]]);
        }
        if ($existingRowCount > count($rows)) {
            $firstStaleRow = count($rows) + 2;
            $lastExistingRow = $existingRowCount + 1;
            $lastColumn = $this->columnName(max(0, count($rows[0] ?? []) - 1));
            $clear = $this->request()->withBody('{}', 'application/json')
                ->post($this->valuesUrl($this->range($tab, "A{$firstStaleRow}:{$lastColumn}{$lastExistingRow}")).':clear');
            $this->ensureSuccess($clear->successful(), $clear->body(), 'clear stale Master rows');
        }
    }

    /** @param array<int,array<int,mixed>> $rows */
    public function replaceAll(
        string $tab,
        array $rows,
        int $existingRowCount,
        ?int $existingColumnCount = null,
    ): void
    {
        if ($rows === []) {
            throw new \RuntimeException("Refusing to replace Google Sheet tab [{$tab}] with no rows.");
        }

        $rowsToClear = max(1, $existingRowCount, count($rows));
        $width = max(array_map('count', $rows));
        $lastWrittenColumn = $this->columnName(max(0, $width - 1));
        $existingWidth = max($width, $existingColumnCount ?? $width);
        $lastExistingColumn = $this->columnName(max(0, $existingWidth - 1));
        $this->batchUpdateValues([[
            'range' => $this->range($tab, "A1:{$lastWrittenColumn}".count($rows)),
            'values' => $rows,
        ]]);

        if ($existingRowCount > count($rows)) {
            $firstStaleRow = count($rows) + 1;
            $clearRows = $this->request()->withBody('{}', 'application/json')->post(
                $this->valuesUrl($this->range($tab, "A{$firstStaleRow}:{$lastExistingColumn}{$rowsToClear}")).':clear'
            );
            $this->ensureSuccess($clearRows->successful(), $clearRows->body(), 'clear stale Sheet rows');
        }

        if ($width < $existingWidth) {
            $firstTrailingColumn = $this->columnName($width);
            $clearColumns = $this->request()->withBody('{}', 'application/json')->post(
                $this->valuesUrl($this->range($tab, "{$firstTrailingColumn}1:{$lastExistingColumn}{$rowsToClear}")).':clear'
            );
            $this->ensureSuccess($clearColumns->successful(), $clearColumns->body(), 'clear removed Sheet columns');
        }
    }

    /** @param array<int,int> $oneBasedRows */
    public function deleteRows(string $tab, array $oneBasedRows): void
    {
        if ($oneBasedRows === []) {
            return;
        }
        $metadata = $this->request()->get($this->baseUrl(), ['fields' => 'sheets.properties']);
        $this->ensureSuccess($metadata->successful(), $metadata->body(), 'metadata');
        $sheet = collect((array) $metadata->json('sheets', []))->first(
            fn (array $item): bool => data_get($item, 'properties.title') === $tab
        );
        if (! is_array($sheet)) {
            throw new \RuntimeException("Google Sheet tab [{$tab}] was not found.");
        }
        rsort($oneBasedRows);
        $requests = array_map(fn (int $row): array => ['deleteDimension' => ['range' => [
            'sheetId' => (int) data_get($sheet, 'properties.sheetId'),
            'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row,
        ]]], $oneBasedRows);
        $response = $this->request()->post($this->baseUrl().':batchUpdate', ['requests' => $requests]);
        $this->ensureSuccess($response->successful(), $response->body(), 'delete rows');
    }

    /** @param array<int,int> $dateColumns @param array<int,int> $dateTimeColumns */
    public function formatDateColumns(string $tab, array $dateColumns, array $dateTimeColumns = []): void
    {
        $metadata = $this->request()->get($this->baseUrl(), ['fields' => 'sheets.properties']);
        $this->ensureSuccess($metadata->successful(), $metadata->body(), 'metadata');
        $sheet = collect((array) $metadata->json('sheets', []))->first(
            fn (array $item): bool => data_get($item, 'properties.title') === $tab
        );
        if (! is_array($sheet)) {
            throw new \RuntimeException("Google Sheet tab [{$tab}] was not found.");
        }

        $sheetId = (int) data_get($sheet, 'properties.sheetId');
        $requests = [];
        foreach ([['columns' => $dateColumns, 'pattern' => 'dd/MM/yyyy'],
            ['columns' => $dateTimeColumns, 'pattern' => 'dd/MM/yyyy HH:mm']] as $group) {
            foreach ($group['columns'] as $column) {
                $requests[] = ['repeatCell' => [
                    'range' => [
                        'sheetId' => $sheetId,
                        'startRowIndex' => 1,
                        'startColumnIndex' => $column,
                        'endColumnIndex' => $column + 1,
                    ],
                    'cell' => ['userEnteredFormat' => ['numberFormat' => [
                        'type' => $group['pattern'] === 'dd/MM/yyyy' ? 'DATE' : 'DATE_TIME',
                        'pattern' => $group['pattern'],
                    ]]],
                    'fields' => 'userEnteredFormat.numberFormat',
                ]];
            }
        }
        if ($requests === []) {
            return;
        }
        $response = $this->request()->post($this->baseUrl().':batchUpdate', ['requests' => $requests]);
        $this->ensureSuccess($response->successful(), $response->body(), 'format date columns');
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->tokens->token())
            ->acceptJson()->asJson()->timeout(max(5, (int) config('google_sheets.timeout_seconds', 60)));
    }

    private function baseUrl(?string $spreadsheetId = null): string
    {
        $id = trim($spreadsheetId ?? (string) config('google_sheets.spreadsheet_id'));
        if ($id === '') {
            throw new \RuntimeException('GOOGLE_SHEETS_SPREADSHEET_ID is not configured.');
        }

        return self::API.'/'.rawurlencode($id);
    }

    private function valuesUrl(string $range): string
    {
        return $this->baseUrl().'/values/'.rawurlencode($range);
    }

    private function columnName(int $zeroBased): string
    {
        $name = '';
        for ($number = $zeroBased + 1; $number > 0; $number = intdiv($number - 1, 26)) {
            $name = chr(65 + (($number - 1) % 26)).$name;
        }

        return $name;
    }

    public function range(string $tab, string $cells): string
    {
        return "'".str_replace("'", "''", $tab)."'!{$cells}";
    }

    private function ensureSuccess(bool $successful, string $body, string $operation): void
    {
        if (! $successful) {
            throw new \RuntimeException("Google Sheets {$operation} failed: {$body}");
        }
    }
}
