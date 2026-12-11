# External Agent API — General Image Submission Assessment

The unrestricted position API recommended in this assessment was not adopted. The implemented contract is [Controlled lifestyle and flat lay submissions](CMS_EXTERNAL_AGENT_IMAGE_SUBMISSION_API.md). The CMS chooses the gallery position from the product type and the image type. This document remains the record of the code that was reviewed.

## Scope and how to read this report

This is a read-only assessment of the CMS image gallery and the external agent lifestyle API, written so a later implementation can add packshots, lifestyle images, flat lays, and replacements without a second image workflow.

Findings marked **Verified** come from the current application code, migrations, and feature tests in this repository. Findings marked **Proposed** are recommendations. They are not implemented. Production data, live Shopify, and AWS were not queried or changed. No application code, migration, or data was modified.

The agreed gallery arrangements (individual products: packshot, lifestyle, flat lay; stacks: lifestyle, flat lay, then component images) are business defaults. They must not be hardcoded. The agent sends a position and an operation. The CMS decides whether that position is valid for the gallery that exists at submission and again at acceptance.

## 1. Current lifestyle API

**Verified.** Routes in [routes/api.php](../routes/api.php):

| Method and path | Handler |
| --- | --- |
| `POST /api/v1/lifestyle-submissions` | `ExternalAgentLifestyleController::storeBySku` |
| `POST /api/v1/products/{id}/lifestyle-submissions` | `ExternalAgentLifestyleController::store` |
| `GET /api/v1/products/{id}` | `ExternalAgentProductController::product`, supplemented by `ExternalAgentProductDetails` |

Both write routes call `ExternalAgentLifestyleSubmissionService::submit`. Authentication is `RequireExternalAgentToken` (bearer token matched to `config/external_agent.php` `token_hashes`). The route group is throttled to 60 requests per minute. Product status must be in `EXTERNAL_AGENT_WRITE_STATUSES`. The default in config is an empty list, so writes stay off until the environment sets a status.

**Verified.** The multipart body is `image`, `alt_text`, and `idempotency_key`. There is no `position`, `operation`, or `image_type` field. The position is the linked New Product draft's `lifestyle_image_position` (LIP). `ExternalAgentLifestyleSources::evaluate` and `effectiveLifestylePosition` turn that preferred position into an effective slot:

- A missing, zero, or negative LIP is rejected.
- Duplicate positions, a position below 1, or unresolved stack ownership reject the submission with `gallery_order_unresolved`.
- A pending or failed stack rebuild rejects the submission with `stack_rebuild_pending`.
- The effective slot is `min(requested, ownedCount + 1)`. A request past the end appends. It does not open a gap.
- For a stack, `ownedCount` is only the leading run of `stack_owned` images that appear before the first `component_inherited` image. A stack-owned image after an inherited image, a null ownership value, or a stack-owned image with a source id makes the gallery unresolved and blocks submission.

**Verified.** `submit` stores a pending row and a content-addressed asset. It does not create an `images` row and it does not call Shopify. `approve` is invoked only from the Filament Images panel (`ImagesRelationManager`, actions `approveApiLifestyleUpdate` and `rejectApiLifestyleUpdate`), and only for a user who can edit the product.

On approval, `ExternalAgentLifestyleSubmissionService::approve`:

1. Locks the submission and the product.
2. Re-reads the draft LIP. If it differs from the value stored on the submission, approval throws and the gallery is unchanged.
3. Shifts active images at or after the effective position up by one (`shiftFollowingImages`).
4. Creates a new `images` row at that position. Existing rows are kept. Shopify media ids on those rows are not cleared.
5. Sets `ownership` to `stack_owned` when `Product::isStackProduct()` is true, otherwise leaves ownership null. `source_image_id` is null.
6. Assigns a versioned import filename, designates the image role `lifestyle`, and increments `products.approval_version`.
7. Sets alt text status to `pending_review`. Acceptance does not approve the sentence and does not publish.

`shiftFollowingImages` is a query-builder update. It sets `needs_shopify_image_sync` on the shifted rows and does not run `ImageObserver`, so it does not regenerate filenames, bump photograph versions, or queue a stack rebuild by itself. Creating the new image does run the observer. `ImageObserver::created` calls `StackImageSync::queueLocalRebuild`, which returns immediately when the product is itself a stack. A lifestyle image added to a normal product that is a component of a stack can queue `RebuildDependentStackImagesJob` for that component.

**Verified.** Idempotency is unique on `(agent, idempotency_key)` (`eals_agent_idempotency_unique` in [database/migrations/2026_12_09_120000_create_external_agent_lifestyle_submissions_table.php](../database/migrations/2026_12_09_120000_create_external_agent_lifestyle_submissions_table.php)). The content fingerprint is `sha256(product id + alt text + file sha256)`. The same key and the same fingerprint return the original row with HTTP 200. The same key with a different product or fingerprint returns HTTP 409. The fingerprint does not include a position, because the client cannot send one.

**Verified.** There is no unique constraint on one pending row per product. `submit` does not look for another pending row. `ExternalAgentProductDetails::supplement` returns every pending row in `pending_lifestyle_submissions`, ordered by id. The Images panel does not. `pendingLifestyleSubmission()` loads `orderBy('id')->first()` and both API Update actions use that single row.

## 2. Feasibility of `POST /api/v1/image-submissions`

**Proposed.** Add the route beside the lifestyle routes. Do not change the lifestyle routes, their request fields, their response fields, or their fingerprint.

The new route should accept `multipart/form-data`:

| Field | Rule |
| --- | --- |
| `sku` | Required. Resolve with the existing SKU filter: one writable product, HTTP 409 with `product_ids` when several match, HTTP 403 when matches exist but none are writable, HTTP 404 when none exist. |
| `image` | Required. Reuse `inspectImage`: content-detected JPEG or PNG, the configured byte, edge, and pixel limits. The extension is not trusted. |
| `alt_text` | Required. Same plain-text and length rules as lifestyle submissions. |
| `position` | Required positive integer. This is the agent's requested gallery position. It is not the draft LIP. |
| `operation` | Required. `insert` or `replace`. Any other value is a validation error. |
| `idempotency_key` | Required. Same agent-scoped uniqueness and 255-character rule. |
| `image_type` | Optional. A short descriptive label such as `packshot`, `lifestyle`, or `flat_lay`. It does not choose the position. |

Keep processing one product per request. The caller repeats the request per SKU when one photograph belongs on several products, each with its own idempotency key.

**Proposed.** Implement the route on `ExternalAgentLifestyleSubmissionService` and the table `external_agent_lifestyle_submissions`. A second service or table would duplicate asset storage, idempotency, deletion release, and the Images-panel review. The table name is historical. Leave it in place so the existing `Product::lifestyleSubmissions` relationship, the API Update filter, and current rows keep working.

The lifestyle methods stay a thin path: they still take the position from the draft, they still force an insert, and they still hash `product id + alt text + file sha256`. The general path records an explicit position and operation, and its fingerprint includes `operation`, `position`, and `image_type` as well. A lifestyle retry must still match the old fingerprint. Changing that hash would turn existing retries into 409 conflicts.

**Proposed response for the new route only.** Return the submission id, product id, SKU, `operation`, requested `position`, effective position, `image_type`, status, `awaiting_approval`, sync status, alt text, and submitted time. Keep `toAgentSummary` unchanged for the lifestyle routes so current clients still receive `lifestyle_image_position` and `effective_lifestyle_image_position`.

The agent still cannot approve, reject, reorder, or call Shopify. Acceptance remains a CMS action.

## 3. Existing image management

### Insertion and reordering

**Verified.** Two different insert behaviours exist.

- Manual create, in `ImagesRelationManager::form`, defaults `position` to `nextImagePosition()` (`max(position) + 1`). The operator can type another number. Create does not shift the other rows, so a typed position can duplicate an existing one. The table flags duplicate positions and can hide the extras. The table is `reorderable('position')`.
- Lifestyle approval inserts by shifting every active image at or after the effective position, then creating one new row. Hidden and deleted rows (`local_deleted`, `remote_deleted`) are not shifted. This is the behaviour to reuse for `insert`.

**Verified.** Nothing compacts the gallery after every write. Positions are not required to be `1..n`. A normal product with positions `1` and `3` is not `gallery_order_unresolved` (that check is duplicates and positions below 1). Lifestyle approval would still insert using the numeric position and the image count. An existing gap is preserved and shifted; a request past the count appends at `count + 1` and does not create a new gap.

**Proposed.** For the general endpoint, treat `position` as a 1-based index in the active gallery and require that active positions already be exactly `1..n` before insert or replace. If they are not, return the existing `gallery_order_unresolved` blocker and leave the gallery unchanged. The lifestyle endpoint keeps its current gap behaviour so existing clients do not change. Do not add a new reorder workflow. The operator already has drag reorder and the duplicate-position actions.

### Replacement

**Verified.** There is no lifestyle replacement. A second lifestyle approval inserts another row and shifts the previous one. [tests/Feature/ExternalAgentLifestyleSubmissionTest.php](../tests/Feature/ExternalAgentLifestyleSubmissionTest.php) covers this: the first image keeps `…-1-v1.jpg` after it moves, and the new row at position 1 receives `…-1-v2.jpg`.

**Verified.** Two replacement mechanisms already exist, and they do not behave the same way.

- S3 import, `ShopifyImageImportService::prepareImageForImportLocked`, updates the image already at that position when the bytes differ. It archives the previous row in `image_revisions` through `ImagePhotographEvidence::archive` with reason `S3 photograph replacement`, clears the Shopify media id, and leaves alt text in `pending_review`. When the bytes match, it does not increment the photograph version or the filename version. On a stack, an inherited image is not the update target. Inherited rows sitting on that position are moved to the next free positions (`relocateInheritedPhotographs`). The import then creates a stack-owned row in the requested slot. The component product is not modified.
- Manual edit, `ImageObserver::updating`, treats a new `image_path` or a real `src` change as a photograph replacement. It archives `Local photograph replacement`, then clears the asset id, Shopify id, and alt text. That path is a poor model for an agent replacement because it drops the submitted alt text.

**Proposed.** Implement agent `replace` by following the import rules on the stack or product image row: same row, new asset, archived revision, Shopify identity cleared, submitted alt text kept and set to `pending_review`, filename version incremented only when the bytes differ. Do not use the manual-edit observer path. Do not call the S3 import batch machinery; the submission is not an S3 key. Extracting a small shared method later is optional. The first implementation can call the same archive, filename, and approval helpers the import already uses.

### Ownership

**Verified.** `ImageOwnership` has `stack_owned` and `component_inherited`. Null on a stack image is `unresolved` and is never inferred from position. `ImageObserver::creating` sets `stack_owned` when a new stack image has null ownership and a null source. Lifestyle approval sets the same value explicitly. Individual products keep null ownership. `ImageOwnership::effective` returns null when the product is not a stack.

Ownership is a column on the image. It is not a function of position. `ComponentStackPropagation::desiredInheritedPositions` reserves every positive position held by a non-inherited active image and then places inherited images after the highest of those positions. The comment and `stageStack` both state that stack-owned images are left where they are.

### Positions, versions, and filenames

**Verified.** `ProductImageFilenameService::generateApprovedImportFilename` builds `{handle}-{position}-v{version}.{extension}`. `nextAvailableImportVersion` scans the product's current `approved_filename` and `last_shopify_synced_filename` values for that position prefix and returns one past the highest match. Lifestyle approval calls this after create, inside `Image::withoutEvents`, with `filename_mode` `manual`.

`Image::save` increments `photograph_version` when the asset or the real file path changes, unless the caller already set the version in the same save. A new row starts at version 1. Alt text gets the same treatment on `alt_text_version`.

Shifted images keep the filename they already had. The version scan still sees that filename, so a new image placed back into the old position receives the next version instead of colliding. This is covered by the versioned-replacement lifestyle test.

### Backups of replaced images

**Verified.** Replaced photographs are not kept as extra gallery rows. `ImagePhotographEvidence::archive` inserts the previous raw attributes into `image_revisions`. The managed file stays in `image_assets`, addressed by SHA-256 (`ProductImageBackupService::storeBytesAsAsset` and the import equivalent). A replacement points the image at the new asset. The old asset remains until nothing references it.

Lifestyle product deletion is the reference-aware path. `ProcessDeletionRequestJob` calls `releaseForProductDeletion`, which nulls `image_path` when another product still uses the asset, deletes the submission rows, and only then deletes the product. `deleteUnreferencedAssets` skips an asset that is still referenced by any submission or image.

**Verified weakness.** `ImageObserver::deleted` calls `deleteStoredImage`, which deletes `image_path` on the `public` disk with no reference check. Lifestyle approval sets `image_path` to the shared asset storage path. Deleting one gallery row can delete a file that another product's image or submission still points at. Whole-product deletion avoids this. Single-image delete and permanent delete do not.

### Approval invalidation and Shopify

**Verified.** Lifestyle approval increments `products.approval_version` once, using `Product::withoutEvents`, matching `ImagesRelationManager::bumpOwnerApprovalVersion`. `ProductShopifyUpdater` skips image publication until `Product::isApprovedByTwo()` is true for that version. The new image is created with `alt_text_status` `pending_review` and `needs_shopify_image_sync` true. The existing alt-review and selected-image sync actions remain the publication path.

Import replacement calls `invalidateGalleryApproval`, which increments the same version, when the photograph bytes differ.

`ImageUploadOperations::claim` is the Shopify upload lock. It is keyed by `sha256(shopify product id + asset sha256)`, taken under an image row lock, and refused when an active claim or `shopify_media_create_uncertain` is set. It runs at sync time, not at submission time. The agent never reaches it.

### What to reuse and what to change

| Piece | Assessment |
| --- | --- |
| `RequireExternalAgentToken`, `ExternalAgentProductAccess`, `ExternalAgentSkuFilter` | Reuse. Same credential, status list, and SKU resolution. |
| `ExternalAgentLifestyleSubmissionService` validation, asset store, idempotency lock, deletion release | Reuse. Branch the new operation inside this service. |
| `external_agent_lifestyle_submissions` | Extend with nullable columns. Do not create a second table. |
| `ProductImageBackupService::storeManagedUpload` | Reuse for every new file. |
| `shiftFollowingImages` | Reuse for `insert`. |
| `ImagePhotographEvidence::archive`, import filename helpers, gallery approval bump, alt `pending_review` | Reuse for `replace`. |
| `ImageGenerationEvidence::designate` | Reuse. Add a `flat_lay` role in code. The `role` column is already `string(20)`. |
| `ImagesRelationManager` API Update actions and the preview Blade | Modify so every pending row can be previewed, accepted, or rejected. |
| `ExternalAgentProductDetails` | Modify the pending list for the new fields. Keep the current lifestyle field names on the old route. |
| `ComponentStackPropagation`, `StackImageSync`, S3 import, manual upload form | Leave in place. Do not retarget them for agent files. |
| `ImageObserver::deleteStoredImage` | Modify so a content-addressed asset path is removed only when no other image, submission, or synced-asset reference remains. |

## 4. Stack image management

This section is the constraint on how far the first release can go.

### Where stack-owned images can sit

**Verified.** A stack-owned row can be stored at any positive position. Ownership does not have to match position. [tests/Feature/ComponentStackPropagationTest.php](../tests/Feature/ComponentStackPropagationTest.php) (`leaves stack owned images at every position independent of a component rebuild`) stages a stack whose owned images are at positions 1, 2, and 3 and asserts those positions, ownership, alt text, and sync state survive `stageStack`.

**Verified from code, not from a dedicated test.** `desiredInheritedPositions` does not look for a leading owned block when it assigns positions. It:

1. Reserves every positive position of every active image that is not `component_inherited`.
2. Starts inherited placement at `max(reserved) + 1`, or at 1 when nothing is reserved.
3. Also reserves positions of inherited rows that are not part of the desired set.
4. Fills the next free integers from that start, in component order.

Stack-owned rows stay on their numbers. Inherited rows are repacked after the highest non-inherited position. They are not left in front of a later stack-owned image, and they are not placed in the holes below that highest position.

Consequence, from that algorithm: an owned image at position 10 with inherited images at 1, 2, and 3 becomes owned at 10 and inherited at 11, 12, and 13. Positions 1–9 are empty. An owned image inserted after the inherited block does not stay "after the components" across a rebuild. The rebuild moves the components to after it and can open a gap.

**Verified.** The lifestyle API does not allow that arrangement through. `ExternalAgentLifestyleSources::galleryBounds` counts only the leading `stack_owned` run. The first inherited image ends the run. A later stack-owned image sets `gallery_order_unresolved` and blocks submission. Effective lifestyle position is therefore always inside that leading run, or one past its end, which is still before the inherited images. After the insert shifts those inherited rows, the next rebuild still starts them at `max(owned position) + 1`, so the leading-run arrangement survives. The versioned-stack lifestyle test approves a stack lifestyle image and then calls `stageStack`; the owned filename, version, and ownership remain, and one inherited row is added.

### Rebuilds, propagation, and membership changes

**Verified.** `stageStack` copies the current component source photographs onto the stack, retires inherited rows whose sources are no longer in the gallery, then calls `assignInheritedGalleryOrder`. It does not upload to Shopify and it does not renumber stack-owned images. The same staging is used by the manual rebuild and by automatic propagation.

**Verified.** Component source selection is `ComponentPhotographSelector::componentSource`. An explicit selected `original` wins. Otherwise it uses the earliest copyable component image that is not inherited and whose current designation is not `lifestyle`. A lifestyle image designated in `approve` is excluded. An unclassified image is eligible. A flat lay role does not exist today, so an unclassified flat lay at the earliest position would be copied onto stacks.

**Verified.** Membership changes flow through the same staging:

- A component added or still missing a copy gets an inherited row, initially at `max(position) + 1`, then the inherited set is repacked after the highest owned position in draft component order.
- A component removed, or a photograph no longer selected, is retired through `retireInheritedAbsentFromGallery` and the removal tasks. Stack-owned rows are not retired by that path. The propagation test `retires only the superseded stack attachment and keeps a stack owned file` keeps the owned Shopify id while the old inherited copy is deleted on the stack.
- Reordering components changes the order of the desired inherited ids, so the inherited slots after the owned images change. Owned positions stay.

**Verified.** `StackImageSourceRepairService` refuses to relink an image that is `stack_owned` or designated `lifestyle` (`isPreservedStackImage`). Other stack images can be linked to a component when the Shopify media id, asset id, or file URL matches. A stack-owned flat lay is preserved only if ownership is set. Lifestyle approval already sets it. A general acceptance must set it too.

**Verified.** Creating or updating a component image queues a dependent stack rebuild unless the image is `component_inherited`. A later stack rebuild therefore runs after ordinary component gallery edits. That rebuild is what would pull inherited images forward past a stack-owned image that had been placed after them.

### Inherited image at the requested position

**Verified.** Import will not overwrite an inherited row. If the only image at that import position is inherited, the import creates a new row and moves the inherited row aside. That is an insert plus a move, not a replacement of the inherited photograph, and it does not write to the component product. The lifestyle API never targets that slot, because the effective position stops at the end of the owned prefix.

**Proposed.** For the first release, reject both operations when the resolved position is occupied by a `component_inherited` image or would fall after the leading stack-owned run.

- `replace` on an inherited position must fail. It must not update the component image, must not clear the component Shopify id, and must not change other stacks that inherit that component. It also must not be turned into "move the inherited row and insert a stack-owned row", which is what import does, because that would silently convert a replacement into an insertion.
- `insert` into or after the inherited section must fail for the same reason the rebuild would not keep it: the next `stageStack` would move the inherited images to after the new owned position and could leave a gap. Accept insert at a position inside the owned prefix, or one past the end of that prefix (append before the inherited images). Past the end of the whole gallery is not a valid stack position while rebuild behaviour stays as it is.

**Proposed later, only with an explicit rebuild change.** Supporting an owned image after component images means teaching `desiredInheritedPositions` to reserve owned positions in the middle of the gallery and to fill inherited images around them without opening gaps, including when components are added, removed, or reordered. That is a change to stack rebuild and is out of scope for this assessment's recommended first release. Do not change `stageStack` as part of the general submission work.

Ownership can stay independent of position. The first release simply refuses positions the current rebuild cannot keep stable.

## 5. Multiple pending submissions

**Verified.** Several pending rows for one product can exist. The database allows them. The product detail API lists them all. The Images panel acts on the oldest only. The API Update filter is a yes/no `whereHas` on any pending row, so a product with three pending submissions looks the same as a product with one.

**Verified.** Each row can be approved or rejected on its own once it is the oldest remaining pending row. Approval of one does not reject the others. There is no combined plan. Both approvals re-read the current gallery and the current draft LIP. Two lifestyle submissions store the same LIP. Approving both inserts twice at the effective position of the gallery at each approval. The image approved second ends up in front of the image approved first when they share that position. The final order follows approval order, not submission order.

**Verified.** The pending API objects are `ExternalAgentLifestyleSubmission::toAgentSummary`: id, product id, SKU, agent, stored LIP, effective position calculated at read time, status, `awaiting_approval`, sync status, alt text, and submitted time. They do not include an operation, because every current row is an insert at the draft LIP.

**Proposed.** Keep one pending row per file. Do not add a batch object.

- The product detail payload keeps returning every pending row. Add `operation`, requested `position`, effective position against the current gallery, and `image_type` on the general-submission representation. Calculate the effective position when the detail is read, so the agent sees where the image would land now.
- The Images panel lists every pending row, with its own preview, accept, and reject. Accepting one leaves the others pending. The API Update filter can stay, and the action label should show the pending count so the single-row label is not mistaken for the whole queue.
- Apply each acceptance immediately to the gallery as it is at that moment, inside the existing product lock.
- `insert` positions are relative to that moment. Accepting position 2 and then an append does not match accepting the append and then position 2, because the first insert shifts later rows. That is inherent to insert-and-shift. The reliable operator rule is to accept inserts from the lowest requested position to the highest. The panel should warn when an earlier pending insert still exists. A single "accept these" action that applies the chosen inserts in ascending position order inside one transaction is enough for the common case of lifestyle plus flat lay. It is the same approve method, called in a defined order. It is not a new review queue.
- `replace` does not depend on acceptance order as long as each replacement is pinned to the image captured at submission (section 6). Two replacements of different positions can be accepted in either order. Two replacements of the same position: the second becomes stale and must fail.
- Do not reserve empty slots for submissions that are still pending. Pending files stay out of the gallery, which is the current rule, and it is what prevents gaps.

Deterministic final order means: the gallery after a stated sequence of acceptances is determined by insert-and-shift and by stale-replace checks. It does not mean that every approval order produces the same gallery. The API should show the effective position of each pending insert against the current gallery so the operator can see the sequence before accepting.

## 6. Replacement safeguards

**Verified.** The agent has no image-id field today, and the CMS already knows the gallery. Photograph identity is `images.id` plus `photograph_version` plus `image_asset_id`. `photograph_version` advances inside `Image::save` when the photograph changes, including saves that use `withoutEvents`. A position-only change does not advance it. Import and the manual observer both archive the previous row before a byte change. `ImageUploadOperations` locks the image row and refuses a second active upload for the same product and asset hash.

There is no compare-and-set on lifestyle approval beyond "the draft LIP is still the stored LIP" and "the submission is still pending". A manual insert, delete, or reorder after submission still allows approval. The image is inserted at whatever the effective position is at approval time.

**Proposed.** On `replace` submission, under a lock on the product's active images, resolve the active image whose position is the requested position.

- If no active image has that position, reject the request. Do not create a pending row. Do not append.
- If that image is `component_inherited`, reject the request (section 4).
- Otherwise store, on the submission, `target_image_id`, `target_photograph_version`, `target_image_asset_id`, and `target_position`. The agent does not send these. They are not part of the lifestyle response.

On acceptance, lock the submission, the product, and the target image.

- The submission must still be pending.
- The target row must still be active, still on that product, still at `target_position`, still on `target_photograph_version`, and still on `target_image_asset_id`.
- If any of those differ, fail the acceptance, leave the gallery unchanged, and leave the submission pending or mark it failed with an explicit stale reason. Do not replace whichever image now sits at that position. Do not convert the replacement into an insert.
- A manual gallery edit that changes the file, removes the row, or moves it to another position makes the replacement stale. A manual edit that only changes a different image, and leaves this image at the same position and version, still allows the replacement.
- An insert accepted earlier, which shifts this image, makes the replacement stale. The operator rejects it or the agent submits a new replacement after reading the updated gallery. That is the safe outcome the business asked for.
- Concurrent acceptance is serialized by the existing `lockForUpdate` on the submission and the product. The second transaction sees the first commit's version or position and fails the stale check.

**Proposed preview.** The current modal ([resources/views/filament/partials/api-lifestyle-submission-preview.blade.php](../resources/views/filament/partials/api-lifestyle-submission-preview.blade.php)) shows the submitted file, the agent, the time, the requested position, the actual insertion position, and the alt text. It does not show the image that already occupies the slot. Extend that partial, for `replace` only, with the current image at `target_position` beside the proposed file, plus a line that the acceptance will fail if that current image has changed. Insert preview can keep a single image and the shift explanation it already has.

## 7. Filename generation and versioning

**Verified.** The agent never supplies the Shopify filename. Lifestyle approval assigns `{handle}-{position}-v{version}.{extension}` from the product handle, the effective position at approval, and `nextAvailableImportVersion`. The same helpers serve S3 import and inherited filenames (`ComponentStackPropagation::assignInheritedFilename`). Inherited filenames are assigned only for a new local row that does not already have a version, a Shopify id, or an active upload claim. `stageStack` does not rename an existing stack-owned file. The versioned-stack test asserts the owned `…-1-v1.jpg` survives a rebuild while the inherited row gets a different filename.

**Verified.** The same photograph on two products is two image rows and one `image_assets` row when the bytes match. Filenames differ because they contain the product handle. `DuplicateImagePreventionTest` asserts that a shared asset hash is not image identity. Upload claims are per Shopify product id plus asset hash, so the same bytes on two products do not share a claim.

**Verified weaknesses.**

- The position number inside the filename is the position used when that version was assigned. After an insert shift, the moved image keeps the old name. Uniqueness holds because the next assignment at the old position sees the old name and increments. Shopify then has a filename whose position number is historical. Repeated sync does not increment the version, because the filename is not rewritten on a position-only shift. That part is what we want.
- `nextAvailableImportVersion` only sees filenames still stored on current image rows. A deleted row, an `image_revisions` snapshot, and a Shopify file that is no longer referenced locally are invisible. A later image can reuse a version that Shopify still has if the local row was removed before the remote file was removed.
- The scan prefix is derived by taking the version-1 `.jpg` sample and cutting off the suffix `1.jpg`. It matches this service's own `{handle}-{position}-v{n}.{ext}` pattern. Title-based auto names (`{title}-{index}.ext` from `generateForImage`) do not reserve an import version. Lifestyle approval overwrites the auto name immediately after create when `first_image_auto_rename_completed_at` is set, so the stored name is the versioned one. The test asserts it is not the zero-padded auto name.
- Inserting the same bytes again always creates a new row and a new version when the position prefix collides. There is no "same photograph, skip the version bump" check on the lifestyle path, because that path never replaces.

**Proposed.**

- Keep assigning the filename in the CMS at acceptance, never from the agent.
- `insert` and append: new row, `nextAvailableImportVersion` at the effective position, same as lifestyle approval. Shifted rows keep their filenames.
- `replace`: keep the row. If the new bytes differ, set the filename version to `nextAvailableImportVersion(position, current + 1)` and archive the old row. If the bytes match, keep the version. This is the import rule and it avoids a version bump for a resubmitted identical file.
- Stack rebuild and repeated Shopify sync: do not rename stack-owned or already versioned files. The upload claim remains the guard against a second create of the same bytes on the same product.
- The same photograph on several products: keep sharing the asset by SHA-256 and keep per-product filenames and image rows.
- Do not rewrite filenames of images that only moved. Do not scan `image_revisions` in the first release. Document the deleted-row version reuse as a known limit. Closing it means also remembering filenames of removed rows, which is a separate filename-history change.

## 8. Shared flat lay images

**Verified.** Nothing in submission deduplication stops the same file being stored for three SKUs. The idempotency key is per agent, not per file. The content fingerprint includes the product id, so the same bytes and the same alt text on another product are a different submission. `storeBytesAsAsset` finds an existing `image_assets` row by SHA-256 and reuses the storage path. Each acceptance creates its own `images` row with its own position, alt text, approval version, and ownership. Replacing or deleting one product's image row does not update the other product's row.

**Verified.** The shared risk is the file, not the gallery row. `assetIsReferenced` and `assetIsReferencedByAnotherProduct` protect the asset during approved product deletion. `ImageObserver::deleted` does not. A single-image delete on one of the three products can remove the shared object. The asset row's `original_filename` is also first-writer-wins; gallery behaviour does not depend on it.

**Proposed.** Keep one asset per SHA-256 and one image row per product. Do not add a "shared flat lay" link between products. Each submission keeps its own position, alt text, approval, and rejection. Before deleting a stored file, use the same reference check product deletion already uses: another image, another submission, or `last_shopify_synced_image_asset_id`. That change protects flat lays and any other shared backup. It does not couple the three galleries.

A flat lay that is also the earliest unclassified photograph on a component will be copied onto stacks by `componentSource`. Designate `flat_lay` in the acceptance transaction and exclude that role next to the existing `lifestyle` exclusion. A flat lay on a stack must be stored as `stack_owned` with a null source, so repair and rebuild do not treat it as a component copy.

## 9. Approval and synchronization

**Verified current path.**

1. The agent posts a file. The CMS stores an asset and a pending submission.
2. The product list API Update filter and the Images panel show that a submission is waiting.
3. A CMS user accepts or rejects. Reject leaves the gallery unchanged. Accept inserts a gallery image, invalidates the product approval version, and marks alt text pending review.
4. Existing alt review and the existing two-person product approval run as they do for any gallery edit.
5. Existing image sync (`ProductShopifyUpdater`, selected-image sync, stack image sync) publishes only after those gates. The agent has no Shopify credential.

**Proposed.** Insert and replace both stop at step 3. Replace updates the chosen row instead of inserting one, using the stale-target check. It still increments `approval_version` when the photograph changes, still sets alt text to `pending_review`, and still sets `needs_shopify_image_sync`. It still does not call Shopify. The external agent still cannot approve or sync.

Keep the current authentication, write-status list, image validation, managed storage, idempotency, and `releaseForProductDeletion` behaviour. Extend the deletion reference check for any new foreign keys on the submission, and for the shared-file delete guard in section 8.

`image_type` is recorded on the submission and, when it is `lifestyle` or `flat_lay`, written with `ImageGenerationEvidence::designate` in the same transaction as the gallery change. It is not an approval and it is not a position.

## 10. Backward compatibility

**Verified impact if the lifestyle path is left byte-for-byte and the general path is additive.**

| Area | Impact |
| --- | --- |
| Pending lifestyle rows | Still approved by the current `approve` branch: draft LIP check, insert, shift. New columns default so those rows do not become replacements. |
| Accepted lifestyle rows | Remain linked through `image_id`. Sync status still derives from the image's Shopify id, sync flag, and alt status (`currentSyncStatus`). |
| Existing API clients | Lifestyle URLs, fields, status codes, and the old content fingerprint stay. The new URL is additive. |
| LIP positioning | Still the only position source for the lifestyle routes. The general route ignores the draft LIP and uses `position`. Accepting a general insert does not write `new_product_drafts.lifestyle_image_position`. |
| Manual image management | Create, edit, reorder, duplicate hiding, and delete stay. The shared-file delete guard is the one observer change, and it only skips a delete when another row still needs the file. |
| Bulk S3 import | Unchanged. It remains the path for operator file drops. It can still relocate an inherited image when an import targets that slot. That behaviour is separate from agent replace, which will reject the inherited slot. |
| Stack rebuild and propagation | Unchanged in the recommended release. Agent inserts are limited to the owned prefix so a later rebuild does not reorder them. |
| Product deletion | Still releases submission rows and unreferenced assets. New nullable foreign keys should `nullOnDelete` the same way `image_id` does. |
| Approval and sync jobs | Still triggered only after CMS acceptance changes the gallery and the existing approval gates pass. Submission itself still does not dispatch a Shopify write. |

**Proposed migration.** One additive migration on `external_agent_lifestyle_submissions`. No change to `images` is required for the first release.

| Column | Purpose | Existing rows |
| --- | --- | --- |
| `placement_mode` string, default `draft_lip` | Selects the legacy approve branch | Stay on the LIP insert path |
| `operation` string, default `insert` | `insert` or `replace` | Insert |
| `image_type` string, nullable | Descriptive label | Null |
| `target_image_id` nullable FK to `images`, `nullOnDelete` | Replace target | Null |
| `target_photograph_version` unsigned integer, nullable | Stale detection | Null |
| `target_image_asset_id` nullable FK to `image_assets`, `nullOnDelete` | Stale detection | Null |
| `target_position` unsigned integer, nullable | Position captured with the target | Null |

`lifestyle_image_position` remains the stored requested position for both paths. The lifestyle response keeps using that name. The general response can call it `position`. Do not rename the table or the column in this release.

Index needs: the current `(product_id, status)` index already supports the pending list. No new uniqueness constraint. In particular, do not add "one pending row per product".

`image_generation_designations.role` is `string(20)`. Adding the code role `flat_lay` does not need a migration. `ComponentPhotographSelector` must treat that role like `lifestyle` or a flat lay can become the component photograph that stacks copy.

## 11. Recommended behaviour

### API contract

**Proposed.** `POST /api/v1/image-submissions` as specified in section 2. `POST /api/v1/products/{id}/lifestyle-submissions` and `POST /api/v1/lifestyle-submissions` stay as they are, including LIP placement.

Validation failures stay HTTP 422 with the existing blocker codes where they already apply (`gallery_order_unresolved`, `stack_rebuild_pending`, and the product-identity codes). Add explicit errors for a bad `operation`, a non-positive `position`, a `replace` with no image at that position, a `replace` or `insert` in the inherited section of a stack, and a stale replacement at acceptance time. Stale acceptance should not be a silent 200.

### Insert

**Proposed.**

- Resolve the effective position as `min(requested, activeCount + 1)` on an individual product whose active positions are `1..n`.
- On a stack, `activeCount` for this operation is the leading stack-owned count, not the full gallery length. Effective position is inside that prefix or one past it.
- Shift active images at or after that position. Create one product-owned or stack-owned row. Leave every existing image and its Shopify id in place.
- If the request is past the end of the allowed range, append at the next position. Do not create a gap.
- Designate `lifestyle` or `flat_lay` when `image_type` says so. Other types, including `packshot` and an omitted type, stay unclassified unless a later role is added. Unclassified does not move the image.

### Replace

**Proposed.**

- Require an active, non-inherited image at the requested position at submission time, and the same image id, photograph version, asset, and position at acceptance time.
- Replace that row's photograph. Archive the previous attributes. Keep the row id. Clear the Shopify media identity the way import replacement does, so sync creates the new file instead of pretending the old media is the new photograph.
- Keep every other row and its position.
- If the target is gone, moved, or already replaced, fail. Never insert instead.

### Stacks

**Proposed.** First release: stack-owned images remain a leading block; inherited images remain after them; rebuild code stays as it is. Positions after component images are rejected with a clear error, not stored for later. Replacing an inherited image is rejected. A future phase can allow mixed positions only by changing `desiredInheritedPositions` and proving that add, remove, and reorder of components preserve each stack-owned image's place without gaps.

### Multiple pending rows

**Proposed.** Many pending rows per product, independent accept and reject, full list in the product API and in the Images panel, inserts applied low position to high when several are accepted together, replacements pinned to the captured image so approval order cannot hit a different photograph.

### CMS interface

**Proposed.**

- API Update opens a list when more than one submission is pending.
- Each entry shows operation, image type, requested position, effective position, alt text, and the file preview.
- Replace shows the current gallery image and the proposed image side by side.
- Accept and reject stay on this panel. No new Filament resource.
- The product list filter continues to mean "has a pending submission". Show the count on the image action.

## 12. Regression testing

Existing tests that must stay green, because they describe the production lifestyle and stack contracts:

- [tests/Feature/ExternalAgentLifestyleSubmissionTest.php](../tests/Feature/ExternalAgentLifestyleSubmissionTest.php) — LIP insert, append, stack prefix, idempotency, SKU ambiguity, status refusal, filename versions, stack rebuild after accept.
- [tests/Feature/ExternalAgentLifestyleApiTest.php](../tests/Feature/ExternalAgentLifestyleApiTest.php) and [tests/Feature/ApiLifestyleSubmissionPreviewTest.php](../tests/Feature/ApiLifestyleSubmissionPreviewTest.php) — read API, pending list, preview.
- [tests/Feature/ExternalAgentProductDeletionTest.php](../tests/Feature/ExternalAgentProductDeletionTest.php) — submission release and shared assets.
- [tests/Feature/ComponentStackPropagationTest.php](../tests/Feature/ComponentStackPropagationTest.php), [tests/Feature/StackImageRebuildSourceTest.php](../tests/Feature/StackImageRebuildSourceTest.php), and [tests/Feature/StackOrderAndReminderEpisodeTest.php](../tests/Feature/StackOrderAndReminderEpisodeTest.php) — owned positions survive rebuild, inherited order follows components.
- [tests/Feature/DuplicateImagePreventionTest.php](../tests/Feature/DuplicateImagePreventionTest.php) and [tests/Feature/ShopifyImageImportDefectsTest.php](../tests/Feature/ShopifyImageImportDefectsTest.php) — import replacement, inherited images not overwritten, filename versions.
- [tests/Feature/ShopifyImageProtectionTest.php](../tests/Feature/ShopifyImageProtectionTest.php) — sync still waits for approval.

New tests for the general route, before any production use:

- Insert at position 1, 2, and 3 on an individual product shifts the later rows and keeps their Shopify ids and filenames.
- Insert past the end appends at `count + 1` and does not leave a hole.
- Replace at an occupied position swaps that row only, archives the previous revision, bumps the filename version, and leaves the neighbours in place.
- Replace of an empty position, a zero position, or a position past the end is rejected and creates no row.
- Replace after the target is moved, deleted, or given a new asset fails and does not change the image now at that position.
- Stack insert at the end of the owned prefix stays in front of inherited images after `stageStack`.
- Stack insert or replace on an inherited position is rejected, and the component product's image id, asset, and Shopify id are unchanged.
- Two pending inserts and one pending replace on one SKU appear in the product detail list and can be accepted or rejected independently.
- Accepting inserts from low position to high lands them at the requested positions. The test should also record the different result when a higher position is accepted first, so the order rule does not regress quietly.
- The same JPEG posted to three SKUs with three idempotency keys creates three image rows, one asset, and three independent alt texts. Deleting one image row does not delete the file while another row references it.
- A `flat_lay` on a component at a position ahead of the original is not the photograph `componentSource` copies.
- An unchanged lifestyle request still returns the original submission for the same idempotency key and still 409s when the file or alt text differs.
- A lifestyle approval still refuses when the draft LIP changes after submission.

## 13. Effort and phases

Estimates are engineering days for one developer who already knows this Laravel and Filament code, including the tests above. They exclude a rebuild redesign, production deployment, and live Shopify verification.

| Phase | What lands | Estimate |
| --- | --- | --- |
| 1. Additive contract | Migration, new route, explicit insert for individual products and the stack owned prefix, lifestyle path untouched | 4–6 days |
| 2. Replace | Target snapshot, stale check, archive, filename bump, inherited position rejected | 4–6 days |
| 3. Review UI | All pending rows, count, side-by-side replace preview, accept-in-position-order | 3–5 days |
| 4. Classification and shared files | `flat_lay` role excluded from component source, shared asset delete guard, three-SKU flat lay test | 2–4 days |
| 5. Regression pass | The existing lifestyle, import, and stack suites plus the new cases | 2–3 days |

Recommended total for the safe release: **15–24 engineering days**.

A later phase that allows stack-owned images after inherited component images is not included. The original external-agent assessment put interleaved stack positions at the high end of a 5–9 day gallery-order effort, and that was before this rebuild behaviour was fixed in code. Re-estimate that phase only after the business accepts a rebuild change. It has to cover add, remove, and reorder of components, repair, and Shopify reorder, and it must not ship inside phases 1–5.

## 14. Business decisions required first

1. Confirm that the first release rejects a stack position inside or after the inherited component images, and that images after components wait for a separate rebuild change. The agreed stack arrangement (lifestyle, flat lay, then components) fits the current rebuild. An image after the components does not survive it.
2. Confirm that replacing the image in an inherited slot is rejected, rather than writing a stack-only override or changing the component.
3. Confirm that `image_type` does not select the position, and that `lifestyle` and `flat_lay` are excluded from the photograph stacks copy. `packshot` can stay unclassified so the earliest original remains eligible.
4. Confirm that operators accept multiple inserts from lowest position to highest when they want the requested positions to be the final positions, and that a replacement whose target moved is failed rather than applied to a different image.
5. Confirm that a shared flat lay is three independent gallery rows over one stored file, and that deleting it from one product must not delete the file the others use.

No application change should start until those five are accepted. The lifestyle API can stay in production unchanged while they are decided.
