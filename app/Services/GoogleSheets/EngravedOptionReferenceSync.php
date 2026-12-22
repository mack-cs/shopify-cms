<?php

namespace App\Services\GoogleSheets;

use App\Services\EngravedOptionSelection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class EngravedOptionReferenceSync
{
    public function __construct(
        private readonly GoogleSheetsClient $sheets,
        private readonly EngravedOptionSelection $engraved,
    ) {}

    public function sync(): void
    {
        $id = (string) config('google_sheets.engraved_options_spreadsheet_id', config('google_sheets.style_edit_spreadsheet_id'));
        $range = $this->sheets->range('LA Dropdowns', 'T1:T');
        $lock = Cache::store('database')->lock('engraved-option-reference:'.$id, 300);
        $lock->block(5, function () use ($id, $range, $lock): void {
            $rows = $this->sheets->rangeValues($range, $id, ['valueRenderOption' => 'FORMULA']);
            $column = array_map(fn (array $row): string => (string) ($row[0] ?? ''), $rows);
            if (! in_array($column[0] ?? '', ['', EngravedOptionSelection::HEADER], true)) {
                throw new RuntimeException('LA Dropdowns T1 must be empty or contain LR Engraved Options.');
            }

            $prior = array_slice($column, 1);
            foreach ($prior as $value) {
                if ($value !== '' && (str_starts_with($value, '=') || ! EngravedOptionSelection::isEngraving($value))) {
                    throw new RuntimeException('Unexpected value in LA Dropdowns column T.');
                }
            }

            try {
                $discovered = $this->engraved->catalogue();
            } catch (\Throwable $exception) {
                throw new RuntimeException('Engraving tag discovery failed; the existing dropdown list was left unchanged.', 0, $exception);
            }

            if ($discovered === [] && array_filter($prior, fn (string $value): bool => $value !== '') !== []) {
                return;
            }

            $target = [EngravedOptionSelection::HEADER, ...EngravedOptionSelection::tags([...$prior, ...$discovered])];
            $target = array_pad($target, max(count($target), count($column)), '');
            if ($target === $column) {
                return;
            }
            if (! $lock->isOwnedByCurrentProcess()) {
                throw new RuntimeException('Engraved option reference synchronization lock expired.');
            }

            $this->sheets->batchUpdateValues([[
                'range' => $this->sheets->range('LA Dropdowns', 'T1:T'.count($target)),
                'values' => array_map(fn (string $value): array => [$value], $target),
            ]], $id);
        });
    }
}
