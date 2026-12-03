<?php

namespace App\Services\GoogleSheets;

use App\Services\StyleEditSelection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class StyleEditReferenceSync
{
    public function __construct(private readonly GoogleSheetsClient $sheets, private readonly StyleEditSelection $looks) {}

    public function sync(): void
    {
        $id = (string) config('google_sheets.style_edit_spreadsheet_id');
        $range = $this->sheets->range('LA Dropdowns', 'I1:I');
        $lock = Cache::store('database')->lock('style-edit-reference:'.$id, 300);
        $lock->block(5, function () use ($id, $range, $lock): void {
            $rows = $this->sheets->rangeValues($range, $id, ['valueRenderOption' => 'FORMULA']);
            $column = array_map(fn (array $row): string => (string) ($row[0] ?? ''), $rows);
            if (! in_array($column[0] ?? '', ['', 'STSE'], true)) {
                throw new RuntimeException('LA Dropdowns I1 must be empty or contain STSE.');
            }

            $prior = array_slice($column, 1);
            foreach ($prior as $value) {
                if ($value !== '' && strcasecmp($value, StyleEditSelection::NONE) !== 0
                    && (str_starts_with($value, '=') || ! StyleEditSelection::isLook($value))) {
                    throw new RuntimeException('Unexpected value in LA Dropdowns column I.');
                }
            }

            $target = ['STSE', StyleEditSelection::NONE, ...StyleEditSelection::looks([...$prior, ...$this->looks->catalogue()])];
            $target = array_pad($target, max(count($target), count($column)), '');
            if ($target === $column) {
                return;
            }
            if (! $lock->isOwnedByCurrentProcess()) {
                throw new RuntimeException('Style Edit reference synchronization lock expired.');
            }

            $this->sheets->batchUpdateValues([[
                'range' => $this->sheets->range('LA Dropdowns', 'I1:I'.count($target)),
                'values' => array_map(fn (string $value): array => [$value], $target),
            ]], $id);
        });
    }
}
