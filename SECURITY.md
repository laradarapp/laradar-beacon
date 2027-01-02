# Security policy

## Supported versions

Until 1.0, only the newest release gets security fixes. They come as a new release, so update to get them.

## Reporting a vulnerability

**Please do not open a public issue.** Report it privately on GitHub: open the
[Security tab](https://github.com/laradarapp/laradar-beacon/security) of this repository and choose "Report a vulnerability". If that choice is not shown, open an issue that only
asks for a private way to report, without any detail of the fault.

Please include:

- the versions of laradar-beacon, Laravel and PHP
- what somebody can do with it, and what they need for that, such as another user account on the same machine
- how to reproduce it, as short as possible
- log lines or records that matter, **without** tokens, passwords or the data of real people

This is a small project. Reports are read and answered as time allows.

A secret that is recorded although the README says that it is not, under [What is never recorded](README.md#what-is-never-recorded) or
[Secret words](README.md#secret-words), counts as a vulnerability.

A fault in the program that sends the events belongs to [laradar-watcher](https://github.com/laradarapp/laradar-watcher/security), and one in the
server to [Laradar](https://github.com/laradarapp/laradar/security). If you are not sure, report it here.
