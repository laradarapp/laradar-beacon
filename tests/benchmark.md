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

Apple M4, 10 cores, macOS, 30 December 2026. The machine was busy with other work, so times are pessimistic. The benchmark
ran twice with each PHP version within 6 minutes, one run at a time. These are all of them, with the load average of
the last minute before and after each.

| PHP | Run | Load | 100 records, budget 0.25 ms | 500 records, budget 1 ms |
| --- | --- | --- | --- | --- |
| 8.3.38 | 1 | 9.3 to 6.9 | 0.235 ms | 0.977 ms |
| 8.3.38 | 2 | 7.5 to 7.2 | 0.250 ms | **1.149 ms, over** |
| 8.4.29 | 1 | 6.4 to 8.3 | 0.207 ms | **1.052 ms, over** |
| 8.4.29 | 2 | 6.4 to 5.9 | 0.192 ms | **1.115 ms, over** |

That is the time in the request, without writes. **For 500 records it is over budget** in three of four runs; for 100 records it
is within budget. Single measurements for 500 records lie between 0.86 and 1.22 ms, so on this machine the noise is larger than the
distance to the budget.

Everything else was within budget in every run:

| Shape | Figure | Budget | PHP 8.3.38 | PHP 8.4.29 |
| --- | --- | --- | --- | --- |
| 500 ordinary records | each write during the request | 1 ms | 0.198 and 0.199 ms | 0.192 and 0.195 ms |
| 1 MB | each write during the request | 5 ms | 0.297 and 0.301 ms | 0.270 and 0.310 ms |
| 100 records | after the response | 0.5 ms | 0.183 and 0.190 ms | 0.182 and 0.185 ms |
| Just under 1 MB | after the response | 5 ms | 0.315 and 0.316 ms | 0.300 and 0.293 ms |
| Large context | in the request, without writes | 5 ms | 1.689 and 1.705 ms | 1.597 and 1.600 ms |
| 500 records | extra peak memory | 1 MB | 0.122 MB | 0.122 MB |
| Just under 1 MB | extra peak memory | 4 MB | 0.993 MB | 0.993 MB |
| Large context | extra peak memory | 1 MB | 0.849 MB | 0.849 MB |

The log lines of the benchmark all have the same context keys, which is the best case for remembering which keys are secret.

## Where the time in the request goes

Counted in processor instructions with PHP 8.3, which the load does not disturb, and so only roughly the same as time,
before the secret keys were remembered, which makes log lines cheaper.
Of 500 records, the 300 queries take about 54%, the 150 cache reads 24% and the 50 log lines 22%. A log line costs about
2.5 times as much as a query, half of it for redacting its context.

Across all types, about a fifth is Laravel calling a listener, and about a quarter is encoding the record as JSON. The rest is
mostly making the text safe and redacting. No single part is large enough to bring 500 records within budget by itself.
