# External Agent API — read-only procurement

These routes let an existing external agent read purchase orders and trace a SKU back to the purchase-order line that sets the product's Next ETA Date. They do not create or change purchase orders, ETAs, inventory, or Shopify.

Authentication is the existing bearer token from `EXTERNAL_AGENT_TOKEN_HASHES`. The agent name, which is the key in that JSON object, must also be listed in `EXTERNAL_AGENT_PROCUREMENT_READERS`. An authenticated agent that is not on that list receives 403. Image and lifestyle routes are unchanged.

```bash
curl -sS -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" \
  "https://<host>/api/v1/purchase-orders?per_page=25"
```

## Endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/v1/purchase-orders` | List purchase orders, open and closed |
| GET | `/api/v1/purchase-orders/{id}` | One purchase order and its lines |
| GET | `/api/v1/procurement/skus/{sku}` | Procurement records for one SKU |

`{id}` is the CMS purchase-order id. `{sku}` is matched without regard to case. Other HTTP methods are not registered and return 405.

## Purchase order list

Query parameters:

| Parameter | Meaning |
| --- | --- |
| `page` | Page number, starting at 1 |
| `per_page` | 1 to 100. Default 25 |
| `order_number` | Exact purchase-order number, case-insensitive |
| `sku` | Exact line SKU, case-insensitive |
| `status` | `open`, `partially_received`, `received`, or `cancelled` |
| `line_status` | `open` or `cancelled` |
| `product_status` | Shopify product status, for example `active`, `draft`, or `archived` |
| `eta_from`, `eta_to` | `Y-m-d` range on a line ETA |
| `overdue` | `1` for open lines whose ETA is before today in `Africa/Johannesburg` |
| `outstanding_only` | `1` for open lines that still have quantity to receive |
| `updated_from`, `updated_to` | `Y-m-d` range on the purchase order `updated_at` |

Line filters choose which purchase orders are returned. Each returned order still includes all of its lines. Archived and draft products are included unless `product_status` says otherwise. The weekly ETA email's active-only rule is not applied.

Pagination matches the product list. The JSON has `data`, `current_page`, `per_page`, `next_page_url`, and `prev_page_url`. There is no total count. Pass the query parameters again on the next page; the response URLs keep the ones sent on the request.

```json
{
  "current_page": 1,
  "per_page": 25,
  "data": [
    {
      "id": 6,
      "order_number": "LA2601",
      "supplier_name": "Leigh Avenue",
      "order_date": "2026-12-18",
      "status": "Partially received",
      "created_at": "2026-12-18T09:00:00+02:00",
      "updated_at": "2026-12-18T09:00:00+02:00",
      "lines": [
        {
          "id": 25,
          "sku": "LRB0015",
          "product_name": "Mother's Legacy Black and Gold Bracelet",
          "product_status": "active",
          "quantity_ordered": 30,
          "quantity_received": 0,
          "quantity_cancelled": 0,
          "quantity_outstanding": 30,
          "eta_date": "2026-08-28",
          "status": "open",
          "updated_at": "2026-12-18T09:00:00+02:00"
        }
      ]
    }
  ]
}
```

`supplier_name` is the distinct product vendor names on that order. The purchase-order table does not store a supplier. `order_date` is the date the purchase-order record was created. There is no separate order-date column.

`status` uses the existing purchase-order status: `Open`, `Partially received`, `Received`, or `Cancelled`.

`quantity_received` is succeeded receipts. `quantity_outstanding` is ordered minus those receipts while the line is open, and 0 when the line is cancelled. `quantity_cancelled` is that same unreceived quantity once the line status is `cancelled`, and 0 while the line is open.

## One purchase order

`GET /api/v1/purchase-orders/6` returns `{ "data": { ...same object as a list row... } }`. An unknown id returns 404 `{ "message": "Purchase order not found." }`.

## SKU lookup

`GET /api/v1/procurement/skus/LRB0015`

Optional `outstanding_only=1` limits the `lines` array to open lines that still have quantity to receive. `total_outstanding_quantity` stays the full outstanding quantity for that SKU.

`next_eta_date` comes from `NextEtaDateCalculator`: the earliest ETA on an open, outstanding line across the product's variants. `next_eta_order_line_id`, `next_eta_sku`, and `next_eta_purchase_order_number` identify that line. It can belong to another SKU on the same product, because the Shopify date is product-level. `determines_next_eta` is true on that line when it is included in `lines`.

`shopify_eta` is the status already stored on the product. The request does not call Shopify. `enabled` is `PROCUREMENT_NEXT_ETA_SYNC_ENABLED`. `synced_at` is the last successful synchronisation timestamp when one is stored.

```json
{
  "data": [
    {
      "sku": "LRM0119",
      "product_name": "Indigo Coast Bracelet",
      "product_status": "active",
      "next_eta_date": "2026-11-01",
      "next_eta_order_line_id": 41,
      "next_eta_sku": "LRM0119B",
      "next_eta_purchase_order_number": "LA2603",
      "total_outstanding_quantity": 20,
      "shopify_eta": {
        "status": "synced",
        "synced_value": "2026-12-31",
        "synced_at": "2026-12-01T08:00:00+02:00",
        "enabled": false
      },
      "lines": []
    }
  ]
}
```

An unknown SKU returns 404 `{ "message": "SKU not found." }`. More than one product with that SKU returns one object per product.

## Errors

| Status | When |
| --- | --- |
| 401 | Missing or unknown bearer token. Header `WWW-Authenticate: Bearer`. Body `{ "message": "Invalid external agent credential." }` |
| 403 | Token is valid and the agent is not in `EXTERNAL_AGENT_PROCUREMENT_READERS` |
| 404 | Unknown purchase order or SKU |
| 405 | Any method other than GET |
| 422 | A query parameter is the wrong type or an unknown status |

Every procurement response is `Cache-Control: private, no-store`. A completed request writes an application log entry, `External agent procurement read.`, with the agent name, HTTP method, path, and status. The token is not logged.

## Local setup

Add the existing agent name to `.env` and reload config:

```text
EXTERNAL_AGENT_PROCUREMENT_READERS=claude
```

Use the name already configured as a key in `EXTERNAL_AGENT_TOKEN_HASHES`. No migration is required.
