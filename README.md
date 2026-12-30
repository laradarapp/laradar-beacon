# laradar-beacon

Records what a Laravel application does and writes it to a local spool for Laradar. It never opens a network connection:
[laradar-watcher](#the-watcher-and-the-server) ships the files to your Laradar server.

It needs Laravel 13 and PHP 8.3 or later, 64-bit, on a host with a persistent disk. Laravel 12 and platforms such as Vapor are not supported.

## Installation

**Upgrade the Laradar server before this package.** An older server does not know the newer records and sets them aside.

<!-- ADDRESS-TO-FILL-IN: remove this comment and the next line when the package is on Packagist. -->
The package is not released yet, so the command below does not find it.

1. Add the package. Laravel discovers it by itself, and nothing is recorded yet.

   ```bash
   composer require laradarapp/laradar-beacon
   ```

2. [Prepare the spool](#the-spool), so that every user who needs it can write there.
3. Switch recording on in `.env`:

   ```ini
   LARADAR_ENABLED=true
   ```

4. If you cache the configuration, run `php artisan optimize` (or `config:cache`) again. Then restart what keeps running: queue
   workers with `php artisan queue:restart`, and Horizon or Octane if you use them.
5. Open a page of the application. A file appears in `storage/laradar/ready`, and the watcher can take it from there.

### After every update

```bash
composer update laradarapp/laradar-beacon
php artisan optimize          # or config:cache, if you cache the configuration
php artisan queue:restart     # and Horizon or Octane, if you use them
```

**Do not leave out the second line.** A configuration that was cached before the update lacks the settings that the update brought.
Until it is cached again, the package uses their defaults and passes over what `.env` says about them.

## The spool

The package writes to `storage/laradar`. It creates the directory, with a `.gitignore` that keeps the files out of your repository.

- **Keep it on a healthy local disk, never on a network disk.** The package writes a file for every recorded request, and that write
  has no timeout. A spool disk that hangs can tie up every PHP worker and stop the whole site. `LARADAR_ENABLED=false` turns recording off.
- **It must survive a deploy.** Usually it does, because releases share `storage`. In containers, mount a persistent volume at
  `storage/laradar` and share it between the application, its queue workers and the watcher. Whatever was not yet sent is lost with a container that has none.
- To use another directory, copy `config/laradar-beacon.php` from the package into the `config` directory of your application and change
  `spool` there. That copy is the *published configuration file* mentioned below.

### Permissions

The user of the web server, the user of the queue workers and the user of the watcher all write to the spool. If they are not the same user,
give them a common group and create the directory before you switch recording on. On Debian and Ubuntu the group of the web server is `www-data`, which
the service of the watcher uses as well. In the directory of the application, with `deploy` as the user of the queue workers and the scheduler:

```bash
sudo usermod --append --groups www-data deploy
sudo install --directory --group=www-data --mode=2775 storage/laradar
```

**Once the watcher is installed,** which creates its user, add that one too:

```bash
sudo usermod --append --groups www-data laradar-watcher
```

- Restart PHP, the queue workers and the watcher afterwards: a process learns its groups when it starts. **If you are logged in as `deploy` yourself, log out and in
  again** before the next `php artisan`. Otherwise that command cannot write to the spool, and says so in the application's log.
- The `2` in `2775` makes everything inside belong to the same group. The package sets the modes of what it creates itself, whatever the umask.
- All of these users must also be able to enter the directories above `storage/laradar`.
- `laradar-watcher check` tells you whether the watcher can use the spool, once the application has written to it.

### Limits

Only the watcher takes files away. While it does not run, the spool grows until it reaches a limit:

| Variable | Default | Meaning |
| --- | --- | --- |
| `LARADAR_SPOOL_MAX_FILES` | `250000` | The most files that may wait |
| `LARADAR_SPOOL_MAX_BYTES` | `5368709120` (5 GB) | The most bytes that may wait. Digits only: `5GB` counts as a mistake and gives the default |

Recording also pauses while the disk has less than 1 GB free. That figure is not a setting.

- **At a limit, new records are discarded and lost.** What is already in the spool stays, and the application runs on as usual.
- Recording resumes by itself once there is room. The spool is counted at most once a minute, so it can pass a limit by about what one minute
  brings, and can take as long to resume.
- The application's log gets a warning that begins with `Laradar could not record:`, at most one a minute. The same line reports a
  spool that cannot be written, whose records are lost too.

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

## What is never recorded

- The URL and the query string of a request, its headers and its body. A request is known by its route, such as `/products/{product}`, and an outgoing request by its host.
- The values bound to a query, and cached values. SQL is recorded with its placeholders, and a cache event with its key.
- The arguments and options of commands and scheduled tasks, and the content of jobs, but for the one exception above.
- The subject, the addresses and the content of mails, and who received a notification and what it said.
- Outgoing requests that do not go through Laravel's HTTP client, such as those made with Guzzle directly.

What your code itself writes into an exception's message, a log line, the SQL of a query or a cache key is recorded with it. Of the signed-in user, the id, the name and
the username or email address are recorded, unless `LARADAR_IGNORE` contains `user`; the id stays on requests and exceptions even then.

## The watcher and the server

<!-- ADDRESS-TO-FILL-IN: link laradar-watcher and the guide of Laradar below. -->
- **laradar-watcher** runs beside the application and sends what is in the spool. Its README explains how to install it. It takes
  `LARADAR_URL`, `LARADAR_TOKEN` and `LARADAR_SPOOL`, the full path of `storage/laradar`. The package itself needs none of the three.
- **Laradar**, the server, stores and shows the events. Its guide covers the whole installation, and the page of an environment has its token.

## Releasing

Nothing here is automatic. On the commit to be released, in this order:

1. `composer pre-commit` with PHP 8.3, and again with PHP 8.4.
2. `composer benchmark` with both. The figures go into [tests/benchmark.md](tests/benchmark.md).
3. `bash tests/load.sh "<path of php-fpm>"` on a machine that does nothing else, for both. The figures go into [tests/load.md](tests/load.md),
   with the machine. Neither budget is raised to fit a result.
4. `bash tests/EndToEnd/run.sh` in the repository of the server, with the commits of the server and the watcher that this release is meant to work with. **It must pass.**
5. `git archive HEAD | tar -t` lists only `composer.json`, `LICENSE`, `README.md`, `config/` and `src/`.

Publishing comes after these.

## Licence

MIT
