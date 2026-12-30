# What recording costs

`composer benchmark` measures what the package adds to a request and exits with 1 when a figure is over budget. Run it
after every change, with PHP 8.3 and 8.4.

Each figure is the median of five runs. A run handles the same 60 requests, after 20 to warm up, in one process with the
package off and one with it on, and takes the difference between the two medians. Ten events are six queries on SQLite in
memory, three cache reads and one log line with a tiny context. OPcache is on and its JIT compiler off, as is usual on a web server.

The contexts of all those log lines are tiny. The shape *large context* is about the opposite: one log line with 200,000 rows,
of which only the event is raised, because writing such a line takes Laravel far longer than the package.

## Figures

**These are macOS figures. Linux figures are owed:** the budget is meant for a Linux server with a local disk and spare CPU.

Commit `cca6e9c`, Apple M4, 10 cores, macOS 27.2.1, 30 December 2026. Measured once with each PHP version and recorded as it came, while other programs also used
the machine. Load average of the last minute 3.0 before and 6.0 after PHP 8.3, then 6.0 before and 6.8 after PHP 8.4. Figures in bold are over budget.

| Shape | Figure | Budget | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- | --- | --- |
| 100 records | in the request, without writes | 0.25 ms | **0.267** | **0.308** |
| 500 records | in the request, without writes | 1 ms | **1.318** | **1.100** |
| 500 ordinary records | each write during the request | 1 ms | 0.205 | 0.204 |
| 1 MB | each write during the request | 5 ms | 0.284 | 0.374 |
| 100 records | after the response | 0.5 ms | 0.195 | 0.209 |
| Just under 1 MB | after the response | 5 ms | 0.390 | 0.378 |
| Large context | in the request, without writes | 5 ms | 2.100 | 1.938 |
| 500 records | extra peak memory | 1 MB | 0.123 | 0.123 |
| Just under 1 MB | extra peak memory | 4 MB | 0.993 | 0.993 |
| Large context | extra peak memory | 1 MB | 0.850 | 0.850 |

**The time in the request is over budget for 100 and for 500 records,** with both PHP versions. Everything else is within it. The five runs behind each figure:

| Shape | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- |
| 100 records | 0.267, 0.255, 0.281, 0.229, 0.289 | 0.308, 0.735, 0.226, 0.255, 0.322 |
| 500 records | 1.107, 1.183, 1.386, 1.396, 1.318 | 1.164, 2.488, 0.990, 1.100, 1.061 |

## Earlier figures

Before the last changes to the recorders, on the same machine and day. The benchmark ran twice with each PHP version, one after the other, with the load average of the
last minute between 4.2 and 4.9. Figures in bold are over budget.

| Shape | Figure | Budget | PHP 8.3.38 | PHP 8.4.29 | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- | --- | --- | --- | --- |
| 100 records | in the request, without writes | 0.25 ms | **0.272** | 0.238 | **0.250** | 0.234 |
| 500 records | in the request, without writes | 1 ms | **1.183** | **1.428** | **1.076** | **1.035** |
| 500 ordinary records | each write during the request | 1 ms | 0.210 | 0.215 | 0.204 | 0.188 |
| 1 MB | each write during the request | 5 ms | 0.263 | 0.328 | 0.305 | 0.285 |
| 100 records | after the response | 0.5 ms | 0.194 | 0.204 | 0.195 | 0.178 |
| Just under 1 MB | after the response | 5 ms | 0.299 | 0.374 | 0.339 | 0.318 |
| Large context | in the request, without writes | 5 ms | 2.028 | 1.999 | 2.042 | 1.967 |
| 500 records | extra peak memory | 1 MB | 0.123 | 0.123 | 0.123 | 0.123 |
| Just under 1 MB | extra peak memory | 4 MB | 0.993 | 0.993 | 0.993 | 0.993 |
| Large context | extra peak memory | 1 MB | 0.850 | 0.850 | 0.850 | 0.850 |

**For 500 records the time in the request is over budget,** as it was before jobs, commands, tasks, mail and notifications were recorded. For 100 records it is at its
limit: once over, and once by less than a microsecond. The five runs behind one figure for 500 records lie up to 0.5 ms apart, so the noise is larger than the distance to the budget.

## What the five-second rule costs

A record that is added when the oldest one waits for more than five seconds writes them all. For that, every record reads a clock and compares it once. These are all runs
of the benchmark before that change, after the recorder was prepared for more than requests, and after the change itself, in ms in the request, on a busy machine (load average 7 to 14).

| Version | PHP | 100 records | 500 records |
| --- | --- | --- | --- |
| Before | 8.3 | 0.245, 0.286 | 1.170, 1.604 |
| Before | 8.4 | 0.239, 0.237 | 1.079, 0.927 |
| Prepared | 8.3 | 0.248, 0.218 | 1.173, 1.006 |
| Prepared | 8.4 | 0.248, 0.232 | 1.097, 1.072 |
| With the rule | 8.3 | 0.255, 0.235 | 1.218, 1.069 |
| With the rule | 8.4 | 0.267, 0.222 | 0.998, 0.990 |

The times do not tell them apart. In processor instructions, which the load does not disturb, the preparation saved about 5% and the rule took back up to 3%.

The log lines of the benchmark all have the same context keys, which is the best case for remembering which keys are secret.

## Where the time in the request goes

Counted in processor instructions with PHP 8.3, which the load does not disturb, and so only roughly the same as time,
before the secret keys were remembered, which makes log lines cheaper.
Of 500 records, the 300 queries take about 54%, the 150 cache reads 24% and the 50 log lines 22%. A log line costs about
2.5 times as much as a query, half of it for redacting its context.

Across all types, about a fifth is Laravel calling a listener, and about a quarter is encoding the record as JSON. The rest is
mostly making the text safe and redacting. No single part is large enough to bring 500 records within budget by itself.
