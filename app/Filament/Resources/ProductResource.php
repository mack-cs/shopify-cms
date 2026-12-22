<?php

namespace App\Filament\Resources;

use Filament\Forms;
use Filament\Tables;
use App\Enums\PermissionEnum;
use App\Enums\RolesEnum;
use App\Models\User;
use App\Models\Status;
use App\Models\ExternalAgentLifestyleSubmission;
use App\Models\Product;
use App\Models\Approval;
use App\Models\DeletionRequest;
use App\Models\Image;
use App\Models\Import;
use App\Models\ProductPartialApprovalRequest;
use App\Models\ShopifyAudit;
use App\Models\ShopifyImageImportBatch;
use App\Models\ShopifyRow;
use App\Models\RequiredField;
use App\Models\Setting;
use App\Models\Variant;
use Filament\Tables\Table;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Actions\Action as FormAction;
use Filament\Forms\Components\Grid;
use Filament\Forms\Get;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Tables\Actions\ExportBulkAction;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Actions\BulkActionGroup;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Actions\DeleteBulkAction;
use Illuminate\Support\Collection;
use App\Filament\Exports\ProductExporter;
use App\Filament\Resources\NewProductDraftResource;
use App\Filament\Resources\ProductResource\Pages;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Resources\RelationManagers\RelationManager;
use App\Filament\Resources\ProductResource\RelationManagers;
use App\Services\HeaderStore;
use App\Services\AdminNotification;
use App\Services\CategoryTypeMap;
use App\Services\DeletionRequestWorkflowService;
use App\Services\DuplicateSkuDeletionRequestService;
use App\Services\TagNormalizer;
use App\Services\Normalizer;
use App\Services\NewProductDraftSeeder;
use App\Services\DropdownCollectionCatalog;
use App\Services\ElevatedBasicsStackCatalog;
use App\Services\ProductShopifyUpdater;
use App\Services\ProductPartialApprovalService;
use App\Services\ProductSeoTracker;
use App\Services\SkuListFilterService;
use App\Services\ComplementaryProductAuditService;
use App\Models\Tag;
use App\Models\Color;
use App\Models\DropdownOption;
use League\Csv\Reader;
use Illuminate\Validation\Rule;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Arr;
use Carbon\Carbon;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationGroup = 'Catalog';
    protected static ?int $navigationSort = 2;

    protected static function isDraftOwnedLocked(?Product $record): bool
    {
        return (bool) $record;
    }


    public static function form(Forms\Form $form): Forms\Form
    {
        return $form->schema([
            Tabs::make('ProductTabs')
                ->columnSpanFull()
                ->schema([
                Tabs\Tab::make('Details')->schema([
                    Forms\Components\ViewField::make('sales_channels')
                        ->view('filament.forms.product-sales-channels')
                        ->dehydrated(false)
                        ->visible(fn (?Product $record): bool => $record !== null)
                        ->columnSpanFull(),
                    Grid::make(3)->schema([
                        Section::make()->schema([
                            TextInput::make('handle')
                                ->required()
                                ->maxLength(255)
                                ->disabled(fn (?Product $record): bool => (bool) $record)
                                ->helperText(fn (?Product $record): ?string => $record
                                    ? 'Current live Shopify handle. This stays unchanged until users run the Apply Approved URLs action.'
                                    : 'Initial live handle. The first 2/2 approval will also lock an SEO-approved handle from the approved title.')
                                ->rules(function (?Product $record): array {
                                    if ($record) {
                                        return [];
                                    }

                                    $importId = Import::where('is_current', true)->value('id');
                                    if (!$importId) {
                                        return [];
                                    }

                                    return [
                                        Rule::unique('products', 'handle')->where('import_id', $importId),
                                    ];
                                }),
                            TextInput::make('approved_handle')
                                ->label('Approved SEO Handle')
                                ->disabled()
                                ->dehydrated(false)
                                ->visible(fn (?Product $record): bool => (bool) $record)
                                ->helperText('Locked once from the approved title on the first 2/2 approval. Review products with URL Update Pending, then run Apply Approved URLs only for the selected products that should change.'),
                            TextInput::make('title')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record)),
                            RichEditor::make('body_html')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->columnSpanFull(),
                            Grid::make(3)->schema([
                            Select::make('target_gender')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Target gender')
                                ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                    HeaderStore::TARGET_GENDER,
                                    tags: $get('tags')
                                ))
                                ->default('unisex')
                                ->placeholder('Select target gender')
                                ->searchable()
                                ->reactive()
                                ->createOptionForm([
                                    TextInput::make('value')->required()->maxLength(255),
                                ])
                                ->createOptionUsing(function (array $data) {
                                    $value = trim((string) ($data['value'] ?? ''));
                                    if ($value === '') {
                                        return null;
                                    }

                                    DropdownOption::create([
                                        'header' => HeaderStore::TARGET_GENDER,
                                        'value' => $value,
                                        'active' => true,
                                    ]);

                                    return $value;
                                })
                                ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $component->state(self::shopifyRowValue($record, HeaderStore::TARGET_GENDER));
                                }),
                                Select::make('type')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                    ->label('Type')
                                    ->options(function (): array {
                                        $types = CategoryTypeMap::types();
                                        return array_combine($types, $types);
                                    })
                                    ->searchable()
                                    ->preload()
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, callable $set, Get $get): void {
                                        if (!$state) {
                                            $set('product_category', null);
                                            $set('google_product_category', null);
                                            return;
                                        }

                                        $mapping = CategoryTypeMap::byType($state);
                                        if ($mapping) {
                                            $set('product_category', $mapping['shopify_taxonomy_gid'] ?? $mapping['category']);
                                            $set('google_product_category', $mapping['google_product_category']);
                                        }

                                        self::syncStackTagsAfterProductTypeChange($set, $get);
                                    }),
                                TextInput::make('google_product_category')
                                    ->label('Google Product Category')
                                    ->disabled()
                                    ->dehydrated(),
                            ])->columnSpanFull(),
                            Grid::make(2)->schema([
                                Select::make('product_category')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                    ->label('Category')
                                    ->options(fn (): array => CategoryTypeMap::categoryOptions())
                                    ->searchable()
                                    ->reactive()
                                    ->getOptionLabelUsing(fn ($value): ?string => CategoryTypeMap::categoryLabelForValue(
                                        is_string($value) ? $value : null
                                    ))
                                    ->dehydrateStateUsing(function ($state): ?string {
                                        if (!is_string($state) || trim($state) === '') {
                                            return null;
                                        }

                                        $mapping = CategoryTypeMap::byCategoryValue($state);
                                        return $mapping['shopify_taxonomy_gid'] ?? $state;
                                    })
                                    ->afterStateUpdated(function ($state, callable $set, Get $get): void {
                                        if (!$state) {
                                            $set('type', null);
                                            $set('google_product_category', null);
                                            return;
                                        }

                                        $mapping = CategoryTypeMap::byCategoryValue(is_string($state) ? $state : null);
                                        if ($mapping) {
                                            $set('type', $mapping['type']);
                                            $set('google_product_category', $mapping['google_product_category']);
                                            self::syncStackTagsAfterProductTypeChange($set, $get);
                                        }
                                    }),
                            Select::make('tags')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Tags')
                                ->multiple()
                                ->searchable()
                                ->reactive()
                                ->preload()
                                ->options(fn () => \App\Models\Tag::query()
                                        ->orderBy('name')
                                        ->pluck('name', 'name')
                                        ->all()
                                    )
                                    ->afterStateUpdated(function (Select $component, $state, callable $set): void {
                                        $values = is_array($state) ? $state : [];
                                        $normalized = TagNormalizer::parseTokens(implode(', ', $values));
                                        if ($normalized !== $values) {
                                            $set('tags', $normalized);
                                        }
                                    })
                                    ->afterStateHydrated(function (Select $component, $state): void {
                                        if (! is_string($state) || trim($state) === '') {
                                            $component->state([]);
                                            return;
                                        }

                                        $component->state(TagNormalizer::parseTokens($state));
                                    })
                                    ->dehydrateStateUsing(function ($state): ?string {
                                        $values = is_array($state) ? $state : [];
                                        return TagNormalizer::normalizeFromArray($values);
                                    }),
                            ])->columnSpanFull(),
                            Grid::make(2)->schema([
                            Select::make('color_string')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Colors')
                                ->helperText(fn (Get $get, ?Product $record): ?HtmlString => self::invalidDropdownHint(
                                    $get,
                                    $record,
                                    'color_string',
                                    HeaderStore::COLOR_METAFIELD,
                                    true,
                                    true
                                ))
                                ->multiple()
                                ->searchable()
                                ->preload()
                                ->reactive()
                                ->options(function (Get $get): array {
                                    $vendor = $get('vendor');
                                    $type = $get('type');
                                    $tags = self::filterTags($get, $vendor, $type);
                                    return self::dropdownOptionsForHeader(
                                        HeaderStore::COLOR_METAFIELD,
                                        vendor: $vendor,
                                        productType: $type,
                                        tags: $tags
                                    );
                                })
                                    ->afterStateUpdated(function (Select $component, $state, callable $set, callable $get): void {
                                        $values = is_array($state) ? $state : [];
                                        $normalized = array_values(array_unique(array_filter(array_map(
                                            fn ($v) => trim((string) $v),
                                            $values
                                        ))));

                                        $prev = $get('color_selection_prev') ?? [];
                                        $prev = is_array($prev) ? $prev : [];
                                        $prevLower = array_map('strtolower', $prev);

                                        $lower = array_map('strtolower', $normalized);
                                        $hasSolidPlain = in_array('solid', $lower, true) || in_array('plain', $lower, true);
                                        $hasMulti = in_array('multicolour', $lower, true);

                                        $message = null;
                                        if ($hasSolidPlain && $hasMulti) {
                                            $added = array_diff($lower, $prevLower);
                                            if (in_array('multicolour', $added, true)) {
                                                $message = "Multicolour can't be selected with Solid or Plain.";
                                            } elseif (in_array('solid', $added, true) || in_array('plain', $added, true)) {
                                                $message = "You can't select Solid or Plain with Multicolour.";
                                            } else {
                                                $message = "Multicolour can't be selected with Solid or Plain.";
                                            }
                                        }

                                        if ($normalized !== $values) {
                                            $set('color_string', $normalized);
                                        }

                                        $set('color_selection_prev', $normalized);
                                        $set('color_conflict_message', $message);

                                        $livewire = $component->getContainer()->getLivewire();
                                        if ($message) {
                                            $livewire->validateOnly($component->getStatePath());
                                        } else {
                                            $livewire->resetErrorBag($component->getStatePath());
                                        }
                                    })
                                    ->rules([
                                        function (Get $get): \Closure {
                                            return function (string $attribute, $value, $fail) use ($get): void {
                                                $values = is_array($value) ? $value : [];
                                                $lower = array_map(
                                                    'strtolower',
                                                    array_values(array_unique(array_filter(array_map(
                                                        fn ($v) => trim((string) $v),
                                                        $values
                                                    ))))
                                                );

                                                $hasSolidPlain = in_array('solid', $lower, true) || in_array('plain', $lower, true);
                                                $hasMulti = in_array('multicolour', $lower, true);
                                                if (!$hasSolidPlain || !$hasMulti) {
                                                    return;
                                                }

                                                $message = $get('color_conflict_message')
                                                    ?: "Multicolour can't be selected with Solid or Plain.";
                                                $fail($message);
                                            };
                                        },
                                    ])

                                    // ?. DB -> UI state (ALWAYS return array for multiple select)
                                    ->afterStateHydrated(function (Select $component, $state): void {
                                        if (! is_string($state) || trim($state) === '') {
                                            $component->state([]);   // IMPORTANT
                                            return;
                                        }

                                        $normalized = str_replace(',', ';', $state);

                                        $component->state(
                                            array_values(array_filter(array_map('trim', explode(';', $normalized))))
                                        );
                                    })

                                    // ?. UI -> DB string
                                    ->dehydrateStateUsing(function ($state) {
                                        $arr = is_array($state) ? $state : [];

                                        $clean = array_values(array_unique(array_filter(array_map(
                                            fn ($v) => trim((string) $v),
                                            $arr
                                        ))));

                                        return $clean ? implode('; ', $clean) : null;
                                    }),

                                Select::make('materials_and_dimensions')
                                    ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                    ->label('Materials and dimensions')
                                    ->helperText(fn (Get $get, ?Product $record): ?HtmlString => self::invalidDropdownHint(
                                        $get,
                                        $record,
                                        'materials_and_dimensions',
                                        HeaderStore::MATERIALS_AND_DIMENSIONS
                                    ))
                                    ->placeholder('Select option')
                                    ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                        HeaderStore::MATERIALS_AND_DIMENSIONS,
                                        tags: self::filterTags($get)
                                    ))
                                    ->searchable()
                                    ->reactive()
                                    ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                        if (!$record) {
                                            return;
                                        }
                                        $component->state(self::shopifyRowValue($record, HeaderStore::MATERIALS_AND_DIMENSIONS));
                                    }),
                            ])->columnSpanFull(),
                            Grid::make(2)->schema([
                                Select::make('jewelry_material')
                                    ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                    ->label('Jewelry material')
                                    ->helperText(fn (Get $get, ?Product $record): ?HtmlString => self::invalidDropdownHint(
                                        $get,
                                        $record,
                                        'jewelry_material',
                                        HeaderStore::JEWELRY_MATERIAL,
                                        true
                                    ))
                                    ->placeholder('Select option')
                                    ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                        HeaderStore::JEWELRY_MATERIAL,
                                        tags: self::filterTags($get)
                                    ))
                                    ->multiple()
                                    ->searchable()
                                    ->reactive()
                                    ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                        if (!$record) {
                                            return;
                                        }
                                        $raw = self::shopifyRowValue($record, HeaderStore::JEWELRY_MATERIAL);
                                        if (!is_string($raw) || trim($raw) === '') {
                                            $component->state([]);
                                            return;
                                        }

                                        $normalized = str_replace(',', ';', $raw);
                                        $component->state(
                                            array_values(array_filter(array_map('trim', explode(';', $normalized))))
                                        );
                                    })
                                    ->dehydrateStateUsing(function ($state): ?string {
                                        $arr = is_array($state) ? $state : [];
                                        $clean = array_values(array_unique(array_filter(array_map(
                                            fn ($v) => trim((string) $v),
                                            $arr
                                        ))));

                                        return $clean ? implode('; ', $clean) : null;
                                    }),
                                Select::make('jewelry_type')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                    ->label('Jewelry type')
                                    ->placeholder('Select option')
                                    ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                        HeaderStore::JEWELRY_TYPE,
                                        tags: self::filterTags($get)
                                    ))
                                    ->searchable()
                                    ->reactive()
                                    ->createOptionForm([
                                        TextInput::make('value')->required()->maxLength(255),
                                    ])
                                    ->createOptionUsing(function (array $data) {
                                        $value = trim((string) ($data['value'] ?? ''));
                                        if ($value === '') {
                                            return null;
                                        }

                                        DropdownOption::create([
                                            'header' => HeaderStore::JEWELRY_TYPE,
                                            'value' => strtolower($value),
                                            'active' => true,
                                        ]);

                                        return strtolower($value);
                                    })
                                    ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                        if (!$record) {
                                            return;
                                        }
                                        $component->state(self::shopifyRowValue($record, HeaderStore::JEWELRY_TYPE));
                                    }),
                            ])->columnSpanFull(),
                            TextInput::make('seo_title')
                                ->columnSpanFull()
                                ->disabled(fn (?Product $record): bool => Setting::getBool(
                                    'style_profiles.lock_product_seo',
                                    config('style_profiles.lock_product_seo', true)
                                ) && ($record?->styleProfiles()->exists() ?? false))
                                ->helperText(function (?Product $record): ?string {
                                    $locked = Setting::getBool(
                                        'style_profiles.lock_product_seo',
                                        config('style_profiles.lock_product_seo', true)
                                    ) && ($record?->styleProfiles()->exists() ?? false);
                                    return $locked ? 'Edit SEO in Styles when a style is linked.' : null;
                                }),
                            Textarea::make('seo_description')
                                ->columnSpanFull()
                                ->disabled(fn (?Product $record): bool => Setting::getBool(
                                    'style_profiles.lock_product_seo',
                                    config('style_profiles.lock_product_seo', true)
                                ) && ($record?->styleProfiles()->exists() ?? false))
                                ->helperText(function (?Product $record): ?string {
                                    $locked = Setting::getBool(
                                        'style_profiles.lock_product_seo',
                                        config('style_profiles.lock_product_seo', true)
                                    ) && ($record?->styleProfiles()->exists() ?? false);
                                    return $locked ? 'Edit SEO in Styles when a style is linked.' : null;
                                }),
                            Grid::make(4)->schema([
                                Placeholder::make('seo_updated_at_display')
                                    ->label('Last SEO update')
                                    ->content(fn (?Product $record): string => $record?->seo_updated_at?->format('Y-m-d H:i') ?? 'Not tracked yet'),
                                Placeholder::make('seo_updated_by_display')
                                    ->label('SEO updated by')
                                    ->content(fn (?Product $record): string => $record?->seoUpdatedBy?->name ?? 'System / not tracked'),


                                Placeholder::make('latest_approval_at_display')
                                    ->label('Last full approval')
                                    ->content(fn (?Product $record): string => $record?->latestApprovalAt()?->format('Y-m-d H:i:s') ?? 'Not approved yet'),
                                Placeholder::make('latest_partial_approval_at_display')
                                    ->label('Last partial approval')
                                    ->content(fn (?Product $record): string => $record?->latestPartialApprovalAt()?->format('Y-m-d H:i:s') ?? 'No partial approval yet'),

                            ])->columnSpanFull(),

                        ])->columnSpan(2)->columns(2),
                        Section::make()->schema([
                            Select::make('vendor')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Vendor')
                                ->placeholder('Select option')
                                ->options(fn (Get $get): array => self::vendorOptionsForCollection(
                                    $get('collection_filter'),
                                    $get('vendor')
                                ))
                                ->afterStateHydrated(function (Select $component, mixed $state): void {
                                    $display = ElevatedBasicsStackCatalog::displayName(is_string($state) ? $state : null);
                                    if (is_string($display) && $display !== $state) {
                                        $component->state($display);
                                    }
                                })
                                ->searchable()
                                ->preload()
                                ->reactive()
                                ->helperText(fn (Get $get): ?HtmlString => self::vendorSelectionHint(
                                    $get('collection_filter'),
                                    $get('vendor')
                                ))
                                ->rules([
                                    fn (Get $get): \Closure => self::vendorMatchesCollectionRule(
                                        $get('collection_filter')
                                    ),
                                ]),
                            Select::make('collection_filter')
                                ->label('Collection')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->placeholder('Select option')
                                ->options(fn (): array => ElevatedBasicsStackCatalog::collectionSelectOptions(self::collectionOptions()))
                                ->searchable()
                                ->reactive()
                                ->dehydrated(false)
                                ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $component->state(ElevatedBasicsStackCatalog::selectableCollection(
                                        self::collectionFromTags($record->tags)
                                    ));
                                })
                                ->afterStateUpdated(function ($state, callable $set, Get $get): void {
                                    $collectionTags = self::collectionTagsForBundleState(
                                        $state,
                                        filter_var(self::stateFromGet($get, 'is_bundle'), FILTER_VALIDATE_BOOLEAN)
                                    );
                                    if ($collectionTags === []) {
                                        return;
                                    }

                                    $expectedVendor = self::expectedVendorForCollection(
                                        is_string($state) ? $state : null
                                    );
                                    if ($expectedVendor !== null) {
                                        $set('vendor', $expectedVendor);
                                    }

                                    $current = $get('tags');
                                    $normalized = self::normalizeTagList($current);
                                    $collectionPool = self::allCollectionTags();

                                    $kept = array_values(array_filter(
                                        $normalized,
                                        fn (string $tag): bool => !in_array($tag, $collectionPool, true)
                                    ));

                                    $merged = array_values(array_unique(array_merge($kept, $collectionTags)));
                                    if (ElevatedBasicsStackCatalog::isVariant(is_string($state) ? $state : null)) {
                                        $type = ElevatedBasicsStackCatalog::productType($state);
                                        $mapping = CategoryTypeMap::byType($type);
                                        $set('type', $type);
                                        if ($mapping !== null) {
                                            $set('product_category', $mapping['shopify_taxonomy_gid'] ?? $mapping['category']);
                                            $set('google_product_category', $mapping['google_product_category']);
                                        }

                                        $isNewIn = array_intersect($merged, [
                                            'new-in',
                                            ElevatedBasicsStackCatalog::NEW_IN_TAG,
                                            ElevatedBasicsStackCatalog::LEGACY_NEW_IN_TAG,
                                        ]) !== [];
                                        $merged = ElevatedBasicsStackCatalog::finalizeTags($merged, $state, $isNewIn);
                                    }
                                    $set('tags', $merged);
                                }),

                        Select::make('google_shopping_age_group')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                            ->label('Google Shopping / Age Group')
                            ->placeholder('Select option')
                            ->options([
                                'adult' => 'Adult',
                                'teen' => 'Teen',
                                'kids' => 'Kids',
                                'toddler' => 'Toddler',
                                'infant' => 'Infant',
                                'newborn' => 'Newborn',
                            ])
                            ->searchable()
                            ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                if (!$record) {
                                    return;
                                }
                                $raw = trim(self::shopifyRowValue($record, HeaderStore::GOOGLE_SHOPPING_AGE_GROUP));
                                $component->state($raw !== '' ? strtolower($raw) : null);
                            })
                            ->dehydrateStateUsing(function ($state): ?string {
                                $value = is_string($state) ? strtolower(trim($state)) : '';
                                return $value === '' ? null : $value;
                            }),
                        Hidden::make('color_conflict_message')
                            ->dehydrated(false),
                        Hidden::make('color_selection_prev')
                            ->dehydrated(false),
                        Grid::make(2)->schema([
                            Select::make('bracelet_design')
                                ->label('Bracelet design')
                                ->helperText(fn (Get $get, ?Product $record): ?HtmlString => self::invalidDropdownHint(
                                    $get,
                                    $record,
                                    'bracelet_design',
                                    HeaderStore::BRACELET_DESIGN
                                ))
                                ->placeholder('Select option')
                                ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                    HeaderStore::BRACELET_DESIGN,
                                    tags: self::filterTags($get)
                                ))
                                ->searchable()
                                ->reactive()
                                ->createOptionForm(self::controlledDropdownCreateOptionForm(
                                    'bracelet_design',
                                    HeaderStore::BRACELET_DESIGN
                                ))
                                ->createOptionUsing(fn (array $data): ?string => self::createControlledDropdownOption(
                                    $data,
                                    HeaderStore::BRACELET_DESIGN
                                ))
                                ->visible(fn (Get $get): bool => self::showsDesignField($get, HeaderStore::BRACELET_DESIGN))
                                ->columnSpanFull()
                                ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $component->state(self::shopifyRowValue($record, HeaderStore::BRACELET_DESIGN));
                                }),
                            TextInput::make('variant_price')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Variant price')
                                ->numeric()
                                ->inputMode('decimal')
                                ->afterStateHydrated(function (TextInput $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $value = $record->variants()->orderBy('id')->value('price');
                                    if ($value === null || trim((string) $value) === '') {
                                        $value = self::shopifyRowValue($record, HeaderStore::VARIANT_PRICE);
                                    }
                                    $component->state($value);
                                }),
                            TextInput::make('cost_per_item')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Cost per item')
                                ->numeric()
                                ->inputMode('decimal')
                                ->afterStateHydrated(function (TextInput $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $component->state(self::shopifyRowValue($record, 'Cost per item'));
                                }),
                            Select::make('variant_weight_unit')
                                ->label('Variant weight unit')
                                ->placeholder('Select option')
                                ->options([
                                    'g' => 'g',
                                    'kg' => 'kg',
                                    'mg' => 'mg',
                                ])
                                ->default('g')
                                ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $value = $record->variants()->orderBy('id')->value('weight_unit');
                                    $component->state($value ?: 'g');
                                }),
                        ])->columnSpanFull(),
                        Grid::make(1)->schema([
                            Select::make('necklace_design')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Necklace design')
                                ->helperText(fn (Get $get, ?Product $record): ?HtmlString => self::invalidDropdownHint(
                                    $get,
                                    $record,
                                    'necklace_design',
                                    'Necklace design (product.metafields.shopify.necklace-design)'
                                ))
                                ->placeholder('Select option')
                                ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                    'Necklace design (product.metafields.shopify.necklace-design)',
                                    tags: self::filterTags($get)
                                ))
                                ->searchable()
                                ->reactive()
                                ->visible(fn (Get $get): bool => self::showsDesignField($get, HeaderStore::NECKLACE_DESIGN))
                                ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $component->state(self::shopifyRowValue(
                                        $record,
                                        'Necklace design (product.metafields.shopify.necklace-design)'
                                    ));
                                }),
                            Select::make('earring_design')
                                ->label('Earring design')
                                ->helperText(fn (Get $get, ?Product $record): ?HtmlString => self::invalidDropdownHint(
                                    $get,
                                    $record,
                                    'earring_design',
                                    'Earring design (product.metafields.shopify.earring-design)'
                                ))
                                ->placeholder('Select option')
                                ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                    'Earring design (product.metafields.shopify.earring-design)',
                                    tags: self::filterTags($get)
                                ))
                                ->searchable()
                                ->reactive()
                                ->createOptionForm(self::controlledDropdownCreateOptionForm(
                                    'earring_design',
                                    'Earring design (product.metafields.shopify.earring-design)'
                                ))
                                ->createOptionUsing(fn (array $data): ?string => self::createControlledDropdownOption(
                                    $data,
                                    'Earring design (product.metafields.shopify.earring-design)'
                                ))
                                ->visible(fn (Get $get): bool => self::showsDesignField($get, HeaderStore::EARRING_DESIGN))
                                ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $component->state(self::shopifyRowValue(
                                        $record,
                                        'Earring design (product.metafields.shopify.earring-design)'
                                    ));
                                }),
                        ])->columnSpanFull(),
                        Grid::make(2)->schema([
                            Select::make('pattern_category')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Color Style')
                                ->helperText(fn (Get $get, ?Product $record): ?HtmlString => self::invalidDropdownHint(
                                    $get,
                                    $record,
                                    'pattern_category',
                                    HeaderStore::PATTERN_CATEGORY
                                ))
                                ->placeholder('Select option')
                                ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                    'Pattern Category (product.metafields.custom.pattern_category)',
                                    tags: self::filterTags($get)
                                ))
                                ->searchable()
                                ->reactive()
                                ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $component->state(self::shopifyRowValue(
                                        $record,
                                        'Pattern Category (product.metafields.custom.pattern_category)'
                                    ));
                                }),
                            Select::make('product_metals')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Product metals')
                                ->helperText(fn (Get $get, ?Product $record): ?HtmlString => self::invalidDropdownHint(
                                    $get,
                                    $record,
                                    'product_metals',
                                    HeaderStore::PRODUCT_METALS
                                ))
                                ->placeholder('Select option')
                                ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                    'Product Metals (product.metafields.custom.product_metals)',
                                    tags: self::filterTags($get)
                                ))
                                ->searchable()
                                ->reactive()
                                ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $component->state(self::shopifyRowValue(
                                        $record,
                                        'Product Metals (product.metafields.custom.product_metals)'
                                    ));
                                }),
                        ])->columnSpanFull(),
                        Grid::make(2)->schema([
                            Select::make('age_group')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Age group')
                                ->placeholder('Select option')
                                ->options(fn (Get $get): array => self::dropdownOptionsForHeader(
                                    HeaderStore::AGE_GROUP,
                                    tags: self::filterTags($get)
                                ))
                                ->default('universal')
                                ->searchable()
                                ->reactive()
                                ->afterStateHydrated(function (Select $component, ?Product $record): void {
                                    if (!$record) {
                                        return;
                                    }
                                    $component->state(self::shopifyRowValue($record, HeaderStore::AGE_GROUP));
                                }),
                            Select::make('status')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Status')
                                ->placeholder('Select option')
                                ->searchable()
                                ->preload()
                                ->options(fn () => Status::query()
                                    ->orderBy('name')
                                    ->pluck('name', 'name')
                                    ->all()),
                        ])->columnSpanFull(),

                        Grid::make(2)->schema([
                            Toggle::make('published')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                            ->label('Published')
                            ->afterStateHydrated(function (Toggle $component, $state): void {
                                $component->state(filter_var($state, FILTER_VALIDATE_BOOLEAN));
                            })
                            ->dehydrateStateUsing(fn (bool $state): string => $state ? 'true' : 'false'),
                        Toggle::make('seo_deindex')
                                    ->label('Deindex')
                                    ->afterStateHydrated(function (Toggle $component, ?Product $record): void {
                                        if (!$record) {
                                            return;
                                        }
                                        $raw = self::shopifyRowValue($record, HeaderStore::SEO_DEINDEX);
                                        $component->state(filter_var($raw, FILTER_VALIDATE_BOOLEAN));
                                    })
                                    ->dehydrateStateUsing(fn (bool $state): string => $state ? 'true' : 'false')
                        ])->columnSpanFull(),
                        Grid::make(2)->schema([
                            TextInput::make('you_save')
                            ->label('You Save')
                            ->numeric()
                            ->inputMode('decimal')
                            ->helperText('Internal use only.'),
                             Toggle::make('is_bundle')
                                    ->label('Bundle')
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, callable $set, Get $get): void {
                                        $collection = self::stateFromGet($get, 'collection_filter');
                                        $collectionTags = self::collectionTagsForBundleState(
                                            $collection,
                                            filter_var($state, FILTER_VALIDATE_BOOLEAN)
                                        );
                                        if ($collectionTags === []) {
                                            return;
                                        }

                                        $currentTags = self::normalizeTagList(self::stateFromGet($get, 'tags'));
                                        $collectionPool = self::allCollectionTags();
                                        $keptTags = array_values(array_filter(
                                            $currentTags,
                                            fn (string $tag): bool => !in_array($tag, $collectionPool, true)
                                        ));

                                        $set('tags', array_values(array_unique(array_merge($keptTags, $collectionTags))));
                                    })
                                    ->helperText('Internal use only'),
                        ])->columnSpanFull(),

                            RichEditor::make('uvp_short_paragraph')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('UVP Short Paragraph')
                                ->toolbarButtons(self::compactRichTextToolbarButtons())
                                ->columnSpanFull(),
                            TextInput::make('batch')
                                ->disabled(fn (?Product $record): bool => self::isDraftOwnedLocked($record))
                                ->label('Batch')
                                ->datalist(fn () => Product::query()
                                    ->whereNotNull('batch')
                                    ->distinct()
                                    ->orderBy('batch')
                                    ->pluck('batch')
                                    ->all())
                                ->placeholder('import_YYYYMMDDH')
                                ->helperText('Internal use only.'),
                            Placeholder::make('approvals_current')
                                    ->label('Approvals')
                                    ->content(fn (?Product $record): string => $record
                                        ? ($record->approvalsForCurrentVersionCount() . '/2')
                                        : '0/2'),
                        ])->columnSpan(1),

                    ]),
                ]),
                Tabs\Tab::make('Extra Fields')->schema([
                    Section::make('Extra Shopify Fields')
                        ->schema([
                            Repeater::make('extra_shopify_fields')
                                ->label('Fields')
                                ->helperText('Edit these fields from New Products.')
                                ->schema([
                                    TextInput::make('key')
                                        ->label('Field')
                                        ->disabled()
                                        ->dehydrated(),
                                    TextInput::make('value')
                                        ->label('Value')
                                        ->disabled()
                                        ->dehydrated(false),
                                ])
                                ->columns(2)
                                ->grid(2)
                                ->addable(false)
                                ->deletable(false)
                                ->reorderable(false)
                                ->rules(function (Get $get): array {
                                    $key = $get('key');
                                    if (!$key) {
                                        return [];
                                    }
                                    if (!in_array($key, HeaderStore::semicolonSeparatedHeaders(), true)) {
                                        return [];
                                    }
                                    return [
                                        function (string $attribute, $value, $fail) use ($key): void {
                                            if ($value !== null && str_contains((string) $value, ',')) {
                                                $fail("{$key} must use ';' separators (no commas).");
                                            }
                                        },
                                    ];
                                })
                                ->afterStateHydrated(function (Repeater $component, ?Product $record): void {
                                    $component->state(self::extraShopifyFields($record));
                                }),
                        ]),
                ]),
            ]),
            Placeholder::make('product_edit_scroll_hint')
                ->label('')
                ->visible(fn (?Product $record): bool => (bool) $record)
                ->content(new HtmlString(
                    '<div class="flex items-center justify-center gap-4">' .
                    '<div class="text-sm font-medium" style="color:#2563eb;">Scroll up to edit product details.</div>' .
                    '<button type="button" class="fi-btn fi-btn-size-sm rounded-lg px-3 py-2 text-sm font-semibold" style="background-color:#2563eb;color:#ffffff;border:1px solid #2563eb;" onclick="window.scrollTo({ top: 0, behavior: \'smooth\' })">Scroll Up</button>' .
                    '</div>'
                ))
                ->columnSpanFull(),
        ])->columns(1);
    }
    public static function table(Table $table): Table
    {
        return $table->columns([
            ImageColumn::make('thumbnail')
                ->label('')
                ->state(fn (Product $record) => $record->images()->orderBy('position')->value('src'))
                ->square()
                ->size(40)
                ->sortable(query: fn (Builder $query, string $direction): Builder => self::sortProductsByThumbnail($query, $direction))
                ->toggleable(),
            IconColumn::make('duplicate_image_positions')
                ->label('Duplicate Images')
                ->boolean()
                ->state(fn (Product $record): bool => $record->hasDuplicateImagePositions())
                ->trueColor('danger')
                ->falseColor('success')
                ->tooltip(fn (Product $record): string => $record->hasDuplicateImagePositions()
                    ? 'This product has at least two active images sharing the same position.'
                    : 'No duplicate active image positions detected.')
                ->toggleable(),
            IconColumn::make('removed_images_pending_sync')
                ->label('Image Deletions Pending')
                ->boolean()
                ->state(fn (Product $record): bool => $record->allImages()
                    ->where('sync_state', Image::SYNC_STATE_LOCAL_DELETED)
                    ->where('local_dirty', true)
                    ->exists()
                )
                ->trueColor('warning')
                ->falseColor('success')
                ->toggleable(),
            TextColumn::make('engraved_bead_configuration')
                ->label('Engraved beads')
                ->state(fn (Product $record): string => \App\Services\EngravedBeads\EngravedBeadConfiguration::fromProduct($record)->label())
                ->placeholder('-')
                ->badge()
                ->color(fn (Product $record): string => $record->engraved_bead_configuration === 'invalid' ? 'danger' : 'info')
                ->wrap()
                ->toggleable(),
            TextColumn::make('handle')
                ->searchable(query: function (Builder $query, string $search): Builder {
                    return $query->where('handle', 'like', "%{$search}%")
                        ->orWhere('title', 'like', "%{$search}%")
                        ->orWhereHas('variants', fn (Builder $variantQuery) => $variantQuery->where('sku', 'like', "%{$search}%"));
                })
                ->sortable()
                ->toggleable(),
            TextColumn::make('approved_handle')
                ->label('Approved URL')
                ->placeholder('-')
                ->color(fn (Product $record): string => trim((string) ($record->approved_handle ?? '')) !== ''
                    && trim((string) ($record->approved_handle ?? '')) !== trim((string) ($record->handle ?? ''))
                    ? 'warning'
                    : 'gray')
                ->sortable()
                ->toggleable(),
            TextColumn::make('title')->searchable()->sortable()->toggleable(),
            TextColumn::make('image_update_reason')
                ->label('Image update')
                ->visible(fn ($livewire): bool => $livewire instanceof ProductResource\Pages\ListProducts
                    && $livewire->activeTab === 'image_updates')
                ->state(function (Product $record): string {
                    $images = $record->pendingImageUpdates->sortBy('position');
                    $image = $images->first();
                    if (! $image instanceof Image) {
                        return '';
                    }
                    $component = $image->sourceImage?->product;
                    $change = match (true) {
                        $image->shopify_image_sync_error === Image::ORDER_CONFIRMATION_PENDING => 'Shopify order pending',
                        $image->needs_shopify_image_sync || $image->shopify_media_create_uncertain => 'Photo update',
                        default => 'Image or alt-text update',
                    };
                    $reason = $change.' at position '.$image->position;
                    if ($component) {
                        $reason .= ' from '.($component->title ?: $component->handle);
                    }
                    $remaining = $images->count() - 1;

                    return $remaining > 0 ? $reason.' (+'.$remaining.' more)' : $reason;
                })
                ->wrap(),
            TextColumn::make('seo_title')
                ->label('SEO title')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('seo_description')
                ->label('SEO description')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('seo_updated_at')
                ->label('SEO updated')
                ->dateTime('Y-m-d H:i')
                ->sortable()
                ->toggleable(),
            TextColumn::make('styleProfiles.seo_updated_at')
                ->label('SEO draft updated')
                ->state(fn (Product $record): ?string => $record->styleProfiles()
                    ->orderByDesc('seo_updated_at')
                    ->value('seo_updated_at'))
                ->dateTime('Y-m-d H:i')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('seoUpdatedBy.name')
                ->label('SEO by')
                ->placeholder('-')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('color_string')
                ->label('Colors')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('jewelry_material')
                ->label('Jewelry material')
                ->state(fn (Product $record): string => self::shopifyRowValue($record, HeaderStore::JEWELRY_MATERIAL))
                ->sortable(query: fn (Builder $query, string $direction): Builder => self::sortProductsByShopifyPrimaryHeader($query, HeaderStore::JEWELRY_MATERIAL, $direction))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('google_shopping_age_group')
                ->label('Age group')
                ->state(fn (Product $record): string => self::shopifyRowValue($record, HeaderStore::GOOGLE_SHOPPING_AGE_GROUP))
                ->sortable(query: fn (Builder $query, string $direction): Builder => self::sortProductsByShopifyPrimaryHeader($query, HeaderStore::GOOGLE_SHOPPING_AGE_GROUP, $direction))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('cost_per_item')
                ->label('Cost per item')
                ->state(fn (Product $record): string => self::shopifyRowValue($record, HeaderStore::COST_PER_ITEM))
                ->sortable(query: fn (Builder $query, string $direction): Builder => self::sortProductsByShopifyPrimaryHeader($query, HeaderStore::COST_PER_ITEM, $direction))
                ->toggleable(isToggledHiddenByDefault: true),
            IconColumn::make('has_errors')
                ->label('Errors')
                ->icon(fn (bool $state): string => $state ? 'heroicon-o-x-circle' : 'heroicon-o-check-circle')
                ->color(fn (bool $state): string => $state ? 'danger' : 'success')
                ->sortable()
                ->toggleable(),
            TextColumn::make('error_fields')
                ->label('Error fields')
                ->color(fn (Product $record): string => $record->has_errors ? 'danger' : 'gray')
                ->formatStateUsing(function ($state): string {
                    if (is_array($state)) {
                        return empty($state) ? 'All required fields are good.' : implode(', ', $state);
                    }

                    $value = trim((string) $state);
                    return $value === '' ? 'All required fields are good.' : $value;
                })
                ->sortable()
                ->toggleable(),
            TextColumn::make('type')->label('Type')->sortable()->toggleable(),
            TextColumn::make('vendor')->sortable()->toggleable(),
            IconColumn::make('published')
                ->label('Published')
                ->boolean()
                ->state(fn (Product $record): bool => filter_var($record->published, FILTER_VALIDATE_BOOLEAN))
                ->sortable()
                ->toggleable(),
            TextColumn::make('batch')
                ->label('Batch')
                ->sortable()
                ->toggleable(),
            IconColumn::make('is_bundle')
                ->label('Bundle')
                ->boolean()
                ->trueColor('warning')
                ->falseColor('gray')
                ->sortable()
                ->toggleable(),
            TextColumn::make('you_save')
                ->label('You Save')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('approvals_current')
                ->label('Full Approvals')
                ->state(fn (Product $record) => $record->approvalsForCurrentVersionCount())
                ->formatStateUsing(fn (int $state) => "{$state}/2")
                ->description(function (Product $record): ?string {
                    $latestApprovalAt = $record->latestApprovalAt()?->format('Y-m-d H:i:s');
                    $partialStatus = self::partialApprovalStatusLabel($record);

                    if ($partialStatus !== 'None') {
                        return $latestApprovalAt !== null
                            ? "{$partialStatus} | Full: {$latestApprovalAt}"
                            : $partialStatus;
                    }

                    return $latestApprovalAt;
                })
                ->badge()
                ->color(fn (int $state) => $state >= 2 ? 'success' : ($state === 1 ? 'warning' : 'gray'))
                ->sortable(query: fn (Builder $query, string $direction): Builder => self::sortProductsByApprovalCount($query, $direction))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('approval_status')
                ->label('Approval Status')
                ->state(fn (Product $record): string => self::approvalStatusLabel($record))
                ->description(fn (Product $record): ?string => $record->latestApprovalAt()?->format('Y-m-d H:i:s'))
                ->badge()
                ->color(fn (string $state): string => match ($state) {
                    'Approved' => 'success',
                    'Pending 1/2' => 'warning',
                    default => 'gray',
                })
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('delete_request_status')
                ->label('Delete Request')
                ->state(fn (Product $record): string => self::deletionRequestStatusLabel($record))
                ->badge()
                ->color(fn (string $state): string => match ($state) {
                    'Processing' => 'danger',
                    'Pending 1/2', 'Pending 2/2' => 'warning',
                    default => 'gray',
                })
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('partial_approval_status')
                ->label('Partial Approval')
                ->state(fn (Product $record): string => self::partialApprovalStatusLabel($record))
                ->description(fn (Product $record): ?string => self::partialApprovalFieldsPreview($record))
                ->badge()
                ->color(fn (string $state): string => match (true) {
                    str_starts_with($state, 'Pending') => 'warning',
                    str_starts_with($state, 'Approved') => 'success',
                    default => 'gray',
                })
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('partial_approval_fields_preview')
                ->label('Partial Approval Fields')
                ->state(fn (Product $record): string => self::partialApprovalFieldsPreview($record, false) ?? '-')
                ->wrap()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('latest_approval_at')
                ->label('Approval Time')
                ->state(fn (Product $record): ?string => $record->latestApprovalAt()?->format('Y-m-d H:i:s'))
                ->placeholder('-')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('latest_partial_approval_at')
                ->label('Partial Approval Time')
                ->state(fn (Product $record): ?string => $record->latestPartialApprovalAt()?->format('Y-m-d H:i:s'))
                ->placeholder('-')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('complementaryProductsAudit.status')
                ->label('Complementary Audit')
                ->state(fn (Product $record): string => self::productComplementaryAuditStatusLabel($record))
                ->badge()
                ->color(fn (Product $record): string => self::productComplementaryAuditStatusColor($record))
                ->toggleable(),
            TextColumn::make('complementaryProductsAudit.details')
                ->label('Complementary Audit Issues')
                ->state(fn (Product $record): string => self::productComplementaryAuditIssuesSummary($record))
                ->wrap()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('shopify_sync_state')
                ->label('Shopify Sync')
                ->state(fn (Product $record): string => $record->shopifySyncState())
                ->description(fn (Product $record): ?string => self::syncFieldsPreview($record))
                ->badge()
                ->color(fn (string $state): string => match ($state) {
                    'Synced' => 'success',
                    'Updated After Sync' => 'warning',
                    default => 'gray',
                })
                ->toggleable(),
            TextColumn::make('sync_fields_preview')
                ->label('Sync Preview')
                ->state(fn (Product $record): string => self::syncFieldsPreview($record, false) ?? '-')
                ->wrap()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('sync_batch_id')
                ->label('Sync Batch')
                ->state(fn (Product $record): string => self::syncBatchLabel($record->sync_batch_id))
                ->placeholder('-')
                ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('sync_batch_id', $direction))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('image_import_batch_id')
                ->label('Image Import')
                ->state(fn (Product $record): string => self::imageImportBatchLabel($record->image_import_batch_id))
                ->placeholder('-')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('image_import_status')
                ->label('Image Import Status')
                ->badge()
                ->formatStateUsing(fn (?string $state): string => str_replace('_', ' ', (string) $state))
                ->color(fn (?string $state): string => match ($state) {
                    'updated' => 'success',
                    'failed',
                    'stack_rebuild_failed' => 'danger',
                    default => 'gray',
                })
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('image_rebuild_status')
                ->label('Stack Rebuild')
                ->badge()
                ->placeholder('-')
                ->formatStateUsing(fn (?string $state): string => match ($state) {
                    'completed' => 'Completed',
                    'incomplete' => 'Incomplete',
                    'failed' => 'Failed',
                    'pending' => 'Pending',
                    default => str_replace('_', ' ', (string) $state),
                })
                ->color(fn (?string $state): string => match ($state) {
                    'completed' => 'success',
                    'incomplete' => 'warning',
                    'failed' => 'danger',
                    'pending' => 'gray',
                    default => 'gray',
                })
                ->tooltip(fn (Product $record): ?string => $record->image_rebuild_message)
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('image_imported_at')
                ->label('Image Imported')
                ->dateTime()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('last_synced_at')
                ->label('Last Synced')
                ->dateTime()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            IconColumn::make('approved')
                ->label('Approved')
                ->state(fn (Product $record) => $record->isApprovedByTwo())
                ->boolean()
                ->trueColor('success')
                ->falseColor('gray')
                ->sortable(query: fn (Builder $query, string $direction): Builder => self::sortProductsByApprovalCount($query, $direction))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            Filter::make('sku_list')
                ->label('SKUs')
                ->form([
                    Textarea::make('skus')
                        ->label('SKUs')
                        ->rows(4)
                        ->placeholder("LAP001\nLAP002\nLAP003")
                        ->helperText('Paste one or more SKUs separated by spaces, commas, semicolons, or new lines.'),
                ])
                ->indicateUsing(function (array $data): array {
                    $count = count(app(SkuListFilterService::class)->parse($data['skus'] ?? null));

                    return $count > 0 ? ["SKUs: {$count} selected"] : [];
                })
                ->query(fn (Builder $query, array $data): Builder => app(SkuListFilterService::class)
                    ->applyToProducts($query, $data['skus'] ?? null)),
            TernaryFilter::make('pending_api_lifestyle_update')
                ->label('API Update')
                ->placeholder('All products')
                ->trueLabel('Pending API update')
                ->falseLabel('No pending API update')
                ->queries(
                    true: fn (Builder $query): Builder => $query->whereHas(
                        'lifestyleSubmissions',
                        fn (Builder $submissions): Builder => $submissions->where(
                            'status',
                            ExternalAgentLifestyleSubmission::STATUS_PENDING,
                        ),
                    ),
                    false: fn (Builder $query): Builder => $query->whereDoesntHave(
                        'lifestyleSubmissions',
                        fn (Builder $submissions): Builder => $submissions->where(
                            'status',
                            ExternalAgentLifestyleSubmission::STATUS_PENDING,
                        ),
                    ),
                ),
             Filter::make('recently_edited_today')
                ->label('Recently Edited Today')
                ->indicator('Recently Edited Today')
                ->query(fn (Builder $query): Builder => $query->where(function (Builder $sub): void {
                    $sub->whereDate('updated_at', today())
                        ->orWhereDate('seo_updated_at', today())
                        ->orWhereHas('styleProfiles', function (Builder $styleQuery): void {
                            $styleQuery->whereDate('seo_updated_at', today());
                        });
                })),
            Filter::make('edited_last_7_days')
                ->label('Edited in Last 7 Days')
                ->indicator('Edited in Last 7 Days')
                ->query(fn (Builder $query): Builder => $query->where(function (Builder $sub): void {
                    $sub->where('updated_at', '>=', now()->subDays(7))
                        ->orWhere('seo_updated_at', '>=', now()->subDays(7))
                        ->orWhereHas('styleProfiles', function (Builder $styleQuery): void {
                            $styleQuery->where('seo_updated_at', '>=', now()->subDays(7));
                        });
                })),
            SelectFilter::make('local_complementary_status')
                ->label('Local Complementary')
                ->options([
                    'good' => 'Good Local (4+ saved)',
                    'bad' => 'Bad Local (below 4)',
                ])
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators(
                    $data,
                    'Local Complementary',
                    [
                        'good' => 'Good Local (4+ saved)',
                        'bad' => 'Bad Local (below 4)',
                    ]
                ))
                ->query(function (Builder $query, array $data): Builder {
                    $value = trim((string) ($data['value'] ?? ''));
                    if ($value === '') {
                        return $query;
                    }

                    $ids = app(ComplementaryProductAuditService::class)->productIdsMatchingLocalStatus($value);

                    return $ids === [] ? $query->whereRaw('1 = 0') : $query->whereKey($ids);
                }),
            SelectFilter::make('shopify_complementary_status')
                ->label('Shopify Complementary')
                ->options([
                    'healthy' => 'Healthy on Shopify (valid refs already in local list)',
                    'flagged' => 'Flagged on Shopify (invalid or missing from local list)',
                ])
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators(
                    $data,
                    'Shopify Complementary',
                    [
                        'healthy' => 'Healthy on Shopify (valid refs already in local list)',
                        'flagged' => 'Flagged on Shopify (invalid or missing from local list)',
                    ]
                ))
                ->query(function (Builder $query, array $data): Builder {
                    $value = trim((string) ($data['value'] ?? ''));
                    if ($value === '') {
                        return $query;
                    }

                    $ids = app(ComplementaryProductAuditService::class)->productIdsMatchingShopifyStatus($value);

                    return $ids === [] ? $query->whereRaw('1 = 0') : $query->whereKey($ids);
                }),
            SelectFilter::make('complementary_audit_status')
                ->label('Complementary Audit')
                ->options([
                    'flagged' => 'Needs Audit',
                    'healthy' => 'Healthy',
                    'missing' => 'Not Checked',
                ])
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators(
                    $data,
                    'Complementary Audit',
                    [
                        'flagged' => 'Needs Audit',
                        'healthy' => 'Healthy',
                        'missing' => 'Not Checked',
                    ]
                ))
                ->query(function (Builder $query, array $data): Builder {
                    $value = trim((string) ($data['value'] ?? ''));

                    return match ($value) {
                        'flagged' => $query->whereHas('shopifyAudits', fn (Builder $sub): Builder => $sub
                            ->where('audit_type', ShopifyAudit::TYPE_COMPLEMENTARY_PRODUCTS)
                            ->where('status', ShopifyAudit::STATUS_FLAGGED)),
                        'healthy' => $query->whereHas('shopifyAudits', fn (Builder $sub): Builder => $sub
                            ->where('audit_type', ShopifyAudit::TYPE_COMPLEMENTARY_PRODUCTS)
                            ->where('status', ShopifyAudit::STATUS_HEALTHY)),
                        'missing' => $query->whereDoesntHave('shopifyAudits', fn (Builder $sub): Builder => $sub
                            ->where('audit_type', ShopifyAudit::TYPE_COMPLEMENTARY_PRODUCTS)),
                        default => $query,
                    };
                }),
            Filter::make('pending_changes')
                ->label('Pending Changes')
                ->indicator('Pending Changes')
                ->query(fn (Builder $query): Builder => $query->whereRaw(
                    '(select count(distinct user_id) from approvals where approvals.product_id = products.id and approvals.approval_version = products.approval_version) < 2'
                )),
            Filter::make('awaiting_approval')
                ->label('Awaiting Approval')
                ->indicator('Awaiting Approval')
                ->query(fn (Builder $query): Builder => $query->whereRaw(
                    '(select count(distinct user_id) from approvals where approvals.product_id = products.id and approvals.approval_version = products.approval_version) < 2'
                )),
            Filter::make('awaiting_delete_approval')
                ->label('Awaiting Delete Approval')
                ->indicator('Awaiting Delete Approval')
                ->query(fn (Builder $query): Builder => $query->whereHas('deletionRequests', function (Builder $deletionQuery): void {
                    $deletionQuery->whereIn('status', ['pending', 'processing']);
                })),
            SelectFilter::make('batch')
                ->label('Batch')
                ->options(fn () => Product::query()
                    ->whereNotNull('batch')
                    ->where('batch', '!=', '')
                    ->distinct()
                    ->orderByDesc('batch')
                    ->pluck('batch', 'batch')
                    ->all())
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators($data, 'Batch'))
                ->searchable()
                ->preload(),
            Filter::make('updated_at')
                ->form([
                    DateTimePicker::make('updated_from'),
                    DateTimePicker::make('updated_until'),
                ])
                ->indicateUsing(fn (array $data): array => self::dateTimeRangeIndicators(
                    $data,
                    'updated_from',
                    'updated_until',
                    'Updated From',
                    'Updated Until'
                ))
                ->query(function (Builder $query, array $data): Builder {
                    return $query
                        ->when(
                            $data['updated_from'] ?? null,
                            fn (Builder $query, $date): Builder => $query->where('updated_at', '>=', $date),
                        )
                        ->when(
                            $data['updated_until'] ?? null,
                            fn (Builder $query, $date): Builder => $query->where('updated_at', '<=', $date),
                        );
                }),
            SelectFilter::make('shopify_sync_state')
                ->label('Shopify Sync')
                ->options([
                    'synced' => 'Synced',
                    'updated_after_sync' => 'Updated After Sync',
                    'no_sync' => 'No Sync',
                ])
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators(
                    $data,
                    'Shopify Sync',
                    [
                        'synced' => 'Synced',
                        'updated_after_sync' => 'Updated After Sync',
                        'no_sync' => 'No Sync',
                    ]
                ))
                ->query(function (Builder $query, array $data): Builder {
                    $value = trim((string) ($data['value'] ?? ''));

                    return match ($value) {
                        'synced' => $query->whereNotNull('last_synced_at')
                            ->whereColumn('updated_at', '<=', 'last_synced_at'),
                        'updated_after_sync' => $query->whereNotNull('last_synced_at')
                            ->whereColumn('updated_at', '>', 'last_synced_at'),
                        'no_sync' => $query->whereNull('last_synced_at'),
                        default => $query,
                    };
                }),
            SelectFilter::make('sync_batch_id')
                ->label('Sync Batch')
                ->options(fn () => Product::query()
                    ->whereNotNull('sync_batch_id')
                    ->where('sync_batch_id', '!=', '')
                    ->get(['sync_batch_id', 'last_synced_at'])
                    ->sortByDesc('last_synced_at')
                    ->unique('sync_batch_id')
                    ->mapWithKeys(fn (Product $product): array => [
                        (string) $product->sync_batch_id => self::syncBatchLabel($product->sync_batch_id),
                    ])
                    ->all())
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators($data, 'Sync Batch'))
                ->searchable()
                ->preload(),
            Filter::make('images_updated_latest_import')
                ->label('Images updated in latest import')
                ->indicator('Images updated in latest import')
                ->query(fn (Builder $query): Builder => self::applyLatestImageImportFilter($query)),
            SelectFilter::make('image_import_batch_id')
                ->label('Image Import Batch')
                ->options(fn () => ShopifyImageImportBatch::query()
                    ->latest('completed_at')
                    ->latest('id')
                    ->limit(50)
                    ->get(['id', 's3_prefix', 'completed_at', 'created_at'])
                    ->mapWithKeys(fn (ShopifyImageImportBatch $batch): array => [
                        (string) $batch->id => self::imageImportBatchLabel($batch->id, $batch),
                    ])
                    ->all())
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators($data, 'Image Import Batch'))
                ->searchable()
                ->preload(),
            SelectFilter::make('image_import_status')
                ->label('Image Import Status')
                ->options([
                    'updated' => 'Updated',
                    'failed' => 'Failed',
                    'stack_rebuild_failed' => 'Stack Rebuild Failed',
                ])
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators(
                    $data,
                    'Image Import Status',
                    [
                        'updated' => 'Updated',
                        'failed' => 'Failed',
                        'stack_rebuild_failed' => 'Stack Rebuild Failed',
                    ]
                )),
            SelectFilter::make('image_rebuild_status')
                ->label('Stack Rebuild')
                ->options([
                    'completed' => 'Completed',
                    'incomplete' => 'Incomplete',
                    'failed' => 'Failed',
                    'pending' => 'Pending',
                ])
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators(
                    $data,
                    'Stack Rebuild',
                    [
                        'completed' => 'Completed',
                        'incomplete' => 'Incomplete',
                        'failed' => 'Failed',
                        'pending' => 'Pending',
                    ]
                )),
            Filter::make('image_imported_at')
                ->form([
                    DateTimePicker::make('imported_from'),
                    DateTimePicker::make('imported_until'),
                ])
                ->indicateUsing(fn (array $data): array => self::dateTimeRangeIndicators(
                    $data,
                    'imported_from',
                    'imported_until',
                    'Image Imported From',
                    'Image Imported Until'
                ))
                ->query(function (Builder $query, array $data): Builder {
                    return $query
                        ->when(
                            $data['imported_from'] ?? null,
                            fn (Builder $query, $date): Builder => $query->where('image_imported_at', '>=', $date),
                        )
                        ->when(
                            $data['imported_until'] ?? null,
                            fn (Builder $query, $date): Builder => $query->where('image_imported_at', '<=', $date),
                        );
                }),
            Filter::make('last_synced_at')
                ->form([
                    DateTimePicker::make('synced_from'),
                    DateTimePicker::make('synced_until'),
                ])
                ->indicateUsing(fn (array $data): array => self::dateTimeRangeIndicators(
                    $data,
                    'synced_from',
                    'synced_until',
                    'Synced From',
                    'Synced Until'
                ))
                ->query(function (Builder $query, array $data): Builder {
                    return $query
                        ->when(
                            $data['synced_from'] ?? null,
                            fn (Builder $query, $date): Builder => $query->where('last_synced_at', '>=', $date),
                        )
                        ->when(
                            $data['synced_until'] ?? null,
                            fn (Builder $query, $date): Builder => $query->where('last_synced_at', '<=', $date),
                        );
                }),
            SelectFilter::make('type')
                ->label('Type')
                ->multiple()
                ->options(fn () => ['__none__' => 'No type'] + Product::query()
                    ->whereNotNull('type')
                    ->where('type', '!=', '')
                    ->distinct()
                    ->orderBy('type')
                    ->pluck('type', 'type')
                    ->all())
                ->indicateUsing(fn (array $data): array => self::multiValueIndicators($data, 'Type'))
                ->searchable()
                ->preload()
                ->query(function (Builder $query, array $data): Builder {
                    $values = $data['values'] ?? [];
                    if (!is_array($values) || empty($values)) {
                        return $query;
                    }

                    $values = array_values(array_filter(array_map(
                        fn ($value): string => trim((string) $value),
                        $values
                    )));

                    if ($values === []) {
                        return $query;
                    }

                    $includeNone = in_array('__none__', $values, true);
                    $types = array_values(array_filter(
                        $values,
                        fn (string $value): bool => $value !== '__none__'
                    ));

                    return $query->where(function (Builder $sub) use ($includeNone, $types): void {
                        if ($types !== []) {
                            $sub->orWhereIn('type', $types);
                        }

                        if ($includeNone) {
                            $sub->orWhereNull('type')
                                ->orWhereRaw("TRIM(COALESCE(type, '')) = ''");
                        }
                    });
                }),
            SelectFilter::make('vendor')
                ->label('Vendor')
                ->options(fn () => Product::query()
                    ->whereNotNull('vendor')
                    ->where('vendor', '!=', '')
                    ->distinct()
                    ->orderBy('vendor')
                    ->pluck('vendor', 'vendor')
                    ->all())
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators($data, 'Vendor'))
                ->searchable()
                ->preload(),
            SelectFilter::make('tags')
                ->label('Tags')
                ->multiple()
                ->searchable()
                ->preload()
                ->options(fn () => Tag::query()
                    ->orderBy('name')
                    ->pluck('name', 'name')
                    ->all())
                ->indicateUsing(fn (array $data): array => self::multiValueIndicators($data, 'Tags'))
                ->query(function (Builder $query, array $data): Builder {
                    $values = $data['values'] ?? [];
                    if (!is_array($values) || empty($values)) {
                        return $query;
                    }

                    return $query->where(function (Builder $sub) use ($values): void {
                        foreach ($values as $tag) {
                            $sub->orWhereRaw(
                                "FIND_IN_SET(?, REPLACE(tags, ', ', ','))",
                                [$tag]
                            );
                        }
                    });
                }),
            SelectFilter::make('collection')
                ->label('Collection')
                ->multiple()
                ->searchable()
                ->preload()
                ->options(fn () => ['__none__' => 'No collection'] + DropdownOption::query()
                    ->whereNotNull('collection_style')
                    ->where('collection_style', '!=', '')
                    ->distinct()
                    ->orderBy('collection_style')
                    ->pluck('collection_style', 'collection_style')
                    ->all())
                ->indicateUsing(fn (array $data): array => self::multiValueIndicators($data, 'Collection'))
                ->query(function (Builder $query, array $data): Builder {
                    $collections = $data['values'] ?? [];
                    if (!is_array($collections) || empty($collections)) {
                        return $query;
                    }

                    $collections = array_values(array_filter(array_map(
                        fn ($value): string => trim((string) $value),
                        $collections
                    )));

                    if ($collections === []) {
                        return $query;
                    }

                    $includeNone = in_array('__none__', $collections, true);
                    $collections = array_values(array_filter(
                        $collections,
                        fn (string $value): bool => $value !== '__none__'
                    ));

                    $collectionTags = DropdownOption::query()
                        ->whereIn('collection_style', $collections)
                        ->whereNotNull('collection_tag_primary')
                        ->get(['collection_style', 'collection_tag_primary', 'collection_tag_secondary'])
                        ->reduce(function (array $carry, DropdownOption $option): array {
                            $style = trim((string) $option->collection_style);
                            if ($style === '') {
                                return $carry;
                            }

                            $tags = array_values(array_filter([
                                $option->collection_tag_primary,
                                $option->collection_tag_secondary,
                            ], fn (?string $tag): bool => $tag !== null && trim($tag) !== ''));

                            $carry[$style] = array_values(array_unique(array_merge($carry[$style] ?? [], $tags)));

                            return $carry;
                        }, []);

                    if ($collectionTags === [] && !$includeNone) {
                        return $query;
                    }

                    $allCollectionTags = self::allCollectionTags();

                    return $query->where(function (Builder $sub) use ($collections, $collectionTags, $includeNone, $allCollectionTags): void {
                        foreach ($collections as $collection) {
                            $tags = $collectionTags[$collection] ?? [];
                            if ($tags === []) {
                                continue;
                            }

                            $sub->orWhere(function (Builder $tagQuery) use ($tags): void {
                                foreach ($tags as $tag) {
                                    $tagQuery->whereRaw(
                                        "FIND_IN_SET(?, REPLACE(tags, ', ', ','))",
                                        [$tag]
                                    );
                                }
                            });
                        }

                        if ($includeNone) {
                            $sub->orWhere(function (Builder $noCollectionQuery) use ($allCollectionTags): void {
                                $noCollectionQuery->whereNull('tags')
                                    ->orWhereRaw("TRIM(COALESCE(tags, '')) = ''");

                                if ($allCollectionTags !== []) {
                                    $noCollectionQuery->orWhere(function (Builder $tagFreeQuery) use ($allCollectionTags): void {
                                        foreach ($allCollectionTags as $tag) {
                                            $tagFreeQuery->whereRaw(
                                                "NOT FIND_IN_SET(?, REPLACE(COALESCE(tags, ''), ', ', ','))",
                                                [$tag]
                                            );
                                        }
                                    });
                                }
                            });
                        }
                    });

                }),
            SelectFilter::make('color_string')
                ->label('Colors')
                ->multiple()
                ->searchable()
                ->preload()
                ->options(fn () => Color::query()
                    ->orderBy('name')
                    ->pluck('name', 'name')
                    ->all())
                ->indicateUsing(fn (array $data): array => self::multiValueIndicators($data, 'Colors'))
                ->query(function (Builder $query, array $data): Builder {
                    $values = $data['values'] ?? [];
                    if (!is_array($values) || empty($values)) {
                        return $query;
                    }

                    return $query->where(function (Builder $sub) use ($values): void {
                        foreach ($values as $color) {
                            $sub->orWhereRaw(
                                "FIND_IN_SET(?, REPLACE(REPLACE(color_string, '; ', ','), ';', ','))",
                                [$color]
                            );
                        }
                    });
                }),
            Filter::make('missing_image_alt_text')
                ->label('Missing Image Alt Text')
                ->indicator('Missing Image Alt Text')
                ->query(fn (Builder $query): Builder => $query->missingImageAltText()),
            TernaryFilter::make('variant_clash')
                ->label('Variant Clash')
                ->placeholder('All')
                ->trueLabel('Has Clash')
                ->falseLabel('No Clash')
                ->indicateUsing(fn (array $data): array => self::ternaryValueIndicators(
                    $data,
                    'Variant Clash',
                    'No Variant Clash'
                ))
                ->queries(
                    true: fn (Builder $query): Builder => $query->whereHas('variants', fn (Builder $variantQuery) => $variantQuery
                        ->where('sync_state', Variant::SYNC_STATE_CONFLICT)
                    ),
                    false: fn (Builder $query): Builder => $query->whereDoesntHave('variants', fn (Builder $variantQuery) => $variantQuery
                        ->where('sync_state', Variant::SYNC_STATE_CONFLICT)
                    ),
                ),
            TernaryFilter::make('has_removed_images_pending_shopify_sync')
            ->label('Removed Images Pending Shopify Sync')
            ->queries(
                true: fn (Builder $query): Builder => $query->whereHas('allImages', fn (Builder $imageQuery) => $imageQuery
                    ->where('sync_state', Image::SYNC_STATE_LOCAL_DELETED)
                    ->where('local_dirty', true)
                ),
                false: fn (Builder $query): Builder => $query->whereDoesntHave('allImages', fn (Builder $imageQuery) => $imageQuery
                    ->where('sync_state', Image::SYNC_STATE_LOCAL_DELETED)
                    ->where('local_dirty', true)
                )),
            TernaryFilter::make('duplicate_image_positions')
                ->label('Duplicate Image Positions')
                ->indicateUsing(fn (array $data): array => self::ternaryValueIndicators(
                    $data,
                    'Duplicate Image Positions',
                    'No Duplicate Image Positions'
                ))
                ->queries(
                    true: fn (Builder $query): Builder => self::applyDuplicateImagePositionsFilter($query),
                    false: fn (Builder $query): Builder => self::applyNoDuplicateImagePositionsFilter($query),
                ),
            TernaryFilter::make('approved')
                ->label('Approved')
                ->indicateUsing(fn (array $data): array => self::ternaryValueIndicators(
                    $data,
                    'Approved',
                    'Not Approved'
                ))
                ->queries(
                    true: fn ($query) => $query->whereRaw(
                        '(select count(distinct user_id) from approvals where approvals.product_id = products.id and approvals.approval_version = products.approval_version) >= 2'
                    ),
                    false: fn ($query) => $query->whereRaw(
                        '(select count(distinct user_id) from approvals where approvals.product_id = products.id and approvals.approval_version = products.approval_version) < 2'
                    )
                ),
            SelectFilter::make('status')
                ->label('Status')
                ->options(function (): array {
                    $configured = Status::query()
                        ->whereNotNull('name')
                        ->where('name', '!=', '')
                        ->orderBy('name')
                        ->pluck('name', 'name')
                        ->all();

                    $present = Product::query()
                        ->whereNotNull('status')
                        ->where('status', '!=', '')
                        ->orderBy('status')
                        ->pluck('status', 'status')
                        ->all();

                    return $configured + $present;
                })
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators($data, 'Status'))
                ->searchable()
                ->preload()
                ->query(function (Builder $query, array $data): Builder {
                    $value = trim((string) ($data['value'] ?? ''));

                    if ($value === '') {
                        return $query;
                    }

                    return $query->whereRaw('LOWER(status) = ?', [strtolower($value)]);
                }),
            TernaryFilter::make('url_update_pending')
                ->label('URL Update Pending')
                ->indicateUsing(fn (array $data): array => self::ternaryValueIndicators(
                    $data,
                    'URL Update Pending',
                    'No URL Update Pending'
                ))
                ->queries(
                    true: fn (Builder $query): Builder => $query
                        ->whereNotNull('approved_handle')
                        ->where('approved_handle', '!=', '')
                        ->whereColumn('approved_handle', '!=', 'handle'),
                    false: fn (Builder $query): Builder => $query->where(function (Builder $sub): void {
                        $sub->whereNull('approved_handle')
                            ->orWhere('approved_handle', '')
                            ->orWhereColumn('approved_handle', 'handle');
                    })
                ),
            TernaryFilter::make('is_bundle')
                ->label('Bundles')
                ->indicateUsing(fn (array $data): array => self::ternaryValueIndicators(
                    $data,
                    'Bundles Only',
                    'Exclude Bundles'
                )),
            TernaryFilter::make('in_new_products')
                ->label('In New Products')
                ->indicateUsing(fn (array $data): array => self::ternaryValueIndicators(
                    $data,
                    'In New Products',
                    'Not In New Products'
                ))
                ->queries(
                    true: fn (Builder $query): Builder => $query->whereExists(function ($sub): void {
                        $sub->selectRaw('1')
                            ->from('new_product_drafts')
                            ->whereColumn('new_product_drafts.handle', 'products.handle');
                    }),
                    false: fn (Builder $query): Builder => $query->whereNotExists(function ($sub): void {
                        $sub->selectRaw('1')
                            ->from('new_product_drafts')
                            ->whereColumn('new_product_drafts.handle', 'products.handle');
                    })
                ),
            TernaryFilter::make('title_type_status')
                ->label('Title Type')
                ->placeholder('All')
                ->trueLabel('Needs Update')
                ->falseLabel('Good Title')
                ->indicateUsing(fn (array $data): array => self::ternaryValueIndicators(
                    $data,
                    'Needs Title Update',
                    'Good Title'
                ))
                ->queries(
                    true: fn (Builder $query): Builder => self::applyNeedsTitleUpdateFilter($query),
                    false: fn (Builder $query): Builder => self::applyGoodTitleFilter($query),
                    blank: fn (Builder $query): Builder => $query,
                ),
            Filter::make('missing_seo_information')
                ->label('Missing SEO Info')
                ->indicator('Missing SEO Info')
                ->query(fn (Builder $query): Builder => self::applyMissingSeoInformationFilter($query)),
            Filter::make('seo_push_unconfirmed')
                ->label('SEO draft not confirmed in Shopify')
                ->indicator('SEO draft not confirmed in Shopify')
                ->query(fn (Builder $query): Builder => self::applyUnconfirmedSeoPushFilter($query)),
            Filter::make('seo_updated_at')
                ->label('SEO Updated Date')
                ->form([
                    DateTimePicker::make('from')->label('From'),
                    DateTimePicker::make('to')->label('To'),
                ])
                ->indicateUsing(fn (array $data): array => self::dateTimeRangeIndicators(
                    $data,
                    'from',
                    'to',
                    'SEO Updated From',
                    'SEO Updated To'
                ))
                ->query(function (Builder $query, array $data): Builder {
                    return $query
                        ->when($data['from'] ?? null, fn (Builder $sub, $from): Builder => $sub->where('seo_updated_at', '>=', $from))
                        ->when($data['to'] ?? null, fn (Builder $sub, $to): Builder => $sub->where('seo_updated_at', '<=', $to));
                }),
            Filter::make('seo_draft_updated_at')
                ->label('SEO Draft Updated Date')
                ->form([
                    DateTimePicker::make('from')->label('From'),
                    DateTimePicker::make('to')->label('To'),
                ])
                ->indicateUsing(fn (array $data): array => self::dateTimeRangeIndicators(
                    $data,
                    'from',
                    'to',
                    'SEO Draft Updated From',
                    'SEO Draft Updated To'
                ))
                ->query(function (Builder $query, array $data): Builder {
                    if (($data['from'] ?? null) === null && ($data['to'] ?? null) === null) {
                        return $query;
                    }

                    return $query->whereHas('styleProfiles', function (Builder $sub) use ($data): void {
                        $sub
                            ->when($data['from'] ?? null, fn (Builder $styleQuery, $from): Builder => $styleQuery->where('seo_updated_at', '>=', $from))
                            ->when($data['to'] ?? null, fn (Builder $styleQuery, $to): Builder => $styleQuery->where('seo_updated_at', '<=', $to));
                    });
                }),
            SelectFilter::make('seo_updated_by')
                ->label('SEO Updated By')
                ->relationship('seoUpdatedBy', 'name')
                ->indicateUsing(fn (array $data): array => self::singleValueIndicators($data, 'SEO Updated By', User::query()->pluck('name', 'id')->all()))
                ->searchable()
                ->preload(),
            TernaryFilter::make('has_errors')
                ->label('Errors')
                ->indicateUsing(fn (array $data): array => self::ternaryValueIndicators(
                    $data,
                    'Has Errors',
                    'No Errors'
                )),
            Filter::make('awaiting_partial_approval')
                ->label('Awaiting Partial Approval')
                ->indicator('Awaiting Partial Approval')
                ->query(fn (Builder $query): Builder => $query->whereHas('partialApprovalRequests', function (Builder $sub): void {
                    $sub->whereColumn('approval_version', 'products.approval_version')
                        ->where('status', ProductPartialApprovalRequest::STATUS_PENDING);
                })),
        ])->actions([
            Action::make('approve')
                ->label('Approve')
                ->icon('heroicon-o-check-badge')
                ->iconButton()
                ->color('success')
                ->tooltip('Approve')
                ->requiresConfirmation()
                ->disabled(fn (Product $record): bool => $record->has_errors || $record->isApprovedByTwo())
                ->action(function (Product $record): void {
                    self::approveRecord($record);
                }),
            Action::make('editDraft')
                ->label('Edit Draft')
                ->icon('heroicon-o-pencil-square')
                ->iconButton()
                ->color('gray')
                ->tooltip('Edit Draft')
                ->action(function (Product $record) {
                    $draft = app(NewProductDraftSeeder::class)->openForProduct($record, Auth::id());

                    return redirect(NewProductDraftResource::getUrl('edit', ['record' => $draft]));
                })
                ->visible(fn (Product $record): bool => static::canEdit($record)),
            Action::make('requestDelete')
                ->label('Request Delete')
                ->iconButton()
                ->color('danger')
                ->icon('heroicon-o-trash')
                ->tooltip('Request Delete')
                ->visible(fn (Product $record): bool => static::canDelete($record))
                ->disabled(fn (Product $record): bool => self::currentDeletionRequest($record) !== null)
                ->form([
                    Textarea::make('reason')
                        ->label('Reason')
                        ->rows(3)
                        ->maxLength(1000),
                ])
                ->action(function (Product $record, array $data): void {
                    self::requestDeletion($record, $data['reason'] ?? null);
                }),
            Action::make('approveDelete')
                ->label('Approve Delete')
                ->iconButton()
                ->color('warning')
                ->icon('heroicon-o-check-circle')
                ->tooltip('Approve Delete')
                ->visible(fn (Product $record): bool => static::canDelete($record))
                ->disabled(fn (Product $record): bool => !self::canApproveDeletion($record))
                ->action(function (Product $record): void {
                    self::approveDeletion($record);
                }),
        ])->bulkActions([
            BulkActionGroup::make([
                BulkAction::make('requestDeleteArchivedDuplicates')
                    ->label('Request Delete Archived Duplicates')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (): bool => static::canDeleteAny())
                    ->requiresConfirmation()
                    ->modalHeading('Request deletion for archived duplicate-SKU products?')
                    ->modalDescription('Only selected archived products that currently share a SKU with another product will be submitted. This creates approval requests; it does not delete anything immediately.')
                    ->form([
                        Select::make('target_approver_id')
                            ->label('Send approval request to')
                            ->options(fn (): array => app(DeletionRequestWorkflowService::class)
                                ->eligibleApproversQuery(new Product(), (int) Auth::id())
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->preload()
                            ->required()
                            ->helperText('This person will be mentioned in Slack and will see the requests in their Assigned to me queue.'),
                        Textarea::make('reason')
                            ->label('Reason')
                            ->default('Archived product shares a SKU with another product.')
                            ->rows(3)
                            ->maxLength(1000),
                    ])
                    ->action(function (Collection $records, array $data): void {
                        $summary = app(DuplicateSkuDeletionRequestService::class)
                            ->requestArchivedDuplicates(
                                $records,
                                (int) Auth::id(),
                                (int) $data['target_approver_id'],
                                $data['reason'] ?? null,
                            );

                        $body = "Requested: {$summary['requested']}. "
                            . "Skipped not archived/duplicate: {$summary['skipped_ineligible']}. "
                            . "Skipped with open request: {$summary['skipped_existing']}. "
                            . "Failed: {$summary['failed']}. "
                            . 'Slack: ' . ($summary['slack_sent'] ? 'sent.' : 'not sent.');

                        self::sendNotification(
                            Notification::make()
                                ->title('Archived duplicate deletion requests processed')
                                ->body($body)
                                ->status($summary['requested'] > 0 ? 'warning' : 'info')
                        );
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('bulkApprove')
                    ->label('Bulk Approve')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->extraAttributes(['class' => 'product-bulk-action product-bulk-action--approve'])
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $errorCount = $records->filter(fn (Product $record) => $record->has_errors)->count();
                        $complementaryProducts = app(ComplementaryProductAuditService::class);
                        $complementaryCount = 0;
                        $approvedCount = 0;
                        $skippedCount = 0;

                        foreach ($records as $record) {
                            if (!$complementaryProducts->hasRequiredMinimumForProduct($record)) {
                                $complementaryCount++;
                                continue;
                            }

                            if ($record->has_errors) {
                                continue;
                            }

                            if ($record->isApprovedByTwo()) {
                                $skippedCount++;
                                continue;
                            }

                            $exists = Approval::where('product_id', $record->id)
                                ->where('user_id', Auth::id())
                                ->where('approval_version', $record->approval_version)
                                ->exists();

                            if ($exists) {
                                $skippedCount++;
                                continue;
                            }

                            Approval::create([
                                'product_id' => $record->id,
                                'user_id' => Auth::id(),
                                'approval_version' => $record->approval_version,
                            ]);

                            $record->refresh();
                            if ($record->isApprovedByTwo()) {
                                app(ProductPartialApprovalService::class)->clearRequestsForCurrentVersion($record);
                                self::notifyFullApprovalGranted($record);
                            }
                            $approvedCount++;
                        }

                        $parts = [];
                        if ($approvedCount > 0) {
                            $parts[] = "Approved {$approvedCount}.";
                        }
                        if ($skippedCount > 0) {
                            $parts[] = "Skipped {$skippedCount} already approved by you.";
                        }
                        if ($errorCount > 0) {
                            $parts[] = "Errors on {$errorCount}; fix before approval.";
                        }
                        if ($complementaryCount > 0) {
                            $minimum = ComplementaryProductAuditService::SHOPIFY_TARGET_COUNT;
                            $parts[] = "Missing at least {$minimum} complementary products on {$complementaryCount}.";
                        }

                        self::sendNotification(Notification::make()
                            ->title('Bulk approval complete')
                            ->body($parts ? implode(' ', $parts) : 'No products were approved.')
                            ->success()
                        );
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('bulkSyncShopify')
                    ->label('Sync Approved to Shopify')
                    ->icon('heroicon-o-cloud-arrow-up')
                    ->color('info')
                    ->extraAttributes(['class' => 'product-bulk-action product-bulk-action--sync'])
                    ->requiresConfirmation()
                    ->modalWidth('4xl')
                    ->form([
                        Select::make('sync_scope')
                            ->label('Fields to sync')
                            ->options([
                                'automatic' => 'All approved fields',
                                ProductShopifyUpdater::SYNC_SCOPE_SEO => 'SEO title and description only',
                            ])
                            ->default('automatic')
                            ->required()
                            ->live(),
                        Placeholder::make('sync_preview')
                            ->label('Sync preview')
                            ->content(fn (Get $get): string | HtmlString => $get('sync_scope') === ProductShopifyUpdater::SYNC_SCOPE_SEO
                                ? 'Only the approved SEO title and description will be sent.'
                                : new HtmlString(self::bulkSyncPreviewHtml())),
                    ])
                    ->action(function (Collection $records, array $data): void {
                        $ids = $records->pluck('id')->all();
                        $selectedCount = count($ids);
                        $seoOnly = $data['sync_scope'] === ProductShopifyUpdater::SYNC_SCOPE_SEO;
                        \App\Jobs\ProductShopifyUpdateJob::dispatch(
                            $ids, Auth::id(), $seoOnly ? [ProductShopifyUpdater::SYNC_SCOPE_SEO] : null,
                        );

                        $preview = $seoOnly ? 'Scope is SEO title and description only.' : self::selectedSyncPreviewSummary($records);
                        self::sendNotification(Notification::make()
                            ->title('Shopify sync queued')
                            ->body(trim("Queued {$selectedCount} selected product(s). {$preview}"))
                            ->success()
                        );
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('launchOnShopify')
                    ->label('Launch Products on Shopify')
                    ->icon('heroicon-o-rocket-launch')
                    ->color('success')
                    ->visible(fn (): bool => (bool) config('product_launch.enabled', true)
                        && (Auth::user()?->can(\App\Enums\PermissionEnum::ShopifyPushProducts->value) ?? false))
                    ->modalHeading('Launch products on Shopify')
                    ->modalDescription('Approval does not publish a product. Launch sets ACTIVE status and the sales channels you select. For products that are not launched yet, launch sends received stock to Shopify through procurement, then publishes. It does not use the draft quantity.')
                    ->modalWidth('6xl')
                    ->modalSubmitAction(fn () => self::launchPublicationOptions() === [] ? false : null)
                    ->form(function ($livewire): array {
                        $records = $livewire->getSelectedTableRecords();
                        $publications = self::launchPublicationOptions();

                        return [
                            Placeholder::make('launch_review')
                                ->label('Review')
                                ->content(new HtmlString(self::launchPreviewHtml($records))),
                            $publications === []
                                ? Placeholder::make('launch_channels_unavailable')
                                    ->label('Sales channels unavailable')
                                    ->content('Configure PRODUCT_LAUNCH_PUBLICATIONS with Shopify publication IDs before launching products.')
                                : CheckboxList::make('publication_ids')
                                    ->label('Sales channels')
                                    ->options($publications)
                                    ->default(array_keys($publications))
                                    ->required()
                                    ->columns(1)
                                    ->helperText('All sales channels are selected. One launch publishes every selected product to each channel. ACTIVE status and publication are confirmed separately.'),
                        ];
                    })
                    ->action(function (Collection $records, array $data) {
                        $run = app(\App\Services\Shopify\ProductLaunchService::class)->queue(
                            $records,
                            (array) ($data['publication_ids'] ?? []),
                            Auth::id() ? (int) Auth::id() : null,
                        );

                        self::sendNotification(Notification::make()
                            ->title('Launch queued')
                            ->body('Shopify has not confirmed the launch yet. Open the launch result to watch each product finish or fail.')
                            ->info());

                        return redirect(\App\Filament\Pages\ProductLaunchResult::getUrl().'?run='.$run->id);
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('bulkApplyApprovedHandles')
                    ->label('Apply Approved URLs')
                    ->icon('heroicon-o-link')
                    ->color('primary')
                    ->extraAttributes(['class' => 'product-bulk-action product-bulk-action--url-sync'])
                    ->visible(fn (): bool => Auth::user()?->hasRole(RolesEnum::SuperAdmin->value) ?? false)
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $partialApprovalService = app(ProductPartialApprovalService::class);
                        $handleService = app(\App\Services\ProductHandleService::class);
                        $eligibleIds = [];
                        $skippedNotApproved = 0;
                        $skippedNoChange = 0;

                        foreach ($records as $record) {
                            $isFullyApproved = $record->isApprovedByTwo();
                            $hasApprovedTitlePartial = !$isFullyApproved
                                && $partialApprovalService->hasApprovedTitleForCurrentVersion($record);

                            if ($hasApprovedTitlePartial) {
                                $handleService->syncApprovedHandleToCurrentTitle($record);
                            }

                            $approvedHandle = trim((string) ($record->approved_handle ?? ''));
                            $currentHandle = trim((string) ($record->handle ?? ''));

                            if (!$isFullyApproved && !$hasApprovedTitlePartial) {
                                $skippedNotApproved++;
                                continue;
                            }

                            if ($approvedHandle === '' || $approvedHandle === $currentHandle) {
                                $skippedNoChange++;
                                continue;
                            }

                            $eligibleIds[] = (int) $record->id;
                        }

                        if (empty($eligibleIds)) {
                            $parts = [];
                            if ($skippedNotApproved > 0) {
                                $parts[] = "Skipped {$skippedNotApproved} not approved.";
                            }
                            if ($skippedNoChange > 0) {
                                $parts[] = "Skipped {$skippedNoChange} with no approved URL change.";
                            }

                            self::sendNotification(Notification::make()
                                ->title('No URL updates queued')
                                ->body($parts ? implode(' ', $parts) : 'None of the selected products need a URL update.')
                                ->warning()
                            );
                            return;
                        }

                        \App\Jobs\ProductShopifyUpdateJob::dispatch(
                            $eligibleIds,
                            Auth::id(),
                            [ProductShopifyUpdater::SYNC_SCOPE_PRODUCT],
                            [ProductShopifyUpdater::CORE_FIELD_HANDLE]
                        );

                        $parts = ["Will update " . count($eligibleIds) . " product(s) with approved URLs."];
                        $parts[] = 'Pending redirects will be created only for products whose live handle changes.';
                        if ($skippedNotApproved > 0) {
                            $parts[] = "Skipped {$skippedNotApproved} not approved.";
                        }
                        if ($skippedNoChange > 0) {
                            $parts[] = "Skipped {$skippedNoChange} with no approved URL change.";
                        }

                        self::sendNotification(Notification::make()
                            ->title('Approved URL sync queued')
                            ->body(implode(' ', $parts))
                            ->success()
                        );
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('requestPartialApproval')
                    ->label('Request Partial Approval')
                    ->icon('heroicon-o-check-circle')
                    ->color('warning')
                    ->form(function ($livewire): array {
                        $count = $livewire->getSelectedTableRecords()->count();

                        return [
                            Placeholder::make('partial_approval_selection_count')
                                ->label('Products in this request')
                                ->content($count === 1
                                    ? '1 selected product will be included.'
                                    : "{$count} selected products will be included."),
                            ...self::partialApprovalFormSchema(),
                        ];
                    })
                    ->requiresConfirmation()
                    ->modalWidth('7xl')
                    ->modalFooterActionsAlignment(\Filament\Support\Enums\Alignment::Start)
                    ->modalSubmitAction(fn (\Filament\Actions\StaticAction $action) => $action->size(\Filament\Support\Enums\ActionSize::Medium))
                    ->modalCancelAction(fn (\Filament\Actions\StaticAction $action) => $action->size(\Filament\Support\Enums\ActionSize::Medium))
                    ->action(function (Collection $records, array $data): void {
                        $normalized = app(ProductPartialApprovalService::class)->normalizeSelections(
                            $data['scopes'] ?? [],
                            $data['core_fields'] ?? [],
                            $data['metafield_fields'] ?? [],
                            $data['variant_fields'] ?? [],
                        );

                        if ($normalized['scopes'] === []) {
                            self::sendNotification(Notification::make()
                                ->title('No fields selected')
                                ->body('Choose at least one field group for partial approval.')
                                ->warning()
                            );
                            return;
                        }

                        if (in_array(ProductShopifyUpdater::SYNC_SCOPE_PRODUCT, $normalized['scopes'], true) && $normalized['core_fields'] === []) {
                            self::sendNotification(Notification::make()
                                ->title('No core fields selected')
                                ->body('Choose at least one product core field or deselect Product core fields.')
                                ->warning()
                            );
                            return;
                        }

                        if (
                            in_array(ProductShopifyUpdater::SYNC_SCOPE_METAFIELDS, $normalized['scopes'], true)
                            && empty(array_intersect($normalized['core_fields'], ProductShopifyUpdater::availableMetafieldFields()))
                        ) {
                            self::sendNotification(Notification::make()
                                ->title('No metafields selected')
                                ->body('Choose at least one metafield or deselect Metafields.')
                                ->warning()
                            );
                            return;
                        }

                        if (
                            in_array(ProductShopifyUpdater::SYNC_SCOPE_VARIANTS, $normalized['scopes'], true)
                            && empty(array_intersect($normalized['core_fields'], ProductShopifyUpdater::availableVariantFields()))
                        ) {
                            self::sendNotification(Notification::make()
                                ->title('No variant fields selected')
                                ->body('Choose SKU, barcode, options, weight, or cost on its own, or deselect Variants.')
                                ->warning()
                            );
                            return;
                        }

                        $service = app(ProductPartialApprovalService::class);
                        $targetApproverId = ($data['approval_target'] ?? 'any') === 'specific'
                            ? (int) ($data['target_approver_id'] ?? 0)
                            : null;

                        $summary = $service->request(
                            $records,
                            (int) Auth::id(),
                            $normalized['scopes'],
                            $normalized['core_fields'],
                            $targetApproverId,
                            $data['request_note'] ?? null,
                        );

                        if (($summary['skipped_invalid'] ?? 0) > 0 && !($data['continue_on_invalid'] ?? false)) {
                            $sample = collect($summary['invalid_products'])
                                ->take(5)
                                ->map(fn (array $item): string => "{$item['title']} (" . implode(', ', $item['errors']) . ")")
                                ->implode(' | ');

                            self::sendNotification(Notification::make()
                                ->title('Some selected products failed partial validation')
                                ->body("{$summary['skipped_invalid']} product(s) have errors in the selected fields. Enable 'Continue and skip invalid products' to continue. {$sample}")
                                ->warning()
                            );
                            return;
                        }

                        $parts = [];
                        if ($summary['requested'] > 0) {
                            $parts[] = "Requested {$summary['requested']}.";
                            if (!empty($summary['request_batch_id'])) {
                                $parts[] = 'Batch ' . app(ProductPartialApprovalService::class)->batchLabel($summary['request_batch_id']) . '.';
                            }
                            if ($targetApproverId) {
                                $approverName = self::partialApprovalApproverOptions()[$targetApproverId] ?? 'selected reviewer';
                                $parts[] = "Assigned to {$approverName} only.";
                            } else {
                                $parts[] = 'Available to any eligible reviewer.';
                            }
                            $parts[] = 'Slack reminder will be sent in about 30 minutes if the request is still pending.';
                        }
                        if ($summary['skipped_ineligible'] > 0) {
                            $sample = collect($summary['ineligible_products'] ?? [])
                                ->take(5)
                                ->map(fn (array $item): string => "{$item['title']} [status: {$item['status']}]")
                                ->implode(' | ');
                            $parts[] = "Skipped {$summary['skipped_ineligible']} because partial approval requests only work for active and draft products.";
                            if ($sample !== '') {
                                $parts[] = "Ineligible examples: {$sample}";
                            }
                        }
                        if ($summary['skipped_existing'] > 0) {
                            $sample = collect($summary['existing_products'] ?? [])
                                ->take(5)
                                ->map(fn (array $item): string => $item['title'])
                                ->implode(' | ');
                            $parts[] = "Skipped {$summary['skipped_existing']} because they already have a pending partial approval request.";
                            if ($sample !== '') {
                                $parts[] = "Existing request examples: {$sample}";
                            }
                        }
                        if ($summary['skipped_invalid'] > 0) {
                            $sample = collect($summary['invalid_products'])
                                ->take(5)
                                ->map(fn (array $item): string => "{$item['title']} (" . implode(', ', $item['errors']) . ")")
                                ->implode(' | ');
                            $parts[] = "Skipped {$summary['skipped_invalid']} with selected-field errors.";
                            if ($sample !== '') {
                                $parts[] = "Examples: {$sample}";
                            }
                        }

                        self::sendNotification(Notification::make()
                            ->title('Partial approval request complete')
                            ->body($parts ? implode(' ', $parts) : 'No partial approvals were requested.')
                            ->status($summary['requested'] > 0 ? 'success' : 'warning')
                        );
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('approvePartialRequests')
                    ->label('Approve Partial Requests')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $summary = app(ProductPartialApprovalService::class)->approve($records, (int) Auth::id());

                        $parts = [];
                        if ($summary['approved'] > 0) {
                            $parts[] = "Approved {$summary['approved']} partial request(s).";
                        }
                        if (($summary['skipped_no_pending'] ?? 0) > 0) {
                            $parts[] = "Skipped {$summary['skipped_no_pending']} with no pending partial request.";
                        }
                        if (($summary['skipped_own_request'] ?? 0) > 0) {
                            $parts[] = "Skipped {$summary['skipped_own_request']} because you cannot approve your own request.";
                        }
                        if (($summary['skipped_targeted'] ?? 0) > 0) {
                            $parts[] = "Skipped {$summary['skipped_targeted']} because they were assigned to a different reviewer.";
                        }

                        self::sendNotification(Notification::make()
                            ->title('Partial approval complete')
                            ->body($parts ? implode(' ', $parts) : 'No partial approvals were recorded.')
                            ->status($summary['approved'] > 0 ? 'success' : 'warning')
                        );
                    })
                    ->deselectRecordsAfterCompletion(),
                 BulkAction::make('bulkRemoveDuplicateImages')
                    ->label('Hide Duplicate Images')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Remove duplicate images')
                    ->visible(fn (): bool => Auth::user()?->hasAnyRole([RolesEnum::SuperAdmin->value, RolesEnum::Admin->value]) ?? false)
                    ->modalDescription('Hide local copies that match the position, managed photograph and alt text of an image that will stay in the gallery.')
                    ->action(function (Collection $records): void {
                        $productsProcessed = 0;
                        $imagesRemoved = 0;

                        foreach ($records as $product) {
                            $removedForProduct = self::removeDuplicateImagesForProduct($product);

                            if ($removedForProduct > 0) {
                                $productsProcessed++;
                                $imagesRemoved += $removedForProduct;
                            }
                        }

                        self::sendNotification(Notification::make()
                            ->title('Duplicate image cleanup complete')
                            ->body($imagesRemoved > 0
                                ? "Processed {$productsProcessed} product(s). Hid {$imagesRemoved} duplicate image(s)."
                                : 'No eligible local duplicate images were found.')
                            ->status($imagesRemoved > 0 ? 'success' : 'warning')
                        );
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('bulkDeleteDuplicateImagesForever')
                    ->label('Delete Duplicate Images Forever')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Permanently delete duplicate images?')
                    ->modalDescription('Permanently remove eligible local duplicate rows. Managed files and archived image revisions are retained.')
                    ->visible(fn (): bool => Auth::user()?->hasRole(RolesEnum::SuperAdmin->value) ?? false)
                    ->action(function (Collection $records): void {
                        $productsProcessed = 0;
                        $imagesDeleted = 0;

                        foreach ($records as $product) {
                            if (!$product instanceof Product) {
                                continue;
                            }

                            $deletedForProduct = self::deleteDuplicateImagesForProductForever($product);

                            if ($deletedForProduct > 0) {
                                $productsProcessed++;
                                $imagesDeleted += $deletedForProduct;
                            }
                        }

                        self::sendNotification(Notification::make()
                            ->title('Duplicate images permanently deleted')
                            ->body($imagesDeleted > 0
                                ? "Processed {$productsProcessed} product(s). Deleted {$imagesDeleted} duplicate image row(s)."
                                : 'No eligible local duplicate images were found.')
                            ->status($imagesDeleted > 0 ? 'success' : 'warning')
                        );
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('bulkBackupImages')
                    ->label('Queue Image Backup')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->extraAttributes(['class' => 'product-bulk-action product-bulk-action--backup'])
                    ->requiresConfirmation()
                    ->action(function (Collection $records): void {
                        $ids = $records->pluck('id')->map(fn ($id): int => (int) $id)->all();
                        $selectedCount = count($ids);

                        \App\Jobs\ProductImageBackupJob::dispatch(
                            $ids,
                            Auth::id(),
                            'Manual product image backup'
                        );

                        self::sendNotification(Notification::make()
                            ->title('Image backup queued')
                            ->body("Queued image backup for {$selectedCount} selected product(s). Existing backups will be reused.")
                            ->success()
                        );
                    })
                    ->deselectRecordsAfterCompletion(),
                ExportBulkAction::make()
                    ->color('danger')
                    ->extraAttributes(['class' => 'product-bulk-action product-bulk-action--export'])
                    ->exporter(ProductExporter::class)
                    ->visible(fn (): bool => Auth::user()?->hasAnyRole([RolesEnum::SuperAdmin->value, RolesEnum::Admin->value]) ?? false),

            ]),
        ]);
    }

    private static function removeDuplicateImagesForProduct(Product $product): int
    {
        return self::cleanUpLocalDuplicateImages($product, permanentlyDelete: false);
    }

    private static function deleteDuplicateImagesForProductForever(Product $product): int
    {
        return self::cleanUpLocalDuplicateImages($product, permanentlyDelete: true);
    }

    private static function cleanUpLocalDuplicateImages(Product $product, bool $permanentlyDelete): int
    {
        $boundary = app(\App\Services\StackSynchronizationBoundary::class)->prepareGalleryWrite((int) $product->id);
        try {
            return DB::transaction(function () use ($product, $permanentlyDelete): int {
                $product = Product::query()->lockForUpdate()->findOrFail($product->id);
                $groups = $product->allImages()->where('position', '>', 0)
                    ->whereNotNull('image_asset_id')->whereNull('ownership')->whereNull('source_image_id')
                    ->orderBy('id')->lockForUpdate()->get()
                    ->groupBy(fn (Image $image): string => json_encode([
                        (int) $image->position, (int) $image->image_asset_id, trim((string) $image->alt_text),
                    ], JSON_THROW_ON_ERROR));

                $changed = 0;
                foreach ($groups as $copies) {
                    $keeper = $copies->filter(fn (Image $image): bool => self::isActiveVisibleImage($image))
                        ->sortBy(fn (Image $image): array => [blank($image->shopify_id), (int) $image->id])->first();
                    if (! $keeper instanceof Image) {
                        continue;
                    }

                    foreach ($copies as $copy) {
                        if ($copy->is($keeper) || ! self::canCleanUpLocalDuplicate($copy, $permanentlyDelete)) {
                            continue;
                        }

                        if ($permanentlyDelete) {
                            app(\App\Services\ImagePhotographEvidence::class)->archive($copy, 'Bulk deletion of local duplicate');
                            // The surviving image still uses the managed file.
                            $copy->deleteQuietly();
                        } else {
                            $copy->hideAsDuplicate($keeper, Auth::id(), 'Bulk cleanup of matching local photograph');
                        }
                        $changed++;
                    }
                }

                if ($permanentlyDelete && $changed > 0) {
                    Product::withoutEvents(fn () => $product->forceFill([
                        'approval_version' => ((int) ($product->approval_version ?? 1)) + 1,
                    ])->save());
                    app(Normalizer::class)->recalculateErrorsForProduct($product);
                }

                return $changed;
            });
        } finally {
            $boundary?->release();
        }
    }

    private static function canCleanUpLocalDuplicate(Image $image, bool $permanentlyDelete): bool
    {
        $isNew = $image->sync_state === Image::SYNC_STATE_LOCAL_NEW && ! $image->is_duplicate_hidden;
        $wasHidden = $permanentlyDelete && $image->sync_state === Image::SYNC_STATE_LOCAL_DELETED && $image->is_duplicate_hidden;
        if ((! $isNew && ! $wasHidden) || filled($image->shopify_id) || filled($image->src)
            || filled($image->shopify_cdn_url) || (int) $image->last_shopify_synced_image_asset_id > 0
            || $image->shopify_media_create_uncertain
            || in_array($image->alt_text_status, [Image::ALT_APPROVED, Image::ALT_PUBLISHED, Image::ALT_AWAITING_CONFIRMATION], true)) {
            return false;
        }

        $imageId = (int) $image->id;

        return ! Variant::query()->where('image_id', $imageId)->exists()
            && ! Image::query()->where('source_image_id', $imageId)->orWhere('duplicate_of_image_id', $imageId)->exists()
            && ! ExternalAgentLifestyleSubmission::query()->where('image_id', $imageId)->orWhere('target_image_id', $imageId)->exists()
            && ! DB::table('image_generation_designations')->where('image_id', $imageId)->exists()
            && ! DB::table('component_image_authorizations')->where('image_id', $imageId)->exists()
            && ! DB::table('image_upload_operations')->where('image_id', $imageId)->exists();
    }

    private static function isActiveVisibleImage(Image $image): bool
    {
        return !in_array($image->sync_state, [
            Image::SYNC_STATE_LOCAL_DELETED,
            Image::SYNC_STATE_REMOTE_DELETED,
        ], true)
            && !(bool) ($image->is_duplicate_hidden ?? false);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\StyleProfileRelationManager::class,
            RelationManagers\ImagesRelationManager::class,
            RelationManagers\VariantsRelationManager::class,
            RelationManagers\ChangeLogsRelationManager::class,
        ];
    }

    public static function approveRecord(Product $record): void
    {
        $complementaryProducts = app(ComplementaryProductAuditService::class);
        if (!$complementaryProducts->hasRequiredMinimumForProduct($record)) {
            self::sendNotification(Notification::make()
                ->title('Approval blocked')
                ->body('Select at least ' . ComplementaryProductAuditService::SHOPIFY_TARGET_COUNT . ' complementary products before approval.')
                ->warning()
            );
            return;
        }

        if ($record->has_errors) {
            self::sendNotification(Notification::make()
                ->title('Approval blocked')
                ->body('Fix product errors before approval.')
                ->warning()
            );
            return;
        }

        if ($record->isApprovedByTwo()) {
            self::sendNotification(Notification::make()
                ->title('Already fully approved')
                ->body('This version already has 2 approvals.')
                ->warning()
            );
            return;
        }

        $exists = Approval::where('product_id', $record->id)
            ->where('user_id', Auth::id())
            ->where('approval_version', $record->approval_version)
            ->exists();

        if ($exists) {
            self::sendNotification(Notification::make()
                ->title('Already approved')
                ->body('You have already approved this version.')
                ->warning()
            );
            return;
        }

        Approval::create([
            'product_id' => $record->id,
            'user_id' => Auth::id(),
            'approval_version' => $record->approval_version,
        ]);

        $record->refresh();

        if ($record->isApprovedByTwo()) {
            app(ProductPartialApprovalService::class)->clearRequestsForCurrentVersion($record);
            self::notifyFullApprovalGranted($record);
        }

        self::sendNotification(Notification::make()
            ->title('Product approved')
            ->body("Approvals: {$record->approvalsForCurrentVersionCount()}/2.")
            ->success()
        );
    }

    /**
     * @param array<int, int> $imageIds
     */
    public static function queueSelectedImageSync(Product $record, array $imageIds): void
    {
        $imageIds = array_values(array_unique(array_map('intval', $imageIds)));

        if (empty($imageIds)) {
            self::sendNotification(Notification::make()
                ->title('No images selected')
                ->body('Select at least one image to sync.')
                ->warning()
            );
            return;
        }

        $remoteDeletedIds = $record->allImages()
            ->whereIn('id', $imageIds)
            ->where('sync_state', Image::SYNC_STATE_REMOTE_DELETED)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if (!empty($remoteDeletedIds)) {
            self::sendNotification(Notification::make()
                ->title('Remote-deleted images require restore')
                ->body('Use the restore action for images that were removed from Shopify and need to be republished explicitly.')
                ->warning()
            );
            return;
        }

        if (!$record->isApprovedByTwo()) {
            self::sendNotification(Notification::make()
                ->title('Approval required')
                ->body('This product needs 2 approvals before image sync.')
                ->warning()
            );
            return;
        }

        if (!$record->handle) {
            self::sendNotification(Notification::make()
                ->title('Missing handle')
                ->body('This product must have a handle before image sync.')
                ->warning()
            );
            return;
        }

        \App\Jobs\SelectedProductImageShopifySyncJob::dispatch(
            $record->id,
            $imageIds,
            Auth::id(),
            'Manual selected image sync'
        );

        self::sendNotification(Notification::make()
            ->title('Selected image sync queued')
            ->body('Shopify image sync has been queued for the selected images.')
            ->success()
        );
    }

    /**
     * @param array<int, int> $imageIds
     */
    public static function queueRemoteDeletedImageRestore(Product $record, array $imageIds): void
    {
        $imageIds = array_values(array_unique(array_map('intval', $imageIds)));

        if (empty($imageIds)) {
            self::sendNotification(Notification::make()
                ->title('No images selected')
                ->body('Select at least one remote-deleted image to restore.')
                ->warning()
            );
            return;
        }

        if (!(Auth::user()?->hasRole(RolesEnum::SuperAdmin->value) ?? false)) {
            self::sendNotification(Notification::make()
                ->title('Super admin required')
                ->body('Only super admins can restore remote-deleted Shopify images.')
                ->warning()
            );
            return;
        }

        if (!$record->handle) {
            self::sendNotification(Notification::make()
                ->title('Missing handle')
                ->body('This product must have a handle before image restore.')
                ->warning()
            );
            return;
        }

        $restorableIds = $record->allImages()
            ->whereIn('id', $imageIds)
            ->where('sync_state', Image::SYNC_STATE_REMOTE_DELETED)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if (empty($restorableIds)) {
            self::sendNotification(Notification::make()
                ->title('No remote-deleted images selected')
                ->body('Select images marked as remote deleted to restore them to Shopify.')
                ->warning()
            );
            return;
        }

        \App\Jobs\SelectedProductImageShopifySyncJob::dispatch(
            $record->id,
            $restorableIds,
            Auth::id(),
            'Manual remote-deleted image restore',
            true,
        );

        self::sendNotification(Notification::make()
            ->title('Remote-deleted image restore queued')
            ->body('The selected remote-deleted images will be backed up if needed and then restored to Shopify.')
            ->success()
        );
    }

    public static function queueProductImageBackup(Product $record): void
    {
        \App\Jobs\ProductImageBackupJob::dispatch(
            [$record->id],
            Auth::id(),
            'Manual product image backup'
        );

        self::sendNotification(Notification::make()
            ->title('Image backup queued')
            ->body('Image backup has been queued for this product. Existing backups will be reused.')
            ->success()
        );
    }

    private static function sendNotification(Notification $notification): void
    {
        AdminNotification::send($notification);
    }

    private static function partialApprovalFormSchema(): array
    {
        $defaultCoreFields = array_values(array_intersect(
            ProductShopifyUpdater::defaultCoreFields(),
            ProductShopifyUpdater::availableProductCoreFields()
        ));

        return [
            CheckboxList::make('scopes')
                ->label('Fields to request approval for')
                ->options(array_intersect_key(ProductShopifyUpdater::syncScopeLabels(), array_flip(ProductShopifyUpdater::availableSyncScopes())))
                ->default([ProductShopifyUpdater::SYNC_SCOPE_SEO])
                ->required()
                ->live()
                ->columns(2)
                ->helperText('Select only the fields to approve. Photographs and their alt text are reviewed together. Approval saves the selection for a later Shopify push.'),
            CheckboxList::make('core_fields')
                ->label('Product core fields')
                ->options(ProductShopifyUpdater::productCoreFieldLabels())
                ->default($defaultCoreFields)
                ->columns(5)
                ->visible(fn (Get $get): bool => in_array(
                    ProductShopifyUpdater::SYNC_SCOPE_PRODUCT,
                    array_values(array_filter($get('scopes') ?? [], 'is_string')),
                    true
                )),
            CheckboxList::make('metafield_fields')
                ->label('Metafields')
                ->options(ProductShopifyUpdater::metafieldFieldLabels())
                ->columns(5)
                ->visible(fn (Get $get): bool => in_array(
                    ProductShopifyUpdater::SYNC_SCOPE_METAFIELDS,
                    array_values(array_filter($get('scopes') ?? [], 'is_string')),
                    true
                )),
            CheckboxList::make('variant_fields')
                ->label('Variant fields')
                ->options(ProductShopifyUpdater::variantFieldLabels())
                ->columns(5)
                ->helperText('Each box is a separate Shopify update. Inventory quantity, tracking, and policy are not available here.')
                ->visible(fn (Get $get): bool => in_array(
                    ProductShopifyUpdater::SYNC_SCOPE_VARIANTS,
                    array_values(array_filter($get('scopes') ?? [], 'is_string')),
                    true
                )),
            Placeholder::make('partial_approval_preview')
                ->label('Preview')
                ->content(fn (Get $get): string => self::partialApprovalSelectionPreview($get))
                ->live(),
            Checkbox::make('continue_on_invalid')
                ->label('Continue and skip invalid products')
                ->helperText('If some selected products have errors in the selected fields, they will be skipped instead of blocking the request.'),
            Select::make('approval_target')
                ->label('Approver routing')
                ->options([
                    'any' => 'Any eligible reviewer',
                    'specific' => 'Specific reviewer only',
                ])
                ->default('any')
                ->native(false)
                ->live()
                ->helperText('Choose whether any eligible reviewer can approve this request, or assign it to one specific reviewer.'),
            Select::make('target_approver_id')
                ->label('Specific reviewer')
                ->options(fn (): array => self::partialApprovalApproverOptions())
                ->searchable()
                ->preload()
                ->visible(fn (Get $get): bool => $get('approval_target') === 'specific')
                ->required(fn (Get $get): bool => $get('approval_target') === 'specific'),
            Textarea::make('request_note')
                ->label('Review note')
                ->rows(3)
                ->maxLength(1000)
                ->helperText('Optional context for the reviewer. This stays recorded with the request.'),
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function partialApprovalApproverOptions(): array
    {
        return app(ProductPartialApprovalService::class)
            ->eligibleApproversQuery((int) Auth::id())
            ->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int|string $id): array => [(int) $id => $name])
            ->all();
    }

    private static function currentDeletionRequest(Product $record): ?DeletionRequest
    {
        return app(DeletionRequestWorkflowService::class)->openRequestFor($record);
    }

    private static function canApproveDeletion(Product $record): bool
    {
        $request = self::currentDeletionRequest($record);

        return $request !== null
            && $request->status === DeletionRequest::STATUS_PENDING
            && !$request->userHasApproved(Auth::id());
    }

    private static function deletionRequestStatusLabel(Product $record): string
    {
        $request = self::currentDeletionRequest($record);
        if (!$request) {
            return 'None';
        }

        if ($request->status === DeletionRequest::STATUS_PROCESSING) {
            return 'Processing';
        }

        return 'Pending ' . $request->approvalCount() . '/2';
    }

    private static function partialApprovalStatusLabel(Product $record): string
    {
        $pending = $record->partialApprovalRequests()
            ->where('approval_version', $record->approval_version)
            ->where('status', ProductPartialApprovalRequest::STATUS_PENDING)
            ->count();

        if ($pending > 0) {
            return "Partial Pending {$pending}";
        }

        $approved = $record->partialApprovalRequests()
            ->where('approval_version', $record->approval_version)
            ->where('status', ProductPartialApprovalRequest::STATUS_APPROVED)
            ->count();

        if ($approved > 0) {
            return "Partially Approved {$approved}";
        }

        return 'None';
    }

    private static function partialApprovalFieldsPreview(Product $record, bool $limit = true): ?string
    {
        $pendingLabels = self::partialApprovalFieldLabelsByStatus($record, ProductPartialApprovalRequest::STATUS_PENDING);
        if ($pendingLabels !== []) {
            return self::previewLabelList('Pending', $pendingLabels, $limit);
        }

        $approvedLabels = self::partialApprovalFieldLabelsByStatus($record, ProductPartialApprovalRequest::STATUS_APPROVED);
        if ($approvedLabels !== []) {
            return self::previewLabelList('Approved', $approvedLabels, $limit);
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private static function partialApprovalFieldLabelsByStatus(Product $record, string $status): array
    {
        $requests = $record->partialApprovalRequests()
            ->where('approval_version', $record->approval_version)
            ->where('status', $status)
            ->get(['scopes', 'core_fields']);

        $labels = [];
        $service = app(ProductPartialApprovalService::class);

        foreach ($requests as $request) {
            $labels = array_merge($labels, $service->requestFieldLabels(
                is_array($request->scopes) ? $request->scopes : [],
                is_array($request->core_fields) ? $request->core_fields : [],
            ));
        }

        return array_values(array_unique(array_filter(array_map('strval', $labels))));
    }

    private static function syncFieldsPreview(Product $record, bool $limit = true): ?string
    {
        $labels = self::syncPreviewLabels($record);
        if ($labels === []) {
            return null;
        }

        return self::previewLabelList('Will sync', $labels, $limit);
    }

    /**
     * @return array<int, string>
     */
    private static function syncPreviewLabels(Product $record): array
    {
        $service = app(ProductPartialApprovalService::class);

        if ($record->isApprovedByTwo()) {
            return $service->requestFieldLabels(
                ProductShopifyUpdater::availableSyncScopes(),
                array_values(array_unique(array_merge(
                    ProductShopifyUpdater::defaultCoreFields(),
                    ProductShopifyUpdater::availableVariantFields()
                ))),
            );
        }

        if (!$service->isActiveProduct($record)) {
            return [];
        }

        $allowed = $service->allowedSelections($record);

        $scopes = is_array($allowed['scopes'] ?? null) ? $allowed['scopes'] : [];
        $coreFields = is_array($allowed['core_fields'] ?? null) ? $allowed['core_fields'] : [];

        if ($scopes === []) {
            return [];
        }

        return $service->requestFieldLabels($scopes, $coreFields);
    }

    private static function previewLabelList(string $prefix, array $labels, bool $limit = true): ?string
    {
        $labels = array_values(array_unique(array_filter(array_map('trim', $labels))));
        if ($labels === []) {
            return null;
        }

        $text = $prefix . ': ' . implode(', ', $labels);

        return $limit
            ? \Illuminate\Support\Str::limit($text, 110)
            : $text;
    }

    private static function partialApprovalSelectionPreview(Get $get): string
    {
        $service = app(ProductPartialApprovalService::class);
        $normalized = $service->normalizeSelections(
            $get('scopes') ?? [],
            $get('core_fields') ?? [],
            $get('metafield_fields') ?? [],
            $get('variant_fields') ?? [],
        );

        if (($normalized['scopes'] ?? []) === []) {
            return 'Choose at least one field group.';
        }

        $labels = $service->requestFieldLabels(
            is_array($normalized['scopes'] ?? null) ? $normalized['scopes'] : [],
            is_array($normalized['core_fields'] ?? null) ? $normalized['core_fields'] : [],
        );

        return self::previewLabelList('Will request approval for', $labels, false)
            ?? 'Choose at least one valid field.';
    }

    /** @param Collection<int, Product> $records */
    private static function launchPreviewHtml(Collection $records): string
    {
        $rows = '';
        foreach ($records as $product) {
            if (! $product instanceof Product) {
                continue;
            }
            $product->loadMissing('variants');
            $variant = $product->variants->count() === 1 ? $product->variants->first() : null;
            $stack = $product->isStackProduct();
            $validation = 'Ready';
            if (! $product->isApprovedByTwo()) {
                $validation = 'Blocked: not approved';
            } elseif ($product->has_errors) {
                $validation = 'Blocked: product errors';
            } elseif (! $variant instanceof Variant || trim((string) $variant->sku) === '') {
                $validation = 'Blocked: SKU mapping';
            }
            $received = (! $stack && $variant instanceof Variant)
                ? app(\App\Services\Shopify\ProductLaunchService::class)->receivedStockMissingFromShopify($variant)
                : null;
            $pendingOnly = $received !== null && $received['statuses'] === ['pending'];
            $canIncorporate = $pendingOnly && strtolower((string) $product->status) !== 'active';
            if ($validation === 'Ready' && $received !== null && ! $canIncorporate) {
                $validation = $pendingOnly
                    ? 'Blocked: received stock not in Shopify'
                    : 'Blocked: receipt needs reconciliation';
            }
            $currentInventory = $stack ? '—' : ($variant?->current_on_hand_quantity === null ? '—' : (string) (int) $variant->current_on_hand_quantity);
            if ($received !== null) {
                $currentInventory .= '<br><span style="color:#6b7280;">'.e((string) $received['quantity']).' received, not in Shopify</span>';
            }
            $proposedInventory = $stack ? 'Not assigned' : 'Not changed';
            if ($canIncorporate) {
                $proposedInventory = (string) ((int) ($variant?->current_on_hand_quantity ?? 0) + $received['quantity']);
            }
            $rows .= '<tr>'
                .'<td>'.e((string) $product->title).'<br><span style="color:#6b7280;">'.e((string) ($variant?->sku ?: 'No SKU')).'</span></td>'
                .'<td>'.e((string) ($product->status ?: 'unknown')).'</td>'
                .'<td>active</td>'
                .'<td>'.($stack ? 'Untracked' : ($variant?->inventory_tracked === true ? 'Tracked' : 'Untracked')).'</td>'
                .'<td>'.$currentInventory.'</td>'
                .'<td>'.e($proposedInventory).'</td>'
                .'<td>'.e($validation).'</td>'
                .'</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="7">No products selected.</td></tr>';
        }

        return '<div style="overflow:auto;"><table style="width:100%;border-collapse:collapse;font-size:13px;">'
            .'<thead><tr>'
            .'<th style="text-align:left;padding:6px;">Product</th>'
            .'<th style="text-align:left;padding:6px;">Current status</th>'
            .'<th style="text-align:left;padding:6px;">New status</th>'
            .'<th style="text-align:left;padding:6px;">Inventory tracking</th>'
            .'<th style="text-align:left;padding:6px;">Current inventory</th>'
            .'<th style="text-align:left;padding:6px;">Proposed inventory</th>'
            .'<th style="text-align:left;padding:6px;">Validation</th>'
            .'</tr></thead><tbody>'.$rows.'</tbody></table>'
            .'<p style="margin-top:8px;color:#6b7280;">Every sales channel is selected below. Launch publishes each product to all of them. For products that are not launched yet, received stock that is still waiting is sent to Shopify through procurement first. Draft quantities are not used. Blocked products are skipped and the others continue.</p></div>';
    }

    /** @return array<string, string> */
    private static function launchPublicationOptions(): array
    {
        $options = [];
        try {
            $options = app(\App\Services\Shopify\ProductLaunchService::class)->salesChannelOptions();
        } catch (\Throwable) {
            $options = [];
        }

        foreach ((array) config('product_launch.publications', []) as $id) {
            $id = trim((string) $id);
            if ($id !== '' && ! array_key_exists($id, $options)) {
                $options[$id] = $id;
            }
        }

        return $options;
    }

    private static function bulkSyncPreviewHtml(): string
    {
        $service = app(ProductPartialApprovalService::class);
        $fullLabels = $service->requestFieldLabels(
            ProductShopifyUpdater::availableSyncScopes(),
            array_values(array_unique(array_merge(
                ProductShopifyUpdater::defaultCoreFields(),
                ProductShopifyUpdater::availableVariantFields()
            ))),
        );

        $fullText = e(implode(', ', $fullLabels));

        return '<div style="display:flex;flex-direction:column;gap:8px;">'
            . '<div><strong>Fully approved products:</strong> ' . $fullText . '</div>'
            . '<div><strong>Partially approved active products:</strong> only fields from the latest applicable approval will sync.</div>'
            . '<div style="color:#6b7280;">Use the selectable <strong>Sync Preview</strong> and <strong>Partial Approval Fields</strong> columns to inspect products before running sync.</div>'
            . '</div>';
    }

    private static function selectedSyncPreviewSummary(Collection $records): string
    {
        $previewTexts = $records
            ->map(fn (Product $record): ?string => self::syncFieldsPreview($record, false))
            ->filter(fn (?string $value): bool => is_string($value) && trim($value) !== '')
            ->unique()
            ->take(3)
            ->values()
            ->all();

        if ($previewTexts === []) {
            return 'No approved sync fields were found on the selected products.';
        }

        $summary = 'Preview: ' . implode(' | ', $previewTexts);

        if ($records->count() > 3) {
            $summary .= ' | Additional products may differ.';
        }

        return $summary;
    }

    private static function approvalStatusLabel(Product $record): string
    {
        $count = $record->approvalsForCurrentVersionCount();

        if ($count >= 2) {
            return 'Approved';
        }

        if ($count === 1) {
            return 'Pending 1/2';
        }

        return 'None';
    }

    private static function notifyFullApprovalGranted(Product $record): void
    {
        $approvalUserIds = $record->approvalsForCurrentVersion()
            ->distinct('user_id')
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->all();

        if ($approvalUserIds === []) {
            return;
        }

        $title = trim((string) ($record->title ?? '')) ?: ('Product #' . $record->id);
        $approvedAt = $record->latestApprovalAt()?->format('Y-m-d H:i:s');
        $body = $approvedAt !== null
            ? "{$title} reached full approval at {$approvedAt}."
            : "{$title} reached full approval.";

        foreach ($approvalUserIds as $userId) {
            AdminNotification::sendToUserId(
                Notification::make()
                    ->title('Product fully approved')
                    ->body($body)
                    ->success(),
                $userId
            );
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {
        return Auth::user()?->can(PermissionEnum::ProductView->value) ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return Auth::user()?->can(PermissionEnum::ProductEdit->value) ?? false;
    }

    public static function canDelete($record): bool
    {
        return Auth::user()?->hasRole(RolesEnum::SuperAdmin->value) ?? false;
    }

    public static function canDeleteAny(): bool
    {
        return Auth::user()?->hasRole(RolesEnum::SuperAdmin->value) ?? false;
    }

    public static function requestDeletion(Product $record, ?string $reason = null): void
    {
        try {
            $request = app(DeletionRequestWorkflowService::class)->submit($record, (int) Auth::id(), $reason);

            self::sendNotification(Notification::make()
                ->title('Delete request created')
                ->body('Delete approvals: ' . $request->approvalCount() . '/2.')
                ->warning()
            );
        } catch (\Throwable $e) {
            self::sendNotification(Notification::make()
                ->title('Delete request not created')
                ->body($e->getMessage())
                ->danger()
            );
        }
    }

    public static function approveDeletion(Product $record): void
    {
        try {
            $result = app(DeletionRequestWorkflowService::class)->approve($record, (int) Auth::id());
            /** @var DeletionRequest $request */
            $request = $result['request'];

            self::sendNotification(Notification::make()
                ->title($result['queued'] ? 'Delete approved and queued' : 'Delete approval recorded')
                ->body($result['queued']
                    ? 'Two delete approvals were recorded. Shopify and local deletion are now queued.'
                    : 'Delete approvals: ' . $request->approvalCount() . '/2.')
                ->warning()
            );
        } catch (\Throwable $e) {
            self::sendNotification(Notification::make()
                ->title('Delete approval failed')
                ->body($e->getMessage())
                ->danger()
            );
        }
    }

    private static function extraShopifyFields(?Product $record): array
    {
        $headers = [];
        $row = null;

        if ($record) {
            $headers = $record->import?->headers ?? [];
            $row = ShopifyRow::where('import_id', $record->import_id)
                ->where('handle', $record->handle)
                ->where('row_type', 'product_primary')
                ->first();
        } else {
            $currentImport = Import::where('is_current', true)->first();
            $headers = $currentImport?->headers ?? [];
        }

        if (empty($headers)) {
            $headers = self::templateHeaders();
        }

        $extraHeaders = HeaderStore::extraProductHeaders($headers);
          $extraHeaders = array_values(array_filter(
              $extraHeaders,
              fn (string $header) => $header !== HeaderStore::GOOGLE_SHOPPING_AGE_GROUP
                  && $header !== HeaderStore::TARGET_GENDER
                  && $header !== 'Cost per item'
                  && $header !== HeaderStore::JEWELRY_MATERIAL
                  && $header !== HeaderStore::PRODUCT_MATERIALS
                  && $header !== HeaderStore::MATERIALS_AND_DIMENSIONS
                  && $header !== HeaderStore::JEWELRY_TYPE
                  && $header !== HeaderStore::AGE_GROUP
                  && $header !== HeaderStore::BRACELET_DESIGN
          ));

        return array_map(function (string $header) use ($row): array {
            return [
                'key' => $header,
                'value' => $row?->get($header, '') ?? '',
            ];
        }, $extraHeaders);
    }

    private static function shopifyRowValue(Product $record, string $header): string
    {
        $row = ShopifyRow::where('import_id', $record->import_id)
            ->where('handle', $record->handle)
            ->where('row_type', 'product_primary')
            ->first();

        return (string) ($row?->get($header, '') ?? '');
    }

    public static function applyMissingSeoInformationFilter(Builder $query): Builder
    {
        return $query->where(function (Builder $sub): void {
            $sub->where(function (Builder $seo): void {
                $seo->whereNull('seo_title')
                    ->orWhere('seo_title', '');
            })->where(function (Builder $seo): void {
                $seo->whereNull('seo_description')
                    ->orWhere('seo_description', '');
            });
        });
    }

    public static function applyUnconfirmedSeoPushFilter(Builder $query): Builder
    {
        return $query->whereHas('styleProfiles', function (Builder $profiles): void {
            $profiles->where(function (Builder $draft): void {
                $draft->whereRaw("TRIM(draft_seo_title) <> ''")
                    ->orWhereRaw("TRIM(draft_seo_description) <> ''");
            })->where(function (Builder $confirmation): void {
                $confirmation->whereNull('seo_synced_at')
                    ->orWhereNull('seo_shopify_verified_at')
                    ->orWhereColumn('seo_synced_at', '<>', 'seo_shopify_verified_at');
            });
        });
    }

    public static function applyDuplicateImagePositionsFilter(Builder $query): Builder
    {
        return $query->whereExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('images')
                ->whereColumn('images.product_id', 'products.id')
                ->whereNotNull('images.position')
                ->whereNotIn('images.sync_state', [
                    Image::SYNC_STATE_LOCAL_DELETED,
                    Image::SYNC_STATE_REMOTE_DELETED,
                ])
                ->where(function ($imageQuery): void {
                    $imageQuery->whereNull('images.is_duplicate_hidden')
                        ->orWhere('images.is_duplicate_hidden', false);
                })
                ->groupBy('images.position')
                ->havingRaw('COUNT(*) > 1');
        });
    }

    public static function applyNoDuplicateImagePositionsFilter(Builder $query): Builder
    {
        return $query->whereNotExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('images')
                ->whereColumn('images.product_id', 'products.id')
                ->whereNotNull('images.position')
                ->whereNotIn('images.sync_state', [
                    Image::SYNC_STATE_LOCAL_DELETED,
                    Image::SYNC_STATE_REMOTE_DELETED,
                ])
                ->where(function ($imageQuery): void {
                    $imageQuery->whereNull('images.is_duplicate_hidden')
                        ->orWhere('images.is_duplicate_hidden', false);
                })
                ->groupBy('images.position')
                ->havingRaw('COUNT(*) > 1');
        });
    }

    private static function sortProductsByApprovalCount(Builder $query, string $direction): Builder
    {
        return $query->orderBy(
            Approval::query()
                ->selectRaw('COUNT(DISTINCT user_id)')
                ->whereColumn('approvals.product_id', 'products.id')
                ->whereColumn('approvals.approval_version', 'products.approval_version'),
            $direction
        );
    }

    private static function sortProductsByThumbnail(Builder $query, string $direction): Builder
    {
        return $query->orderBy(
            Image::query()
                ->select('src')
                ->whereColumn('images.product_id', 'products.id')
                ->whereNotIn('images.sync_state', [
                    Image::SYNC_STATE_LOCAL_DELETED,
                    Image::SYNC_STATE_REMOTE_DELETED,
                ])
                ->where(function ($imageQuery): void {
                    $imageQuery->whereNull('images.is_duplicate_hidden')
                        ->orWhere('images.is_duplicate_hidden', false);
                })
                ->orderByRaw('COALESCE(position, 2147483647)')
                ->limit(1),
            $direction
        );
    }

    private static function sortProductsByShopifyPrimaryHeader(Builder $query, string $header, string $direction): Builder
    {
        return $query->orderBy(
            ShopifyRow::query()
                ->selectRaw('JSON_UNQUOTE(JSON_EXTRACT(data, ?))', [self::jsonPathForHeader($header)])
                ->whereColumn('shopify_rows.import_id', 'products.import_id')
                ->whereColumn('shopify_rows.handle', 'products.handle')
                ->where('row_type', 'product_primary')
                ->limit(1),
            $direction
        );
    }

    private static function jsonPathForHeader(string $header): string
    {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $header);

        return '$."' . $escaped . '"';
    }

    private static function templateHeaders(): array
    {
        $templatePath = self::latestTemplatePath();
        if ($templatePath === null || !is_file($templatePath)) {
            return [];
        }

        $csv = Reader::createFromPath($templatePath);
        $csv->setHeaderOffset(0);
        return $csv->getHeader();
    }

    private static function latestTemplatePath(): ?string
    {
        $templateDir = storage_path('app/public/template');
        $paths = glob($templateDir . '/*.csv') ?: [];

        if (empty($paths)) {
            $legacyPath = storage_path('app/private/imports/products.csv');
            return is_file($legacyPath) ? $legacyPath : null;
        }

        usort($paths, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        return $paths[0] ?? null;
    }

    private static function bulkEditFormSchema(): array
    {
        $fields = self::bulkEditableFields();
        if (empty($fields)) {
            return [
                Placeholder::make('no_bulk_fields')
                    ->content('No bulk-editable fields are configured.'),
            ];
        }

        $schema = [
            Placeholder::make('bulk_edit_hint')
                ->label('')
                ->content('Tick a field to enable it, then enter the value to apply to all selected products.'),
        ];

        $schema[] = Grid::make(1)
            ->schema(array_map(function (array $field) {
                $safeKey = $field['safe_key'];
                $label = $field['label'];

                return Grid::make(12)
                    ->schema([
                        Checkbox::make("fields.{$safeKey}")
                            ->label($label)
                            ->live()
                            ->columnSpan(4),
                        self::bulkEditComponent($field)
                            ->label('')
                            ->statePath("values.{$safeKey}")
                            ->columnSpan(8)
                            ->disabled(fn (Get $get): bool => !($get("fields.{$safeKey}") ?? false))
                            ->dehydrated(fn (Get $get): bool => (bool) ($get("fields.{$safeKey}") ?? false)),
                    ]);
            }, $fields));

        return $schema;
    }

    private static function quickEditFormSchema(): array
    {
        $fields = self::quickEditableFields();
        if (empty($fields)) {
            return [
                Placeholder::make('no_quick_fields')
                    ->content('No quick-edit fields are configured.'),
            ];
        }

        $schema = [
            Placeholder::make('quick_edit_hint')
                ->label('Quick edit hint - (Tick the fields to edit for this row, then enter the values.)')
                ->content(''),
        ];

        $schema[] = Grid::make(1)
            ->schema(array_map(function (array $field) {
                $safeKey = $field['safe_key'];
                $label = $field['label'];

                return Grid::make(12)
                    ->schema([
                        Checkbox::make("fields.{$safeKey}")
                            ->label($label)
                            ->live()
                            ->columnSpan(4),
                        self::bulkEditComponent($field)
                            ->label('')
                            ->statePath("values.{$safeKey}")
                            ->columnSpan(8)
                            ->disabled(fn (Get $get): bool => !($get("fields.{$safeKey}") ?? false))
                            ->dehydrated(fn (Get $get): bool => (bool) ($get("fields.{$safeKey}") ?? false)),
                    ]);
            }, $fields));

        return $schema;
    }

    private static function bulkEditableFields(): array
    {
        return self::editableFieldsByFlag('bulk_editable');
    }

    private static function quickEditableFields(): array
    {
        return self::editableFieldsByFlag('quick_edit');
    }

    private static function editableFieldsByFlag(string $flagColumn): array
    {
        $labelOverrides = [
            'product|color_string' => 'Colors',
            'product|product_category' => 'Category',
            'product|google_product_category' => 'Google product category',
            'product|seo_title' => 'SEO title',
            'product|seo_description' => 'SEO description',
            'row|' . HeaderStore::JEWELRY_MATERIAL => 'Jewelry material',
            'row|Bracelet design (product.metafields.shopify.bracelet-design)' => 'Bracelet design',
        ];

        $lockedProductFields = $flagColumn === 'quick_edit'
            ? ['handle']
            : [
                'handle',
                'title',
                'body_html',
                'seo_title',
                'seo_description',
            ];

        $lockedRowFields = $flagColumn === 'quick_edit'
            ? []
            : [
                HeaderStore::IMAGE_SRC,
                HeaderStore::IMAGE_ALT_TEXT,
                HeaderStore::IMAGE_POSITION,
            ];

        $query = RequiredField::query()
            ->where($flagColumn, true)
            ->whereIn('source', $flagColumn === 'quick_edit'
                ? ['product', 'row', 'variant', 'image']
                : ['product', 'row']
            )
            ->orderBy('label');

        $fields = [];
        foreach ($query->get() as $field) {
            if ($field->source === 'product' && in_array($field->attribute, $lockedProductFields, true)) {
                continue;
            }
            if ($field->source === 'row' && in_array($field->attribute, $lockedRowFields, true)) {
                continue;
            }

            $labelKey = "{$field->source}|{$field->attribute}";
            $label = $labelOverrides[$labelKey] ?? $field->label;

            $key = "{$field->source}__{$field->attribute}";
            $fields[] = [
                'key' => $key,
                'safe_key' => 'f_' . md5($key),
                'source' => $field->source,
                'attribute' => $field->attribute,
                'label' => $label,
            ];
        }

        return $fields;
    }

    private static function bulkEditComponent(array $field): Forms\Components\Component
    {
        $name = $field['safe_key'];

        if ($field['source'] === 'product' && $field['attribute'] === 'tags') {
            return Select::make($name)
                ->multiple()
                ->searchable()
                ->preload()
                ->options(fn () => Tag::query()->orderBy('name')->pluck('name', 'name')->all());
        }

        if ($field['source'] === 'product' && $field['attribute'] === 'color_string') {
            return Select::make($name)
                ->multiple()
                ->searchable()
                ->preload()
                ->options(fn (): array => self::dropdownOptionsForHeader(HeaderStore::COLOR_METAFIELD));
        }

        if ($field['source'] === 'product' && $field['attribute'] === 'type') {
            $types = CategoryTypeMap::types();
            return Select::make($name)
                ->options(array_combine($types, $types))
                ->searchable();
        }

        if ($field['source'] === 'product' && $field['attribute'] === 'product_category') {
            return Select::make($name)
                ->options(CategoryTypeMap::categoryOptions())
                ->getOptionLabelUsing(fn ($value): ?string => CategoryTypeMap::categoryLabelForValue(
                    is_string($value) ? $value : null
                ))
                ->dehydrateStateUsing(function ($state): ?string {
                    if (!is_string($state) || trim($state) === '') {
                        return null;
                    }

                    $mapping = CategoryTypeMap::byCategoryValue($state);
                    return $mapping['shopify_taxonomy_gid'] ?? $state;
                })
                ->searchable();
        }

        if ($field['source'] === 'product' && $field['attribute'] === 'status') {
            return Select::make($name)
                ->options(fn () => Status::query()->orderBy('name')->pluck('name', 'name')->all())
                ->searchable();
        }

        if ($field['source'] === 'product' && $field['attribute'] === 'published') {
            return Toggle::make($name);
        }

        if ($field['source'] === 'product' && $field['attribute'] === 'body_html') {
            return Textarea::make($name)->rows(4);
        }

        return TextInput::make($name);
    }

    private static function quickEditDefaults(Product $record): array
    {
        $rows = ShopifyRow::where('import_id', $record->import_id)
            ->where('handle', $record->handle)
            ->orderBy('row_index')
            ->get();

        $primaryRow = $rows->firstWhere('row_type', 'product_primary') ?? $rows->first();
        $variantRow = $rows->firstWhere('row_type', 'variant');
        $imageRow = $rows->firstWhere('row_type', 'image');

        $values = [];
        foreach (self::quickEditableFields() as $field) {
            $values[$field['safe_key']] = self::quickEditDefaultValue(
                $record,
                $field,
                $primaryRow,
                $variantRow,
                $imageRow
            );
        }

        return [
            'fields' => [],
            'values' => $values,
        ];
    }

    private static function editModalDefaults(Product $record): array
    {
        $data = $record->toArray();
        $data['extra_shopify_fields'] = self::extraShopifyFields($record);

        $ageGroupRaw = trim(self::shopifyRowValue($record, HeaderStore::GOOGLE_SHOPPING_AGE_GROUP));
        $data['google_shopping_age_group'] = $ageGroupRaw !== '' ? $ageGroupRaw : null;
        $data['target_gender'] = self::shopifyRowValue($record, HeaderStore::TARGET_GENDER);
        $data['variant_price'] = $record->variants()->orderBy('id')->value('price')
            ?? self::shopifyRowValue($record, HeaderStore::VARIANT_PRICE);
        $data['cost_per_item'] = self::shopifyRowValue($record, HeaderStore::COST_PER_ITEM);
        $data['uvp_short_paragraph'] = $record->uvp_short_paragraph
            ?? self::shopifyRowValue($record, HeaderStore::UVP_SHORT_PARAGRAPH);

        return $data;
    }

    private static function quickEditDefaultValue(
        Product $record,
        array $field,
        ?ShopifyRow $primaryRow,
        ?ShopifyRow $variantRow,
        ?ShopifyRow $imageRow
    )
    {
        if ($field['source'] === 'product') {
            $attribute = $field['attribute'];
            $attributeHeaders = [
                'handle' => HeaderStore::HANDLE,
                'title' => HeaderStore::TITLE,
                'body_html' => HeaderStore::BODY_HTML,
                'vendor' => HeaderStore::VENDOR,
                'tags' => HeaderStore::TAGS,
                'type' => HeaderStore::TYPE,
                'published' => HeaderStore::PUBLISHED,
                'product_category' => HeaderStore::PRODUCT_CATEGORY,
                'google_product_category' => HeaderStore::GOOGLE_PRODUCT_CATEGORY,
                'status' => HeaderStore::STATUS,
                'seo_title' => HeaderStore::SEO_TITLE,
                'seo_description' => HeaderStore::SEO_DESCRIPTION,
                'color_string' => HeaderStore::COLOR_METAFIELD,
            ];

            $rowHeader = $attributeHeaders[$attribute] ?? null;
            if ($attribute === 'tags') {
                $raw = (string) ($record->tags ?? '');
                if (trim($raw) === '' && $rowHeader && $primaryRow) {
                    $raw = (string) $primaryRow->get($rowHeader, '');
                }
                return TagNormalizer::parseTokens($raw);
            }
            if ($attribute === 'color_string') {
                $raw = (string) ($record->color_string ?? '');
                if (trim($raw) === '' && $rowHeader && $primaryRow) {
                    $raw = (string) $primaryRow->get($rowHeader, '');
                }
                $normalized = str_replace(',', ';', $raw);
                return array_values(array_filter(array_map('trim', explode(';', $normalized))));
            }
            if ($attribute === 'published') {
                $raw = $record->published;
                if ($raw === null && $rowHeader && $primaryRow) {
                    $raw = $primaryRow->get($rowHeader, null);
                }
                if (is_bool($raw)) {
                    return $raw;
                }
                if (is_numeric($raw)) {
                    return (bool) $raw;
                }
                return strtolower((string) $raw) === 'true';
            }

            $value = $record->{$attribute} ?? null;
            if (is_string($value) && trim($value) === '') {
                $value = null;
            }

            if ($value === null && $rowHeader && $primaryRow) {
                $value = $primaryRow->get($rowHeader, '');
            }

            return $value;
        }

        if ($field['source'] === 'row') {
            return $primaryRow?->get($field['attribute'], '') ?? '';
        }

        if ($field['source'] === 'variant') {
            return $variantRow?->get($field['attribute'], '') ?? '';
        }

        if ($field['source'] === 'image') {
            return $imageRow?->get($field['attribute'], '') ?? '';
        }

        return null;
    }

    private static function applyBulkEdits(Collection $records, array $data): void
    {
        $selected = array_keys(array_filter($data['fields'] ?? []));
        $values = $data['values'] ?? [];
        if (!is_array($selected) || empty($selected)) {
            return;
        }

        $fieldMap = [];
        foreach (self::bulkEditableFields() as $field) {
            $fieldMap[$field['safe_key']] = $field;
        }

        foreach ($records as $product) {
            $productUpdates = [];
            $rowUpdates = [];
            $approvalBumped = false;

            foreach ($selected as $safeKey) {
                $field = $fieldMap[$safeKey] ?? null;
                if (!$field) {
                    continue;
                }

                $value = $values[$safeKey] ?? null;
                if ($field['source'] === 'product') {
                    $attribute = $field['attribute'];
                    if ($attribute === 'tags') {
                        $arr = is_array($value) ? $value : [];
                        $productUpdates['tags'] = TagNormalizer::normalizeFromArray($arr);
                        continue;
                    }
                    if ($attribute === 'color_string') {
                        $arr = is_array($value) ? $value : [];
                        $clean = array_values(array_unique(array_filter(array_map(
                            fn ($v) => trim((string) $v),
                            $arr
                        ))));
                        $productUpdates['color_string'] = $clean ? implode('; ', $clean) : null;
                        continue;
                    }
                    if ($attribute === 'published') {
                        $productUpdates['published'] = $value ? 'true' : 'false';
                        continue;
                    }

                    $productUpdates[$attribute] = $value;
                    continue;
                }

                if ($field['source'] === 'row') {
                    $rowUpdates[$field['attribute']] = $value;
                }
            }

            if (!empty($productUpdates)) {
                $product->fill($productUpdates);
                $product->save();
                $approvalBumped = $product->wasChanged('approval_version');
            }

            if (!empty($rowUpdates)) {
                $row = ShopifyRow::where('import_id', $product->import_id)
                    ->where('handle', $product->handle)
                    ->where('row_type', 'product_primary')
                    ->first();
                if ($row) {
                    $rowChanged = self::applyRowUpdates($row, $rowUpdates);
                    if ($rowChanged && !$approvalBumped) {
                        self::bumpApprovalVersion($product);
                        $approvalBumped = true;
                    }
                }
            }

            app(Normalizer::class)->recalculateErrorsForProduct($product);
        }
    }

    private static function applyQuickEdits(Product $product, array $data): void
    {
        $selected = array_keys(array_filter($data['fields'] ?? []));
        $values = $data['values'] ?? [];
        if (!is_array($selected) || empty($selected)) {
            return;
        }

        $fieldMap = [];
        foreach (self::quickEditableFields() as $field) {
            $fieldMap[$field['safe_key']] = $field;
        }

        $productUpdates = [];
        $rowUpdates = [];
        $approvalBumped = false;

        foreach ($selected as $safeKey) {
            $field = $fieldMap[$safeKey] ?? null;
            if (!$field) {
                continue;
            }

            $value = $values[$safeKey] ?? null;
            if ($field['source'] === 'product') {
                $attribute = $field['attribute'];
                if ($attribute === 'tags') {
                    $arr = is_array($value) ? $value : [];
                    $productUpdates['tags'] = TagNormalizer::normalizeFromArray($arr);
                    continue;
                }
                if ($attribute === 'color_string') {
                    $arr = is_array($value) ? $value : [];
                    $clean = array_values(array_unique(array_filter(array_map(
                        fn ($v) => trim((string) $v),
                        $arr
                    ))));
                    $productUpdates['color_string'] = $clean ? implode('; ', $clean) : null;
                    continue;
                }
                if ($attribute === 'published') {
                    $productUpdates['published'] = $value ? 'true' : 'false';
                    continue;
                }

                $productUpdates[$attribute] = $value;
                continue;
            }

            if ($field['source'] === 'row') {
                $rowUpdates[$field['attribute']] = $value;
            }
        }

        if (!empty($productUpdates)) {
            $product->fill($productUpdates);
            $product->save();
            $approvalBumped = $product->wasChanged('approval_version');
        }

        if (!empty($rowUpdates)) {
            $row = ShopifyRow::where('import_id', $product->import_id)
                ->where('handle', $product->handle)
                ->where('row_type', 'product_primary')
                ->first();
            if ($row) {
                $rowChanged = self::applyRowUpdates($row, $rowUpdates);
                if ($rowChanged && !$approvalBumped) {
                    self::bumpApprovalVersion($product);
                    $approvalBumped = true;
                }
            }
        }

        app(Normalizer::class)->recalculateErrorsForProduct($product);
    }

    private static function applyEditModal(Product $product, array $data): void
    {
        $extra = $data['extra_shopify_fields'] ?? [];
        $googleShoppingAgeGroup = $data['google_shopping_age_group'] ?? '';
        $targetGender = $data['target_gender'] ?? '';
        $ageGroup = $data['age_group'] ?? '';
        $seoDeindex = $data['seo_deindex'] ?? null;
        $variantPrice = self::nullIfEmpty($data['variant_price'] ?? null);
        $costPerItem = $data['cost_per_item'] ?? '';
        $colorString = $data['color_string'] ?? null;
        if (is_array($colorString)) {
            $colorString = implode('; ', array_values(array_unique(array_filter(array_map(
                fn ($value) => trim((string) $value),
                $colorString
            )))));
        }
        $materialsAndDimensions = $data['materials_and_dimensions'] ?? '';
        $jewelryMaterial = $data['jewelry_material'] ?? '';
        if (is_array($jewelryMaterial)) {
            $jewelryMaterial = implode('; ', array_values(array_unique(array_filter(array_map(
                fn ($v) => trim((string) $v),
                $jewelryMaterial
            )))));
        }
        $jewelryType = $data['jewelry_type'] ?? '';
        $braceletDesign = $data['bracelet_design'] ?? '';
        $necklaceDesign = $data['necklace_design'] ?? '';
        $earringDesign = $data['earring_design'] ?? '';
        $patternCategory = $data['pattern_category'] ?? '';
        $productMetals = $data['product_metals'] ?? '';
        $variantWeightUnit = $data['variant_weight_unit'] ?? null;

        $productData = Arr::except($data, [
            'extra_shopify_fields',
            'google_shopping_age_group',
            'target_gender',
            'age_group',
            'seo_deindex',
            'variant_price',
            'cost_per_item',
            'materials_and_dimensions',
            'jewelry_material',
            'jewelry_type',
            'bracelet_design',
            'necklace_design',
            'earring_design',
            'pattern_category',
            'product_metals',
            'variant_weight_unit',
        ]);

        $product->fill($productData);
        $product->save();
        $approvalBumped = $product->wasChanged('approval_version');

        $headers = $product->import?->headers ?? [];
        $allowed = array_flip(HeaderStore::extraProductHeaders($headers));

        $row = ShopifyRow::where('import_id', $product->import_id)
            ->where('handle', $product->handle)
            ->where('row_type', 'product_primary')
            ->first();

        if (!$row) {
            $rowIndex = (int) (ShopifyRow::where('import_id', $product->import_id)->max('row_index') ?? 0);
            $row = ShopifyRow::create([
                'import_id' => $product->import_id,
                'row_index' => $rowIndex + 1,
                'handle' => $product->handle,
                'row_type' => 'product_primary',
                'variant_key' => null,
                'image_key' => null,
                'data' => [
                    HeaderStore::HANDLE => $product->handle,
                    HeaderStore::TITLE => $product->title,
                    HeaderStore::BODY_HTML => $product->body_html,
                    HeaderStore::VENDOR => $product->vendor,
                    HeaderStore::TAGS => $product->tags,
                    HeaderStore::TYPE => $product->type,
                    HeaderStore::STATUS => $product->status,
                    HeaderStore::PUBLISHED => $product->published,
                    HeaderStore::PRODUCT_CATEGORY => $product->product_category,
                    HeaderStore::GOOGLE_PRODUCT_CATEGORY => $product->google_product_category,
                ],
            ]);
        }

        if ($row) {
            $rowUpdates = [];
            $seoDeindexChanged = false;
            if ($googleShoppingAgeGroup !== null) {
                $value = trim((string) $googleShoppingAgeGroup);
                $rowUpdates[HeaderStore::GOOGLE_SHOPPING_AGE_GROUP] = $value === '' ? '' : strtolower($value);
            }
            if ($targetGender !== null) {
                $value = trim((string) $targetGender);
                $rowUpdates[HeaderStore::TARGET_GENDER] = $value === '' ? '' : strtolower($value);
            }
            if ($ageGroup !== null) {
                $value = trim((string) $ageGroup);
                $rowUpdates[HeaderStore::AGE_GROUP] = $value === '' ? '' : strtolower($value);
            }
            if ($seoDeindex !== null) {
                $rowUpdates[HeaderStore::SEO_DEINDEX] = $seoDeindex ? 'true' : 'false';
                $seoDeindexChanged = (string) $row->get(HeaderStore::SEO_DEINDEX, '') !== (string) $rowUpdates[HeaderStore::SEO_DEINDEX];
            }
            $uvpShortParagraph = self::nullIfEmpty($data['uvp_short_paragraph'] ?? null);
            if ($uvpShortParagraph !== null) {
                $rowUpdates[HeaderStore::UVP_SHORT_PARAGRAPH] = $uvpShortParagraph;
            }
            if ($colorString !== null) {
                $rowUpdates[HeaderStore::COLOR_METAFIELD] = $colorString;
            }
            if ($variantPrice !== null) {
                $rowUpdates[HeaderStore::VARIANT_PRICE] = $variantPrice;
            }
            if ($costPerItem !== null) {
                $rowUpdates['Cost per item'] = $costPerItem ?: '';
            }
            if ($materialsAndDimensions !== null) {
                $rowUpdates[HeaderStore::MATERIALS_AND_DIMENSIONS] = $materialsAndDimensions ?: '';
            }
            if ($jewelryMaterial !== null) {
                $rowUpdates[HeaderStore::JEWELRY_MATERIAL] = $jewelryMaterial ?: '';
            }
            if ($jewelryType !== null) {
                $rowUpdates[HeaderStore::JEWELRY_TYPE] = $jewelryType ?: '';
            }
            if ($braceletDesign !== null) {
                $rowUpdates[HeaderStore::BRACELET_DESIGN] = $braceletDesign ?: '';
            }
            if ($necklaceDesign !== null) {
                $rowUpdates['Necklace design (product.metafields.shopify.necklace-design)'] = $necklaceDesign ?: '';
            }
            if ($earringDesign !== null) {
                $rowUpdates['Earring design (product.metafields.shopify.earring-design)'] = $earringDesign ?: '';
            }
            if ($patternCategory !== null) {
                $rowUpdates['Pattern Category (product.metafields.custom.pattern_category)'] = $patternCategory ?: '';
            }
            if ($productMetals !== null) {
                $rowUpdates['Product Metals (product.metafields.custom.product_metals)'] = $productMetals ?: '';
            }

            foreach ($extra as $item) {
                $key = $item['key'] ?? null;
                if (!$key || empty($allowed) || !isset($allowed[$key])) {
                    continue;
                }
                $rowUpdates[$key] = $item['value'] ?? '';
            }

            $rowChanged = self::applyRowUpdates($row, $rowUpdates);
            if ($rowChanged && !$approvalBumped) {
                self::bumpApprovalVersion($product);
                $approvalBumped = true;
            }
            if ($seoDeindexChanged) {
                app(ProductSeoTracker::class)->markSeoUpdated($product, Auth::id());
            }
        }

        if ($variantWeightUnit !== null) {
            $normalized = trim((string) $variantWeightUnit);
            if ($normalized === '') {
                $normalized = 'g';
            }
            $product->variants()->update([
                'weight_unit' => $normalized,
            ]);
        }
        if ($variantPrice !== null) {
            $product->variants()->update([
                'price' => $variantPrice,
            ]);
        }

        app(Normalizer::class)->recalculateErrorsForProduct($product);
    }

    private static function nullIfEmpty(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);
        return $trimmed === '' ? null : $trimmed;
    }

    private static function applyRowUpdates(ShopifyRow $row, array $updates): bool
    {
        if (empty($updates)) {
            return false;
        }

        $rowData = $row->data ?? [];
        $changed = false;
        foreach ($updates as $header => $value) {
            if (is_array($value)) {
                $value = implode('; ', array_values(array_filter(array_map('trim', $value))));
            }
            $normalized = $value ?? '';
            if (!array_key_exists($header, $rowData) || (string) $rowData[$header] !== (string) $normalized) {
                $changed = true;
            }
            $rowData[$header] = $normalized;
        }

        if ($changed) {
            $row->data = $rowData;
            $row->save();
        }

        return $changed;
    }

    private static function bumpApprovalVersion(Product $product): void
    {
        Product::withoutEvents(function () use ($product): void {
            $product->forceFill([
                'approval_version' => ($product->approval_version ?? 1) + 1,
            ])->save();
        });
    }

    private static function dropdownOptionsForHeader(
        string $header,
        ?string $vendor = null,
        ?string $productType = null,
        mixed $tags = null
    ): array {
        return DropdownOption::optionsForHeader($header, $vendor, $productType, $tags)
            ->unique()
            ->sort()
            ->mapWithKeys(fn (string $value): array => [$value => $value])
            ->all();
    }

    private static function controlledDropdownCreateOptionForm(
        string $field,
        string $header,
        bool $multiple = false,
        bool $isColor = false
    ): array
    {
        return [
            TextInput::make('value')
                ->required()
                ->maxLength(255)
                ->default(fn (Get $get): ?string => self::defaultInvalidDropdownValue(
                    $get,
                    $field,
                    $header,
                    $multiple,
                    $isColor
                )),
            Select::make('collection_style')
                ->label('Collection')
                ->options(fn (): array => self::collectionOptions())
                ->default(fn (Get $get): ?string => self::defaultCollectionStyleForState($get))
                ->searchable()
                ->placeholder('Use current product collection by default')
                ->helperText('Pick a collection only if you want to override the current one.'),
        ];
    }

    private static function defaultInvalidDropdownValue(
        Get $get,
        string $field,
        string $header,
        bool $multiple = false,
        bool $isColor = false
    ): ?string {
        $invalid = self::invalidDropdownValuesForField(
            $get,
            null,
            $field,
            $header,
            $multiple,
            $isColor
        );

        return $invalid[0] ?? null;
    }

    private static function defaultCollectionStyleForState(Get $get): ?string
    {
        $selected = self::nullIfEmpty(self::stateFromGet($get, 'collection_filter'));
        if ($selected !== null) {
            return ElevatedBasicsStackCatalog::sourceCollection($selected) ?? $selected;
        }

        $tags = self::normalizeTagList(self::stateFromGet($get, 'tags'));
        if (empty($tags)) {
            return null;
        }

        return self::collectionFromTags(implode(', ', $tags));
    }

    private static function invalidDropdownHint(
        Get $get,
        ?Product $record,
        string $field,
        string $header,
        bool $multiple = false,
        bool $isColor = false
    ): ?HtmlString {
        $invalid = self::invalidDropdownValuesForField($get, $record, $field, $header, $multiple, $isColor);
        if (empty($invalid)) {
            return null;
        }

        $values = implode(', ', $invalid);
        $safe = e($values);
        return new HtmlString(
            "<span class='text-danger-600 font-medium'>Invalid value(s): {$safe}. ".
            "Remove them or add them to dropdown options for a collection.</span>"
        );
    }

    private static function invalidDropdownValuesForField(
        Get $get,
        ?Product $record,
        string $field,
        string $header,
        bool $multiple,
        bool $isColor
    ): array {
        $state = self::stateFromGet($get, $field);
        $values = self::normalizeDropdownStateValues($state, $multiple, $isColor);
        if (empty($values)) {
            return [];
        }

        $vendor = null;
        $type = null;
        if ($header === HeaderStore::COLOR_METAFIELD) {
            $vendor = self::nullIfEmpty(self::stateFromGet($get, 'vendor') ?? $record?->vendor);
            $type = self::nullIfEmpty(self::stateFromGet($get, 'type') ?? $record?->type);
        }

        $tags = self::filterTags($get, $vendor, $type);
        $options = self::dropdownOptionsForHeader($header, $vendor, $type, $tags);
        $known = array_fill_keys(array_map(
            static fn (string $value): string => DropdownOption::canonicalValue($header, $value),
            array_keys($options)
        ), true);

        $invalid = [];
        foreach ($values as $value) {
            $key = DropdownOption::canonicalValue($header, $value);
            if ($key === '' || isset($known[$key])) {
                continue;
            }
            $invalid[] = $value;
        }

        return array_values(array_unique($invalid));
    }

    private static function normalizeDropdownStateValues(mixed $state, bool $multiple, bool $isColor): array
    {
        if ($state === null) {
            return [];
        }

        if ($multiple) {
            $raw = is_array($state) ? $state : explode(';', (string) $state);
            $values = array_values(array_filter(array_map(
                static fn ($value): string => trim((string) $value),
                $raw
            ), static fn (string $value): bool => $value !== ''));

            if (!$isColor) {
                return $values;
            }

            return self::normalizeColorTokens($values);
        }

        $value = trim((string) $state);
        if ($value === '') {
            return [];
        }

        if ($isColor) {
            return self::normalizeColorTokens([$value]);
        }

        return [$value];
    }

    private static function normalizeColorTokens(array $values): array
    {
        $tokens = [];
        $seen = [];

        foreach ($values as $value) {
            $normalized = strtolower(trim((string) $value));
            if ($normalized === '') {
                continue;
            }
            $normalized = str_replace('&', 'and', $normalized);
            $normalized = preg_replace('/\s+/', '-', $normalized) ?? $normalized;
            $normalized = preg_replace('/-+/', '-', $normalized) ?? $normalized;
            $normalized = trim($normalized, '-');
            if ($normalized === 'multi') {
                $normalized = 'multicolour';
            }
            if ($normalized === '' || isset($seen[$normalized])) {
                continue;
            }
            $seen[$normalized] = true;
            $tokens[] = $normalized;
        }

        return $tokens;
    }

    private static function createControlledDropdownOption(
        array $data,
        string $header,
        bool $isColor = false
    ): ?string {
        $value = trim((string) ($data['value'] ?? ''));
        if ($value === '') {
            return null;
        }

        if ($isColor) {
            $tokens = self::normalizeColorTokens([$value]);
            $value = $tokens[0] ?? $value;
        }

        $collectionStyle = self::nullIfEmpty($data['collection_style'] ?? null);
        $context = self::contextForCreateOption($header, $collectionStyle);

        $vendor = null;
        $productType = null;
        if ($header === HeaderStore::COLOR_METAFIELD) {
            $vendor = self::nullIfEmpty($data['vendor'] ?? null);
            $productType = self::nullIfEmpty($data['product_type'] ?? null);
        }

        $query = DropdownOption::query()
            ->where('header', $header)
            ->whereRaw('LOWER(value) = ?', [strtolower($value)]);

        if ($context['tag_primary'] !== null) {
            $query->where('collection_tag_primary', $context['tag_primary']);
        } else {
            $query->whereNull('collection_tag_primary');
        }

        if ($context['tag_secondary'] !== null) {
            $query->where('collection_tag_secondary', $context['tag_secondary']);
        } else {
            $query->whereNull('collection_tag_secondary');
        }

        if ($header === HeaderStore::COLOR_METAFIELD) {
            if ($vendor !== null) {
                $query->where('vendor', $vendor);
            } else {
                $query->whereNull('vendor');
            }
            if ($productType !== null) {
                $query->where('product_type', $productType);
            } else {
                $query->whereNull('product_type');
            }
        }

        $existing = $query->first();
        if ($existing) {
            if (!$existing->active) {
                $existing->update(['active' => true]);
            }
        } else {
            DropdownOption::create([
                'header' => $header,
                'value' => $value,
                'vendor' => $vendor,
                'product_type' => $productType,
                'collection_style' => $context['collection_style'],
                'collection_tag_primary' => $context['tag_primary'],
                'collection_tag_secondary' => $context['tag_secondary'],
                'active' => true,
                'sort_order' => 0,
            ]);
        }

        self::recalculateAllProductErrors();

        return $value;
    }

    private static function contextForCreateOption(string $header, ?string $collectionStyle): array
    {
        $contexts = self::applicableCollectionContexts($header);
        if (empty($contexts)) {
            return [
                'collection_style' => null,
                'tag_primary' => null,
                'tag_secondary' => null,
            ];
        }

        if ($collectionStyle !== null) {
            foreach ($contexts as $ctx) {
                if (strcasecmp((string) $ctx['collection_style'], $collectionStyle) === 0) {
                    return $ctx;
                }
            }
        }

        return $contexts[0];
    }

    private static function recalculateAllProductErrors(): void
    {
        $normalizer = app(Normalizer::class);
        Product::query()->chunkById(200, function ($products) use ($normalizer): void {
            foreach ($products as $product) {
                $normalizer->recalculateErrorsForProduct($product);
            }
        });
    }

    /**
     * @return array<int, array{collection_style:string,tag_primary:string,tag_secondary:?string}>
     */
    private static function collectionContexts(): array
    {
        return app(DropdownCollectionCatalog::class)->contexts();
    }

    /**
     * @return array<int, array{collection_style:string,tag_primary:string,tag_secondary:?string}>
     */
    private static function applicableCollectionContexts(string $header): array
    {
        $contexts = self::collectionContexts();

        $needle = match ($header) {
            HeaderStore::BRACELET_DESIGN => 'bracelet',
            'Necklace design (product.metafields.shopify.necklace-design)' => 'necklace',
            'Earring design (product.metafields.shopify.earring-design)' => 'earring',
            default => null,
        };

        if ($needle === null) {
            return $contexts;
        }

        return array_values(array_filter($contexts, function (array $ctx) use ($needle): bool {
            $haystack = strtolower(implode(' ', array_filter([
                $ctx['collection_style'] ?? '',
                $ctx['tag_primary'] ?? '',
                $ctx['tag_secondary'] ?? '',
            ])));

            return str_contains($haystack, $needle) || str_contains($haystack, $needle . 's');
        }));
    }

    private static function collectionOptions(): array
    {
        $collections = array_values(array_unique(array_filter(array_map(
            static fn (array $ctx): ?string => self::nullIfEmpty($ctx['collection_style'] ?? null),
            self::collectionContexts()
        ))));
        sort($collections);

        return empty($collections) ? [] : array_combine($collections, $collections);
    }

    /**
     * @return array<string, string>
     */
    private static function vendorOptionsForCollection(mixed $collection, mixed $currentValue = null): array
    {
        $expected = self::expectedVendorForCollection(is_string($collection) ? $collection : null);
        if ($expected !== null) {
            return self::withCurrentOption([$expected => $expected], $currentValue);
        }

        $options = Product::query()
            ->whereNotNull('vendor')
            ->where('vendor', '!=', '')
            ->distinct()
            ->orderBy('vendor')
            ->pluck('vendor', 'vendor')
            ->all();

        return self::withCurrentOption($options, $currentValue);
    }

    private static function collectionFromTags(?string $tags): ?string
    {
        if ($tags === null || trim($tags) === '') {
            return null;
        }

        $normalized = TagNormalizer::parseTokens($tags);
        if (empty($normalized)) {
            return null;
        }

        $tokenSet = array_map('strtolower', $normalized);
        foreach (self::collectionContexts() as $ctx) {
            $primary = strtolower((string) ($ctx['tag_primary'] ?? ''));
            $secondary = strtolower((string) ($ctx['tag_secondary'] ?? ''));
            if ($primary === '' || !in_array($primary, $tokenSet, true)) {
                continue;
            }
            if ($secondary !== '' && !in_array($secondary, $tokenSet, true)) {
                continue;
            }
            return (string) $ctx['collection_style'];
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private static function compactRichTextToolbarButtons(): array
    {
        return [
            'bold',
            'italic',
            'bulletList',
            'orderedList',
            'undo',
            'redo',
        ];
    }

    private static function collectionTags(?string $collection): array
    {
        $collection = ElevatedBasicsStackCatalog::sourceCollection($collection);
        if ($collection === null || trim($collection) === '') {
            return [];
        }

        foreach (self::collectionContexts() as $ctx) {
            if (strcasecmp((string) ($ctx['collection_style'] ?? ''), $collection) !== 0) {
                continue;
            }

            return array_values(array_filter([
                self::nullIfEmpty($ctx['tag_primary'] ?? null),
                self::nullIfEmpty($ctx['tag_secondary'] ?? null),
            ]));
        }

        return [];
    }

    private static function allCollectionTags(): array
    {
        $tags = [];
        foreach (self::collectionContexts() as $ctx) {
            $primary = self::nullIfEmpty($ctx['tag_primary'] ?? null);
            $secondary = self::nullIfEmpty($ctx['tag_secondary'] ?? null);
            if ($primary !== null) {
                $tags[] = $primary;
            }
            if ($secondary !== null) {
                $tags[] = $secondary;
            }
        }

        return array_values(array_unique($tags));
    }

    private static function expectedVendorForCollection(?string $collection): ?string
    {
        return app(DropdownCollectionCatalog::class)->vendorForCollection(
            ElevatedBasicsStackCatalog::sourceCollection($collection)
        );
    }

    private static function vendorSelectionHint(mixed $collection, mixed $vendor): ?HtmlString
    {
        $collectionName = is_string($collection) ? trim($collection) : '';
        if ($collectionName === '') {
            return null;
        }

        $expected = self::expectedVendorForCollection($collectionName);
        if ($expected === null) {
            return null;
        }

        $expected = ElevatedBasicsStackCatalog::displayName($expected) ?? $expected;
        $current = self::nullIfEmpty($vendor);
        if ($current !== null && !ElevatedBasicsStackCatalog::namesMatch($current, $expected)) {
            return null;
        }

        return new HtmlString('<span class="text-gray-600">Expected vendor: ' . e($expected) . '.</span>');
    }

    private static function vendorMatchesCollectionRule(mixed $collection): \Closure
    {
        $expected = self::expectedVendorForCollection(is_string($collection) ? $collection : null);
        $expected = ElevatedBasicsStackCatalog::displayName($expected) ?? $expected;

        return function (string $attribute, $value, $fail) use ($expected): void {
            if ($expected === null) {
                return;
            }

            $vendor = self::nullIfEmpty($value);
            if ($vendor === null) {
                $fail("Expected vendor: {$expected}.");
                return;
            }

            if (!ElevatedBasicsStackCatalog::namesMatch($vendor, $expected)) {
                $fail("Expected vendor: {$expected}.");
            }
        };
    }

    /**
     * @param array<string, string> $options
     */
    private static function withCurrentOption(array $options, mixed $currentValue): array
    {
        $current = trim((string) ($currentValue ?? ''));
        if ($current === '') {
            return $options;
        }

        if (!array_key_exists($current, $options)) {
            $options[$current] = $current;
            ksort($options);
        }

        return $options;
    }

    private static function syncBatchLabel(?string $batchId): string
    {
        $value = trim((string) $batchId);
        if ($value === '') {
            return '-';
        }

        return strtoupper(substr(str_replace('-', '', $value), 0, 8));
    }

    public static function applyLatestImageImportFilter(Builder $query): Builder
    {
        $latestBatchId = ShopifyImageImportBatch::latestCompletedId();
        if ($latestBatchId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('image_import_batch_id', $latestBatchId)
            ->where('image_import_status', 'updated');
    }

    private static function imageImportBatchLabel(mixed $batchId, ?ShopifyImageImportBatch $batch = null): string
    {
        $id = (int) ($batchId ?? 0);
        if ($id <= 0) {
            return '-';
        }

        $batch ??= ShopifyImageImportBatch::query()->find($id);
        $prefix = trim((string) ($batch?->s3_prefix ?? ''));
        $date = $batch?->completed_at ?? $batch?->created_at;
        $dateLabel = $date?->format('Y-m-d H:i');

        return trim('#' . $id . ($prefix !== '' ? " {$prefix}" : '') . ($dateLabel ? " ({$dateLabel})" : ''));
    }

    private static function normalizeTagList(mixed $value): array
    {
        if (is_array($value)) {
            $tokens = [];
            foreach ($value as $item) {
                $token = TagNormalizer::normalizeToken((string) $item);
                if ($token !== null) {
                    $tokens[] = $token;
                }
            }
            return array_values(array_unique($tokens));
        }

        return TagNormalizer::parseTokens(is_string($value) ? $value : '');
    }

    private static function filterTags(Get $get, ?string $vendor = null, ?string $productType = null): array
    {
        $collection = self::stateFromGet($get, 'collection_filter');
        if ($collection) {
            $tags = self::collectionTagsForBundleState(
                $collection,
                filter_var(self::stateFromGet($get, 'is_bundle'), FILTER_VALIDATE_BOOLEAN)
            );
            if (!empty($tags)) {
                return $tags;
            }
        }

        $rawTags = self::stateFromGet($get, 'tags');
        if (is_array($rawTags)) {
            $tokens = [];
            foreach ($rawTags as $value) {
                $token = TagNormalizer::normalizeToken((string) $value);
                if ($token !== null) {
                    $tokens[] = $token;
                }
            }
            return array_values(array_unique($tokens));
        }

        return TagNormalizer::parseTokens(is_string($rawTags) ? $rawTags : '');
    }

    /**
     * @return array<int, string>
     */
    private static function collectionTagsForBundleState(mixed $collection, bool $isBundle): array
    {
        $collectionName = is_string($collection) ? trim($collection) : '';
        if ($collectionName === '') {
            return [];
        }

        $tags = self::collectionTags($collectionName);
        if (!$isBundle && !TagNormalizer::containsBundleOrStackTag(implode(',', $tags))) {
            return $tags;
        }

        if (TagNormalizer::containsBundleOrStackTag(implode(',', $tags))) {
            $secondary = TagNormalizer::normalizeToken((string) ($tags[1] ?? ''));

            return self::tagsAfterProductTypeChange(array_values(array_filter(['bundles', $secondary])));
        }

        $primary = TagNormalizer::normalizeToken((string) ($tags[0] ?? ''));
        if ($primary === null) {
            return self::tagsAfterProductTypeChange($tags);
        }

        foreach (self::collectionContexts() as $context) {
            $candidatePrimary = TagNormalizer::normalizeToken((string) ($context['tag_primary'] ?? ''));
            $candidateSecondary = TagNormalizer::normalizeToken((string) ($context['tag_secondary'] ?? ''));

            if (
                $candidatePrimary === $primary
                && $candidateSecondary !== null
                && TagNormalizer::containsBundleOrStackTag($candidateSecondary)
            ) {
                return self::tagsAfterProductTypeChange(array_values(array_filter(['bundles', $candidateSecondary])));
            }
        }

        return self::tagsAfterProductTypeChange($tags);
    }

    /**
     * Stack and bundle products keep an accurate product type without the tags
     * that also place them in the main Bracelet or Necklace collections.
     *
     * @param array<int, string> $tags
     * @return array<int, string>
     */
    private static function tagsAfterProductTypeChange(array $tags): array
    {
        if (!TagNormalizer::containsBundleOrStackTag(implode(',', $tags))) {
            return array_values($tags);
        }

        return TagNormalizer::withoutGenericProductTypeTags($tags);
    }

    private static function showsDesignField(Get $get, string $header): bool
    {
        $tags = self::filterTags($get);
        $tagVisible = match ($header) {
            HeaderStore::BRACELET_DESIGN => in_array('bracelets', $tags, true),
            HeaderStore::NECKLACE_DESIGN => in_array('necklaces', $tags, true),
            HeaderStore::EARRING_DESIGN => in_array('earrings', $tags, true),
            default => false,
        };

        if ($tagVisible) {
            return true;
        }

        return TagNormalizer::containsBundleOrStackTag(implode(',', $tags))
            && HeaderStore::designHeaderForTypeAndTags(
                is_string($get('type')) ? $get('type') : null,
                $tags
            ) === $header;
    }

    private static function syncStackTagsAfterProductTypeChange(callable $set, Get $get): void
    {
        $tags = self::normalizeTagList($get('tags'));
        $next = self::tagsAfterProductTypeChange($tags);
        if ($next !== $tags) {
            $set('tags', $next);
        }
    }

    public static function applyNeedsTitleUpdateFilter(Builder $query): Builder
    {
        return $query
            ->whereNotNull('type')
            ->whereRaw("TRIM(type) != ''")
            ->where(function (Builder $sub): void {
                $sub->whereNull('title')
                    ->orWhereRaw("TRIM(title) = ''")
                    ->orWhere(function (Builder $missingMatch): void {
                        self::applyTitleTypeMissingQuery($missingMatch);
                    });
            });
    }

    public static function applyGoodTitleFilter(Builder $query): Builder
    {
        return $query
            ->whereNotNull('type')
            ->whereRaw("TRIM(type) != ''")
            ->whereNotNull('title')
            ->whereRaw("TRIM(title) != ''")
            ->where(function (Builder $sub): void {
                self::applyTitleTypeMatchesQuery($sub);
            });
    }

    private static function applyTitleTypeMatchesQuery(Builder $query): void
    {
        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('bracelet', 'bracelets')")
                ->where(function (Builder $title): void {
                    $title->whereRaw("LOWER(title) LIKE '%bracelet%'")
                        ->orWhereRaw("LOWER(title) LIKE '%bracelets%'");
                });
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('charm', 'charms')")
                ->where(function (Builder $title): void {
                    $title->whereRaw("LOWER(title) LIKE '%charm%'")
                        ->orWhereRaw("LOWER(title) LIKE '%charms%'");
                });
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('necklace', 'necklaces')")
                ->where(function (Builder $title): void {
                    $title->whereRaw("LOWER(title) LIKE '%necklace%'")
                        ->orWhereRaw("LOWER(title) LIKE '%necklaces%'");
                });
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('earring', 'earrings')")
                ->where(function (Builder $title): void {
                    $title->whereRaw("LOWER(title) LIKE '%earring%'")
                        ->orWhereRaw("LOWER(title) LIKE '%earrings%'");
                });
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('gift card', 'gift cards')")
                ->where(function (Builder $title): void {
                    $title->whereRaw("LOWER(title) LIKE '%gift card%'")
                        ->orWhereRaw("LOWER(title) LIKE '%gift cards%'");
                });
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) NOT IN ('bracelet', 'bracelets', 'charm', 'charms', 'necklace', 'necklaces', 'earring', 'earrings', 'gift card', 'gift cards')")
                ->whereRaw("LOWER(TRIM(title)) LIKE CONCAT('%', LOWER(TRIM(type)), '%')");
        });
    }

    private static function applyTitleTypeMissingQuery(Builder $query): void
    {
        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('bracelet', 'bracelets')")
                ->whereRaw("LOWER(title) NOT LIKE '%bracelet%'")
                ->whereRaw("LOWER(title) NOT LIKE '%bracelets%'");
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('charm', 'charms')")
                ->whereRaw("LOWER(title) NOT LIKE '%charm%'")
                ->whereRaw("LOWER(title) NOT LIKE '%charms%'");
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('necklace', 'necklaces')")
                ->whereRaw("LOWER(title) NOT LIKE '%necklace%'")
                ->whereRaw("LOWER(title) NOT LIKE '%necklaces%'");
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('earring', 'earrings')")
                ->whereRaw("LOWER(title) NOT LIKE '%earring%'")
                ->whereRaw("LOWER(title) NOT LIKE '%earrings%'");
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) IN ('gift card', 'gift cards')")
                ->whereRaw("LOWER(title) NOT LIKE '%gift card%'")
                ->whereRaw("LOWER(title) NOT LIKE '%gift cards%'");
        });

        $query->orWhere(function (Builder $sub): void {
            $sub->whereRaw("LOWER(TRIM(type)) NOT IN ('bracelet', 'bracelets', 'charm', 'charms', 'necklace', 'necklaces', 'earring', 'earrings', 'gift card', 'gift cards')")
                ->whereRaw("LOWER(TRIM(title)) NOT LIKE CONCAT('%', LOWER(TRIM(type)), '%')");
        });
    }

    private static function stateFromGet(Get $get, string $field): mixed
    {
        $paths = [
            $field,
            "../{$field}",
            "../../{$field}",
            "../../../{$field}",
            "../../../../{$field}",
            "data.{$field}",
            "../data.{$field}",
            "../../data.{$field}",
            "../../../data.{$field}",
            "../../../../data.{$field}",
        ];

        foreach ($paths as $path) {
            try {
                $value = $get($path);
            } catch (\Throwable $e) {
                continue;
            }

            if ($value !== null && !(is_string($value) && trim($value) === '')) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, Indicator>
     */
    private static function dateTimeRangeIndicators(array $data, string $fromField, string $toField, string $fromLabel, string $toLabel): array
    {
        $indicators = [];

        if (filled($data[$fromField] ?? null)) {
            $indicators[] = Indicator::make($fromLabel . ': ' . self::formatFilterDateTime($data[$fromField]))
                ->removeField($fromField);
        }

        if (filled($data[$toField] ?? null)) {
            $indicators[] = Indicator::make($toLabel . ': ' . self::formatFilterDateTime($data[$toField]))
                ->removeField($toField);
        }

        return $indicators;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int|string, string> $options
     * @return array<int, Indicator>
     */
    private static function singleValueIndicators(array $data, string $label, array $options = [], string $field = 'value'): array
    {
        $value = $data[$field] ?? null;

        if (!filled($value)) {
            return [];
        }

        return [
            Indicator::make($label . ': ' . ($options[$value] ?? (string) $value))
                ->removeField($field),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int|string, string> $options
     * @return array<int, Indicator>
     */
    private static function multiValueIndicators(array $data, string $label, array $options = [], string $field = 'values'): array
    {
        $values = $data[$field] ?? [];

        if (!is_array($values) || $values === []) {
            return [];
        }

        $labels = array_map(
            fn ($value): string => $options[$value] ?? (string) $value,
            array_values($values)
        );

        return [
            Indicator::make($label . ': ' . implode(', ', $labels))
                ->removeField($field),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, Indicator>
     */
    private static function ternaryValueIndicators(array $data, string $trueLabel, ?string $falseLabel = null, string $field = 'value'): array
    {
        $value = self::normalizeTernaryFilterValue($data[$field] ?? null);

        if ($value === null) {
            return [];
        }

        $label = $value ? $trueLabel : $falseLabel;

        if ($label === null) {
            return [];
        }

        return [
            Indicator::make($label)
                ->removeField($field),
        ];
    }

    private static function normalizeTernaryFilterValue(mixed $value): ?bool
    {
        return match (strtolower(trim((string) $value))) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };
    }

    private static function formatFilterDateTime(mixed $value): string
    {
        try {
            return Carbon::parse((string) $value)->format('Y-m-d H:i');
        } catch (\Throwable $e) {
            return (string) $value;
        }
    }

    private static function productComplementaryAuditStatusLabel(Product $record): string
    {
        $audit = $record->complementaryProductsAudit;

        if (!$audit instanceof ShopifyAudit) {
            return 'Not Checked';
        }

        return $audit->status === ShopifyAudit::STATUS_HEALTHY ? 'Healthy' : 'Needs Audit';
    }

    private static function productComplementaryAuditStatusColor(Product $record): string
    {
        $audit = $record->complementaryProductsAudit;

        if (!$audit instanceof ShopifyAudit) {
            return 'gray';
        }

        return $audit->status === ShopifyAudit::STATUS_HEALTHY ? 'success' : 'danger';
    }

    private static function productComplementaryAuditIssuesSummary(Product $record): string
    {
        return self::complementaryAuditIssuesSummaryFromDetails(
            $record->complementaryProductsAudit?->details
        );
    }

    private static function complementaryAuditIssuesSummaryFromDetails(mixed $details): string
    {
        if (!is_array($details)) {
            return 'None';
        }

        $parts = [];

        foreach (($details['local_ineligible'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $label = trim((string) ($item['title'] ?? '')) ?: trim((string) ($item['handle'] ?? ''));
            $reason = trim((string) ($item['reason'] ?? ''));
            if ($label !== '') {
                $parts[] = 'Local ref invalid on Shopify: ' . $label . ($reason !== '' ? ' (' . $reason . ')' : '');
            }
        }

        foreach (($details['shopify_ineligible'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $label = trim((string) ($item['title'] ?? '')) ?: trim((string) ($item['handle'] ?? ''));
            $reason = trim((string) ($item['reason'] ?? ''));
            if ($label !== '') {
                $parts[] = 'Shopify ref invalid: ' . $label . ($reason !== '' ? ' (' . $reason . ')' : '');
            }
        }

        foreach (($details['shopify_missing_local'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $label = trim((string) ($item['title'] ?? '')) ?: trim((string) ($item['handle'] ?? ''));
            if ($label !== '') {
                $parts[] = 'Shopify ref missing from local list: ' . $label;
            }
        }

        return $parts !== [] ? implode(' | ', $parts) : 'None';
    }
}
