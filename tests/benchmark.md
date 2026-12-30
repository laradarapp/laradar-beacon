# What recording costs

`composer benchmark` measures what the package adds to a request and exits with 1 when a figure is over budget. Run it
after every change, with PHP 8.3 and 8.4.

Each figure is the median of five runs. A run handles the same 60 requests, after 20 to warm up, in one process with the
package off and one with it on, and takes the difference between the two medians. Ten events are six queries on SQLite in
memory, three cache reads and one log line with a context. OPcache is on and its JIT compiler off, as is usual on a web server.

## Figures

**These are macOS figures. Linux figures are owed:** the budget is meant for a Linux server with a local disk and spare CPU.

Apple M4, 10 cores, macOS, 30 December 2026. The machine was busy with other work, with a load average between 10 and 18,
so times are pessimistic.

| Shape | Figure | Budget | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- | --- | --- |
| 100 records | in the request, without writes | 0.25 ms | **0.278 ms, over** | **0.288 ms, over** |
| 500 records | in the request, without writes | 1 ms | **1.268 ms, over** | **1.241 ms, over** |
| 500 ordinary records | each write during the request | 1 ms | 0.317 ms | 0.304 ms |
| 1 MB | each write during the request | 5 ms | 0.446 ms | 0.415 ms |
| 100 records | after the response | 0.5 ms | 0.224 ms | 0.226 ms |
| Just under 1 MB | after the response | 5 ms | 0.484 ms | 0.422 ms |
| 500 records | extra peak memory | 1 MB | 0.122 MB | 0.122 MB |
| Just under 1 MB | extra peak memory | 4 MB | 0.990 MB | 0.990 MB |

**The time in the request is over budget.** Repeated runs gave 0.27 to 0.29 ms and 1.24 to 1.47 ms, and one that was
disturbed 2.10 ms. Under the same load, listeners that only encode the same records, without making their text safe or
redacting anything, took about 0.5 to 0.6 ms for 500.
