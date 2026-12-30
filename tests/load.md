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

## Figures

**These are macOS figures. Linux and Octane figures are owed:** the budget is meant for a Linux server with a local disk and spare CPU.

Apple M4, 10 cores, macOS 27.2.1, PHP 8.4.29, Apache 2.4.67, 30 December 2026. The load generator shared the machine. Load average of the last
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

- **It was over budget before jobs, commands, tasks, mail and notifications were recorded.** The version before them, in the same setup and nearly as quiet,
  lost 8.5% without events and 16.7% with 100, with 2 clients. A request pays about 0.1 ms more since then, whatever it does: more hooks are
  registered when the application boots.
- **With 2 clients the package adds about 0.25 ms to a request without events and 0.64 ms to one with 100.** In a single process, 100 records take about
  0.24 ms in the request and 0.2 ms after it, which leaves out the start of the application. An application that spends 20 ms on a request would lose about 3%. That is a calculation, not a measurement.
- **Writing is not the main cost when the CPU is saturated.** Without it the loss falls from 26% to 14% for an empty request, but only from 25% to 22% for one with 100 events.
- **Too many workers for the cores are not the cause:** 6 workers lose about as much as 12.
- macOS itself works for every file that is written and deleted. Its `fseventsd` and Spotlight together used more than a core right after a run. Linux has neither.
