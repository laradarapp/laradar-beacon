# What recording costs

`composer benchmark` measures what the package adds to a request and exits with 1 when a figure is over budget. Run it
after every change, with PHP 8.3 and 8.4.

Each figure is the median of five runs. A run handles the same 60 requests, after 20 to warm up, in one process with the
package off and one with it on, and takes the difference between the two medians. Ten events are six queries on SQLite in
memory, three cache reads and one log line with a context. OPcache is on and its JIT compiler off, as is usual on a web server.

## Figures

**These are macOS figures. Linux figures are owed:** the budget is meant for a Linux server with a local disk and spare CPU.

Apple M4, 10 cores, macOS, 30 December 2026. The machine was busy with other work, so times are pessimistic. The benchmark
ran five times with each PHP version, one run at a time: four within 13 minutes, and the fifth after a small later
change. These are all of them, with the load average of
the last minute before and after each.

| PHP | Run | Load | 100 records, budget 0.25 ms | 500 records, budget 1 ms |
| --- | --- | --- | --- | --- |
| 8.3.38 | 1 | 10.3 to 6.4 | **0.257 ms, over** | **1.098 ms, over** |
| 8.3.38 | 2 | 3.5 to 3.6 | 0.244 ms | **1.181 ms, over** |
| 8.3.38 | 3 | 7.2 to 9.6 | 0.236 ms | **1.162 ms, over** |
| 8.3.38 | 4 | 25.5 to 15.2 | 0.232 ms | **1.106 ms, over** |
| 8.3.38 | 5 | 7.6 to 6.9 | 0.250 ms | **1.109 ms, over** |
| 8.4.29 | 1 | 4.6 to 4.4 | 0.208 ms | 0.952 ms |
| 8.4.29 | 2 | 2.7 to 5.3 | 0.213 ms | **1.144 ms, over** |
| 8.4.29 | 3 | 8.6 to 36.3 | 0.246 ms | **1.050 ms, over** |
| 8.4.29 | 4 | 11.4 to 9.8 | **0.258 ms, over** | **1.055 ms, over** |
| 8.4.29 | 5 | 6.9 to 6.6 | 0.216 ms | 0.974 ms |

That is the time in the request, without writes. **For 500 records it is over budget** in eight of ten runs, typically
1.11 ms with PHP 8.3 and 1.05 ms with 8.4. For 100 records it is typically 0.24 ms and 0.22 ms, just within budget.
In the third run of each version, some of the five measurements were disturbed by other work, by up to 118 ms.

Everything else was within budget in every run. The lowest and highest of the five:

| Shape | Figure | Budget | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- | --- | --- |
| 500 ordinary records | each write during the request | 1 ms | 0.199 to 0.297 ms | 0.196 to 0.292 ms |
| 1 MB | each write during the request | 5 ms | 0.273 to 0.409 ms | 0.268 to 0.411 ms |
| 100 records | after the response | 0.5 ms | 0.189 to 0.213 ms | 0.187 to 0.217 ms |
| Just under 1 MB | after the response | 5 ms | 0.301 to 0.451 ms | 0.304 to 0.498 ms |
| 500 records | extra peak memory | 1 MB | 0.122 MB | 0.122 MB |
| Just under 1 MB | extra peak memory | 4 MB | 0.993 MB | 0.993 MB |

## Where the time in the request goes

Counted in processor instructions with PHP 8.3, which the load does not disturb, and so only roughly the same as time.
Of 500 records, the 300 queries take about 54%, the 150 cache reads 24% and the 50 log lines 22%. A log line costs about
2.5 times as much as a query, half of it for redacting its context.

Across all types, about a fifth is Laravel calling a listener, and about a quarter is encoding the record as JSON. The rest is
mostly making the text safe and redacting. No single part is large enough to bring 500 records within budget by itself.
