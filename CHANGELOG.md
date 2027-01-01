# Changelog

What changed in each release of laradar-beacon, for those who have it in an application. Each release runs one version of laradar-watcher, which
`php artisan laradar:watch` downloads by itself. **Upgrade the Laradar server before this package,** and
[restart what runs](README.md#after-every-update) after every update.

## 0.2.3 - 2027-01-01

Runs laradar-watcher 0.2.2. Goes with Laradar 0.3.6.

### Added

- More names of secret keys are redacted in the context of log lines, such as `pwd`, `passphrase`, `private_key`, `access_key`, `credential`, `bearer` and
  `csrf`, and `pass`, `session`, `otp` and `totp` as words. The README has [the whole list](README.md#secret-words).

### Changed

- `ssn` counts only at the beginning or end of a word, so that `className` and `businessName` are no longer redacted.

### Fixed

- **Other users of the same machine could see what was in the spool,** `storage/laradar`, and read the batches waiting to be sent. New directories are
  open to their owner and group only, and `laradar:watch` closes existing ones that its user owns.
- A user with write access to the spool could hold up the application with a pipe in place of one of its files.
- Another user of the machine could suppress the log lines that say why nothing is recorded.

### Upgrading

- **Every user that writes to the spool must be in its group before you update,** or its records are lost. Directories that belong to another user than that of the
  worker have to be closed by hand. See [Permissions](README.md#permissions).
- While everybody can write to one of these directories (`777`), no mode is changed, and `laradar:watch` says so when it starts.

## 0.2.2 - 2027-01-01

Runs laradar-watcher 0.2.1. Goes with Laradar 0.3.4.

### Added

- `LARADAR_CA_FILE` names a PEM file with the certificate of your own authority, for a Laradar server whose certificate no public authority signed.

## 0.2.1 - 2027-01-01

Runs laradar-watcher 0.2.0. Goes with Laradar 0.3.1.

### Added

- `LARADAR_PROXY` names an HTTP proxy through which this host reaches Laradar.

## 0.2.0 - 2027-01-01

Runs laradar-watcher 0.1.1. Goes with Laradar 0.3.0, the first version that shows what is new here.

### Added

- Queries and other events name the request, job, command or task that ran them.
- The stack trace of an exception: file, line, class and function of at most 50 calls, without arguments or source code.
- The number of a job's attempt, for the queue drivers `sync`, `database`, `redis` and `sqs`.
- The name of the server. `LARADAR_SERVER_NAME` sets it, and the host name is the default. Set it in containers, whose host names change with every deploy.

### Upgrading

- `composer update` does not move an application from 0.1 to 0.2. Use `composer require laradarapp/laradar-beacon:^0.2`.

## 0.1.0 - 2026-12-31

The first release. Runs laradar-watcher 0.1.0. Goes with Laradar 0.1.0.

- Records requests, queries, outgoing requests, exceptions, cache events, log lines, users, queued jobs and their attempts, commands, scheduled tasks, mail
  and notifications, for Laravel 13 on PHP 8.3 or later.
- Writes to a local directory only, with limits on its files and size, and never opens a network connection while it records.
- `php artisan laradar:watch` sends what was recorded, and `--check` tests the setup.
- Record types can be left out, requests, jobs, commands and tasks can be sampled, and secret values in the context of log lines are redacted.
