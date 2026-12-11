# External Agent API — Lifestyle and flat lay submissions

The agent submits a lifestyle or flat lay photograph. The CMS chooses the gallery position from the product type and the image type. A person accepts or rejects the submission in the CMS. Acceptance updates the local gallery only. The agent never writes to Shopify.

`POST /api/v1/lifestyle-submissions` remains available. It still places a lifestyle image at the draft lifestyle image position. It uses the same authentication, product status rules, image checks, storage, and approval service, and it cannot insert a second lifestyle image.

## Gallery positions

These positions apply to accepted agent images. Images added or reordered by hand in the CMS are not forced into this order.

Individual products:

| Position | Image |
| --- | --- |
| 1 | Original product photograph |
| 2 | Lifestyle |
| 3 | Flat lay |

Stacks:

| Position | Image |
| --- | --- |
| 1 | Lifestyle |
| 2 | Flat lay |
| 3 onward | Other stack-owned images, then inherited component images |

The canonical position is returned as `intended_position`. `effective_position` is where the image will be inserted or replaced in the gallery that exists now. If only one of the two images has been accepted, it occupies the first agent slot and later images shift. No empty position is reserved for the image that has not arrived. When both have been accepted, the gallery follows the table above.

An individual product with only its original photograph therefore reports flat lay as intended position 3 and effective position 2. After a lifestyle image is also accepted, the flat lay is at position 3.

## Endpoint

`POST /api/v1/image-submissions`

`POST /api/v1/products/{id}/image-submissions` accepts the same fields without `sku`. Use the SKU endpoint unless the CMS product id is already known.

Authentication is the existing bearer token. The product status must be in `EXTERNAL_AGENT_WRITE_STATUSES`, and the operation must be allowed for that status. The body is `multipart/form-data`. `position` is optional. The other fields are required.

| Field | Values |
| --- | --- |
| `sku` | One exact SKU. Matching ignores case and surrounding spaces. Required on the SKU endpoint. |
| `image` | JPEG or PNG file. The existing size limits apply. The CMS does not resize or compress the file. |
| `image_type` | `lifestyle` or `flat_lay` |
| `operation` | `insert` or `replace` |
| `alt_text` | Plain text, required, at most 125 characters. |
| `idempotency_key` | Up to 255 characters. Retries of the same request must reuse it. |
| `position` | Optional. A positive whole number. Allowed only on `replace`. It selects the existing gallery image to replace. Omit it to keep classification-based replacement. |

The CMS generates the Shopify filename. Do not send a filename.

### Insert

```http
POST /api/v1/image-submissions
Authorization: Bearer <agent token>
Content-Type: multipart/form-data

sku: LRB0015
image: <file>
image_type: lifestyle
operation: insert
alt_text: A bracelet worn beside a window.
idempotency_key: lrb0015-lifestyle-2026-12-11
```

```json
{
  "data": {
    "id": 1201,
    "product_id": 88,
    "sku": "LRB0015",
    "agent": "prod-agent",
    "image_type": "lifestyle",
    "operation": "insert",
    "intended_position": 2,
    "effective_position": 2,
    "status": "pending",
    "awaiting_approval": true,
    "sync_status": "awaiting_approval",
    "alt_text": "A bracelet worn beside a window.",
    "submitted_at": "2026-12-11T08:15:00+00:00"
  }
}
```

A new submission returns 201. The same request, including the same file bytes and alt text, returns 200 with the same `id`.

Insert is rejected when that image type is already in the gallery. It does not overwrite the existing image. Use `replace`.

### Replace

Submit `operation: replace` for an image type that is already in the gallery. The CMS records the current image id, photograph version, asset, and position. Acceptance checks those values again. If the image was moved, edited, or removed, acceptance fails and the gallery is left unchanged. Reject that submission and send the replacement again.

```http
POST /api/v1/image-submissions
Authorization: Bearer <agent token>

sku: LRB0015
image: <file>
image_type: lifestyle
operation: replace
alt_text: A bracelet in the evening light.
idempotency_key: lrb0015-lifestyle-replace-2026-12-11
```

The response uses the same fields. `effective_position` is the current position of the lifestyle or flat lay image, which can differ from `intended_position` when an older lifestyle submission was placed by the draft lifestyle image position. `requested_position` is null unless `position` was sent.

Replacement is rejected when no image of that type exists. The same file bytes cannot replace the image that already contains them.

Original photographs and inherited component images cannot be replaced. The image type is taken from the CMS classification, not from the current position. If the gallery order is ambiguous, or a stored classification no longer matches the photograph, the CMS returns a blocker and does not guess.

### Replace by position

Send `position` to refresh an existing gallery image, including one that was uploaded before classification existed. The CMS does not turn a replacement into an insertion. Sending `position` with `insert` is rejected. The idempotency fingerprint includes the requested position, so the same key with a different position is a different request.

```http
POST /api/v1/image-submissions
Authorization: Bearer <agent token>

sku: LRB0015
image: <file>
image_type: lifestyle
operation: replace
position: 2
alt_text: A bracelet in the evening light.
idempotency_key: lrb0015-lifestyle-position-2
```

```json
{
  "data": {
    "image_type": "lifestyle",
    "operation": "replace",
    "intended_position": 2,
    "requested_position": 2,
    "effective_position": 2,
    "status": "pending",
    "awaiting_approval": true
  }
}
```

On an individual product, position 1 is protected as the original photograph unless a later image is explicitly classified as the original, in which case that image is protected instead. An unclassified image can be replaced at position 2 as a lifestyle image and at position 3 as a flat lay. An explicit classification that disagrees with `image_type` is rejected.

On a stack that already has explicit ownership, an unclassified image can be replaced only when its ownership is `stack_owned`, its component source is empty, and the position is the lifestyle or flat lay slot for the submitted type. Position 1 is not treated as stack-owned merely because it is first. An inherited component image is rejected. Acceptance classifies the replaced image as the submitted type and does not add a gallery row.

The submission stores the target image id, product, position, photograph version, asset, classification, and ownership. Acceptance locks that same image and checks those values again. If the image was moved, deleted, reclassified, or its ownership changed, acceptance fails and the gallery stays as it was. The image that now sits at the requested position is not used instead.

`POST /api/v1/products/{id}/image-submissions` accepts the same fields, including `position`, without `sku`.

### Historical imported stacks

A historical stack is a catalogue import: at least one gallery image still has a Shopify `ProductImage` id or a catalogue observation time, and the stack has no rebuild record, inherited ownership, component source, provenance row, or stack image sync task. Missing ownership alone does not select this path. A gallery of inherited component images stays on the explicit ownership rules, including a gallery that contains only those images.

For a historical stack whose positions are exactly 1, 2, 3, and so on:

- Position 1 is the lifestyle photograph. Replace it with `image_type=lifestyle` and `operation=replace`. Position may be `1` or omitted. Inserting another lifestyle image is rejected.
- A flat lay is inserted at position 2. The images already at position 2 and later keep their ids, files, assets, Shopify ids, filenames, ownership, and order, and move one position later.
- Acceptance classifies the new lifestyle or flat lay as that type and `stack_owned`. The remaining historical photographs are left unclassified.
- Either operation can be accepted first. After one is classified, the other still applies, and a second insert of the same type is rejected.
- Replacing a component photograph, or a flat lay that does not exist yet, is rejected. Duplicate or missing positions are rejected and are not renumbered by the submission.

Accepting one of these images does not rebuild the stack or copy component photographs. A stack whose positions are duplicated stays blocked until those positions are corrected in the CMS.

### Shared flat lay

Submit the same photograph once per SKU. Each request needs its own idempotency key and can carry different alt text.

```http
POST /api/v1/image-submissions
sku: LRB0015
image: <the same file>
image_type: flat_lay
operation: insert
alt_text: Bracelet and earrings arranged on linen.
idempotency_key: flat-lay-2026-12-11-lrb0015

POST /api/v1/image-submissions
sku: LRB0046
image: <the same file>
image_type: flat_lay
operation: insert
alt_text: Earrings and bracelet arranged on linen.
idempotency_key: flat-lay-2026-12-11-lrb0046
```

Each SKU has its own submission, acceptance, gallery row, alt text, and filename. The file bytes are stored once. Deleting or replacing one product does not remove that file while another product, submission, or gallery row still references it.

### Both image types

Lifestyle and flat lay may both be waiting for review. Either may be submitted or accepted first. Accepting one does not create a placeholder for the other.

`GET /api/v1/products/{id}` returns every pending row in `pending_image_submissions`. `pending_lifestyle_submissions` still lists lifestyle rows, including a legacy submission, in the existing lifestyle summary.

## Status codes

| Code | When |
| --- | --- |
| 201 | The submission was stored and is waiting for a person to accept it. |
| 200 | The same idempotency key, product, image type, operation, alt text, file, and requested position were already stored. |
| 401 | The bearer token is missing or unknown. |
| 403 | The product status is not writable, the status does not allow this operation, or image submissions are disabled. Read requests still succeed when submissions are disabled. |
| 404 | The SKU or product id does not match a product the agent can address. |
| 409 | The idempotency key was reused with different content, this image type is already pending, another submission already targets this image, the photograph is already pending or already in the gallery, or the SKU matches more than one writable product. |
| 422 | A field is missing or unsupported, the position does not exist or is not eligible, the gallery order is ambiguous, a stack image has no ownership, a stack rebuild is in progress, or the classification is missing, conflicting, already present, or stale. |
| 429 | Another submission for this agent is still being saved, or the rate or daily limit has been reached. |

Validation responses use `errors` keyed by the field or blocker:

| Key | Meaning |
| --- | --- |
| `image_type` | Send `lifestyle` or `flat_lay`. |
| `operation` | Send `insert` or `replace`. |
| `classification_exists` | Insert was used when that image type is already present. |
| `classification_missing` | Replace was used when that image type is not present. |
| `classification_ambiguous` | More than one image has that classification, or the stored classification does not match the current photograph. |
| `gallery_order_unresolved` | Positions are missing, duplicated, or not contiguous, or a stack mixes ownership so the CMS cannot place the image safely. |
| `stack_rebuild_pending` | The stack gallery rebuild is pending, incomplete, or failed. |
| `inherited_image_protected` | The classified image is an inherited component image. |
| `original_image_protected` | The classified image is an original product photograph. |
| `position` | `position` was sent on an insert, or it was not a positive whole number. |
| `position_not_found` | No gallery image is at the requested position. |
| `position_ambiguous` | More than one gallery image is at the requested position. |
| `position_not_eligible` | The requested position is not the lifestyle or flat lay slot for this product and image type. |
| `classification_conflict` | The image at that position is explicitly classified as a different type. |
| `ownership_unresolved` | A stack image has no stack-owned record, so the CMS will not infer one from its position. |
| `stale_replacement` | Returned when a person accepts a replacement whose target image changed after submission. |

## Legacy lifestyle endpoint

`POST /api/v1/lifestyle-submissions` and `POST /api/v1/products/{id}/lifestyle-submissions` are unchanged for the agent that already uses them.

Fields remain `image`, `alt_text`, and `idempotency_key`, plus `sku` on the SKU endpoint. The response still uses `lifestyle_image_position` and `effective_lifestyle_image_position`. Placement still comes from the draft lifestyle image position.

A legacy submission counts as the pending lifestyle image. A second lifestyle submission, on either endpoint, is rejected while one is pending and after one has been accepted. A flat lay submission is still accepted alongside it. A lifestyle image placed by the legacy position is not moved to the canonical position later. Replacing it updates that same gallery row in place. The legacy endpoint is an insertion, so an active or archived product cannot use it to bypass the operation rules below.

## Safety controls

| Setting | Default | Effect |
| --- | --- | --- |
| `EXTERNAL_AGENT_WRITE_STATUSES` | empty | Product statuses that can receive a submission. Empty means every submission returns 403. Production should stay on `draft` until active replacement is launched. |
| `EXTERNAL_AGENT_OPERATION_PERMISSIONS` | draft: insert and replace; active: replace either type, and insert a flat lay only | JSON object of status to allowed operations. A list allows every image type. A map limits each operation to the named types. Archived is omitted, so archived products accept nothing. Active access also requires `active` in `EXTERNAL_AGENT_WRITE_STATUSES`. |
| `EXTERNAL_AGENT_IMAGE_SUBMISSIONS_ENABLED` | `true` | Set `false` to stop image posts without disabling read access. |
| `EXTERNAL_AGENT_SUBMISSION_RATE_PER_MINUTE` | `120` | New submissions per agent per minute. A retry of an existing idempotency key does not count again. |
| `EXTERNAL_AGENT_SUBMISSION_DAILY_LIMIT` | `500` | New submission rows per agent since the start of the day. |

The route also allows up to 600 submission posts per minute so the route limit does not reject a launch of about 80 images before the settings above apply. Read routes remain at 60 requests per minute. One pending submission is allowed per product and image type. The same file cannot be inserted twice into one product. Concurrent posts for one agent are saved one at a time. Manual CMS image management is not counted or blocked by these limits.

There is no limit on the number of images a person manages in the CMS.

## Acceptance

On the product Images panel, API Update lists every pending submission. A replacement shows the existing photograph beside the proposed photograph, with the target position, image type, product status, alt text, submission date, and agent. Accept adds or replaces the local gallery image and marks its alt text for review. Reject leaves the gallery unchanged. Submitting or accepting an image does not write to Shopify. Product approval and Shopify synchronization continue to require the existing two-person approval.

Catalog also has an API Image Submissions page directly below Products. It lists the same submission records for individual products and stacks, in draft or active status. Reviewers can accept or reject one submission, or a selected set. Both the page and API Update call `ExternalAgentLifestyleSubmissionService::approve` and `reject`. A rejection can store an optional reason. Accepting still updates only the local gallery: it does not approve the product, approve the alt text, upload the file to Shopify, or rebuild stacks.

## Filenames

Accepted images receive `{handle}-{position}-v{version}.{extension}`. A replacement receives the next version. Shifting another image to make room does not rename it. Claiming the Shopify upload uses that filename and does not increment the version again. A filename that was assigned or sent to Shopify is remembered after the gallery row is deleted, so a later image does not reuse it. Existing Shopify media is not renamed automatically.
