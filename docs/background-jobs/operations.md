# Operating background jobs

Register job definitions during normal WordPress initialization on each site that runs them. WordPress Cron,
Ajax, and recovery requests must be able to find the same definition. The job engine does not depend on an open
browser or an authenticated WordPress session.

## Delivery and recovery

WP-Cron drives scheduled slices, retries, and the recurring recovery event. Use the site's normal WP-Cron driver.
If the host disables traffic-triggered WP-Cron, configure its scheduler to call `wp-cron.php` or run due WordPress
Cron events through WP-CLI for each site. Inspect the schedule with `wp cron event list`. The jobs engine registers
`dev4press_v57_jobs_recover` once per site and schedules `dev4press_v57_jobs_deliver` with arguments specific to
each pending run generation.

Cron is the default transport. A definition can use `new Policy( delivery: 'ajax' )` to send due continuations as
nonblocking POST requests to the site's WordPress Ajax URL. Keep this loopback reachable to the PHP worker and
configure the host to trust the site's TLS certificate. Future due times still use Cron. If a loopback is blocked,
fails, or goes missing after the HTTP client accepts it, recovery schedules the committed intent through Cron.
Recovery normally checks once per minute, with delays possible on sites with many job keys or a delayed Cron driver.
Each tick rotates through a bounded number of job slots.

`RunStatus::$due_at` is the earliest time a waiting slice can be claimed. A delivery can arrive late. A delayed or
duplicate delivery cannot overwrite a newer generation. When the transport reports a failure, look for
`cron_schedule_failed`, `ajax_request_failed`, `recovery_schedule_failed`, or `dispatch_exception` in
`RunStatus::$dispatch_error`. The next
accepted claim clears this diagnostic. A successful Ajax submission only acknowledges the transport attempt.

## Progress and interruption

`last_progress_at` tracks committed progress and the transition out of initialization. `heartbeat_at` records a claim
or successful step. A single long-running operation may leave both timestamps unchanged until control returns.
The lease is fixed for one slice and covers its work budget and save reserve. The worker takes the earliest
applicable PHP, slice, and lease deadline and cooperatively checks memory and cancellation between units.

Cancel while queued or waiting for a retry to invalidate the remaining delivery immediately. Cancel while running to
request a stop at the next safe boundary. The run preserves previously committed results. A blocking I/O call can
delay the response. If the cancelling owner dies, recovery finalizes cancellation after its lease expires.

Explicit temporary failures retry from the committed checkpoint with bounded backoff. Expired work is retried only
when the definition opts into replay and still has crash allowance. Jobs with external effects need idempotency or
reconciliation before automatic replay. Inspect the run's error and partial results before starting fresh. A new
start after a terminal outcome creates a new UUID.

## Reading the admin panel

Check **Last progress** for the last durable change to the work and **Worker heartbeat** for the last recorded
claim or step. **Last refreshed** is when the panel last received a report. If live updates disconnect, the panel
keeps the last report visible. Open **View results** to inspect committed findings when the plugin provides a
results screen. A retrying run shows its last error and its next eligible retry time. A cancelling run waits for
its worker to yield or its lease to expire.

[Running with partial results](images/panel-running.png) · [Waiting for a retry](images/panel-retrying.png) ·
[Cancellation requested](images/panel-cancelling.png) · [Cancelled with retained results](images/panel-cancelled.png)

## Completion listeners and retention

Set `notify_completion: true` in the job's policy to receive the `dev4press_v57_jobs_finished` WordPress action.
The action receives one terminal `RunStatus`. Filter by `$status->run->key` and use the run UUID to make the listener
idempotent. The store commits the terminal snapshot and its delivery intent together. Recovery publishes the
notification after commit, even if the run's results have been cleared in the meantime.

Notification attempts use at-least-once delivery semantics within the configured retry allowance, so an interrupted
listener can run again. Listener exceptions update `RunStatus::$notification_error` on any retained report and leave
the terminal work outcome intact. A successful notification clears a previous diagnostic. Notifications that keep
failing stop after the initial attempt and the captured number of retries.

Terminal reports remain accessible until the job's retention policy retires them or an authorized caller clears
them. Recovery purges obsolete result pages in bounded batches. Review a run by its exact reference if another run
has since started.

## Local verification

Run the execution acceptance script with the absolute WP-CLI PHAR path from a local test installation.

```sh
wp eval-file wp-content/libraries/library/scripts/verify-jobs-execution.php /path/to/wp-cli.phar
```

It starts synthetic jobs, runs the Cron callback, interrupts separate PHP processes at persistence boundaries, and
exercises recovery, retries, and duplicate delivery. To test the HTTP endpoint too, temporarily register
`Dev4Press_Jobs_Execution_Fixture` from `scripts/jobs-execution-fixture.php` with an unused key and `ajax` transport
during WordPress `init`. Pass the key as the second script argument. For a disposable local HTTPS test site with a
self-signed certificate, add `fixture-self-signed` to allow the verification requests to reach that endpoint.
Remove the fixture registration when finished.
