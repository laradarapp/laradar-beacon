# What recording costs

`composer benchmark` measures what the package adds to a request and exits with 1 when a figure is over budget. Run it
after every change, with PHP 8.3 and 8.4.

Each figure is the median of five runs. A run handles the same 60 requests, after 20 to warm up, in one process with the
package off and one with it on, and takes the difference between the two medians. Ten events are six queries on SQLite in
memory, three cache reads and one log line with a tiny context. OPcache is on and its JIT compiler off, as is usual on a web server.

The contexts of all those log lines are tiny. The shape *large context* is about the opposite: one log line with 200,000 rows,
of which only the event is raised, because writing such a line takes Laravel far longer than the package.

## Figures on Linux

This is what the budget is meant for. Commit `d24a39b`, which is 0.2.0-rc.1. A Debian 13 server (x86_64) with 4 shared vCPUs and ext4, idle but for the benchmark, 1 January 2027, PHP 8.3.38 and 8.4.29.
The benchmark ran six times with PHP 8.4 and later three times with PHP 8.3, 20 seconds apart. The load average of the last minute was 0.22 and 0.13 before the first run of each, and 0.49 to 0.72 before the others,
most of it from the benchmark itself. The results in the order of the runs, in ms or MB. Figures in bold are over budget.

| Shape | Figure | Budget | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- | --- | --- |
| 100 records | in the request, without writes | 0.25 ms | 0.238, 0.212, 0.194 | 0.218, 0.228, 0.214, 0.218, 0.214, 0.229 |
| 500 records | in the request, without writes | 1 ms | 0.766, 0.794, 0.817 | 0.912, 0.753, 0.646, **1.012**, 0.838, 0.705 |
| 500 ordinary records | each write during the request | 1 ms | 0.809, 0.794, 0.808 | 0.814, 0.802, 0.788, 0.787, 0.797, 0.805 |
| 1 MB | each write during the request | 5 ms | 0.621, 0.658, 0.652 | 0.676, 0.655, 0.664, 0.654, 0.645, 0.641 |
| 100 records | after the response | 0.5 ms | 0.296, 0.299, 0.299 | 0.301, 0.304, 0.295, 0.298, 0.293, 0.298 |
| Just under 1 MB | after the response | 5 ms | 0.694, 0.671, 0.651 | 0.676, 0.625, 0.703, 0.688, 0.663, 0.693 |
| Large context | in the request, without writes | 5 ms | 1.584, 1.602, 1.617 | 1.604, 1.559, 1.548, 1.581, 1.567, 1.597 |
| 500 records | extra peak memory | 1 MB | 0.294 | 0.294 |
| Just under 1 MB | extra peak memory | 4 MB | 0.997 | 0.997 |
| Large context | extra peak memory | 1 MB | 0.848 | 0.848 |

**One of these nine benchmarks was over budget,** for 500 records in the request with PHP 8.4, and ended with 1. The five runs behind that 1.012 ms were 1.012, 1.052, 0.411, 0.578 and 1.043. The other eight were within every budget,
and 100 records in the request were within theirs in all nine. As before, a median of five varies by more than the room that is left.

After the response, the 99th percentile of 100 records was 0.395 ms with PHP 8.3 and 0.366 ms with PHP 8.4, of 2 ms. One stack trace of 50 frames took 0.037 and 0.035 ms to build.

PHP 8.4 has twice as many runs because Debian's `composer` starts `/usr/bin/php`, whatever `php` is first on the path. Three runs that were meant for PHP 8.3 were therefore made with 8.4, and those with 8.3 were made
afterwards with `php /usr/bin/composer benchmark`. The benchmark names its version in its first line.

### When callers and stack traces were added

A Debian 13 server (x86_64) with 4 shared vCPUs and ext4, idle but for the benchmark, 31 December 2026, PHP 8.3.38 and 8.4.29. The benchmark
ran three times with each PHP version, in turn, 20 seconds apart, on commit `ca62b89` and on `908bd14`, which records what ran each event, the attempt, the server and stack traces. The load average of the last minute was
0.14 before the first run and 0.47 to 0.67 before the others, most of it from the benchmark itself. Each column has the three results, in ms or MB. Figures in bold are over budget.

| Shape | Figure | Budget | PHP | `ca62b89` | `908bd14` |
| --- | --- | --- | --- | --- | --- |
| 100 records | in the request, without writes | 0.25 ms | 8.3 | **0.266**, **0.271**, 0.247 | 0.246, 0.231, 0.233 |
| | | | 8.4 | **0.256**, 0.163, 0.241 | 0.247, 0.220, 0.227 |
| 500 records | in the request, without writes | 1 ms | 8.3 | 0.739, **1.033**, **1.118** | 0.740, 0.853, 0.969 |
| | | | 8.4 | 0.898, 0.784, 0.726 | 0.713, 0.785, 0.865 |
| 500 ordinary records | each write during the request | 1 ms | 8.3 | 0.780, 0.765, 0.754 | 0.805, 0.810, 0.800 |
| | | | 8.4 | 0.745, 0.772, 0.757 | 0.797, 0.794, 0.806 |
| 1 MB | each write during the request | 5 ms | 8.3 | 0.658, 0.673, 0.634 | 0.649, 0.637, 0.678 |
| | | | 8.4 | 0.691, 0.713, 0.660 | 0.668, 0.648, 0.656 |
| 100 records | after the response | 0.5 ms | 8.3 | 0.291, 0.294, 0.288 | 0.301, 0.298, 0.299 |
| | | | 8.4 | 0.287, 0.281, 0.290 | 0.300, 0.296, 0.292 |
| Just under 1 MB | after the response | 5 ms | 8.3 | 0.662, 0.737, 0.672 | 0.663, 0.640, 0.699 |
| | | | 8.4 | 0.673, 0.683, 0.675 | 0.692, 0.668, 0.677 |
| Large context | in the request, without writes | 5 ms | 8.3 | 1.640, 1.608, 1.600 | 1.600, 1.645, 1.662 |
| | | | 8.4 | 1.571, 1.611, 1.623 | 1.593, 1.557, 1.589 |
| 500 records | extra peak memory | 1 MB | 8.3, 8.4 | 0.266 | 0.294 |
| Just under 1 MB | extra peak memory | 4 MB | 8.3, 8.4 | 0.994 | 0.997 |
| Large context | extra peak memory | 1 MB | 8.3, 8.4 | 0.848 | 0.848 |

**On `908bd14` every figure is within budget in all six benchmarks.** 100 records in the request end close to the limit, at 0.247 ms of 0.25, and on `ca62b89` three of six benchmarks were over it. The medians of five runs
vary by more than the two commits differ, so another benchmark may end over it, and the lower figures do not show that `908bd14` is faster in the request: nothing was made cheaper there.

What the new fields cost shows where records are written: a write of 500 records takes about 0.04 ms longer, and 100 records after the response about 0.01 ms. They also take 0.028 MB more for 500 records.
Records are longer with the caller, so *just under 1 MB* is 376 queries on `908bd14` and 385 on `ca62b89`.

After the response, the 99th percentile of 100 records was 0.396 ms with PHP 8.3 and 0.374 ms with 8.4 on `908bd14`, and 0.372 and 0.394 ms on `ca62b89`, of 2 ms.

**One stack trace** of 50 frames, 2,951 bytes encoded, takes 0.037 ms with PHP 8.3 and 0.035 ms with PHP 8.4 to build (medians; the 99th percentiles are 0.060 and 0.051 ms). It is built only for an exception that is
recorded. It has no budget, and the shapes above report no exceptions.

### Before callers and stack traces

Commit `0342aa3`, a Debian 13 server (x86_64) with 4 shared vCPUs and ext4, idle but for the benchmark, 31 December 2026. It ran once with
each PHP version, one after the other. Load average of the last minute 0.08 before PHP 8.3 and 0.23 before PHP 8.4. In ms or MB:

| Shape | Figure | Budget | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- | --- | --- |
| 100 records | in the request, without writes | 0.25 ms | 0.243 | 0.184 |
| 500 records | in the request, without writes | 1 ms | 0.767 | 0.842 |
| 500 ordinary records | each write during the request | 1 ms | 0.780 | 0.755 |
| 1 MB | each write during the request | 5 ms | 0.667 | 0.626 |
| 100 records | after the response | 0.5 ms | 0.300 | 0.295 |
| Just under 1 MB | after the response | 5 ms | 0.696 | 0.650 |
| Large context | in the request, without writes | 5 ms | 1.590 | 1.634 |
| 500 records | extra peak memory | 1 MB | 0.266 | 0.266 |
| Just under 1 MB | extra peak memory | 4 MB | 0.994 | 0.994 |
| Large context | extra peak memory | 1 MB | 0.848 | 0.848 |

**Every figure is within budget, but that of 100 records in the request is close to its limit with PHP 8.3.** Single runs of it lie on both sides of the limit, so another
benchmark may end over it, as one of the earlier ones did. The five runs behind each time, in ms:

| Shape | Figure | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- | --- |
| 100 records | in the request, without writes | 0.263, 0.298, 0.243, 0.148, 0.172 | 0.265, 0.246, 0.177, 0.136, 0.184 |
| 500 records | in the request, without writes | 0.876, -0.015, 0.613, 0.767, 0.843 | 1.065, 0.909, 0.679, 0.736, 0.842 |
| 500 ordinary records | each write during the request | 0.800, 0.780, 0.805, 0.753, 0.772 | 0.749, 0.738, 0.755, 0.757, 0.759 |
| 1 MB | each write during the request | 0.739, 0.754, 0.613, 0.667, 0.647 | 0.626, 0.651, 0.623, 0.600, 0.658 |
| 100 records | after the response | 0.300, 0.323, 0.306, 0.300, 0.300 | 0.301, 0.290, 0.295, 0.292, 0.295 |
| Just under 1 MB | after the response | 0.696, 0.670, 0.760, 0.672, 0.728 | 0.686, 0.650, 0.720, 0.643, 0.623 |
| Large context | in the request, without writes | 1.577, 1.636, 1.642, 1.590, 1.566 | 1.546, 1.634, 1.640, 1.641, 1.569 |

A run is the difference between two medians, so noise can make one negative.

### Earlier on Linux

A Debian 13 server (x86_64) with 4 shared vCPUs and ext4, idle but for the benchmark, 30 December 2026, PHP 8.3.38 and 8.4.29.
The benchmark ran three times with each PHP version, in turn, 20 seconds apart, on commits `627eb79`, `4cc338e` and `0b6934d`. The load average of the last minute was
0.00 to 0.85 before each run, most of it from the benchmark itself. Each column has the three results, in ms or MB. Figures in bold are over budget.

| Shape | Figure | Budget | PHP | `627eb79` | `4cc338e` | `0b6934d` |
| --- | --- | --- | --- | --- | --- | --- |
| 100 records | in the request, without writes | 0.25 ms | 8.3 | **0.424, 0.458, 0.470** | 0.201, 0.163, 0.224 | 0.217, 0.205, 0.203 |
| | | | 8.4 | **0.395, 0.414, 0.465** | 0.227, 0.232, 0.213 | **0.267**, 0.222, 0.219 |
| 500 records | in the request, without writes | 1 ms | 8.3 | **1.711, 1.867, 1.887** | 0.682, 0.955, 0.734 | 0.653, 0.646, 0.949 |
| | | | 8.4 | **1.906, 1.773, 1.794** | 0.757, 0.539, 0.818 | 0.677, 0.667, 0.945 |
| 500 ordinary records | each write during the request | 1 ms | 8.3 | 0.193, 0.187, 0.193 | 0.771, 0.757, 0.768 | 0.783, 0.767, 0.777 |
| | | | 8.4 | 0.193, 0.192, 0.186 | 0.753, 0.755, 0.744 | 0.767, 0.768, 0.751 |
| 100 records | after the response | 0.5 ms | 8.3 | 0.153, 0.156, 0.157 | 0.295, 0.292, 0.301 | 0.298, 0.291, 0.292 |
| | | | 8.4 | 0.151, 0.152, 0.155 | 0.288, 0.290, 0.288 | 0.298, 0.292, 0.295 |
| 500 records | extra peak memory | 1 MB | 8.3, 8.4 | 0.123 | 0.266 | 0.266 |

On `0b6934d`, both PHP versions: a write of 1 MB takes 0.63 to 0.66 ms, and just under 1 MB after the response 0.65 to 0.69 ms, both of 5 ms. A large context takes 1.57 to 1.61 ms
in the request, of 5 ms. The extra memory of just under 1 MB is 0.994 MB of 4, and that of a large context 0.848 MB of 1.

**The typical time is within every budget, but one benchmark of these six was over it for 100 records.** The five runs behind that 0.267 ms were 0.339, 0.205, 0.253, 0.335 and 0.267. Single runs lie between 0.10 and 0.65 ms
for 100 records and between 0.39 and 1.40 ms for 500, so a median of five varies by more than the room that is left. With 60 pairs of runs instead of five, measured twice, 100 records took
0.234 and 0.222 ms with PHP 8.3 and 0.224 and 0.238 ms with 8.4. On the commit before the last three they took 0.238 and 0.237 ms, and 0.233 and 0.215 ms. In processor instructions the two differ by less than 2%.

What moved is the encoding: queries, cache events and small log lines are made safe, redacted and encoded when they are written, which is after the response unless 500 records or 1 MB wait.
The time after the response and the write of 500 records grew by it, and an application that makes more than 500 records still pays for that write during the request.
Since `0239783` the package also sets aside 512 KB in each process for the report of a fatal error, where Laravel sets 32 KB aside. The memory figures do not show it, because they start after the boot.

## Figures on macOS

These are from before the changes above, on a machine that was not idle.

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

**The time in the request was over budget for 100 and for 500 records,** with both PHP versions. Everything else was within it. The five runs behind each figure:

| Shape | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- |
| 100 records | 0.267, 0.255, 0.281, 0.229, 0.289 | 0.308, 0.735, 0.226, 0.255, 0.322 |
| 500 records | 1.107, 1.183, 1.386, 1.396, 1.318 | 1.164, 2.488, 0.990, 1.100, 1.061 |

### Earlier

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

## What a new key of a log context costs

Whether a key is secret is found out at its first use in a request and then remembered. Measured alone, without the rest of the package: one context with 50 ordinary keys and a whole number under each, redacted 20,000 times,
each time by a redactor that remembers nothing and then once more. The median for each key in nanoseconds, the same in three runs to within 2% for a first use. Apple M4, 1 January 2027, load average 16 to 17, OPcache on and its JIT compiler off.

| Names | First use, PHP 8.3.38 | First use, PHP 8.4.29 | Remembered, both |
| --- | --- | --- | --- |
| The 14 of 0.2.2 | 810 | 770 | 96 to 103 |
| With those that count as words of a key | 1,185 | 1,200 | 96 to 103 |

So a request whose log lines have 50 different keys takes about 0.02 ms longer, however often it uses them. The benchmark above cannot show this, because its log lines all have the same keys.

## Where the time in the request went

This was before the encoding moved to the write. Counted in processor instructions with PHP 8.3, which the load does not disturb, and so only roughly the same as time,
before the secret keys were remembered, which makes log lines cheaper.
Of 500 records, the 300 queries take about 54%, the 150 cache reads 24% and the 50 log lines 22%. A log line costs about
2.5 times as much as a query, half of it for redacting its context.

Across all types, about a fifth is Laravel calling a listener, and about a quarter is encoding the record as JSON. The rest is
mostly making the text safe and redacting. No single part is large enough to bring 500 records within budget by itself.
