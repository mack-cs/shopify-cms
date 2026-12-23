<?php

namespace App\Services;

use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StyleProfile;
use App\Models\Variant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Csv\Reader;

final class NewProductDraftCsvImporter
{
    /** @var array<string, string>|null */
    private ?array $productReferenceLookup = null;

    /** @var array<string, string>|null */
    private ?array $csvProductReferenceLookup = null;

    /**
     * @return array{
     *   total:int,
     *   created:int,
     *   updated:int,
     *   seo_drafts_upserted:int,
     *   skipped_pending_approval:int,
     *   pending_approval_handles:array<int,string>,
     *   skipped_missing_handle:int,
     *   skipped_duplicate_sku:int,
     *   skipped_reference_validation:int,
     *   failed_skus:array<int,string>,
     *   resolved_product_references:int,
     *   unresolved_product_references:int,
     *   import_issues:array<int,string>,
     *   protected_conflict_count:int,
     *   protected_conflicts:array<int,string>,
     *   invalid_seo_count:int,
     *   invalid_seo_rows:int,
     *   seo_corrections:array<int,string>,
     *   prepopulation_applied:int,
     *   prepopulation_unmatched:int,
     *   pricing_batch:?string
     * }
     */
    public function importFromPath(string $absolutePath, bool $unlistedLaunch = false): array
    {
        $csv = Reader::createFromPath($absolutePath);
        $csv->setHeaderOffset(0);
        $headers = array_map($this->normalizeHeader(...), $csv->getHeader());
        if (count(array_keys($headers, 'lip', true)) > 1) {
            throw ValidationException::withMessages(['file' => 'The CSV contains more than one LIP column.']);
        }

        $uvpOnly = ! $unlistedLaunch
            && in_array('sku', $headers, true)
            && array_intersect(['uvp', 'uvp short paragraph'], $headers) !== []
            && array_diff($headers, ['sku', 'handle', 'uvp', 'uvp short paragraph', 'product', 'live link', 'lip']) === [];

        $draftMap = [
            'draft id' => 'draft_id',
            'new product draft id' => 'draft_id',
            'handle' => 'handle',
            'batch' => 'batch',
            'shopify id' => 'shopify_id',
            'product shopify id' => 'shopify_id',
            'sku' => 'sku',
            'lip' => 'lifestyle_image_position',
            'title' => 'title',
            'name' => 'title',
            'product name' => 'title',
            'description' => 'body_html',
            'description html' => 'body_html',
            'body html' => 'body_html',
            'vendor' => 'vendor',
            'tags' => 'tags',
            'additional tag' => 'additional_tags',
            'additional tags' => 'additional_tags',
            'engraved options' => 'engraved_options',
            'lr engraved options' => 'engraved_options',
            'engraved option' => 'engraved_options',
            'collection' => 'collection_prepopulation',
            'collection tag' => 'collection_prepopulation',
            'collection tags' => 'collection_prepopulation',
            'collection handle' => 'collection_prepopulation',
            'prepopulation collection' => 'collection_prepopulation',
            'product type' => 'type',
            'type' => 'type',
            'product category' => 'product_category',
            'google product category' => 'google_product_category',
            'status' => 'status',
            'published' => 'published',
            'colors' => 'color_string',
            'color' => 'color_string',
            'price' => 'variant_price',
            'compare at price' => 'variant_compare_at_price',
            'compare-at price' => 'variant_compare_at_price',
            'compare at price stricked out price' => 'variant_compare_at_price',
            'inventory' => 'variant_inventory_qty',
            'inventory available in stock' => 'variant_inventory_qty',
            'variant inventory qty' => 'variant_inventory_qty',
            'weight' => 'variant_weight',
            'variant weight' => 'variant_weight',
            'variant grams' => 'variant_weight',
            'weight unit' => 'variant_weight_unit',
            'variant weight unit' => 'variant_weight_unit',
            'variant inventory policy' => 'variant_inventory_policy',
            'variant fulfillment service' => 'variant_fulfillment_service',
            'material cost' => 'material_cost',
            'material cost use 19 00 not 19 00' => 'material_cost',
            'jewelry material' => 'jewelry_material',
            'jewelry materials' => 'jewelry_material',
            'jewellery material' => 'jewelry_material',
            'jewellery materials' => 'jewelry_material',
            'product materials' => 'product_materials',
            'propduct materials' => 'product_materials',
            'propduct materials new metafield' => 'product_materials',
            'product materials new metafield' => 'product_materials',
            'materials and dimensions' => 'materials_and_dimensions',
            'product design' => 'product_design',
            'product design beaded' => 'product_design',
            'metal' => 'metal',
            'pattern category' => 'colour_style',
            'color style' => 'colour_style',
            'colour style' => 'colour_style',
            'colour style solid multicolor' => 'colour_style',
            'size' => 'size',
            'siblings collection name' => 'siblings_collection_name',
            'sibling collection' => 'sibling_collection',
            'shop your vibe' => 'shop_your_vibe_tags',
            'shop your vibe tag' => 'shop_your_vibe_tags',
            'shop your vibe tags' => 'shop_your_vibe_tags',
            'siblings tag' => 'sibling_collection',
            'uvp' => 'uvp_short_paragraph',
            'uvp short paragraph' => 'uvp_short_paragraph',
            'bead colour finish' => 'bead_colour_finish',
            'bead color finish' => 'bead_colour_finish',
            'complementary products' => 'complementary_products',
            'complementary products finish the set and get one free' => 'complementary_products',
            'complementary products handles' => 'complementary_products',
            'complementary product handles' => 'complementary_products',
            'complementary product skus' => 'complementary_product_skus',
            'complementary products skus' => 'complementary_product_skus',
            'complementary skus' => 'complementary_product_skus',
            'associated products' => 'associated_products',
            'associated product handles' => 'associated_products',
            'associated products handles' => 'associated_products',
            'associated product skus' => 'associated_product_skus',
            'associated products skus' => 'associated_product_skus',
            'associated skus' => 'associated_product_skus',
            'bundle products' => 'associated_products',
            'bundle product handles' => 'associated_products',
            'bundle product skus' => 'associated_product_skus',
            'component products' => 'associated_products',
            'component product handles' => 'associated_products',
            'component product skus' => 'associated_product_skus',
            'stack products' => 'associated_products',
            'stack product handles' => 'associated_products',
            'stack product skus' => 'associated_product_skus',
        ];

        $seoDraftMap = [
            'style' => 'style_type',
            'style materials' => 'materials',
            'style components' => 'components',
            'materials' => 'materials',
            'components' => 'components',
            'colour prompt' => 'colour_prompt',
            'color prompt' => 'colour_prompt',
            'draft title' => 'draft_title',
            'draft description' => 'draft_description',
            'seo title' => 'draft_seo_title',
            'seo title 60 chars' => 'draft_seo_title',
            'seo title 70 chars' => 'draft_seo_title',
            'seo description 160 chars' => 'draft_seo_description',
            'seo description' => 'draft_seo_description',
            'draft image alt text' => 'draft_image_alt_text',
            'image alt text 125 chars' => 'draft_image_alt_text',
            'image alt text' => 'draft_image_alt_text',
        ];

        $total = 0;
        $created = 0;
        $updated = 0;
        $seoDraftsUpserted = 0;
        $skippedPendingApproval = 0;
        $pendingApprovalHandles = [];
        $skippedMissingHandle = 0;
        $skippedDuplicateSku = 0;
        $skippedReferenceValidation = 0;
        $failedSkus = [];
        $resolvedProductReferences = 0;
        $unresolvedProductReferences = 0;
        $importIssues = [];
        $protectedConflicts = [];
        $invalidSeoCount = 0;
        $invalidSeoRows = [];
        $seoCorrections = [];
        $prepopulationApplied = 0;
        $prepopulationUnmatched = 0;
        $pricingFields = ['variant_price', 'variant_compare_at_price', 'material_cost'];
        $pricingImport = false;

        foreach ($csv->getHeader() as $header) {
            $field = $draftMap[$this->normalizeHeader((string) $header)] ?? null;
            if (in_array($field, $pricingFields, true)) {
                $pricingImport = true;
                break;
            }
        }

        $pricingBatch = $pricingImport ? 'import_batch_'.now()->format('Y_m_d_His') : null;
        $this->csvProductReferenceLookup = $this->csvProductReferenceLookup($csv, $draftMap);
        $records = iterator_to_array($csv->getRecords());
        $membershipBoundary = app(StackSynchronizationBoundary::class)->acquireForStacks(
            $this->stackIdsForCsvRecords($records, $draftMap)
        );

        try {
        DB::transaction(function () use (
            $records,
            $draftMap,
            $seoDraftMap,
            &$total,
            &$created,
            &$updated,
            &$seoDraftsUpserted,
            &$skippedPendingApproval,
            &$pendingApprovalHandles,
            &$skippedMissingHandle,
            &$skippedDuplicateSku,
            &$skippedReferenceValidation,
            &$failedSkus,
            &$resolvedProductReferences,
            &$unresolvedProductReferences,
            &$importIssues,
            &$protectedConflicts,
            &$invalidSeoCount,
            &$invalidSeoRows,
            &$seoCorrections,
            &$prepopulationApplied,
            &$prepopulationUnmatched,
            $pricingBatch,
            $unlistedLaunch,
            $uvpOnly
        ): void {
            foreach ($records as $rowOffset => $row) {
                $total++;

                $data = [];
                $seoDraftData = [];
                $payload = [];
                $styleEditInputs = [];
                $styleEditHeader = null;
                $owner = null;

                foreach ($row as $header => $value) {
                    $normalized = $this->normalizeHeader((string) $header);
                    $value = trim((string) $value);
                    $field = $draftMap[$normalized] ?? null;
                    if (StyleEditSelection::enabled() && (in_array($normalized, ['shop the style edit', 'shop the style'], true) || $field === 'shop_your_vibe_tags')) {
                        $styleEditHeader ??= trim((string) $header);
                        if ($value !== '') {
                            $styleEditInputs[] = $value;
                        }

                        continue;
                    }
                    if ($field) {
                        $authoritativeNullable = in_array($field, [
                            'variant_price',
                            'variant_compare_at_price',
                        ], true);

                        if ($value === '' && ! $authoritativeNullable) {
                            continue;
                        }

                        if ($field === 'material_cost' && $value !== '') {
                            $value = $this->normalizeNumeric($value);
                        }
                        if ($field === 'lifestyle_image_position') {
                            $validator = Validator::make([$field => $value], [$field => NewProductDraft::LIFESTYLE_IMAGE_POSITION_RULES]);
                            if ($validator->fails()) {
                                throw ValidationException::withMessages([
                                    'file' => 'Row '.($total + 1).': LIP must be a whole number from 1 to 4294967295.',
                                ]);
                            }
                            $value = (int) $value;
                        }

                        $data[$field] = $value === '' ? null : $value;
                    } elseif (isset($seoDraftMap[$normalized])) {
                        if ($value === '') {
                            continue;
                        }
                        $seoDraftData[$seoDraftMap[$normalized]] = $value;
                    } else {
                        if ($value === '') {
                            continue;
                        }
                        $payload[$header] = $value;
                    }
                }

                if ($uvpOnly) {
                    $sku = $data['sku'] ?? '';
                    $handle = $data['handle'] ?? '';
                    $uvp = $data['uvp_short_paragraph'] ?? '';
                    $matches = NewProductDraft::query()->whereRaw('LOWER(TRIM(sku)) = ?', [strtolower($sku)])
                        ->orderBy('id')->limit(2)->lockForUpdate()->get();
                    $draft = $matches->first();
                    if ($matches->count() > 1) {
                        $skippedDuplicateSku++;
                        $this->recordFailedSku($failedSkus, $sku);
                        $importIssues[] = $this->importRowLabel($total + 1, $sku, $handle, null).': this SKU matches more than one draft, so the row was not imported.';
                    } elseif ($sku === '' || $uvp === '' || ! $draft || ($handle !== '' && strcasecmp($handle, (string) $draft->handle) !== 0)) {
                        $skippedReferenceValidation++;
                        $this->recordFailedSku($failedSkus, $sku);
                        $importIssues[] = $this->importRowLabel($total + 1, $sku, $handle, null).': '.$this->uvpImportFailureReason($sku, $uvp, $draft, $handle).' The row was not imported.';
                    } elseif ($draft->isPendingApproval()) {
                        $skippedPendingApproval++;
                        $pendingApprovalHandles[] = $draft->handle ?: $sku;
                        $importIssues[] = $this->importRowLabel($total + 1, $sku, $draft->handle, $draft->title).': approval is still pending, so the row was not imported. Withdraw approval first if you still want to update it.';
                    } else {
                        if (isset($data['lifestyle_image_position'])) {
                            $this->ensureLifestylePositionEditUnlocked($draft, $total + 1);
                            NewProductDraft::query()->whereKey($draft->id)
                                ->update(['lifestyle_image_position' => $data['lifestyle_image_position']]);
                        }
                        if ($draft->uvp_short_paragraph !== $uvp) {
                            NewProductDraft::withoutEvents(fn () => $draft->update([
                                'uvp_short_paragraph' => $uvp,
                                'approval_version' => ((int) ($draft->approval_version ?? 1)) + 1,
                            ]));
                            $this->syncImportedDraftToProduct($draft, ['uvp_short_paragraph' => $uvp], []);
                        }
                        $updated++;
                    }

                    continue;
                }

                $data = $this->applyImportedTypeCategoryMapping($data);
                [$data, $appliedCollectionRule] = $this->applyCollectionPrepopulation($data);
                $data = $this->mergeImportedTagSources($data);
                [$data, $additionalTags] = $this->pullAdditionalTags($data);
                $engravedRaw = array_key_exists('engraved_options', $data) ? $data['engraved_options'] : null;
                $engravedColumnPresent = array_key_exists('engraved_options', $data);
                unset($data['engraved_options']);
                if ($appliedCollectionRule === true) {
                    $prepopulationApplied++;
                } elseif ($appliedCollectionRule === false) {
                    $prepopulationUnmatched++;
                }

                unset($data['draft_id']);
                unset($data['collection_prepopulation']);

                $handle = $data['handle'] ?? null;
                $shopifyId = $data['shopify_id'] ?? null;
                $sku = $data['sku'] ?? null;

                $draft = $this->findDraftForImport($sku, $shopifyId, $handle);
                $skuOwnerProductIds = $this->productIdsForSku(is_string($sku) ? $sku : null);

                if (! $draft && count($skuOwnerProductIds) === 1) {
                    $owner = Product::query()->find($skuOwnerProductIds[0]);
                    if ($owner instanceof Product) {
                        $draft = $this->findDraftForLinkedProduct($owner);
                        if (! $draft) {
                            if (empty($data['handle']) && trim((string) $owner->handle) !== '') {
                                $data['handle'] = $owner->handle;
                                $handle = $owner->handle;
                            }
                            if (empty($data['shopify_id']) && trim((string) $owner->shopify_id) !== '') {
                                $data['shopify_id'] = $owner->shopify_id;
                                $shopifyId = $owner->shopify_id;
                            }
                            if (! array_key_exists('title', $data) && trim((string) $owner->title) !== '') {
                                $data['title'] = $owner->title;
                            }
                        }
                    }
                }

                if ($draft) {
                    if (isset($data['lifestyle_image_position'])) {
                        $draft = NewProductDraft::query()->lockForUpdate()->findOrFail($draft->id);
                    }
                    foreach ($this->protectedFieldConflicts($draft, $data) as $conflict) {
                        $protectedConflicts[] = $conflict;
                    }

                    unset($data['handle']);
                    $handle = trim((string) ($draft->handle ?? '')) ?: null;

                    if (count($skuOwnerProductIds) === 1) {
                        $owner = Product::query()->find($skuOwnerProductIds[0]);
                        if ($owner instanceof Product) {
                            if ($handle === null && trim((string) $owner->handle) !== '') {
                                $draft->handle = $owner->handle;
                                $handle = $owner->handle;
                            }
                            if (trim((string) ($draft->shopify_id ?? '')) === '' && trim((string) $owner->shopify_id) !== '') {
                                $draft->shopify_id = $owner->shopify_id;
                            }
                        }
                    }

                    if ($pricingBatch !== null) {
                        $data['batch'] = $pricingBatch;
                    }
                }

                if ($draft && empty($handle)) {
                    $handle = trim((string) ($draft->handle ?? '')) ?: null;
                }

                if (! $sku && ! $draft) {
                    $skippedMissingHandle++;
                    $importIssues[] = $this->importRowLabel($total + 1, $sku, $handle, $data['title'] ?? null).': the row has no SKU and no matching draft, so it was not imported.';

                    continue;
                }

                if ($draft instanceof NewProductDraft && $draft->isPendingApproval()) {
                    $skippedPendingApproval++;
                    $pendingApprovalHandles[] = trim((string) ($draft->handle ?: $draft->title ?: $draft->shopify_id ?: 'Draft #'.$draft->id));
                    $this->recordFailedSku($failedSkus, is_string($sku) ? $sku : null);
                    $importIssues[] = $this->importRowLabel($total + 1, $sku ?: $draft->sku, $draft->handle, $draft->title).': approval is still pending, so the row was not imported. Withdraw approval first if you still want to update it.';

                    continue;
                }

                if ($draft && isset($data['lifestyle_image_position'])) {
                    $this->ensureLifestylePositionEditUnlocked($draft, $total + 1);
                }

                if (! $draft) {
                    $payload = $this->applyDefaultExtraShopifyPayload($payload);
                }

                if (array_key_exists('complementary_products', $data) || array_key_exists('complementary_product_skus', $data)) {
                    [$data['complementary_products'], $resolvedCount, $unresolved] = $this->normalizeProductReferenceField(
                        $data['complementary_products'] ?? null,
                        $data['complementary_product_skus'] ?? null
                    );
                    $resolvedProductReferences += $resolvedCount;
                    $unresolvedProductReferences += count($unresolved);
                    foreach ($unresolved as $issue) {
                        $importIssues[] = $this->importRowLabel($total + 1, $sku, $handle, $data['title'] ?? null).': complementary product "'.$issue['token'].'" '.$issue['reason'].'. The row was saved, and that link was kept as entered.';
                    }
                }
                unset($data['complementary_product_skus']);

                if (array_key_exists('associated_products', $data) || array_key_exists('associated_product_skus', $data)) {
                    [$data['bundle_product_ids'], $resolvedCount, $unresolved] = $this->normalizeAssociatedProductField(
                        $data['associated_products'] ?? null,
                        $data['associated_product_skus'] ?? null
                    );
                    $resolvedProductReferences += $resolvedCount;
                    $unresolvedProductReferences += count($unresolved);
                    foreach ($unresolved as $issue) {
                        $importIssues[] = $this->importRowLabel($total + 1, $sku, $handle, $data['title'] ?? null).': associated product "'.$issue['token'].'" '.$issue['reason'].'. The row was saved, and that associated product was left out.';
                    }
                }
                unset($data['associated_products'], $data['associated_product_skus']);

                $referenceFailure = $this->productReferenceRuleFailure($data);
                if ($referenceFailure !== null) {
                    $skippedReferenceValidation++;
                    $this->recordFailedSku($failedSkus, is_string($sku) ? $sku : null);
                    $importIssues[] = $this->importRowLabel($total + 1, $sku, $handle, $data['title'] ?? null).': '.$referenceFailure.'. The row was not imported.';

                    continue;
                }

                if ($sku) {
                    $normalizedSku = strtolower(trim((string) $sku));
                    $draftQuery = NewProductDraft::query()
                        ->whereRaw('LOWER(TRIM(sku)) = ?', [$normalizedSku]);
                    if ($draft) {
                        $draftQuery->whereKeyNot($draft->getKey());
                    } elseif ($handle) {
                        $draftQuery->where('handle', '!=', $handle);
                    }

                    $variantQuery = Variant::query()
                        ->whereRaw('LOWER(TRIM(sku)) = ?', [$normalizedSku]);
                    $linkedProductId = $draft ? $this->linkedProductId($draft) : null;
                    if ($linkedProductId === null && count($skuOwnerProductIds) === 1) {
                        $linkedProductId = $skuOwnerProductIds[0];
                    }
                    if ($linkedProductId !== null) {
                        $variantQuery->where('product_id', '!=', $linkedProductId);
                    }

                    if ($draftQuery->exists() || $variantQuery->exists()) {
                        $skippedDuplicateSku++;
                        $this->recordFailedSku($failedSkus, is_string($sku) ? $sku : null);
                        $importIssues[] = $this->importRowLabel($total + 1, $sku, $handle, $data['title'] ?? null).': this SKU already belongs to another draft or product, so the row was not imported.';

                        continue;
                    }
                }

                $resolvedGid = filled($data['shopify_id'] ?? null)
                    ? (string) $data['shopify_id']
                    : $draft?->shopify_id;
                if ($appliedCollectionRule === true) {
                    $data['tags'] = TagNormalizer::normalizeFromArray(app(NewInTagService::class)->tagsForNewProduct(
                        TagNormalizer::parseTokens($data['tags'] ?? null),
                        $data['type'] ?? null,
                        $data['title'] ?? null,
                        productGid: $resolvedGid,
                    ));
                } elseif (array_key_exists('tags', $data) && filled($resolvedGid)) {
                    $data['tags'] = TagNormalizer::normalizeFromArray(app(NewInTagExpirationService::class)->filterLocalAssignmentTags(
                        TagNormalizer::parseTokens($data['tags']),
                        productGid: $resolvedGid,
                    ));
                }

                $seoReference = trim((string) ($sku ?: $handle ?: 'unknown product'));
                $skuOnlyCreate = ! $draft
                    && filled($sku)
                    && blank($data['title'] ?? null)
                    && blank($handle);
                if (StyleEditSelection::enabled() && (! $draft || $styleEditInputs !== []) && ! ($skuOnlyCreate && $styleEditInputs === [])) {
                    $looks = app(StyleEditSelection::class);
                    $rowLabel = 'Row '.($rowOffset + 1)." ({$seoReference})";
                    if ($styleEditInputs === []) {
                        $instruction = $styleEditHeader === null
                            ? 'Add the "'.StyleEditSelection::HEADER.'" column and fill it in.'
                            : "Fill in the blank \"{$styleEditHeader}\" cell.";

                        $none = StyleEditSelection::NONE;
                        throw $looks->invalid("{$rowLabel}. {$instruction} Enter a valid Shop Your Vibe look or \"{$none}\" if none applies.");
                    }

                    try {
                        $selection = $looks->validate($styleEditInputs[0]);
                        foreach (array_slice($styleEditInputs, 1) as $alternate) {
                            if ($looks->validate($alternate) !== $selection) {
                                throw $looks->invalid('Conflicting Style Edit columns.');
                            }
                        }
                    } catch (ValidationException $exception) {
                        throw $looks->invalid("{$rowLabel}, \"{$styleEditHeader}\". ".collect($exception->errors())->flatten()->first());
                    }
                    $existing = $draft?->tags ?? $owner->tags ?? null;
                    $data['tags'] = $looks->apply([
                        ...TagNormalizer::parseTokens($existing),
                        ...TagNormalizer::parseTokens($data['tags'] ?? null),
                    ], $selection);
                    $payload[StyleEditSelection::KEY] = $looks->decision($selection, $draft, $existing);
                } elseif (StyleEditSelection::enabled() && array_key_exists('tags', $data)) {
                    $data['tags'] = app(StyleEditSelection::class)->apply(
                        [
                            ...TagNormalizer::parseTokens($draft?->tags),
                            ...TagNormalizer::parseTokens($data['tags'] ?? null),
                        ],
                        StyleEditSelection::looks($draft?->tags)
                    );
                }
                $data = $this->appendAdditionalTags($data, $additionalTags, $draft instanceof NewProductDraft ? $draft : null);
                try {
                    [$engravedOptions, $engravedProvided] = $this->resolveImportedEngravedOptions(
                        $engravedColumnPresent,
                        $engravedRaw,
                        $draft instanceof NewProductDraft ? $draft : null
                    );
                } catch (ValidationException $exception) {
                    throw app(EngravedOptionSelection::class)->invalid(
                        'Row '.($rowOffset + 1)." ({$seoReference}). ".collect($exception->errors())->flatten()->first()
                    );
                }
                $data = $this->applyImportedEngravedOptions($data, $engravedOptions, $engravedProvided, $draft instanceof NewProductDraft ? $draft : null);
                $data = $this->mergePersistentDraftTags($data, $draft instanceof NewProductDraft ? $draft : null, $additionalTags);
                $seoRules = [
                    'draft_seo_title' => [
                        'label' => 'SEO title',
                        'min' => 20,
                        'max' => StyleProfile::SEO_TITLE_RECOMMENDED_MAX,
                    ],
                    'draft_seo_description' => [
                        'label' => 'SEO description',
                        'min' => StyleProfile::SEO_DESCRIPTION_RECOMMENDED_MIN,
                        'max' => StyleProfile::SEO_DESCRIPTION_RECOMMENDED_MAX,
                    ],
                ];

                foreach ($seoRules as $field => $rule) {
                    if (! array_key_exists($field, $seoDraftData)) {
                        continue;
                    }

                    if ($unlistedLaunch) {
                        continue;
                    }

                    $length = StyleProfile::trimmedLength($seoDraftData[$field]);
                    if ($length >= $rule['min'] && $length <= $rule['max']) {
                        continue;
                    }

                    unset($seoDraftData[$field]);
                    $invalidSeoCount++;
                    $invalidSeoRows[$total] = true;
                    $seoCorrections[] = 'Row '.($total + 1)." ({$seoReference}): {$rule['label']} is {$length} characters; required {$rule['min']}-{$rule['max']}.";
                }

                $priceOverrides = array_values(array_unique(array_merge(
                    (array) ($draft?->payload['_csv_price_overrides'] ?? []),
                    array_keys(array_intersect_key($data, array_flip(['variant_price', 'variant_compare_at_price'])))
                )));
                if ($priceOverrides !== []) {
                    $payload['_csv_price_overrides'] = $priceOverrides;
                }

                if ($unlistedLaunch) {
                    $data['unlisted_launch'] = true;
                    $data['status'] = 'unlisted';
                    $data['published'] = 'false';
                }

                if ($draft) {
                    $mergedPayload = array_merge($draft->payload ?? [], $payload);
                    $draft->fill($data);
                    if ($payload !== []) {
                        $draft->payload = $mergedPayload;
                    }
                    if (isset($data['lifestyle_image_position']) && array_diff(array_keys($draft->getDirty()), ['lifestyle_image_position']) === []) {
                        if ($draft->isDirty('lifestyle_image_position')) {
                            NewProductDraft::query()->whereKey($draft->id)
                                ->update(['lifestyle_image_position' => $draft->lifestyle_image_position]);
                        }
                    } elseif (! StyleEditSelection::enabled() || $draft->isDirty()) {
                        $draft->save();
                        $draft->touch();
                        $this->syncImportedDraftToProduct($draft, $data, $payload);
                    }
                    $updated++;
                } else {
                    $data['payload'] = $payload ?: null;
                    $data['created_by'] = Auth::id();
                    $data['variant_inventory_policy'] = $data['variant_inventory_policy'] ?? 'deny';
                    $data['variant_fulfillment_service'] = $data['variant_fulfillment_service'] ?? 'manual';
                    $data['batch'] = $data['batch'] ?? ('batch'.now()->format('Ymd'));
                    $data['origin'] = $data['origin'] ?? NewProductDraft::ORIGIN_DRAFT_TOOL;

                    $draft = NewProductDraft::create($data);
                    $this->syncImportedDraftToProduct($draft, $data, $payload);
                    $created++;
                }

                if (! empty($seoDraftData)) {
                    $resolvedSku = trim((string) ($data['sku'] ?? $draft?->sku ?? $sku ?? ''));
                    $resolvedHandle = trim((string) ($handle ?: $draft?->handle ?: '')) ?: null;
                    $inferredHandle = $resolvedHandle
                        ?: (trim((string) ($data['title'] ?? $draft?->title ?? '')) !== ''
                            ? Str::slug((string) ($data['title'] ?? $draft?->title))
                            : null);

                    $product = $this->productForSeoDraft($resolvedSku, $resolvedHandle);
                    $styleProfile = $this->styleProfileForSeoDraft($resolvedSku, $resolvedHandle);
                    $styleProfileHandle = $resolvedHandle
                        ?: trim((string) ($product?->handle ?? ''))
                        ?: $inferredHandle;
                    $styleProfileSku = trim((string) (
                        $styleProfile?->sku
                        ?? $resolvedSku
                        ?? $product?->variants()->orderBy('id')->value('sku')
                        ?? $styleProfileHandle
                    ));

                    if ($styleProfileSku === '' || trim((string) $styleProfileHandle) === '') {
                        continue;
                    }

                    $styleProfileData = array_merge($seoDraftData, [
                        'handle' => $styleProfileHandle,
                        'product_id' => $product?->id,
                        'sku' => $styleProfileSku,
                    ]);

                    if ($styleProfile) {
                        $styleProfile->update($styleProfileData);
                    } else {
                        StyleProfile::create($styleProfileData);
                    }

                    if ($draft) {
                        $draft->touch();
                    }

                    $seoDraftsUpserted++;
                }
            }
        });
        } finally {
            $membershipBoundary->release();
        }

        return [
            'total' => $total,
            'created' => $created,
            'updated' => $updated,
            'seo_drafts_upserted' => $seoDraftsUpserted,
            'skipped_pending_approval' => $skippedPendingApproval,
            'pending_approval_handles' => array_values(array_unique(array_filter($pendingApprovalHandles))),
            'skipped_missing_handle' => $skippedMissingHandle,
            'skipped_duplicate_sku' => $skippedDuplicateSku,
            'skipped_reference_validation' => $skippedReferenceValidation,
            'failed_skus' => array_values(array_unique($failedSkus)),
            'resolved_product_references' => $resolvedProductReferences,
            'unresolved_product_references' => $unresolvedProductReferences,
            'import_issues' => array_values(array_unique(array_merge(
                $importIssues,
                array_map(
                    static fn (string $conflict): string => $conflict.'. The handle was not changed.',
                    array_values(array_unique($protectedConflicts)),
                ),
                $seoCorrections,
            ))),
            'protected_conflict_count' => count($protectedConflicts),
            'protected_conflicts' => array_values(array_unique($protectedConflicts)),
            'invalid_seo_count' => $invalidSeoCount,
            'invalid_seo_rows' => count($invalidSeoRows),
            'seo_corrections' => $seoCorrections,
            'prepopulation_applied' => $prepopulationApplied,
            'prepopulation_unmatched' => $prepopulationUnmatched,
            'pricing_batch' => $pricingBatch,
        ];
    }

    /**
     * @param  array<int, string>  $failedSkus
     */
    private function recordFailedSku(array &$failedSkus, ?string $sku): void
    {
        $sku = trim((string) $sku);
        if ($sku === '') {
            return;
        }

        $failedSkus[] = $sku;
    }

    /**
     * Shop Your Vibe and sibling collection are supplied as their own columns.
     * Their values are also membership tags, so add them to the product tags.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mergeImportedTagSources(array $data): array
    {
        $supplemental = [];

        if (array_key_exists('shop_your_vibe_tags', $data)) {
            $supplemental = array_merge(
                $supplemental,
                TagNormalizer::parseTokens(is_string($data['shop_your_vibe_tags']) ? $data['shop_your_vibe_tags'] : null)
            );
            unset($data['shop_your_vibe_tags']);
        }

        $sibling = trim((string) ($data['sibling_collection'] ?? ''));
        if (
            $sibling !== ''
            && strcasecmp($sibling, 'no sibling collection') !== 0
            && $sibling !== NewProductDraft::NO_SIBLING_COLLECTION
        ) {
            $supplemental = array_merge($supplemental, TagNormalizer::parseTokens($sibling));
        }

        if ($supplemental === []) {
            return $data;
        }

        $data['tags'] = TagNormalizer::normalizeFromArray(array_merge(
            TagNormalizer::parseTokens(is_string($data['tags'] ?? null) ? $data['tags'] : null),
            $supplemental
        ));

        return $data;
    }

    /**
     * The Additional Tags column is import-only. Its values are appended to the
     * tags field after generated tags are assigned. A blank cell is ignored so a
     * later import does not remove tags already stored on the draft.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: array<int, string>}
     */
    private function pullAdditionalTags(array $data): array
    {
        if (! array_key_exists('additional_tags', $data)) {
            return [$data, []];
        }

        $normalized = TagNormalizer::normalizeString(
            is_string($data['additional_tags']) ? $data['additional_tags'] : null
        );
        unset($data['additional_tags']);

        return [$data, TagNormalizer::parseTokens($normalized)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $additionalTags
     * @return array<string, mixed>
     */
    private function appendAdditionalTags(array $data, array $additionalTags, ?NewProductDraft $draft): array
    {
        if ($additionalTags === []) {
            return $data;
        }

        $base = array_key_exists('tags', $data)
            ? TagNormalizer::parseTokens(is_string($data['tags'] ?? null) ? $data['tags'] : null)
            : TagNormalizer::parseTokens($draft?->tags);
        $data['tags'] = TagNormalizer::normalizeFromArray([...$base, ...$additionalTags]);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: array<int, string>, 2: bool}
     */
    /**
     * @return array{0: array<int, string>, 1: bool}
     */
    private function resolveImportedEngravedOptions(bool $columnPresent, mixed $raw, ?NewProductDraft $draft): array
    {
        if (! $columnPresent || ! is_string($raw) || trim($raw) === '') {
            return [app(EngravedOptionSelection::class)->selected($draft), false];
        }

        return [app(EngravedOptionSelection::class)->validate($raw), true];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $engravedOptions
     * @return array<string, mixed>
     */
    private function applyImportedEngravedOptions(array $data, array $engravedOptions, bool $engravedProvided, ?NewProductDraft $draft): array
    {
        if ($engravedProvided) {
            $data['engraved_options'] = $engravedOptions === [] ? null : implode(', ', $engravedOptions);
        } elseif ($draft && filled($draft->engraved_options)) {
            $data['engraved_options'] = $draft->engraved_options;
        } elseif ($engravedOptions !== []) {
            $data['engraved_options'] = implode(', ', $engravedOptions);
        }

        if (! $engravedProvided && $engravedOptions === []) {
            return $data;
        }

        $base = array_key_exists('tags', $data)
            ? (is_string($data['tags'] ?? null) ? $data['tags'] : null)
            : $draft?->tags;
        $data['tags'] = app(EngravedOptionSelection::class)->apply($base, $engravedOptions);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $additionalTags
     * @return array<string, mixed>
     */
    private function mergePersistentDraftTags(array $data, ?NewProductDraft $draft, array $additionalTags): array
    {
        $persistent = app(PersistentProductTags::class);
        if ($additionalTags !== []) {
            $existing = TagNormalizer::parseTokens($draft?->additional_tags);
            $data['additional_tags'] = TagNormalizer::normalizeFromArray([...$existing, ...$additionalTags]);
        } elseif ($draft && filled($draft->additional_tags)) {
            $data['additional_tags'] = $draft->additional_tags;
        }

        $record = $draft ?? new NewProductDraft;
        if (isset($data['additional_tags'])) {
            $record->additional_tags = $data['additional_tags'];
        }
        if (array_key_exists('engraved_options', $data)) {
            $record->engraved_options = $data['engraved_options'];
        }

        $previous = TagNormalizer::parseTokens($draft?->tags);
        $generated = TagNormalizer::parseTokens(is_string($data['tags'] ?? null) ? $data['tags'] : null);
        if ($previous !== [] && ! array_key_exists('tags', $data)) {
            $generated = $previous;
        } elseif ($previous !== []) {
            $generated = $persistent->preserveUnmanaged($generated, $previous);
        }

        $data['tags'] = $persistent->mergeIntoTags(
            TagNormalizer::normalizeFromArray($generated),
            $record
        );

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: ?bool}
     */
    private function applyCollectionPrepopulation(array $data): array
    {
        $collection = trim((string) ($data['collection_prepopulation'] ?? ''));
        if ($collection === '') {
            return [$data, null];
        }

        $service = app(PrepopulationRuleService::class);
        $stackOption = ElevatedBasicsStackCatalog::optionForTags(array_filter([
            TagNormalizer::normalizeToken($collection) ?? '',
        ]));
        $rule = $service->ruleForCollection($collection);
        if ($rule === null && $stackOption === null) {
            return [$data, false];
        }

        $explicit = array_flip(array_keys($data));
        if ($rule !== null) {
            $updates = $service->applyCollectionRuleReplacingManagedTags(
                $rule,
                $data['tags'] ?? null,
                is_string($data['type'] ?? null) ? $data['type'] : null
            );

            foreach ($updates as $field => $value) {
                if ($field === 'tags') {
                    $data['tags'] = TagNormalizer::normalizeFromArray(
                        is_array($value) ? $value : TagNormalizer::parseTokens((string) $value)
                    );
                    continue;
                }

                if (isset($explicit[$field])) {
                    continue;
                }

                $data[$field] = $value;
            }
        }

        if ($stackOption !== null) {
            $data['tags'] = TagNormalizer::normalizeFromArray(ElevatedBasicsStackCatalog::finalizeTags(
                TagNormalizer::parseTokens(is_string($data['tags'] ?? null) ? $data['tags'] : null),
                $stackOption,
                false
            ));
            $mapping = CategoryTypeMap::byType(ElevatedBasicsStackCatalog::productType($stackOption));
            if (is_array($mapping)) {
                if (! isset($explicit['type'])) {
                    $data['type'] = $mapping['type'];
                }
                if (! isset($explicit['product_category'])) {
                    $data['product_category'] = $mapping['shopify_taxonomy_gid'] ?? ($data['product_category'] ?? null);
                }
                if (! isset($explicit['google_product_category'])) {
                    $data['google_product_category'] = $mapping['google_product_category'] ?? ($data['google_product_category'] ?? null);
                }
            }
            if (! isset($explicit['vendor']) && blank($data['vendor'] ?? null)) {
                $data['vendor'] = ElevatedBasicsStackCatalog::VENDOR;
            }
        }

        return [$data, true];
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<string, string>  $draftMap
     * @return list<int>
     */
    private function stackIdsForCsvRecords(array $records, array $draftMap): array
    {
        $boundary = app(StackSynchronizationBoundary::class);
        $ids = [];
        foreach ($records as $row) {
            if (! is_array($row)) {
                continue;
            }
            $data = [];
            foreach ($row as $header => $value) {
                $field = $draftMap[$this->normalizeHeader((string) $header)] ?? null;
                if (! is_string($field) || $field === '') {
                    continue;
                }
                $trimmed = trim((string) $value);
                if ($trimmed !== '') {
                    $data[$field] = $trimmed;
                }
            }
            $sku = $data['sku'] ?? null;
            $draft = $this->findDraftForImport(
                is_string($sku) ? $sku : null,
                isset($data['shopify_id']) ? (string) $data['shopify_id'] : null,
                isset($data['handle']) ? (string) $data['handle'] : null
            );
            $product = null;
            if (is_string($sku) && $sku !== '') {
                $owners = $this->productIdsForSku($sku);
                if (count($owners) === 1) {
                    $product = Product::query()->find($owners[0]);
                    if (! $draft && $product instanceof Product) {
                        $draft = $this->findDraftForLinkedProduct($product);
                    }
                }
            }
            if (! $draft instanceof NewProductDraft && (filled($data['shopify_id'] ?? null) || filled($data['handle'] ?? null))) {
                $draft = new NewProductDraft;
                $draft->forceFill([
                    'shopify_id' => $data['shopify_id'] ?? null,
                    'handle' => $data['handle'] ?? null,
                ]);
            }
            if ($draft instanceof NewProductDraft) {
                $stackId = $boundary->stackIdForDraft($draft);
                if ($stackId !== null) {
                    $ids[] = $stackId;
                }
                if (! $product instanceof Product) {
                    $shopifyId = trim((string) $draft->shopify_id);
                    $handle = trim((string) $draft->handle);
                    $product = $shopifyId !== '' ? Product::query()->where('shopify_id', $shopifyId)->first() : null;
                    if (! $product instanceof Product && $handle !== '') {
                        $product = Product::query()->where('handle', $handle)->first();
                    }
                }
            }
            if ($product instanceof Product) {
                foreach ($boundary->stackIdsForComponent((int) $product->id) as $stackId) {
                    $ids[] = $stackId;
                }
            }
        }

        return $ids;
    }

    private function findDraftForImport(?string $sku, ?string $shopifyId, ?string $handle): ?NewProductDraft
    {
        $trimmedSku = trim((string) ($sku ?? ''));
        if ($trimmedSku !== '') {
            $draft = NewProductDraft::query()
                ->whereRaw('LOWER(TRIM(sku)) = ?', [strtolower($trimmedSku)])
                ->orderBy('id')
                ->first();
            if ($draft) {
                return $draft;
            }
        }

        $trimmedShopifyId = trim((string) ($shopifyId ?? ''));
        if ($trimmedShopifyId !== '') {
            $draft = NewProductDraft::query()
                ->where('shopify_id', $trimmedShopifyId)
                ->first();
            if ($draft) {
                return $draft;
            }
        }

        $trimmedHandle = trim((string) ($handle ?? ''));
        if ($trimmedHandle === '') {
            return null;
        }

        return NewProductDraft::query()
            ->whereRaw('LOWER(TRIM(handle)) = ?', [strtolower($trimmedHandle)])
            ->first();
    }

    private function productForSeoDraft(?string $sku, ?string $handle): ?Product
    {
        $trimmedHandle = trim((string) ($handle ?? ''));
        if ($trimmedHandle !== '') {
            $product = Product::query()
                ->where('handle', $trimmedHandle)
                ->first();
            if ($product instanceof Product) {
                return $product;
            }
        }

        $trimmedSku = trim((string) ($sku ?? ''));
        if ($trimmedSku === '') {
            return null;
        }

        $variant = Variant::query()
            ->whereRaw('LOWER(TRIM(sku)) = ?', [strtolower($trimmedSku)])
            ->with('product')
            ->orderBy('id')
            ->first();

        return $variant?->product instanceof Product ? $variant->product : null;
    }

    private function styleProfileForSeoDraft(?string $sku, ?string $handle): ?StyleProfile
    {
        $trimmedHandle = trim((string) ($handle ?? ''));
        if ($trimmedHandle !== '') {
            $profile = StyleProfile::query()
                ->where('handle', $trimmedHandle)
                ->first();
            if ($profile instanceof StyleProfile) {
                return $profile;
            }
        }

        $trimmedSku = trim((string) ($sku ?? ''));
        if ($trimmedSku === '') {
            return null;
        }

        return StyleProfile::query()
            ->whereRaw('LOWER(TRIM(sku)) = ?', [strtolower($trimmedSku)])
            ->orderBy('id')
            ->first();
    }

    /**
     * Apply the same dependent selections as the New Product Draft form. An
     * imported type is treated as the user's selection and therefore drives
     * the canonical Shopify and Google categories.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function applyImportedTypeCategoryMapping(array $data): array
    {
        $type = trim((string) ($data['type'] ?? ''));
        if ($type === '') {
            return $data;
        }

        $mapping = CategoryTypeMap::byType($type);
        if ($mapping === null) {
            return $data;
        }

        $data['type'] = $mapping['type'];
        $data['product_category'] = $mapping['shopify_taxonomy_gid'] ?? $mapping['category'];
        $data['google_product_category'] = $mapping['google_product_category'];

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function protectedFieldConflicts(NewProductDraft $draft, array $data): array
    {
        $conflicts = [];
        $identity = trim((string) ($draft->sku ?: $draft->shopify_id ?: $draft->handle ?: "Draft #{$draft->id}"));

        $incomingHandle = trim((string) ($data['handle'] ?? ''));
        $existingHandle = trim((string) ($draft->handle ?? ''));
        if ($incomingHandle !== '' && strcasecmp($incomingHandle, $existingHandle) !== 0) {
            $conflicts[] = "{$identity}: Handle protected (file: {$incomingHandle}; existing: {$existingHandle})";
        }

        return $conflicts;
    }

    /**
     * @return array<int, int>
     */
    private function productIdsForSku(?string $sku): array
    {
        $normalizedSku = strtolower(trim((string) $sku));
        if ($normalizedSku === '') {
            return [];
        }

        return Variant::query()
            ->whereRaw('LOWER(TRIM(sku)) = ?', [$normalizedSku])
            ->pluck('product_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function findDraftForLinkedProduct(Product $product): ?NewProductDraft
    {
        $handle = trim((string) ($product->handle ?? ''));
        if ($handle !== '') {
            $draft = NewProductDraft::query()
                ->whereRaw('LOWER(TRIM(handle)) = ?', [strtolower($handle)])
                ->first();
            if ($draft instanceof NewProductDraft) {
                return $draft;
            }
        }

        $shopifyId = trim((string) ($product->shopify_id ?? ''));
        if ($shopifyId === '') {
            return null;
        }

        $draft = NewProductDraft::query()
            ->where('shopify_id', $shopifyId)
            ->first();

        return $draft instanceof NewProductDraft ? $draft : null;
    }

    private function linkedProductId(NewProductDraft $draft): ?int
    {
        $shopifyId = trim((string) ($draft->shopify_id ?? ''));
        if ($shopifyId !== '') {
            $productId = Product::query()
                ->where('shopify_id', $shopifyId)
                ->value('id');

            if ($productId !== null) {
                return (int) $productId;
            }
        }

        $handle = trim((string) ($draft->handle ?? ''));
        if ($handle === '') {
            return null;
        }

        $productId = Product::query()
            ->where('handle', $handle)
            ->value('id');

        return $productId === null ? null : (int) $productId;
    }

    /**
     * @return array{0:?string,1:int,2:array<int, array{token:string,reason:string}>}
     */
    private function normalizeProductReferenceField(?string $value, ?string $skuValue = null): array
    {
        $tokens = $this->parseProductReferenceTokens($value);
        $skuTokens = $this->parseProductReferenceTokens($skuValue);
        if ($tokens === [] && $skuTokens === []) {
            return [null, 0, []];
        }

        $normalizedTokens = [];
        $resolvedCount = 0;
        $unresolved = [];

        foreach ($tokens as $token) {
            $resolved = $this->resolveProductReferenceToken($token);
            if ($resolved !== null) {
                if ($resolved !== trim($token)) {
                    $resolvedCount++;
                }
                $normalizedTokens[] = $resolved;

                continue;
            }

            $normalizedTokens[] = trim($token);
            $unresolved[] = ['token' => trim($token), 'reason' => $this->unresolvedReferenceReason($token)];
        }

        foreach ($skuTokens as $token) {
            $resolved = $this->resolveProductReferenceSku($token);
            if ($resolved !== null) {
                if ($resolved !== trim($token)) {
                    $resolvedCount++;
                }
                $normalizedTokens[] = $resolved;

                continue;
            }

            $normalizedTokens[] = trim($token);
            $unresolved[] = ['token' => trim($token), 'reason' => $this->unresolvedReferenceReason($token)];
        }

        $normalizedTokens = array_values(array_unique(array_filter($normalizedTokens)));

        return [
            $normalizedTokens === [] ? null : implode('; ', $normalizedTokens),
            $resolvedCount,
            $unresolved,
        ];
    }

    private function normalizeHeader(string $header): string
    {
        $lower = strtolower(trim($header));
        $lower = preg_replace('/[^\\x20-\\x7E]/', '', $lower);
        $lower = preg_replace('/[^a-z0-9]+/', ' ', $lower);

        return trim($lower);
    }

    private function normalizeNumeric(string $value): string
    {
        $normalized = str_replace([' ', ','], ['', '.'], $value);
        $normalized = preg_replace('/[^0-9.]/', '', $normalized ?? '');
        if ($normalized === null) {
            return $value;
        }
        $parts = explode('.', $normalized);
        if (count($parts) > 2) {
            $normalized = array_shift($parts).'.'.implode('', $parts);
        }

        return $normalized;
    }

    /**
     * @return array<int, string>
     */
    private function parseProductReferenceTokens(?string $value): array
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return [];
        }

        if (str_starts_with($raw, '[')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $this->parseProductReferenceTokens(implode('; ', array_map('strval', $decoded)));
            }
        }

        $parts = str_contains($raw, ';')
            ? explode(';', $raw)
            : explode(',', $raw);

        return array_values(array_unique(array_filter(array_map(
            static fn (string $item): string => trim($item),
            $parts
        ), static fn (string $item): bool => $item !== '')));
    }

    private function resolveProductReferenceToken(string $token): ?string
    {
        $trimmed = trim($token);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('#(?:^|/)products/([a-z0-9][a-z0-9\\-]*)(?:[/?\\#].*)?$#i', $trimmed, $matches)) {
            $trimmed = $matches[1];
        }

        $lookup = $this->productReferenceLookup();
        $normalized = $this->normalizeReferenceToken($trimmed);

        if ($normalized === '') {
            return null;
        }

        return $lookup[$normalized] ?? null;
    }

    private function resolveProductReferenceSku(string $sku): ?string
    {
        $normalized = $this->normalizeReferenceToken($sku);
        if ($normalized === '') {
            return null;
        }

        $csvLookup = $this->csvProductReferenceLookup ?? [];
        if (isset($csvLookup[$normalized])) {
            return $csvLookup[$normalized];
        }

        $lookup = $this->productReferenceLookup();

        return $lookup[$normalized] ?? null;
    }

    /**
     * @return array{0:?array<int, int>,1:int,2:array<int, array{token:string,reason:string}>}
     */
    private function normalizeAssociatedProductField(?string $value, ?string $skuValue = null): array
    {
        $tokens = $this->parseProductReferenceTokens($value);
        $skuTokens = $this->parseProductReferenceTokens($skuValue);
        if ($tokens === [] && $skuTokens === []) {
            return [null, 0, []];
        }

        $productIds = [];
        $resolvedCount = 0;
        $unresolved = [];

        foreach ($tokens as $token) {
            $productId = $this->resolveAssociatedProductToken($token);
            if ($productId !== null) {
                $productIds[] = $productId;
                $resolvedCount++;

                continue;
            }

            $unresolved[] = ['token' => trim($token), 'reason' => $this->unresolvedReferenceReason($token)];
        }

        foreach ($skuTokens as $token) {
            $productId = $this->resolveAssociatedProductSku($token);
            if ($productId !== null) {
                $productIds[] = $productId;
                $resolvedCount++;

                continue;
            }

            $unresolved[] = ['token' => trim($token), 'reason' => $this->unresolvedReferenceReason($token)];
        }

        $productIds = array_values(array_unique(array_filter(
            array_map('intval', $productIds),
            static fn (int $id): bool => $id > 0
        )));

        return [$productIds === [] ? null : $productIds, $resolvedCount, $unresolved];
    }

    private function resolveAssociatedProductSku(string $sku): ?int
    {
        $reference = $this->resolveProductReferenceSku($sku);

        return $reference === null ? null : $this->resolveAssociatedProductToken($reference);
    }

    private function resolveAssociatedProductToken(string $token): ?int
    {
        $reference = $this->resolveProductReferenceToken($token) ?? trim($token);
        if ($reference === '') {
            return null;
        }

        if (preg_match('#(?:^|/)products/([a-z0-9][a-z0-9\\-]*)(?:[/?\\#].*)?$#i', $reference, $matches)) {
            $reference = $matches[1];
        }

        $normalized = $this->normalizeReferenceToken($reference);
        if ($normalized === '') {
            return null;
        }

        $product = Product::query()
            ->whereRaw('LOWER(TRIM(shopify_id)) = ?', [$normalized])
            ->orWhereRaw('LOWER(TRIM(handle)) = ?', [$normalized])
            ->first(['id']);

        return $product instanceof Product ? (int) $product->id : null;
    }

    /**
     * @return array<string, string>
     */
    private function productReferenceLookup(): array
    {
        if ($this->productReferenceLookup !== null) {
            return $this->productReferenceLookup;
        }

        $lookup = [];

        Product::query()
            ->select(['id', 'shopify_id', 'handle'])
            ->whereNotNull('shopify_id')
            ->where('shopify_id', '!=', '')
            ->chunkById(500, function ($products) use (&$lookup): void {
                foreach ($products as $product) {
                    $shopifyId = trim((string) ($product->shopify_id ?? ''));
                    if ($shopifyId === '') {
                        continue;
                    }

                    foreach ([
                        $shopifyId,
                        trim((string) ($product->handle ?? '')),
                    ] as $token) {
                        $normalized = $this->normalizeReferenceToken($token);
                        if ($normalized !== '' && ! isset($lookup[$normalized])) {
                            $lookup[$normalized] = $shopifyId;
                        }
                    }
                }
            });

        Variant::query()
            ->with(['product:id,shopify_id,handle'])
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->chunkById(500, function ($variants) use (&$lookup): void {
                $resolved = [];
                $duplicates = [];

                foreach ($variants as $variant) {
                    $sku = $this->normalizeReferenceToken((string) ($variant->sku ?? ''));
                    if ($sku === '') {
                        continue;
                    }

                    $reference = trim((string) ($variant->product?->shopify_id ?? ''))
                        ?: trim((string) ($variant->product?->handle ?? ''));
                    if ($reference === '') {
                        continue;
                    }

                    if (isset($resolved[$sku]) && $resolved[$sku] !== $reference) {
                        $duplicates[$sku] = true;
                        continue;
                    }

                    $resolved[$sku] = $reference;
                }

                foreach ($resolved as $sku => $reference) {
                    if (isset($duplicates[$sku]) || isset($lookup[$sku])) {
                        continue;
                    }

                    $lookup[$sku] = $reference;
                }
            });

        NewProductDraft::query()
            ->select(['id', 'sku', 'shopify_id', 'handle'])
            ->whereNotNull('sku')
            ->where('sku', '!=', '')
            ->chunkById(500, function ($drafts) use (&$lookup): void {
                $resolved = [];
                $duplicates = [];

                foreach ($drafts as $draft) {
                    $sku = $this->normalizeReferenceToken((string) ($draft->sku ?? ''));
                    if ($sku === '') {
                        continue;
                    }

                    $reference = trim((string) ($draft->shopify_id ?? ''))
                        ?: trim((string) ($draft->handle ?? ''));
                    if ($reference === '') {
                        continue;
                    }

                    if (isset($resolved[$sku]) && $resolved[$sku] !== $reference) {
                        $duplicates[$sku] = true;
                        continue;
                    }

                    $resolved[$sku] = $reference;
                }

                foreach ($resolved as $sku => $reference) {
                    if (isset($duplicates[$sku]) || isset($lookup[$sku])) {
                        continue;
                    }

                    $lookup[$sku] = $reference;
                }
            });

        $this->productReferenceLookup = $lookup;

        return $lookup;
    }

    /**
     * @param  array<string, string>  $draftMap
     * @return array<string, string>
     */
    private function csvProductReferenceLookup(Reader $csv, array $draftMap): array
    {
        $lookup = [];
        $duplicates = [];

        foreach ($csv->getRecords() as $row) {
            $data = [];
            foreach ($row as $header => $value) {
                $field = $draftMap[$this->normalizeHeader((string) $header)] ?? null;
                if (! in_array($field, ['sku', 'shopify_id', 'handle'], true)) {
                    continue;
                }

                $value = trim((string) $value);
                if ($value === '') {
                    continue;
                }

                $data[$field] = $value;
            }

            $sku = $this->normalizeReferenceToken((string) ($data['sku'] ?? ''));
            if ($sku === '') {
                continue;
            }

            $reference = trim((string) ($data['shopify_id'] ?? ''))
                ?: trim((string) ($data['handle'] ?? ''));
            if ($reference === '') {
                continue;
            }

            if (isset($lookup[$sku]) && $lookup[$sku] !== $reference) {
                $duplicates[$sku] = true;
                continue;
            }

            $lookup[$sku] = $reference;
        }

        foreach (array_keys($duplicates) as $sku) {
            unset($lookup[$sku]);
        }

        return $lookup;
    }

    private function normalizeReferenceToken(string $value): string
    {
        $normalized = strtolower(trim($value));
        $normalized = str_replace(['_', ' '], '-', $normalized);
        $normalized = preg_replace('/[^a-z0-9-:\/]+/', '', $normalized) ?? '';
        $normalized = preg_replace('/-+/', '-', $normalized) ?? '';

        return trim($normalized, '-');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function failsProductReferenceRules(array $data): bool
    {
        return $this->productReferenceRuleFailure($data) !== null;
    }

    private function productReferenceRuleFailure(array $data): ?string
    {
        $invalid = $this->invalidProductReferenceStatuses($data['complementary_products'] ?? null);
        if ($invalid !== []) {
            return 'complementary product '.implode(', ', $invalid).' is not active or draft';
        }

        if (! $this->complementaryMinimumEnabled()) {
            return null;
        }

        $count = count($this->parseProductReferenceTokens($data['complementary_products'] ?? null));
        $minimum = $this->complementaryMinimumCount();
        if ($count < $minimum) {
            return "only {$count} complementary product(s) were linked; {$minimum} are required";
        }

        return null;
    }

    private function unresolvedReferenceReason(string $token): string
    {
        $normalized = $this->normalizeReferenceToken($token);
        if ($normalized !== '' && $this->referenceSkuIsAmbiguous($normalized)) {
            return 'matches more than one product';
        }

        return 'could not be matched to a product, draft, or SKU';
    }

    private function referenceSkuIsAmbiguous(string $normalizedSku): bool
    {
        $references = [];
        $variants = Variant::query()
            ->with('product:id,shopify_id,handle')
            ->whereRaw('LOWER(TRIM(sku)) = ?', [$normalizedSku])
            ->get();
        foreach ($variants as $variant) {
            $reference = trim((string) ($variant->product?->shopify_id ?? ''))
                ?: trim((string) ($variant->product?->handle ?? ''));
            if ($reference !== '') {
                $references[$reference] = true;
            }
        }
        $drafts = NewProductDraft::query()
            ->whereRaw('LOWER(TRIM(sku)) = ?', [$normalizedSku])
            ->get(['shopify_id', 'handle']);
        foreach ($drafts as $draft) {
            $reference = trim((string) ($draft->shopify_id ?? ''))
                ?: trim((string) ($draft->handle ?? ''));
            if ($reference !== '') {
                $references[$reference] = true;
            }
        }

        return count($references) > 1;
    }

    private function importRowLabel(int $rowNumber, mixed $sku, mixed $handle, mixed $title): string
    {
        $name = trim((string) ($sku ?: $handle ?: $title ?: ''));

        return $name === '' ? "Row {$rowNumber}" : "Row {$rowNumber} ({$name})";
    }

    private function uvpImportFailureReason(string $sku, string $uvp, mixed $draft, string $handle): string
    {
        if ($sku === '') {
            return 'the SKU is missing.';
        }
        if ($uvp === '') {
            return 'the UVP text is missing.';
        }
        if (! $draft) {
            return 'no draft matches this SKU.';
        }
        if ($handle !== '' && strcasecmp($handle, (string) $draft->handle) !== 0) {
            return 'the handle does not match the draft for this SKU.';
        }

        return 'the row could not be matched.';
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{title:string,body:string,status:string,persistent:bool}
     */
    public static function resultNotification(array $result): array
    {
        $issues = array_values(array_filter(
            $result['import_issues'] ?? [],
            static fn (mixed $issue): bool => is_string($issue) && trim($issue) !== '',
        ));
        $skipped = (int) ($result['skipped_missing_handle'] ?? 0)
            + (int) ($result['skipped_duplicate_sku'] ?? 0)
            + (int) ($result['skipped_reference_validation'] ?? 0)
            + (int) ($result['skipped_pending_approval'] ?? 0);
        $lines = [
            'Imported '.((int) ($result['created'] ?? 0) + (int) ($result['updated'] ?? 0)).' of '.(int) ($result['total'] ?? 0).' rows: '
            .(int) ($result['created'] ?? 0).' created, '.(int) ($result['updated'] ?? 0).' updated'
            .($skipped > 0 ? ", {$skipped} skipped" : '').'.',
        ];
        if ($issues === []) {
            $lines[] = 'No rows failed.';
        } else {
            $lines[] = count($issues).' item(s) need attention:';
            foreach (array_slice($issues, 0, 8) as $issue) {
                $lines[] = $issue;
            }
            if (count($issues) > 8) {
                $lines[] = 'And '.(count($issues) - 8).' more.';
            }
        }
        if ((int) ($result['resolved_product_references'] ?? 0) > 0) {
            $lines[] = (int) $result['resolved_product_references'].' product links were matched.';
        }

        return [
            'title' => $issues === [] ? 'Import complete' : 'Import finished with problems',
            'body' => implode("\n", $lines),
            'status' => $issues === [] ? 'success' : 'warning',
            'persistent' => $issues !== [],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function invalidProductReferenceStatuses(?string $value): array
    {
        $selected = $this->parseProductReferenceTokens($value);
        if ($selected === []) {
            return [];
        }

        $products = Product::query()
            ->whereIn('shopify_id', $selected)
            ->get(['shopify_id', 'title', 'handle', 'status'])
            ->keyBy(fn (Product $product): string => trim((string) ($product->shopify_id ?? '')));

        $invalid = [];
        foreach ($selected as $shopifyId) {
            $product = $products->get($shopifyId);
            if (! $product instanceof Product) {
                continue;
            }

            $status = strtolower(trim((string) ($product->status ?? '')));
            if (in_array($status, ['active', 'draft'], true)) {
                continue;
            }

            $invalid[] = trim((string) ($product->handle ?: $product->title ?: $shopifyId));
        }

        return array_values(array_unique($invalid));
    }

    private function complementaryMinimumEnabled(): bool
    {
        return Setting::getBool('new_product_drafts.complementary_minimum.enabled', false);
    }

    private function complementaryMinimumCount(): int
    {
        return max(1, (int) Setting::getValue('new_product_drafts.complementary_minimum.count', 3));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    private function syncImportedDraftToProduct(NewProductDraft $draft, array $data, array $payload): void
    {
        unset($data['lifestyle_image_position']);
        $attributes = array_keys($data);

        if (! empty($payload)) {
            $attributes[] = 'payload';
        }

        $attributes = array_values(array_unique(array_filter($attributes, 'is_string')));

        if ($attributes === []) {
            return;
        }

        app(NewProductDraftProductSync::class)->syncToExistingProduct(
            $draft,
            ensureApprovalReset: true,
            attributes: $attributes
        );

        $attributeLookup = array_flip($attributes);
        $authoritativeAttributes = array_intersect_key($draft->getAttributes(), $attributeLookup);
        unset($authoritativeAttributes['payload']);

        if ($authoritativeAttributes !== []) {
            $boundary = array_key_exists('bundle_product_ids', $authoritativeAttributes)
                ? app(StackSynchronizationBoundary::class)->prepareMembershipWrite($draft)
                : null;
            try {
                NewProductDraft::query()
                    ->whereKey($draft->getKey())
                    ->update($authoritativeAttributes);
            } finally {
                $boundary?->release();
            }
            $draft->refresh();
        }

        $this->acceptImportedValuesOverShopifyWarnings($draft, $attributes);
    }

    private function ensureLifestylePositionEditUnlocked(NewProductDraft $draft, int $row): void
    {
        if ($draft->isActivelyEditedByAnotherUser(Auth::id())) {
            throw ValidationException::withMessages([
                'file' => "Row {$row}: LIP cannot be updated while another user is editing the draft.",
            ]);
        }
    }

    /**
     * The uploaded file is the local source of truth. Drop Shopify clash warnings
     * for fields this row just wrote so the new values are not left locked.
     *
     * @param  array<int, string>  $attributes
     */
    private function acceptImportedValuesOverShopifyWarnings(NewProductDraft $draft, array $attributes): void
    {
        if (! NewProductDraft::supportsShopifySyncWarningsColumn() || $attributes === []) {
            return;
        }

        $draft->refresh();
        $imported = array_fill_keys($attributes, true);
        $remaining = [];
        foreach ($draft->shopifySyncWarnings() as $warning) {
            if (! is_array($warning)) {
                continue;
            }

            $field = trim((string) ($warning['field'] ?? ''));
            if ($field !== '' && isset($imported[$field])) {
                continue;
            }

            $remaining[] = $warning;
        }

        if (count($remaining) === count($draft->shopifySyncWarnings())) {
            return;
        }

        NewProductDraft::withoutEvents(function () use ($draft, $remaining): void {
            $draft->forceFill([
                'shopify_sync_warnings' => $remaining === [] ? null : $remaining,
            ])->save();
        });
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function applyDefaultExtraShopifyPayload(array $payload): array
    {
        return $payload + [
            HeaderStore::JEWELRY_TYPE => 'handcrafted-jewellery',
            HeaderStore::TARGET_GENDER => 'Unisex',
            HeaderStore::AGE_GROUP => 'Universal',
            HeaderStore::GOOGLE_SHOPPING_AGE_GROUP => 'adult',
        ];
    }
}
