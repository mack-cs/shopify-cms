# Periodic stack sellability safeguard

The existing Shopify webhook remains the real-time path. The 04:00 daily refresh and the periodic safeguard use the same stack reconciliation, variant locks, write intents and Shopify readback. Each periodic execution reads configured stack associations and required quantities from its own CMS database.

## Schedule and deployment

The default cron expression, `35 */2 * * *`, runs at 00:35, 02:35, 04:35 and every two hours thereafter in Africa/Johannesburg. Set `SHOPIFY_STACK_SELLABILITY_CRON` to change the timing. Refresh Laravel's configuration cache and restart the long-lived workers when deploying. The existing scheduler and the `inventory-reconciliation` connection and queue must be running. Scheduler nodes and workers must use a shared cache that supports distributed locks.

Run `php artisan shopify:check-stack-sellability` to queue the same corrective safeguard manually. The command can make Shopify inventory changes through the queue. Review the `Periodic Shopify stack sellability completed` application log for observed stacks, incomplete reads and verified corrections.

## API request and cost estimates

The safeguard reads up to 10 stack variants per query with up to 20 locations per variant. It then reads up to 50 distinct component variants per query for the active stacks. Shared components are read once during discovery. An already observed stack variant can also supply a component observation. A paginated stack location response falls back to the existing fuller Shopify inventory read. Unavailable or incomplete observations are reported and excluded from corrections.

The ordinary discovery request count is the number of stack batches plus the number of distinct component batches. The examples assume all listed stacks are active, two distinct component variants per stack on average after deduplication, and no pagination or throttling.

| Stack variants | Distinct component variants | Discovery requests | Estimated requested points |
| --- | --- | --- | --- |
| 25 | 50 | 4 | ~1,800 |
| 100 | 200 | 14 | ~7,100 |
| 500 | 1,000 | 70 | ~35,500 |

These conservative planning estimates allow about 65 requested points per stack variant and 3 per component variant. Shopify calculates the actual query cost. The client logs Shopify's requested and actual figures at debug level and pauses when the reported budget is low. The existing client retries short throttles. Longer Retry-After values release the periodic job for a later attempt. [Shopify GraphQL rate limits](https://shopify.dev/docs/apps/build/apis/graphql-admin/rate-limits)

Only discrepancies and stacks with local synchronization problems are rechecked through the existing correction path. A straightforward tracking-only correction adds one read per required component product, four stack reads and one tracking mutation. Enabling tracking can add another read. Policy and per-location quantity mutations are sent only where Shopify differs. A unique queued job and distributed execution lock prevent periodic overlap. The existing draft and variant locks coordinate writes with webhooks and daily reconciliation.

Successful and failed corrections to genuine purchase availability discrepancies include the previous and observed Shopify state, required component quantities and verification outcome. Repeated reports for an unchanged discrepancy are suppressed.

## Verification

The focused regression run passed 157 tests and 1,071 assertions. It covered both correction directions, a zero-stock CONTINUE policy, healthy stacks, shared components, Shopify throttling, incomplete reads, a concurrent variant lock and recovery of an uncertain write. PHP lint and the Git whitespace check passed.
