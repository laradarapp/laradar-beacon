# laradar-beacon

Records what a Laravel application does and writes it to a local spool for Laradar.

**Upgrade the Laradar server before this package.** An older server does not know the newer records and sets them aside.

## Settings for what is recorded

Nothing is recorded unless `LARADAR_ENABLED=true`.

| Variable | Default | Meaning |
| --- | --- | --- |
| `LARADAR_LOG_LEVEL` | `debug` | The lowest level of log lines that are recorded |
| `LARADAR_IGNORE` | | Record types that are never recorded, separated by commas, or an array in the published configuration file: `request`, `query`, `outgoing_request`, `exception`, `cache_event`, `log`, `user` |
| `LARADAR_REDACT` | | More names of secret keys, separated by commas. In the context of a log line, the value of every key whose name contains one of them is replaced by `[redacted]`. These always count: `password`, `passwd`, `secret`, `token`, `authorization`, `cookie`, `signature`, `api_key`, `api-key`, `apikey`, `card`, `cvv`, `cvc`, `ssn` |
| `LARADAR_USER_NAME_ATTRIBUTE` | `name` | The attribute of the user model that holds the name |
| `LARADAR_USER_USERNAME_ATTRIBUTE` | | The attribute that holds the username. When empty, it is `email`, or else `username` |

- Free text is not redacted: a password written into the *message* of a log line is recorded.
- The values in a failed query are removed from the messages that Laravel and the database drivers of PHP write. Driver messages that the application copies in another form, such as only a part of one, cannot all be recognised.
- A request that the application ends with `exit`, `die` or `dd()` leaves no records, except those of a very large request that were already written while it ran.
- Log lines below the application's own `LOG_LEVEL` are not recorded, whatever `LARADAR_LOG_LEVEL` says.
- An exception is not recorded when the application stops its report first, with `reportable(...)->stop()` or with a `report()` method on the exception itself.
