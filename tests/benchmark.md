# What recording costs

`composer benchmark` measures what the package adds to a request and exits with 1 when a figure is over budget. Run it
after every change, with PHP 8.3 and 8.4.

Each figure is the median of five runs. A run handles the same 60 requests, after 20 to warm up, in one process with the
package off and one with it on, and takes the difference between the two medians. Ten events are six queries on SQLite in
memory, three cache reads and one log line with a context. OPcache is on and its JIT compiler off, as is usual on a web server.

## Figures

**These are macOS figures. Linux figures are owed:** the budget is meant for a Linux server with a local disk and spare CPU.

Apple M4, 10 cores, macOS, 30 December 2026. The machine was busy with other work, so times are pessimistic. The benchmark
ran three times with each PHP version within 7 minutes, one run at a time. These are all of them, with the load average of
the last minute before and after each.

| PHP | Run | Load | 100 records, budget 0.25 ms | 500 records, budget 1 ms |
| --- | --- | --- | --- | --- |
| 8.3.38 | 1 | 10.4 to 9.5 | 0.242 ms | 0.890 ms |
| 8.3.38 | 2 | 8.7 to 7.7 | **0.251 ms, over** | **1.052 ms, over** |
| 8.3.38 | 3 | 6.3 to 4.3 | **0.261 ms, over** | 0.910 ms |
| 8.4.29 | 1 | 8.2 to 8.6 | 0.209 ms | **1.046 ms, over** |
| 8.4.29 | 2 | 6.9 to 7.3 | 0.241 ms | **1.013 ms, over** |
| 8.4.29 | 3 | 3.8 to 7.5 | 0.225 ms | **1.053 ms, over** |

That is the time in the request, without writes. **It is at the limit, and still over budget in five of the six runs** for one
size or the other. The middle run is 0.251 ms and 0.910 ms with PHP 8.3, and 0.225 ms and 1.046 ms with 8.4. Single
measurements for 500 records lie between 0.73 and 1.21 ms, so on this machine the noise is larger than the distance to the budget.

Everything else was within budget in every run. The lowest and highest of the three:

| Shape | Figure | Budget | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- | --- | --- |
| 500 ordinary records | each write during the request | 1 ms | 0.192 to 0.287 ms | 0.193 to 0.267 ms |
| 1 MB | each write during the request | 5 ms | 0.259 to 0.416 ms | 0.274 to 0.385 ms |
| 100 records | after the response | 0.5 ms | 0.184 to 0.232 ms | 0.181 to 0.233 ms |
| Just under 1 MB | after the response | 5 ms | 0.292 to 0.486 ms | 0.320 to 0.461 ms |
| 500 records | extra peak memory | 1 MB | 0.122 MB | 0.122 MB |
| Just under 1 MB | extra peak memory | 4 MB | 0.993 MB | 0.993 MB |

The log lines of the benchmark all have the same context keys, which is the best case for remembering which keys are secret.

## Where the time in the request goes

Counted in processor instructions with PHP 8.3, which the load does not disturb, and so only roughly the same as time,
before the secret keys were remembered, which makes log lines cheaper.
Of 500 records, the 300 queries take about 54%, the 150 cache reads 24% and the 50 log lines 22%. A log line costs about
2.5 times as much as a query, half of it for redacting its context.

Across all types, about a fifth is Laravel calling a listener, and about a quarter is encoding the record as JSON. The rest is
mostly making the text safe and redacting. No single part is large enough to bring 500 records within budget by itself.
