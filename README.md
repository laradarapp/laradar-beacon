# laradar-beacon

Records what a Laravel application does and writes it to a local spool for Laradar.

**Upgrade the Laradar server before this package.** An older server does not know the newer records and sets them aside.

## Settings for what is recorded

Nothing is recorded unless `LARADAR_ENABLED=true`.

| Variable | Default | Meaning |
| --- | --- | --- |
| `LARADAR_LOG_LEVEL` | `debug` | The lowest level of log lines that are recorded |
| `LARADAR_IGNORE` | | Record types that are never recorded, separated by commas, or an array in the published configuration file: `request`, `query`, `outgoing_request`, `exception`, `cache_event`, `log`, `user`, `queued_job`, `job_attempt`, `command`, `scheduled_task`, `mail`, `notification` |
| `LARADAR_SAMPLE_REQUESTS` | `1` | The share of requests that are recorded, from `0` to `1` |
| `LARADAR_SAMPLE_JOBS` | `1` | The same for the attempts of queued jobs that a worker runs |
| `LARADAR_SAMPLE_COMMANDS` | `1` | The same for artisan commands |
| `LARADAR_SAMPLE_SCHEDULED_TASKS` | `1` | The same for scheduled tasks |
| `LARADAR_REDACT` | | More names of secret keys, separated by commas. In the context of a log line, the value of every key whose name contains one of them is replaced by `[redacted]`. These always count: `password`, `passwd`, `secret`, `token`, `authorization`, `cookie`, `signature`, `api_key`, `api-key`, `apikey`, `card`, `cvv`, `cvc`, `ssn` |
| `LARADAR_USER_NAME_ATTRIBUTE` | `name` | The attribute of the user model that holds the name |
| `LARADAR_USER_USERNAME_ATTRIBUTE` | | The attribute that holds the username. When empty, it is `email`, or else `username` |

- A request, job, command or task is recorded with everything that happens in it, or not at all. Sampling requests therefore also hides the exceptions of those left out, and the jobs that they queued do not count as queued. A job that a worker runs is decided on by itself, and so is the command of a scheduled task.
- Laradar shows counts as they were recorded and does not scale them up: at `0.1`, about a tenth of the requests are counted. A share that is not a number from `0` to `1` counts as `1`.
- `LARADAR_IGNORE` leaves out records of one type only. What happens in an ignored request, job, command or task is still recorded.
- Commands and scheduled tasks are recorded by name, never with their arguments or options. The next point has the one exception.
- Laravel's message about a job that timed out or was attempted too many times quotes the job's display name. In messages and log contexts it is replaced by the name the job is recorded under, but not in a cache key or another identifier: an application that puts the message there has the raw display name recorded. For `Artisan::queue()` that is the whole command line, with its arguments and options.
- What the callbacks after a background task do, such as `then()` and `onSuccess()`, is not recorded. When one of them throws, the task is recorded as failed, with that exception.
- Jobs of a batch (`Bus::batch()`) on the database queue count as attempts but not as queued, because Laravel does not announce that they are queued.
- Work that a console command dispatches after the response, such as with `dispatchAfterResponse()`, starts a new trace.
- Free text is not redacted: a password written into the *message* of a log line is recorded. With Laravel's `log` mailer, the application itself writes the address and subject of each mail into a log line, which is recorded as written.
- The values in a failed query are removed from the messages that Laravel and the database drivers of PHP write. Driver messages that the application copies in another form, such as only a part of one, cannot all be recognised.
- A request, job, command or task that the application ends with `exit`, `die` or `dd()` leaves no records, except those already written while it ran. That happens every 500 records or 1 MB, and when a record is added more than five seconds after the first one that waits.
- Log lines below the application's own `LOG_LEVEL` are not recorded, whatever `LARADAR_LOG_LEVEL` says.
- An exception is not recorded when the application stops its report first, with `reportable(...)->stop()` or with a `report()` method on the exception itself.
