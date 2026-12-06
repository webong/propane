# Laravel Octane HTTP runtimes with Propane

December 6–7, 2026. Matched HTTP workloads on stock Octane and Propane using revision `7e4c410f391e1f1d7b4f835e48de70fccaf10525`. This run covers HTTP procedures. The earlier report covers job queues and gRPC. [Previous benchmark](../2026-12-05/README.md)

- **Short HTTP requests.** Workerman · Event reached the highest observed median at 6,897 requests/s. Stock RoadRunner reached 4,100 requests/s and Propane-managed RoadRunner reached 4,010 requests/s on the same route. The results include the measured variation across trials.
- **FrankenPHP route pools.** Propane's shared pool gave a 318.1 ms fast-route p95 under reports traffic. A 3+1 split brought it to 4.6 ms while reports throughput moved from 37.3 to 9.7 requests/s. A 2+2 split gave a 5.0 ms fast-route p95 and 19.0 reports/s. Stock Octane with the identical Caddyfile reproduced the 3+1 behavior.
- **FrankenPHP configuration and metrics.** The JSON-route medians were 4,560 requests/s on stock Octane, 4,710 with Propane's generated Caddyfile, and 4,474 with metrics enabled. The trial ranges overlap. One stock JSON trial returned 1,610 requests/s, compared with 4,560 and 4,679 in the other two trials.
- **What Propane configures.** FrankenPHP uses its native Caddy worker routing and metrics. Propane generates that configuration from Laravel and shows worker status through Artisan. RoadRunner gets generated HTTP configuration. Workerman gets an Octane adapter and configurable event loops. Swoole and OpenSwoole use Octane's existing launcher and worker, including when Propane is loaded.

## Throughput with two PHP workers

Each value is the median of three trials. Error counts total all three scored trials for the respective workload. Latencies describe successful responses.

| Setup | JSON req/s | JSON p95 | 10 ms I/O req/s | I/O p95 | Errors JSON / I/O |
| --- | ---: | ---: | ---: | ---: | ---: |
| Stock Octane · FrankenPHP | 4,560 | 13.1 ms | 153.6 | 222.8 ms | 0 / 0 |
| Propane · FrankenPHP generated | 4,710 | 12.1 ms | 154.9 | 223.8 ms | 0 / 0 |
| Propane · FrankenPHP + metrics | 4,474 | 13.6 ms | 153.5 | 221.5 ms | 0 / 0 |
| Stock Octane · Swoole 6.2.6 debug | 5,455 | 8.1 ms | 154.4 | 219.9 ms | 0 / 0 |
| Propane loaded · Swoole 6.2.6 debug | 5,719 | 6.5 ms | 156.7 | 213.3 ms | 0 / 0 |
| Stock Octane · Swoole 6.2.7 | 5,863 | 7.1 ms | 155.7 | 215.4 ms | 0 / 0 |
| Propane loaded · Swoole 6.2.7 | 6,016 | 6.8 ms | 154.1 | 214.2 ms | 0 / 0 |
| Stock Octane · OpenSwoole | 6,008 | 7.0 ms | 152.6 | 223.5 ms | 0 / 0 |
| Propane loaded · OpenSwoole | 6,041 | 6.7 ms | 153.4 | 228.8 ms | 0 / 0 |
| Stock Octane · RoadRunner | 4,100 | 11.4 ms | 148.8 | 233.0 ms | 0 / 0 |
| Propane · RoadRunner generated | 4,010 | 11.7 ms | 150.4 | 229.7 ms | 0 / 0 |
| Workerman · Auto (Event) | 6,438 | 6.7 ms | 150.0 | 290.5 ms | 0 / 2 |
| Workerman · Select | 6,693 | 7.0 ms | 154.8 | 220.5 ms | 0 / 18 |
| Workerman · Event | 6,897 | 6.3 ms | 149.3 | 263.8 ms | 0 / 25 |
| Workerman · Ev | 5,858 | 9.3 ms | 157.4 | 262.5 ms | 0 / 2 |
| Workerman · Fiber (PHP Streams) | 6,347 | 7.0 ms | 136.6 | 301.2 ms | 0 / 5 |
| Workerman · Swoole 6.2.6 debug | 6,162 | 6.8 ms | 157.7 | 233.4 ms | 0 / 0 |
| Workerman · Swoole 6.2.7 | 6,719 | 6.8 ms | 151.2 | 284.6 ms | 0 / 0 |
| Workerman · Swow | 5,510 | 8.6 ms | 151.8 | 276.3 ms | 0 / 0 |
| Workerman · Fiber/Event | 6,352 | 7.2 ms | 146.5 | 234.7 ms | 0 / 41 |
| Workerman · Fiber/Ev | 6,209 | 7.5 ms | 147.1 | 258.3 ms | 0 / 3 |
| Workerman · Fiber/libuv | 5,631 | 8.8 ms | 145.7 | 221.0 ms | 0 / 51 |

The short route returned a JSON response with a 512-byte string. The I/O route made one blocking HTTP call to a local downstream service with a 10 ms delay and then returned the same body. The load generator ran 32 closed-loop HTTP/1.1 clients using keep-alive and verified the exact response body and status. Each trial warmed each route for one second, then measured for three seconds plus the time required to finish requests already in flight. Rate ranges, p99, and verified response and error counts are in the CSV. [Throughput CSV](throughput.csv)

The FrankenPHP generated cases ran two Laravel workers, one classic PHP thread, and a three-thread process limit. The metrics case enabled Caddy/FrankenPHP instrumentation. The load generator sent no metrics scrapes during the scored throughput trials. Swoole and OpenSwoole used the `swoole` server option with zero task workers. The two Swoole builds are labeled separately. Workerman `auto` resolved to Event, and Fiber rows identify Revolt's underlying driver. [Octane server options](https://laravel.com/docs/13.x/octane) · [FrankenPHP settings](https://frankenphp.dev/docs/config/)

## Concurrent report traffic with four PHP workers

Each split uses four total Laravel worker slots. The 3+1 and 2+2 labels give the default and reports pool sizes, respectively. The reports pool has a fixed thread limit. Stock Octane's 3+1 control receives the same generated Caddyfile through `--caddyfile` with the Propane service provider disabled. The recorded configuration digest matches the Propane 3+1 case.

The client timeout was four seconds. Both p95 columns use successful responses only. The error columns count unsuccessful attempts across the scored trials.

| Setup | Fast p95 | Fast req/s | Reports req/s | Reports p95 | Errors fast / reports |
| --- | ---: | ---: | ---: | ---: | ---: |
| Stock Octane · FrankenPHP | 320.6 ms | 124.8 | 36.7 | 356.9 ms | 0 / 0 |
| Propane · FrankenPHP generated | 318.1 ms | 125.0 | 37.3 | 333.5 ms | 0 / 0 |
| Stock Octane · FrankenPHP split 3+1 | 5.2 ms | 125.0 | 9.5 | 1,262.7 ms | 0 / 0 |
| Propane · FrankenPHP split 3+1 | 4.6 ms | 125.0 | 9.7 | 1,248.4 ms | 0 / 0 |
| Propane · FrankenPHP split 2+2 | 5.0 ms | 125.0 | 19.0 | 632.3 ms | 0 / 0 |
| Stock Octane · Swoole 6.2.6 debug | 314.4 ms | 124.8 | 38.0 | 323.6 ms | 0 / 0 |
| Stock Octane · OpenSwoole | 313.8 ms | 125.0 | 38.3 | 321.9 ms | 0 / 0 |
| Stock Octane · RoadRunner | 341.8 ms | 125.0 | 34.7 | 389.1 ms | 0 / 0 |
| Propane · RoadRunner generated | 332.8 ms | 125.0 | 36.0 | 358.8 ms | 0 / 0 |
| Workerman · Event | 416.5 ms | 124.2 | 37.8 | 629.7 ms | 167 / 0 |
| Workerman · Select | 792.9 ms | 123.0 | 38.0 | 420.2 ms | 139 / 0 |
| Workerman · Ev | 310.6 ms | 124.5 | 37.8 | 528.3 ms | 7 / 0 |
| Workerman · Fiber/libuv | 3,141.5 ms | 104.0 | 38.2 | 421.3 ms | 397 / 0 |

The fast stream targeted 125 requests/s on the same JSON route. Twelve concurrent clients continuously hit `/reports/slow`, which made a blocking HTTP call to the local service with a 100 ms delay. Each trial warmed for two seconds and sampled six seconds. The fast stream scores requests issued during the window, including the response latency after the window closes. The reports stream counts completions during the window. Both streams validate the response body and status. [Contention CSV](contention.csv) · [FrankenPHP route pools](https://frankenphp.dev/docs/performance/#splitting-the-frankenphp-thread-pool-for-slow-endpoints)

A supplemental rerun classified errors in two additional trials each for Workerman Event, Workerman Fiber/libuv, and the Propane FrankenPHP 3+1 control. All 277 errors were client timeouts on the fast route in the Workerman runs. These reruns have their own raw data. [Error classification trials](diagnostic-trials.jsonl)

## Environment and interpretation

- Apple M3 Pro with OrbStack Linux arm64. PHP 8.4.28 ZTS, Laravel 13.44.1, Octane 2.26.0, RoadRunner 3.2.0, FrankenPHP 1.14.0, Workerman 5.2.4, Swow 1.6.2, OpenSwoole 26.11.1, Swoole 6.2.6 (debug) and 6.2.7, Revolt 1.0.7 with libuv 1.50 where selected.
- The runners shared the same Laravel fixture and used `php artisan octane:start`. The benchmark confirmed which Artisan command was resolved before serving requests. CLI OPcache was enabled, JIT was disabled, and worker recycling was set above the trial's request count.
- Each workload suite rotated runtimes on fixed virtual CPUs. The throughput suite used CPUs 2–3 for the server, 4 for the client, and 5 for the downstream service. The mixed workload used 6–7, 8, and 9 respectively. Workloads overlapped on separate CPU sets in the same VM. Raw throughput and memory capacity on production hardware require separate measurements.
- All requests used loopback HTTP/1.1 and dynamic Laravel routes. These brief trials report observed medians and ranges for this setup.

## Load generators

From this benchmark directory, build the two load generators with Go 1.25 or newer. The downstream service should return `ok` after 10 ms for the I/O route and after 100 ms for the reports route. Each Laravel route should then return the same JSON body with `ok` set to `true` and `data` set to a string of 512 `x` characters.

```sh
go build -o /tmp/propane-http-load ./load/http
go build -o /tmp/propane-mixed-load ./load/mixed
/tmp/propane-http-load -url http://127.0.0.1:8080/bench -concurrency 32 -duration 3s
/tmp/propane-mixed-load -seconds 6 -fast-rps 125 -slow-clients 12
```

The mixed program uses `/bench` and `/reports/slow`. It starts its own two-second warm-up. For the single-route program, run a separate one-second warm-up before each scored trial. Both programs share response validation and percentile calculations. [HTTP load source](load/http/main.go) · [Mixed load source](load/mixed/main.go)

The load generators and CSVs report successful responses as `successful`. Compute total scored attempts as `successful + errors`. The archived trial files record their successful-response count in `requests`.

[Scored individual trials and configuration digests](trials.jsonl)
