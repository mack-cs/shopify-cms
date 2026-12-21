# External Agent API — read-only stock prediction data

These routes return the stock prediction results and the retained inputs already stored for a completed prediction run. They do not run, train, or change the prediction process.

Authentication is the existing bearer token from `EXTERNAL_AGENT_TOKEN_HASHES`. The agent name must also be listed in `EXTERNAL_AGENT_STOCK_PREDICTION_READERS`. This permission is separate from `EXTERNAL_AGENT_PROCUREMENT_READERS`. An authenticated agent that is not on the stock-prediction list receives 403.

```bash
curl -sS -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" \
  "https://<host>/api/v1/stock-predictions?per_page=25"
```

## Endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/v1/stock-predictions` | Stored prediction results |
| GET | `/api/v1/stock-predictions/inputs` | Retained movement and incoming-stock inputs |
| GET | `/api/v1/stock-predictions/{sku}` | Stored inputs and results for one SKU |

The inputs route is registered before the SKU route. `{sku}` is matched without regard to case. Other HTTP methods are not registered and return 405.

## Calculation dates

When `calculation_date` is omitted, the API uses the latest completed prediction run. A failed, queued, or running run is not used. Requesting the date of a run that did not complete returns 404.

`calculation_date` is the business date of the run. `generated_at` is the timestamp stored on the prediction row. Those two values can differ. The local 18 August 2026 run, for example, was generated on 17 August 2026.

A rerun of the same calculation date replaces that date's stored prediction rows and incoming-stock snapshot. Earlier calculation dates remain.

## Filters and pagination

| Parameter | Meaning |
| --- | --- |
| `calculation_date` | Exact `Y-m-d` date of a completed run |
| `sku` | Exact SKU, case-insensitive |
| `action_status` | Stored action status, for example `ORDER_NOW` |
| `vendor` | Exact vendor, case-insensitive |
| `generated_from`, `generated_to` | `Y-m-d` range on the prediction `generated_at` |
| `page` | Page number, starting at 1 |
| `per_page` | 1 to 100. Default 25 |

The prediction list applies these filters to `procurement_predictions`. The inputs list pages the movement rows linked to that prediction run. Action status, vendor, and generated-date filters keep a movement row only when the same run has a matching prediction for that SKU.

Pagination matches the other external-agent lists. The JSON has `data`, `current_page`, `per_page`, `next_page_url`, and `prev_page_url`. There is no total count. The next-page URL keeps the query parameters from the request.

## Prediction results

Each result row uses the stored prediction values.

| Field | Meaning |
| --- | --- |
| `calculation_date` | Run date |
| `generated_at` | Stored generation timestamp |
| `sku`, `product_name`, `variant_name` | Product identification |
| `shopify_product_id`, `shopify_variant_id` | Shopify identifiers |
| `vendor`, `product_type` | Stored catalogue labels |
| `current_inventory` | Inventory stored with the result |
| `average_weekly_demand` | Stored average weekly demand |
| `predicted_weekly_demand` | Stored predicted weekly demand |
| `estimated_days_of_stock_remaining` | Stored days remaining |
| `predicted_runout_date` | Stored run-out date |
| `recommended_order_by_date` | Stored order-by date |
| `stock_required_for_attention_horizon` | Stored horizon quantity |
| `stock_required_for_lead_time` | Stored lead-time quantity |
| `preliminary_order_quantity` | Stored preliminary quantity |
| `quantity_on_order` | Stored quantity on order |
| `projected_inventory_position` | Stored projected position |
| `recommended_order_before_incoming_stock` | Stored quantity before incoming stock |
| `additional_order_required` | Stored additional quantity |
| `incoming_stock_covers_requirement` | Stored cover flag |
| `stockout_before_incoming_arrival` | Stored stockout flag |
| `procurement_actioned` | Stored actioned flag |
| `ignore` | Stored ignore flag |
| `action_status`, `action_reason` | Stored action |
| `data_quality_status`, `data_quality_warning` | Stored data-quality result |

```bash
curl -sS -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" \
  "https://<host>/api/v1/stock-predictions?sku=LAB0148"
```

Local response for the latest completed run:

```json
{
  "current_page": 1,
  "per_page": 25,
  "data": [
    {
      "calculation_date": "2026-08-25",
      "generated_at": "2026-08-25T11:55:48+02:00",
      "sku": "LAB0148",
      "product_name": "Corona Sunsets Bracelet",
      "variant_name": "Default Title",
      "shopify_product_id": "gid://shopify/Product/8516760633480",
      "shopify_variant_id": "gid://shopify/ProductVariant/43378552701064",
      "vendor": "Elevated Basics",
      "product_type": "Bracelets",
      "current_inventory": 0,
      "average_weekly_demand": "0.4254",
      "predicted_weekly_demand": "4.7082",
      "estimated_days_of_stock_remaining": "0.00",
      "predicted_runout_date": "2026-08-25",
      "recommended_order_by_date": null,
      "stock_required_for_attention_horizon": 15,
      "stock_required_for_lead_time": 38,
      "preliminary_order_quantity": 48,
      "quantity_on_order": 0,
      "projected_inventory_position": 0,
      "recommended_order_before_incoming_stock": 48,
      "additional_order_required": 48,
      "incoming_stock_covers_requirement": false,
      "stockout_before_incoming_arrival": false,
      "procurement_actioned": false,
      "ignore": false,
      "action_status": "ORDER_NOW",
      "action_reason": "Current stock covers about 0.0 days, below the 56-day replenishment lead time.",
      "data_quality_status": "WARNING",
      "data_quality_warning": "Inventory availability uses observed snapshot days only (shopify_inventory_snapshots). Product is currently on sale. Historical demand may not represent demand during the active promotion."
    }
  ]
}
```

## Inputs

The inputs list returns the movement row stored on the movement run linked to the selected prediction run. It does not read a newer movement run. Each row also includes the incoming-stock snapshot stored for that prediction run, when that snapshot exists.

`movement_snapshot_available` is true when the linked movement run is completed. `incoming_stock_snapshot_available` is true when the prediction run stored an incoming-stock snapshot. `movement_available` and `incoming_stock_available` describe the individual SKU. When a snapshot or a SKU row is missing, the corresponding object is null.

Movement fields are the stored SKU, CMS product and variant ids, titles, Shopify ids, vendor, product type, product kind, analysis dates, months analysed, direct and stack-attributed unit counts, contributing stack SKUs, combined unit counts, order count, average monthly units, units per 30 days, months with sales, sales consistency, first and last sale dates, days since last sale, inventory snapshot coverage, in-stock and out-of-stock days, units sold per 30 in-stock days, opening, average, and closing inventory, current inventory, inventory tracking and status, movement score and classification, recommended action, price, compare-at price, discount percentage, on-sale status, and the data-quality note.

Incoming-stock fields are SKU, CMS variant id, Shopify ids, calculation date, total quantity on order, ignore flag, procurement-actioned flag, source-changed timestamp, and snapshot timestamp. Phase order fields and the source sheet name are omitted. Live purchase orders remain on the procurement API.

```bash
curl -sS -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" \
  "https://<host>/api/v1/stock-predictions/inputs?sku=LAB0148"
```

```json
{
  "calculation_date": "2026-08-25",
  "movement_snapshot_available": true,
  "incoming_stock_snapshot_available": true,
  "data": [
    {
      "calculation_date": "2026-08-25",
      "sku": "LAB0148",
      "movement_snapshot_available": true,
      "movement_available": true,
      "incoming_stock_snapshot_available": true,
      "incoming_stock_available": true,
      "movement": {
        "sku": "LAB0148",
        "product_title": "Corona Sunsets Bracelet",
        "vendor": "Elevated Basics",
        "product_kind": "standard",
        "analysis_start_date": "2026-02-26",
        "analysis_end_date": "2026-08-25",
        "months_analysed": "5.95",
        "direct_net_units_sold": 11,
        "stack_attributed_net_units": 0,
        "contributing_stack_skus": null,
        "net_units_sold": 11,
        "order_count": 11,
        "in_stock_days": 36,
        "out_of_stock_days": 12,
        "current_inventory": 0,
        "movement_classification": "slow_moving",
        "recommended_action": "monitor",
        "currently_on_sale": true
      },
      "incoming_stock": {
        "sku": "LAB0148",
        "variant_id": 217,
        "shopify_variant_id": "gid://shopify/ProductVariant/43378552701064",
        "calculation_date": "2026-08-25",
        "total_quantity_on_order": 0,
        "ignore": false,
        "procurement_actioned": false,
        "source_changed_at": "2026-08-13T21:16:15+02:00",
        "snapshot_at": "2026-08-25T11:48:09+02:00"
      }
    }
  ]
}
```

The live inputs response includes the full stored movement field list. The example above shows the identifying and quantity fields.

## One SKU

`GET /api/v1/stock-predictions/LAB0148` returns `{ "data": [ ... ] }`. Each match includes the availability flags, the stored result, the linked movement row, and the incoming-stock snapshot. An unknown SKU returns 404 `{ "message": "SKU not found." }`.

The local 25 August 2026 match for `LAB0148` has predicted weekly demand `4.7082`, generated at `2026-08-25T11:55:48+02:00`, movement net units `11` for 26 February 2026 through 25 August 2026, and incoming quantity `0`.

## Historical availability

The local database currently has completed runs from 5 August 2026 through 25 August 2026. The 5 August run has prediction results and a linked movement snapshot, and no incoming-stock snapshot. For that date the API returns `incoming_stock_snapshot_available: false` and `incoming_stock: null`. It does not fill the gap from current purchase orders.

The 21 August 2026 run failed. A request for that date returns 404. The latest completed run remains 25 August 2026.

Order lines, daily inventory files, and catalogue downloads used while a run was produced are not stored as that run's input. The retained inputs are the linked movement rows and the incoming-stock snapshot.

## Errors

| Status | When |
| --- | --- |
| 401 | Missing or unknown bearer token. Body `{ "message": "Invalid external agent credential." }` |
| 403 | Token is valid and the agent is not in `EXTERNAL_AGENT_STOCK_PREDICTION_READERS` |
| 404 | No completed run, no completed run for that date, or unknown SKU |
| 405 | Any method other than GET |
| 422 | A query parameter is the wrong type or format |

Every response is `Cache-Control: private, no-store`. A completed request writes `External agent stock prediction read.` with the agent name, HTTP method, path, and status. The token is not logged.

## Configuration

```text
EXTERNAL_AGENT_STOCK_PREDICTION_READERS=claude
```

Use the name already configured as a key in `EXTERNAL_AGENT_TOKEN_HASHES`. An empty value denies every agent. No migration is required. If configuration is cached, reload it after changing the value.
