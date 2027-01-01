# laradar-beacon

Records what a Laravel application does, and sends it to your Laradar server. Recording only writes files to a local directory, the
*spool*, and never opens a network connection. One command, `php artisan laradar:watch`, runs beside the application and sends them.

It needs Laravel 13 and PHP 8.3 or later, 64-bit, on a host with a persistent disk. Laravel 12 and platforms such as Vapor are not supported.

## Installation

**Upgrade the Laradar server before this package.** An older server does not know the newer records and sets them aside.

1. Add the package. Laravel discovers it by itself.

   ```bash
   composer require laradarapp/laradar-beacon
   ```

2. Add two lines to `.env`. The settings page of the environment in Laradar shows both. Recording is on once there is a token.

   ```ini
   LARADAR_URL=https://laradar.example.com
   LARADAR_TOKEN=the-token-of-the-environment
   ```

3. Run the worker, as the user that the application runs as:

   ```bash
   php artisan laradar:watch
   ```

   If the web server runs as another user than yours, such as `www-data`, type `sudo -u www-data php artisan laradar:watch`. Do the same with
   `php artisan optimize` and with the check below. That user must be able to write to `storage`.

**If you cache the configuration,** run `php artisan optimize` (or `config:cache`) between the second and the third step. Restart what already
runs, so that it records too: queue workers with `php artisan queue:restart`, and Horizon or Octane if you use them.

The worker creates the spool and prints nothing while all is well. The first time, it downloads the program [laradar-watcher](#the-program-behind-the-worker).

**If this host reaches Laradar only through an HTTP proxy,** set `LARADAR_PROXY=http://host:port` in `.env`, or
`http://user:password@host:port`. Special characters in the password are percent-encoded, such as `%40` for `@`. laradar-watcher ignores
`HTTPS_PROXY` and the other usual variables. After a change, run `php artisan optimize` again if you cache the configuration, and restart the
worker. The download of laradar-watcher does not use `LARADAR_PROXY`, but follows `HTTPS_PROXY`. Where GitHub cannot be reached, set
[`LARADAR_WATCHER_BINARY`](#the-program-behind-the-worker).

**If an authority of your own signed the certificate of Laradar,** set `LARADAR_CA_FILE` in `.env` to the full path of a PEM file with the
certificate of that authority. It is trusted in addition to the public ones. The user that runs the worker must be able to read the file. After
a change, also of the file itself, restart the worker, and after one in `.env` run `php artisan optimize` before that if you cache the
configuration. **The download of laradar-watcher does not use this file,** but the certificates of the system.

- **If Laradar's own web server made that authority,** because its name is known only in your network, the guide of Laradar says where the file comes from:
  [A name in your own network](https://github.com/laradarapp/laradar/blob/dev/GUIDE.md#a-name-in-your-own-network).
- The file holds the certificate **of the authority**, not that of the server.
- A `.cer` or `.crt` file may be in DER form, which is not PEM. The README of laradar-watcher has
  [the command that converts it](https://github.com/laradarapp/laradar-watcher#before-you-install-it).

### Check it

```bash
php artisan laradar:watch --check
```

It tests the address, the token and the spool, and may run beside the worker. Every line has to begin with `ok:`. If one
begins with `failed:`, it ends with another status than 0. From laradar-watcher 0.2.2 on, a line before them may begin with `warning:`. It is advice and no
failure: the address in `LARADAR_URL` begins with `http://`, for example, so that the token crosses the network unprotected. Both the check and the worker also say so when recording is off.

### Keep it running

`laradar:watch` runs until it is stopped, as `queue:work` does. Let something start it again, on every host that runs the application. With
Supervisor, in `/etc/supervisor/conf.d/laradar.conf`:

```ini
[program:laradar]
command=php /srv/shop/artisan laradar:watch
user=www-data
autostart=true
autorestart=true
startretries=1000000
redirect_stderr=true
stdout_logfile=/var/log/supervisor/laradar.log
```

```bash
sudo supervisorctl update
```

With its default of `startretries=3`, Supervisor gives up for good when the worker cannot start for a few seconds, such as when a download fails after an
update, and the spool fills. With this value it goes on trying, less and less often.

With Compose, as one more service with the image, user and environment of the application:

```yaml
services:
  app:
    # as before, and:
    volumes:
      - laradar-spool:/var/www/html/storage/laradar

  laradar:
    image: your-app        # the same as that of app
    user: www-data         # the user that handles the requests in app
    command: php artisan laradar:watch
    init: true
    stop_signal: SIGTERM   # images of web servers often set another one
    env_file: .env
    volumes:
      - laradar-spool:/var/www/html/storage/laradar
    restart: unless-stopped

volumes:
  laradar-spool:
```

- **Queue workers and the scheduler need the volume as well,** if they run in containers of their own.
- A new volume takes the owner of the directory that it covers. Create that directory in the image, with the application's user as owner.
- **Install the PHP extension `pcntl` in the image** if it can be done. The worker then becomes laradar-watcher itself, which delivers what is left when
  the container stops. Without `pcntl`, PHP ends first and the container with it. What was not sent stays in the volume until the next start.
- Each new container downloads laradar-watcher again, unless the image holds it. See [below](#the-program-behind-the-worker).

**Never run the worker as root.** If its user is not the one that can write to `storage`, set `LARADAR_WATCHER_BINARY` to a program outside `storage`, and
[prepare the spool](#permissions).

**Run one worker for each spool.** A second one says that another laradar-watcher already uses it, and ends. If several servers run the same
application, each has a spool and a worker of its own, with the same token.

### After every update

```bash
composer update laradarapp/laradar-beacon
php artisan optimize               # or config:cache, if you cache the configuration
php artisan queue:restart          # and Horizon or Octane, if you use them
sudo supervisorctl restart laradar # or however you run laradar:watch
```

**Do not leave out the second line.** A configuration that was cached before the update lacks the settings that the update brought.
Until it is cached again, the package uses their defaults and passes over what `.env` says about them.

**A version whose second number is higher needs its own command.** While the first number is 0, Composer keeps an app on the second one that it
was installed with: `composer update` moves it from 0.1.0 to 0.1.1, and never to 0.2.0. For that, name the version in place of the first line:

```bash
composer require laradarapp/laradar-beacon:^0.2
```

**Restart `laradar:watch` after a changed `.env` and after every deploy too.** It reads its settings once, when it starts. A cached
configuration has to be cached again before that. Whatever is not yet sent stays in the spool in the meantime.

## The spool

The package writes to `storage/laradar`. It creates the directory, with a `.gitignore` that keeps the files out of your repository.

- **Keep it on a healthy local disk, never on a network disk.** The package writes a file for every recorded request, and that write
  has no timeout. A spool disk that hangs can tie up every PHP worker and stop the whole site. `LARADAR_ENABLED=false` turns recording off.
- **It must survive a deploy.** Usually it does, because releases share `storage`. In containers, mount a persistent volume at
  `storage/laradar` and share it between the application, its queue workers and `laradar:watch`. Whatever was not yet sent is lost with a container that has none.
- To use another directory, copy `config/laradar-beacon.php` from the package into the `config` directory of your application and change
  `spool` there. That copy is the *published configuration file* mentioned below.
- **A copy made from an older version** may still say `'enabled' => env('LARADAR_ENABLED', false)`. Recording then stays off although there is a token. Copy the
  line for `enabled` from the package again, with its `use` line at the top of the file, or set `LARADAR_ENABLED=true`.

### Permissions

**If the web server, the queue workers, the scheduler and `laradar:watch` all run as one user, there is nothing to do here.** This section is for
[laradar-watcher as a service of its own](#as-a-service-of-its-own), which has its own user, and for applications that use several users anyway.

All of these users write to the spool. Give them a common group and create the directory before you switch recording on. On Debian and Ubuntu the group of the web server is `www-data`, which
the service of the watcher uses as well. In the directory of the application, with `deploy` as the user of the queue workers and the scheduler:

```bash
sudo usermod --append --groups www-data deploy
sudo install --directory --group=www-data --mode=2770 storage/laradar
```

**For laradar-watcher as a service of its own,** once it is installed, which creates its user, add that one too:

```bash
sudo usermod --append --groups www-data laradar-watcher
```

- Restart PHP, the queue workers and `laradar:watch` or the watcher afterwards: a process learns its groups when it starts. **If you are logged in as `deploy` yourself, log out and in
  again** before the next `php artisan`. Otherwise that command cannot write to the spool, and says so in the application's log.
- The `2` in `2770` makes everything inside belong to the same group, and the `0` at its end keeps all other users of the machine out. The package
  sets the modes of what it creates itself, whatever the umask.
- **Everybody in that group can read, add and delete what was recorded.** Have nobody in it who does not run the application.
- All of these users must also be able to enter the directories above `storage/laradar`.
- `php artisan laradar:watch --check`, typed as the user of the worker, tells you whether it can use the spool, once the application has written to it.

**A spool that was made by version 0.2.2 or older** lets other users of the machine see what is in it, and read the batches that laradar-watcher has made and
not sent yet. From the next version on, `laradar:watch` takes that from the directories of the spool when it starts, where they belong to its own user. Once
`storage/laradar` itself is closed, nobody else reaches what is inside. laradar-watcher does the same from 0.2.2 on. An older one makes `batches` readable
to others each time it starts, which matters only while `storage/laradar` is open.

Neither may change the directories of another user. Then, and where laradar-watcher runs as a service of its own, type this once in the directory of the application:

```bash
sudo find storage/laradar -type d -exec chmod 2770 {} +
```

**Every user that writes to the spool has to be in its group by then,** or its records are lost. If yours has worked without that until now, because everybody may
write to some of these directories (`777`), create the group first, as above. While there is one such directory, `laradar:watch` changes the mode of none, and says so when it starts.

### Limits

Only `laradar:watch` takes files away. While it does not run, the spool grows until it reaches a limit:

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

Recording is on when `LARADAR_TOKEN` is set, unless `LARADAR_ENABLED` says otherwise.

| Variable | Default | Meaning |
| --- | --- | --- |
| `LARADAR_ENABLED` | | `false` or `0` turns recording off although there is a token. `true` or `1` turns it on without one. Empty counts as not set, and anything else as `false` |
| `LARADAR_LOG_LEVEL` | `debug` | The lowest level of log lines that are recorded |
| `LARADAR_IGNORE` | | Record types that are never recorded, separated by commas, or an array in the published configuration file: `request`, `query`, `outgoing_request`, `exception`, `cache_event`, `log`, `user`, `queued_job`, `job_attempt`, `command`, `scheduled_task`, `mail`, `notification` |
| `LARADAR_SAMPLE_REQUESTS` | `1` | The share of requests that are recorded, from `0` to `1` |
| `LARADAR_SAMPLE_JOBS` | `1` | The same for the attempts of queued jobs that a worker runs |
| `LARADAR_SAMPLE_COMMANDS` | `1` | The same for artisan commands |
| `LARADAR_SAMPLE_SCHEDULED_TASKS` | `1` | The same for scheduled tasks |
| `LARADAR_SERVER_NAME` | | What this server is called in Laradar. When empty, it is the name of the host. Set it in containers, whose host names are random and change with every deploy |
| `LARADAR_REDACT` | | More names of secret keys, separated by commas. In the context of a log line, the value of every key whose name contains one of them is replaced by `[redacted]`. These always count: `password`, `passwd`, `secret`, `token`, `authorization`, `cookie`, `signature`, `api_key`, `api-key`, `apikey`, `card`, `cvv`, `cvc`, `pwd`, `passphrase`, `private_key`, `private-key`, `privatekey`, `access_key`, `access-key`, `accesskey`, `credential`, `bearer`, `csrf`, `dbpass`, `sessid`. `pass`, `session`, `otp`, `totp` and `ssn` count only as [words of a key](#secret-words) |
| `LARADAR_USER_NAME_ATTRIBUTE` | `name` | The attribute of the user model that holds the name |
| `LARADAR_USER_USERNAME_ATTRIBUTE` | | The attribute that holds the username. When empty, it is `email`, or else `username` |

- A request, job, command or task is recorded with everything that happens in it, or not at all. Sampling requests therefore also hides the exceptions of those left out, and the jobs that they queued do not count as queued. A job that a worker runs is decided on by itself, and so is the command of a scheduled task.
- Laradar shows counts as they were recorded and does not scale them up: at `0.1`, about a tenth of the requests are counted. A share that is not a number from `0` to `1` counts as `1`.
- `LARADAR_IGNORE` leaves out records of one type only. What happens in an ignored request, job, command or task is still recorded.
- Commands and scheduled tasks are recorded by name, never with their arguments or options. The next point has the one exception.
- Laravel's message about a job that timed out or was attempted too many times quotes the job's display name. In messages and log contexts it is replaced by the name the job is recorded under, but not in a cache key or another identifier: an application that puts the message there has the raw display name recorded. For `Artisan::queue()` that is the whole command line, with its arguments and options.
- What the callbacks after a background task do, such as `then()` and `onSuccess()`, is not recorded. When one of them throws, the task is recorded as failed, with that exception.
- The number of a job's attempt is recorded for the queue drivers `sync`, `database`, `redis` and `sqs`. Others, such as Beanstalkd's, may have to ask their server for it, so their attempts have no number.
- An exception is recorded with its stack trace: the file, line, class and function of at most 50 calls, with files relative to the application.
- Jobs of a batch (`Bus::batch()`) on the database queue count as attempts but not as queued, because Laravel does not announce that they are queued.
- Work that a console command dispatches after the response, such as with `dispatchAfterResponse()`, starts a new trace.
- Free text is not redacted: a password written into the *message* of a log line is recorded, and so is JSON that is logged as text. Full URLs in it lose their path and query string, but a relative one, such as `/reset?token=…`, is recorded with all of it. With Laravel's `log` mailer, the application itself writes the address and subject of each mail into a log line, which is recorded as written.
- Cache keys are recorded as they are. Laravel's rate limiter uses the cache, and the usual limit on logins has the address that was typed and the IP address of the visitor in its key. `LARADAR_IGNORE=cache_event` keeps all cache events out.
- The values in a failed query are removed from the messages that Laravel and the database drivers of PHP write. Driver messages that the application copies in another form, such as only a part of one, cannot all be recognised.
- A request, job, command or task that the application ends with `exit`, `die` or `dd()` leaves no records, except those already written while it ran. That happens every 500 records or 1 MB, and when a record is added more than five seconds after the first one that waits.
- Log lines below the application's own `LOG_LEVEL` are not recorded, whatever `LARADAR_LOG_LEVEL` says.
- An exception is not recorded when the application stops its report first, with `reportable(...)->stop()` or with a `report()` method on the exception itself.

### Secret words

The names in `LARADAR_REDACT`, and those listed with it, count wherever they stand in a key and in any case. So `card` also hides `discarded`: one value too few is better than a card number.
Five more are part of many ordinary names, and count only as words. A word begins and ends beside a digit, `_`, `-` or anything else that is no letter, and where capitals divide a name,
as in `dbPass`, `DBPass` and `OTPCode`.

| Word | Hides | Does not hide |
| --- | --- | --- |
| `pass` | As the last word, also with digits or `hash` after it, the latter with or without `_` or `-`: `pass`, `db_pass`, `pass1`, `pass_hash` | `passenger`, `bypass`, `BYPASS`, `pass_count` |
| `session` | As the last word, also with `id` or `key` after it, with or without `_` or `-`: `shop_session`, `session_id`, `sessionKey` | `sessions`, `session_count` |
| `otp` | Anywhere: `otp`, `otp_code`, `userOtp`, `OTPCode` | `footprint`, `hotplug` |
| `totp` | Anywhere: `totp`, `totp_code`, `userTotp` | `autotopup` |
| `ssn` | At the beginning or the end of a word: `user_ssn`, `userSSN`, `userssn`, `ssnlast4` | `className`, `businessName`, `userssnlast4` |

Nothing divides a name of capitals alone, such as `SMTPPASS`. Only `DBPASS` and `PHPSESSID` are covered, by `dbpass` and `sessid`. Add others to `LARADAR_REDACT`.

## What is never recorded

- The URL and the query string of a request, its headers and its body. A request is known by its route, such as `/products/{product}`, and an outgoing request by its host.
- The values bound to a query, and cached values. SQL is recorded with its placeholders, and a cache event with its key.
- The arguments and options of commands and scheduled tasks, and the content of jobs, but for the one exception above.
- The subject, the addresses and the content of mails, and who received a notification and what it said.
- In a stack trace: the arguments of the functions, variables, lines of source code and absolute paths. Of a file outside the application, only the name is recorded.
- Outgoing requests that do not go through Laravel's HTTP client, such as those made with Guzzle directly.

What your code itself writes into an exception's message, a log line, the SQL of a query or a cache key is recorded with it. Of the signed-in user, the id, the name and
the username or email address are recorded, unless `LARADAR_IGNORE` contains `user`; the id stays on requests and exceptions even then.

## The program behind the worker

`php artisan laradar:watch` starts laradar-watcher, a small program without dependencies, and gives it `LARADAR_URL`, `LARADAR_TOKEN`,
`LARADAR_PROXY` and `LARADAR_CA_FILE` if they are set, and the directory of the spool. The token and the password of the proxy are never printed, logged or put on a command line.

- There is one for Linux (x86_64 and arm64) and for macOS (arm64). It is downloaded once for each version from the
  [releases of laradar-watcher](https://github.com/laradarapp/laradar-watcher/releases) to `storage/app/laradar-watcher`, and
  is run only if its SHA-256 checksum is the one that this package holds. The user of the worker must be able to write there.
- **To use a program that you installed yourself,** set `LARADAR_WATCHER_BINARY` to its full path. Nothing is downloaded then. That is the way for a
  host without access to the internet, for a `storage` from which nothing may be run, and for an image that should hold everything.
- **Whoever can write to `storage/app` can replace the program** in the moment between that check and its start, and it is then run as the user of the worker, with the
  token. Usually that is only the user of the application. If other users of the machine may write there, set `LARADAR_WATCHER_BINARY` to a program that belongs to root.
- What its messages mean stands in the [README of laradar-watcher](https://github.com/laradarapp/laradar-watcher#readme).
- The worker is not recorded as a command.

### As a service of its own

laradar-watcher can also run without `laradar:watch`, as a service of the system with its own user or in its own small container. [Its README](https://github.com/laradarapp/laradar-watcher#readme)
explains how. Then set `LARADAR_ENABLED=true` in the application, which needs neither the address nor the token, and [prepare the spool](#permissions).

## The server

[Laradar](https://github.com/laradarapp/laradar), the server, stores and shows the events.
[Its guide](https://github.com/laradarapp/laradar/blob/dev/GUIDE.md) covers the whole installation.

## Releasing

The release is a pushed tag, from which Composer takes the version. Nothing is built for it, and everything before it is done by hand.

**laradar-watcher is released first,** because this package holds its checksums. Then fill in `src/WatcherRelease.php`: the version of
laradar-watcher, the address of its release, and the checksum of each program from its `SHA256SUMS`:

```php
public string $version = '0.1.0',
public string $address = 'https://github.com/laradarapp/laradar-watcher/releases/download/v0.1.0',
public array $checksums = [
    'laradar-watcher-linux-arm64' => '…',
    'laradar-watcher-linux-x86_64' => '…',
    'laradar-watcher-macos-arm64' => '…',
],
```

Download `SHA256SUMS` once more and compare it with these lines.

On the commit to be released, in this order:

1. `composer pre-commit` with PHP 8.3, and again with PHP 8.4.
2. `composer benchmark` with both. The figures go into [tests/benchmark.md](tests/benchmark.md). A `composer` that a system installed may start its
   own PHP whatever `php` is first in the path: start it as `php8.3 "$(command -v composer)" benchmark`.
3. `bash tests/load.sh "<path of php-fpm>"` on a machine that does nothing else, for both. The figures go into [tests/load.md](tests/load.md),
   with the machine. Neither budget is raised to fit a result.
4. `bash tests/EndToEnd/run.sh` in the repository of the server, with the commits of the server and the watcher that this release is meant to work with. **It must pass.**
5. `git archive HEAD | tar -t` lists only `composer.json`, `LICENSE`, `README.md`, `config/` and `src/`.
6. Push the commit, then the tag:

   ```bash
   git tag -a v0.1.0 -m 'laradar-beacon 0.1.0'
   git push origin v0.1.0
   ```
7. Press *Update* on the package's page on Packagist, unless its GitHub hook is set up. Until then Composer does not find the new version.

After a commit that changes only `src/WatcherRelease.php` or documents, the second to fourth points need not be repeated.

A version with a suffix, such as `v0.1.0-rc.1`, is a trial that Composer installs only when it is asked for by name. Use one to install the package in a new
application, on macOS and on Linux: `php artisan laradar:watch --check` without `LARADAR_WATCHER_BINARY` has to download the program and run it.
Before Packagist lists the trial, Composer can take it from the repository itself:

```bash
composer config repositories.beacon vcs https://github.com/laradarapp/laradar-beacon
composer require laradarapp/laradar-beacon:0.1.0-rc.1
```

**A tag is never moved.** Whoever installed it would keep the old code under the same version. A fault gets a new version.

## Licence

MIT
