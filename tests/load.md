# What recording costs under load

`tests/load.sh` measures how many requests a web server loses to the package. It takes about six minutes and is run by hand:

```bash
bash tests/load.sh "<path of php-fpm>"
```

It starts a PHP-FPM and an Apache of its own from a temporary directory, without root, and stops exactly those. `ab` sends the requests
over connections that stay open. The endpoint *nothing* returns a word. *events* makes the 100 events of `composer benchmark`. Both do almost no work
of their own, so this is close to the worst case in percentage terms.

Each figure is the median of three runs of six seconds, with the package off and on in turn. There are 12 static workers. Finished chunks are
deleted every two seconds, in place of the watcher. The configuration of Laravel is not cached, and OPcache has its defaults.

Two more comparisons look for the cause of the cost: one with a stand-in for `SpoolFile` that writes nothing, and one with 6 workers
on the 10 cores.

## Budget

At most 15% fewer requests a second with 2 clients, and 30% fewer with the CPU saturated. After the response, at most 2 ms at the 99th
percentile, which `php tests/benchmark.php p99` measures in one process.

## Figures on Linux

This is what the budget is meant for; Octane figures are owed. A Debian 13 server (x86_64) with 4 shared vCPUs and ext4, Apache 2.4.72, 30 December 2026, PHP 8.3.38 and 8.4.29. The load generator shared the machine, which did
nothing else. The script ran three times with each PHP version, in turn, 45 seconds apart, on commit `627eb79` and then on `4cc338e`. It is written for macOS, so stand-ins gave it the paths and commands it expects.
On `4cc338e` the load average of the last minute was 0.39 before the first run, about 4 before the others, from the one before, and 8 to 9 after each. The table has the three results: how many requests a second fewer come through with the package.

| | Endpoint | Clients | Budget | PHP | `627eb79` | `4cc338e` |
| --- | --- | --- | --- | --- | --- | --- |
| 12 workers | nothing | 12 | 30% | 8.3 | 18.2, 16.5, 17.0% | 17.6, 18.0, 17.9% |
| | | | | 8.4 | 17.6, 16.5, 16.5% | 17.4, 17.3, 17.2% |
| 12 workers | events | 12 | 30% | 8.3 | 18.0, 18.5, 17.8% | 17.3, 17.6, 16.5% |
| | | | | 8.4 | 18.2, 15.5, 17.0% | 16.3, 16.8, 15.6% |
| 6 workers | events | 6 | | 8.3 | 17.6, 18.4, 19.4% | 16.1, 15.7, 15.8% |
| | | | | 8.4 | 16.9, 17.7, 16.4% | 16.5, 15.3, 16.5% |

**With the CPU saturated it is within budget.** With 2 clients *more* requests came through with the package than without in every run, 6 to 31%. The package cannot make requests faster, so this says nothing about
the budget of 15%: something in how the machine runs a light load outweighs the cost.

The 99th percentile added after the response was 0.396, 0.370 and 0.377 ms with PHP 8.3 and 0.391, 0.380 and 0.369 ms with PHP 8.4, of 2 ms. On `627eb79` it was 0.175 to 0.192 ms.

## Figures on macOS

These are from before the last changes to when records are encoded.

Commit `cca6e9c`, Apple M4, 10 cores, macOS 27.2.1, Apache 2.4.67, 30 December 2026. Measured once with each PHP version, one after the other, and recorded as it came.
The load generator shared the machine, and **the machine was not idle:** between the runs a ClickHouse
server of other work was seen to use most of a core, and Spotlight and `fseventsd` together three to four.

**With 2 clients the cost is over budget on both endpoints and both PHP versions,** and with PHP 8.4 and 12 clients also on *events*.

PHP 8.3.38. Load average of the last minute 13.5 before and 23.1 after:

| | Endpoint | Clients | Requests/s off → on | Fewer | p99 off → on | Requests/s of each run |
| --- | --- | --- | --- | --- | --- | --- |
| 12 workers | nothing | 2 | 887 → 735 | 17.2%, **over 15%** | 3.0 → 3.8 ms | 889, 887, 865 / 736, 735, 732 |
| 12 workers | events | 2 | 517 → 420 | 18.9%, **over 15%** | 7.3 → 9.3 ms | 517, 521, 514 / 424, 420, 411 |
| 12 workers | nothing | 12 | 2884 → 2110 | 26.8% of 30% | 10.5 → 27.6 ms | 2884, 2924, 2868 / 2116, 2107, 2110 |
| 12 workers | events | 12 | 1847 → 1401 | 24.1% of 30% | 20.7 → 37.9 ms | 1836, 1847, 1859 / 1422, 1401, 1401 |
| 12 workers, nothing written | nothing | 12 | 2913 → 2475 | 15.0% | 10.0 → 15.2 ms | 2904, 2923, 2913 / 2531, 2475, 2203 |
| 12 workers, nothing written | events | 12 | 1855 → 1425 | 23.1% | 20.7 → 35.7 ms | 1855, 1854, 1865 / 1428, 1425, 1417 |
| 6 workers | nothing | 6 | 2047 → 1508 | 26.3% | 5.7 → 9.6 ms | 2012, 2055, 2047 / 1506, 1511, 1508 |
| 6 workers | events | 6 | 1286 → 978 | 24.0% | 9.2 → 13.7 ms | 1286, 1277, 1291 / 978, 949, 983 |

PHP 8.4.29. Load average of the last minute 22.5 before and 25.6 after:

| | Endpoint | Clients | Requests/s off → on | Fewer | p99 off → on | Requests/s of each run |
| --- | --- | --- | --- | --- | --- | --- |
| 12 workers | nothing | 2 | 707 → 588 | 16.8%, **over 15%** | 5.7 → 5.9 ms | 933, 707, 361 / 775, 588, 404 |
| 12 workers | events | 2 | 655 → 531 | 19.0%, **over 15%** | 4.4 → 6.8 ms | 484, 655, 656 / 423, 537, 531 |
| 12 workers | nothing | 12 | 3050 → 2253 | 26.1% of 30% | 10.0 → 25.9 ms | 3048, 3066, 3050 / 2221, 2253, 2265 |
| 12 workers | events | 12 | 1900 → 1265 | 33.4%, **over 30%** | 20.7 → 42.4 ms | 1560, 1900, 1960 / 1068, 1428, 1265 |
| 12 workers, nothing written | nothing | 12 | 2678 → 2588 | 3.3% | 22.1 → 14.0 ms | 2471, 2678, 3030 / 2630, 2588, 1948 |
| 12 workers, nothing written | events | 12 | 1712 → 1170 | 31.7% | 27.5 → 102.0 ms | 1939, 828, 1712 / 1483, 1086, 1170 |
| 6 workers | nothing | 6 | 1142 → 1418 | -24.2% | 30.8 → 14.9 ms | 1142, 2396, 719 / 1632, 1418, 1413 |
| 6 workers | events | 6 | 1478 → 1135 | 23.2% | 8.2 → 10.7 ms | 1486, 1453, 1478 / 1135, 907, 1142 |

**The runs with PHP 8.4 were badly disturbed.** Runs of the same row lie up to three times apart, and with 6 workers and no events more requests came through with the package than
without. The runs with PHP 8.3 lie within 5% of each other, but for one with nothing written.

The 99th percentile added after the response, of 2 ms, was 0.274 ms with PHP 8.3 and 0.302 ms with PHP 8.4, at a load average of 6.5 and 5.4.

### Earlier

Before the last changes to the recorders, on the same machine with PHP 8.4.29, 30 December 2026. The load generator shared the machine. Load average of the last
minute 18.3 before and 17.8 after, much of it from the test itself.

| | Endpoint | Clients | Requests/s off → on | Fewer | p99 off → on | Requests/s of each run |
| --- | --- | --- | --- | --- | --- | --- |
| 12 workers | nothing | 2 | 1107 → 973 | 12.2% of 15% | 2.5 → 2.6 ms | 771, 1121, 1107 / 948, 976, 973 |
| 12 workers | events | 2 | 689 → 564 | 18.2%, **over 15%** | 4.1 → 5.2 ms | 682, 689, 694 / 559, 570, 564 |
| 12 workers | nothing | 12 | 3055 → 2248 | 26.4% of 30% | 9.4 → 23.5 ms | 3072, 3055, 3030 / 2234, 2248, 2259 |
| 12 workers | events | 12 | 1980 → 1481 | 25.2% of 30% | 17.0 → 34.8 ms | 1985, 1980, 1938 / 1512, 1481, 1470 |
| 12 workers, nothing written | nothing | 12 | 3105 → 2661 | 14.3% | 8.6 → 12.8 ms | 3090, 3105, 3111 / 2727, 2661, 2409 |
| 12 workers, nothing written | events | 12 | 1954 → 1517 | 22.4% | 17.8 → 30.2 ms | 1948, 1954, 1986 / 1537, 1504, 1517 |
| 6 workers | nothing | 6 | 2423 → 1747 | 27.9% | 4.9 → 7.8 ms | 2463, 2423, 2397 / 1783, 1747, 1684 |
| 6 workers | events | 6 | 1514 → 1190 | 21.4% | 7.5 → 11.2 ms | 1358, 1514, 1550 / 1133, 1190, 1195 |

The 99th percentile added after the response was 0.270 and 0.257 ms with PHP 8.3 and 0.275 and 0.264 ms with PHP 8.4, of 2 ms.

**With 2 clients and 100 events the cost is over budget.** Three earlier runs, while other programs kept the machine busy, gave 17.7%, 22.4% and 21.0% there, and between
20% and 27% with 12 clients. With 2 clients and no events they gave 22.8% and twice more requests with the package than without, which only shows how disturbed they were.

## Findings

They rest on the earlier figures on macOS.

- **It was over budget before jobs, commands, tasks, mail and notifications were recorded.** The version before them, in the same setup and nearly as quiet,
  lost 8.5% without events and 16.7% with 100, with 2 clients. A request pays about 0.1 ms more since then, whatever it does: more hooks are
  registered when the application boots.
- **With 2 clients the package adds about 0.25 ms to a request without events and 0.64 ms to one with 100.** In a single process, 100 records take about
  0.24 ms in the request and 0.2 ms after it, which leaves out the start of the application. An application that spends 20 ms on a request would lose about 3%. That is a calculation, not a measurement.
- **Writing is not the main cost when the CPU is saturated.** Without it the loss falls from 26% to 14% for an empty request, but only from 25% to 22% for one with 100 events.
- **Too many workers for the cores are not the cause:** 6 workers lose about as much as 12.
- macOS itself works for every file that is written and deleted. Its `fseventsd` and Spotlight together used more than a core right after a run. Linux has neither.
