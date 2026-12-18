# Stack inventory reconciliation verification

## 16 December 2026 Change History

The connected CMS database is local. A search of its Change History, failed-job table and workspace logs found zero records matching the 04:01 incident. The database returned zero inventory-change rows for the 68 sampled linked stack products in the incident window and zero intent rows for their variants. The 04:00 Africa/Johannesburg job is a plausible source because it calls the refresh path that writes these fields. The production job identity, original mutation, full intent error and Shopify response remain unverified.

The message shown in the screenshot expands to “An inventory mutation has an uncertain outcome. Operator reconciliation is required.” The refresh path writes it and marks inventory dirty when it finds a variant intent still marked started. The previous refresh could preserve the CMS tracking flag while writing quantity fields from a separate Shopify observation. An untracked observation set the reported location count to zero and represented tracked quantities as blank, even when Shopify still had an inventory level. Those local history entries are consistent with a refresh during an uncertain write. Confirmation of any Shopify quantity mutation requires the original intent or API response.

The previous automatic reconciliation held any started intent whose original desired state it could not confirm. If Shopify had rejected or never applied a request and the outcome remained uncertain, the hold could last indefinitely. A Ready stack could therefore remain tracked and sold out, including cases where the CMS had optimistically stored tracking as off. A causal link between any specific storefront discrepancy and the 04:01 event remains unverified.

## Read-only Shopify verification

| Check | Result |
| --- | --- |
| Configured, linked CMS drafts read | 68 |
| Active Shopify stacks with complete component data evaluated | 24 |
| Ready stacks with tracking on and nonpositive inventory | 4, including LRBU43, LRBU46 and EBB10 |
| Understocked stacks purchasable with tracking off | 1, LRBU30 |
| Other policy or exact-quantity discrepancies | 8 |
| CMS and Shopify tracking flags disagree | 12, overlapping the counts above |
| Evaluated active stacks with a dirty flag or inventory sync error in the connected CMS | 0 |
| Shopify-active stacks without usable CMS component configuration | 25, all with a Shopify component-reference metafield |

Shopify reported LRBU30 available for sale with tracking off while component LRB0080 had 0 of 1 required. Shopify reported LRBU43 unavailable for sale with tracking on and zero available, even though its two components had 11 and 8 available and required one each.

The Shopify Admin API verified EBBM01 as active, untracked and available for sale. Its location still reported −4 available, −3 on hand and 1 committed. The CMS draft has no configured component quantities. The Shopify metafield lists three product identities. Verified source records are needed to restore the required quantities and any repeated components. [Shopify inventory tracking field](https://shopify.dev/docs/api/admin-graphql/2026-01/mutations/inventoryItemUpdate) and [Shopify guidance on inventory retained after tracking is disabled](https://shopify.dev/docs/apps/build/inventory-management-apps/manage-inventory-in-bins).

## Recovery and verification

The daily job and the existing webhook reread component inventory and the stack’s Shopify tracking state. They share the variant inventory lock. The CMS stores the observed state and keeps a dirty flag while a correction is pending. For a confirmed stack-specific intent, reconciliation resolves the intent without resending the mutation. If the old target was not reached, the job waits a full 32-minute inventory writer lease, rereads component and Shopify state, supersedes the old intent and applies the current target. Recoverable errors enter the existing durable webhook retry queue. The Shopify readback verifies tracking, zero available inventory per location, the DENY policy, and any reported purchasability for blocked stacks. Disabling tracking sends no quantity changes.

The writer lease covers this application’s worker and HTTP deadlines. Shopify could complete a delayed request after the lease following a transport failure. The shared lock, fresh reads, absolute targets and location-level compare-and-swap reduce that remaining risk. Intents whose ownership cannot be established and transactional inventory writes retain the existing manual-review safeguards. Incomplete or paginated location data requires verification before a stack write can be confirmed.

Change History now records meaningful differences and recovery outcomes. Routine refresh timestamps are stored without creating history entries. Application logs record the reconciliation source, the intent and operation sent, and the Shopify response status, request ID and errors when available. Email distinguishes corrected, failed, awaiting recovery and manual-review cases for purchasing discrepancies. Unchanged conditions are suppressed.

## Automated verification

The focused inventory and safeguard run passed 150 tests and 988 assertions, including the bead concurrency tests. PHP lint and the Git whitespace check also passed.

In matched isolated full-suite runs, unchanged HEAD reported 1,988 passed and 32 failed. The previous stack fix reported 1,998 passed and 31 failed. Comparing the JUnit test identifiers found all 31 previous-fix failures on unchanged HEAD. The only baseline-only failure was the webhook worker test for a second inventory change arriving after the worker read its snapshot. The earlier sequential run reported 61 failures under the local environment.

The first full recovery run reported 1,998 passed and 35 failed. Three additional failures were tests whose stubs returned a permanently tracked stack even after a tracking mutation. Their fixtures now model the Shopify mutation and readback. A fourth test timed out while starting a bead concurrency worker. All four passed in the focused rerun.

The final isolated full run reported 2,001 passed and 32 failed. Its failures were the same 31 shared baseline failures plus the bead worker setup timeout. The three updated Shopify readback tests passed in that full run. The bead test passed when run by itself in the same isolated snapshot.

In a matched sequential comparison with the workstation configuration loaded into both subprocesses, unchanged HEAD reported 1,918 passed and 102 failed. The previous fix reported 1,928 passed and 101 failed. All 101 failing test identifiers were shared with HEAD. The lone baseline-only failure was again the webhook snapshot test. The historical run reported 61 failures and has no saved per-test manifest available for an exact comparison.

## Deployment verification

The daily schedule remains 04:00 Africa/Johannesburg. Deploy with the existing schema, shared cache, scheduler and inventory queue connections, and restart long-lived workers. Review the first scheduled reconciliation and Shopify readback for the audited discrepant SKUs. Restore the missing CMS component associations and quantities from verified source records before those stacks can be managed automatically. To establish the exact 04:01 incident, collect the production Change History, intent rows and scheduler, worker and application logs for the affected variant and time window, then correlate any Shopify request ID.

Production verification used Shopify queries only. Deployment and data corrections remain pending.
