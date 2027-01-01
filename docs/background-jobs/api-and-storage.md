# Background jobs API and storage

The v57 jobs API is site-scoped. Register the same stateless definition during each WordPress request that uses it. Keys
are case-sensitive and use slash-separated lowercase ASCII segments with letters, digits, underscores, or hyphens, up to
96 characters. Run references carry the site ID, key, and UUID. Keep references with result links and follow-up actions.

## Public API

| Call | Input and result |
| --- | --- |
| `Jobs::i()->register($definition)` | Registers one definition per key. Registering the same instance again is safe. A distinct instance for that key raises `duplicate_key`. |
| `start($key, $args)` | Requires the management capability on the current site. Validates arguments through the definition and returns a queued run, or the active run and its original arguments. `StartResult::$created` identifies a new run. A start after a terminal outcome allocates a fresh UUID. |
| `current($key)` | Requires viewing capability on the current site. Returns the active run, latest retained terminal run, or null. |
| `status($run)` | Requires viewing capability on the owning site. Reads an exact active or retained run. |
| `cancel($run)` | Requires management capability on the owning site. Returns the updated run, or an already committed terminal outcome. |
| `clear($run)` | Requires management capability on the owning site and a terminal run. Makes the run immediately unavailable, then purges one bounded batch. The store can resume an interrupted purge. |
| `report($run, $after)` | Requires viewing capability. Returns status, permitted actions, allowlisted summary metrics, and a page of events with sequence greater than the nonnegative cursor. Follow `next` while `more` is true. `truncated` indicates evicted history. |
| `current_report($key, $seen_run, $after)` | Requires viewing capability on the current site. Selects the active or newest retained run and reads its report in one transaction. Returns `null` when no run is retained. Pass the run ID that owns the nonnegative cursor. The report starts at the first retained event when the selected run changes. |
| `results($run, $query)` | Requires viewing capability. Returns a zero-based page of a named collection, total pages, and total records. An out-of-range page is empty. Results are readable for active and retained runs. |
| `definition($key)` | Resolves a registered definition for engine integration. This method reads no run data. |

`Definition::i()` returns one instance per concrete class per request. `key()`, `panel()`, `initialize()`, and
`process()` are required. `PanelSpec` requires explicit viewing and management capabilities. Its metrics map keys are
summary fields safe to expose. The values are labels or closures that format the selected value. Start arguments and
activity parameters must also be safe for authorized viewers. The API does not persist or return PHP objects supplied
by definitions.

`normalize_args()` validates input before storage. `policy()` supplies immutable defaults. `schema()` identifies the
definition's field format. `hydrate_checkpoint()` and `hydrate_summary()` give a definition typed views of committed
fields. They reject a different schema with `incompatible_schema` by default. Override them to support older versions.
`StartContext` carries the reference and effective arguments. `WorkContext` adds the hydrated checkpoint and summary and
a cooperative `should_yield()` callback.

`Step::advance()` continues the run. `Step::complete()` publishes completion. Both accept checkpoint fields, a nonnegative
processed delta, and optional changes. Supply `total` with `accuracy` set to `estimated` or `exact`, or use a null total
and null accuracy for an unknown total. Omit both to keep the previous total. `summary` replaces the previous summary.
`results` maps collections to lists of primitive records. `activity` is a list of events with a stable lowercase
underscore-delimited `code`, `severity` of `info`, `warning`, or `error`, and optional `params` fields. Storage adds each
event's sequence and database timestamp. `yield_reason` is required for an unchanged advance except on the transition
from initialization to processing. The engine may set the integer Unix timestamp `due_at` when yielding.

`Step::retry($error)` retains prior progress and schedules bounded exponential backoff with jitter. `Step::fail($error)`
records a permanent failure. `JobError::$reason` carries the machine code. Its message is display-safe. Errors include
`invalid_key`, `unknown_job`, `duplicate_key`, `forbidden`, `site_unavailable`, `missing_run` (including cleared runs),
`active_run`, `invalid_payload`, `no_progress`, `incompatible_schema`, `stale_claim`, `unsupported_storage`,
`corrupt_storage`, `storage_failure`, and `commit_unknown`. Constructor argument violations raise
`InvalidArgumentException`. An error on a committed run includes its phase, attempt and checkpoint revision.

## State and ownership

| State | Accepted transition |
| --- | --- |
| Queued or retry wait | One due delivery with the current generation may claim the run. Cancel immediately releases the slot. |
| Running | An owned step advances, completes, retries, or fails the run. Cancel moves it to cancelling while its lease is valid. |
| Cancelling | The owner acknowledges cancellation and discards the unfinished step. Recovery finalizes the same outcome after expiry. |
| Completed, failed, or cancelled | The outcome is durable. Cancel returns it. Clear or retention can retire it. |

The job slot serializes starts and store mutations for one key on one site. A claim commits its token, generation,
revision, and expiry before plugin work proceeds. Each step checks the slot, generation, token, and database lease time.
Cancellation has priority over the normal revision check. A successful yield or terminal outcome invalidates the old
generation. Expired work is recoverable only when the definition opted into safe replay. A lease fences database writes.
Authors with external side effects must also establish idempotency or reconcile the outcome at the destination.

Defaults are a 20-second slice, 3-second save reserve, 35-second lease, batches of 100, and a 500-unit maximum per
slice. The policy permits three retries with delays starting at five seconds and capped at 300 seconds. The fifth
consecutive unchanged yield and the third consecutive expired lease fail the run. Replay is opt-in. Meaningful progress
resets consecutive counters. Initialization-to-process consumes no yield allowance.

## Options format and retention

The store uses the owning site's actual `$wpdb->options` table and restores the original site after cross-site calls.
Starts require InnoDB with a unique full-length index on `option_name`. Options are non-autoloaded and live under
`d4p_jobs_v57_1_`. Slot names hash the exact job key. Header names add the run UUID, and page names add record type,
collection hash when applicable, and page number. The header stores the readable job key, schema, retained policy,
delivery intent, ownership, timing, progress, and page bounds. Checkpoint and summary are separately encoded fields.
Each arguments, checkpoint, or summary payload is limited to 32 KiB.

Pages contain up to 50 records and 64 KiB of encoded JSON. Records above the page limit reject the whole step. A run
supports up to 32 result collections, a step can append up to 1,000 records per collection, and the step changes are
limited to 2 MiB. Activity retains its 16 most recent pages. Results allow direct page access and keep stable indices.
Snapshots use the slot lock to read the header and its selected page consistently.

The store uses prepared SQL on the WordPress mysqli connection without automatic reconnection in a transaction.
Mutations lock the slot before the header and publish result pages and the run at one commit. Deadlocks and lock
timeouts get at most two retries following rollback. After `commit_unknown`, read the run again on a working
connection and compare its committed revision and generation before retrying work. The store never replays an
unacknowledged commit. Option caches are invalidated after commit. The store reads its own rows directly from the database.

The default retention is the three most recent terminal runs per job, any active run, and the latest completed run
if it falls outside the terminal window. Retirement and manual
clear unlink the exact run and leave a durable purge marker. Each purge deletes up to 32 pages and removes the header
and marker when complete. `OptionStore::collect_retired()` is the bounded entry point for future recovery ticks.
Worker execution, dispatch, periodic collection, and optional terminal notifications are described in the
[operations guide](operations.md).

## Worker and delivery

`Jobs::start()` dispatches a new run after its slot and delivery intent commit. The captured policy selects Cron by
default, or Ajax for due continuations when `delivery` is `ajax`. Future continuations use Cron. Older runs without
a transport setting use Cron. The Ajax credential binds the protocol, site, job key, run UUID, generation, due
time, and expiry to the configured WordPress authentication salt. A signed request still needs to claim the run.

The worker constructs the per-slice budget after the permitted PHP memory raise. Processing definitions can
use `WorkContext::$batch_size` and `$max_units` to bound reads and processing, and call `should_yield()` before starting
each unit. `yield_reason()` supplies the current reason for a zero-progress advance. The store independently fences
cancellation and lease expiry when committing. An unexpected exception from a definition becomes a failed run with
a public-safe error code.

The optional completion outbox uses due-ordered option names under `d4p_jobs_v57_1_notify_`. Its rows hold terminal
snapshots so a retired report does not lose a required notification. The recovery callback acquires a separate
notification lease before invoking listeners and records failures independently of the run's terminal state.

Run the acceptance script on a local WordPress test site with WP-CLI and an administrator. Pass the absolute WP-CLI
PHAR path and, on a disposable multisite installation, an optional second test site's ID. The multisite variant flushes
the fixture object cache. Run it with the default cache and again with a persistent object-cache drop-in.

```sh
wp eval-file wp-content/libraries/library/scripts/verify-jobs-storage.php /path/to/wp-cli.phar
```
