# Workerman and RoadRunner benchmarks

December 5, 2026. Workerman with Fiber/libuv led the short HTTP route at **6,630 requests/s**, about **1.9×** Propane RoadRunner. Most HTTP setups were within **147–159 requests/s** when the route waited on a blocking downstream call. For queues, RoadRunner led on the shared SQS emulator and Workerman led on the shared Beanstalkd server. Increasing Redis workers from two to eight slots improved I/O throughput about **3.7×** with either Workerman processes or Swoole threads.

The suite recorded 108 HTTP and gRPC measurements, 28 keep-alive probes, and 288 queue measurements. The tested runtime code is recorded in commit `f4dcf9730eb161c156706438712578eddb0d45be`. The host was an Apple M3 Pro running OrbStack Linux arm64.

| Component | Version |
| --- | --- |
| PHP, Laravel, Octane | PHP 8.4.28 ZTS, Laravel 13.44.1, Octane 2.26.0 |
| Workerman, Revolt | Workerman 5.2.4, Revolt 1.0.7 |
| RoadRunner, Laravel Bridge | RoadRunner 3.2.0, Laravel Bridge 6.8.0 |
| Swoole, Swow, FrankenPHP | Swoole 6.2.6 with debug instrumentation, Swow 1.6.2, FrankenPHP 1.14.0 |
| Fiber/libuv | PHP uv 0.3.1 with libuv 1.50 |

## HTTP and gRPC

Rates are medians of successful responses per second. The failed I/O column counts failed responses across all scored trials for each case. The JSON route had two failed responses with Fiber/Event. Every other JSON case had zero.

| HTTP setup | JSON req/s | 10 ms downstream req/s | Failed I/O requests | Keep-alive sockets |
| --- | ---: | ---: | ---: | ---: |
| Workerman Fiber/libuv | 6,630 | 150 | 10 | 1,200 |
| Workerman Auto (Event) | 6,448 | 158 | 17 | 1,200 |
| Workerman Ev | 6,326 | 159 | 6 | 1,200 |
| Workerman Event | 6,193 | 148 | 10 | 1,200 |
| Workerman Fiber/PHP Streams | 6,035 | 147 | 8 | 1,010 |
| Workerman Fiber/Ev | 5,714 | 133 | 59 | 1,200 |
| Workerman Select | 5,586 | 156 | 29 | 1,023 |
| Workerman Fiber/Event | 5,405 | 149 | 112 | 1,200 |
| Workerman Swoole | 5,403 | 149 | 0 | 1,200 |
| Workerman Swow | 5,035 | 156 | 0 | 1,200 |
| Stock Octane Swoole | 4,375 | 153 | 0 | 1,200 |
| Stock Octane FrankenPHP | 4,147 | 147 | 0 | 1,200 |
| Propane RoadRunner | 3,463 | 149 | 0 | 1,200 |
| Stock Octane RoadRunner | 3,016 | 146 | 0 | 1,200 |

HTTP used two PHP workers and 32 clients over HTTP/1.1 keep-alive. Each trial warmed for one second and measured for four seconds plus the time to collect in-flight requests. Both routes returned a JSON payload containing a 512-byte string, and the client checked HTTP 200 and the response body. The I/O route first made a blocking HTTP call to a local downstream service that waited 10 ms. Direct Event and Fiber with Event or Ev had six trials after wide early swings. Other cases had three. The CSV retains medians, ranges, p95 latency, and failure counts. [Network summary](http-summary.csv) · [Individual network trials](network-trials.jsonl)

The connection probe used one PHP worker. It opened and verified sockets one at a time while keeping previous sockets open, up to 1,200. Select and Fiber/PHP Streams reset connections in both trials. Each other setup served another request on the first socket after reaching 1,200 in both trials. [Connection probes](connections-summary.csv)

The RoadRunner Laravel Bridge served **9,454 unary gRPC echo responses/s** and **153 responses/s** for the 10 ms I/O method, with zero scored failures. The gRPC reference used two workers and 32 clients with the same response data size and downstream service. It used a separate protocol and dispatch path. Propane's Workerman integration serves Octane HTTP. TLS, reverse proxies, WebSockets, and simultaneous HTTP and queue load were outside the fixture. [Laravel Bridge gRPC support](https://github.com/roadrunner-php/laravel-bridge#grpc-plugin)

## Queue backends

Each main case used two PHP execution slots pinned to two vCPUs. Native Laravel used `queue:work`. The Workerman and RoadRunner trials called the same worker-pool entry points as Horizon with dashboard history writes disabled. Workerman ran either two processes or two Swoole threads in one process. The event loop controls scheduling within a standard Workerman worker. Increasing `concurrency` adds Swoole threads that can process multiple jobs in the same process.

| Backends | Setups measured |
| --- | --- |
| Redis, PostgreSQL | Native Laravel, all six explicit Workerman event loops, all four Revolt backends for Fiber, and Workerman Swoole threads |
| SQS, Beanstalkd | The same Laravel and Workerman setups plus both RoadRunner lifecycles |
| Memory, BoltDB, NSQ, NATS JetStream, RabbitMQ, Kafka, Google Pub/Sub | Both RoadRunner lifecycles |

Workerman `auto` resolved to Event. Queue trials used explicit Event for that scheduling path. RabbitMQ and AMQP select the same RoadRunner driver. RoadRunner's Redis plugin serves key-value storage. SQS and Pub/Sub used local emulators. Redis persistence was disabled, and PostgreSQL used disposable tables. [Propane queue configuration](../../README.md#run-laravel-queues-with-workerman) · [Revolt backends](https://revolt.run/extensions)

### Short-job drain rates

Each entry is a median in jobs/s. The Workerman column gives the highest observed median for that broker and its event loop. Dashes indicate unavailable comparisons in this suite.

| Backend | Native Laravel | Workerman | RoadRunner Queue | RoadRunner Octane |
| --- | ---: | ---: | ---: | ---: |
| Redis | 3,925 | 5,544 Fiber/libuv | — | — |
| PostgreSQL | 515 | 646 Fiber/libuv | — | — |
| SQS emulator | 1,100 | 1,790 Fiber/Event | 3,773 | 3,134 |
| Beanstalkd | 2,047 | 5,922 Fiber/libuv | 3.85 | 3.85 |
| Memory | — | — | 8,470 | 3,904 |
| BoltDB | — | — | 2.00 | 2.00 |
| NSQ | — | — | 11,155 | 6,683 |
| NATS JetStream | — | — | 9,583 | 5,983 |
| RabbitMQ | — | — | 9,382 | 5,587 |
| Kafka | — | — | 12,030 | 8,482 |
| Pub/Sub emulator | — | — | 9,974 | 9,215 |

RoadRunner's Queue lifecycle led Octane on seven backends. Beanstalkd and BoltDB had similar rates across both lifecycles and both workloads. On SQS, the I/O job reached 161 jobs/s on RoadRunner Queue and 140 jobs/s on the fastest Workerman configuration. The slow Beanstalkd RoadRunner result also held for the I/O job. Beanstalkd used short 55-job batches and some native and Workerman short-job trials varied widely. RoadRunner Memory ranged from 1,753 to 15,187 short jobs/s under its Queue lifecycle. Its in-memory queue loses pending jobs when RoadRunner stops. [RoadRunner memory driver](https://docs.roadrunner.dev/docs/queues-and-jobs/memory)

The short job hashed a 256-byte payload. The I/O job also made one call to a local HTTP service with a 10 ms delay. The harness warmed the pool, occupied every slot with a gate job, published a batch using one Laravel producer, and opened the gate. It counted unique `JobProcessed` events and checked for job exceptions. The steady drain rate spans the first and last measured completions. This measurement ends at the PHP job event, before RoadRunner completes its broker acknowledgment. The reported p95 measures from batch release to completion of the 95th percentile job and includes backlog time.

Main trials used 800 short jobs and 120 I/O jobs, except for Beanstalkd with 55 of each and BoltDB with 30 of each. Queue medians use two trials. Publishing was measured separately. For example, RoadRunner Queue with local Kafka drained 12,030 short jobs/s from a prefilled batch while the single producer published 1,079 jobs/s. [Queue summary](queue-summary.csv) · [Individual queue trials](queue-trials.jsonl)

## Worker scaling

I/O jobs per second with a 10 ms downstream call and two fixed worker vCPUs. The two-slot trials used 120 I/O jobs. The four- and eight-slot trials used 240.

| Backend and setup | 2 slots | 4 slots | 8 slots |
| --- | ---: | ---: | ---: |
| Redis · native Laravel | 155 | 277 | 503 |
| Redis · Workerman Select processes | 155 | 311 | 581 |
| Redis · Workerman Swoole threads | 159 | 310 | 586 |
| Memory · RoadRunner Queue | 143 | 274 | 592 |
| Memory · RoadRunner Octane | 126 | 296 | 587 |

Workerman threads and processes delivered similar Redis I/O throughput at equal slot counts. One threaded Beanstalkd worker logged `zend_mm_heap corrupted` and exited with status 6 during shutdown after its two timed batches completed. Six focused reruns shut down cleanly, split evenly between the default and disabled OPcache settings. [Scaling summary with both workloads](scaling-summary.csv)

## Reading the results

All measurements used loopback traffic and disposable brokers. The main PHP CLI matrix used OPcache with JIT disabled. The data describes short, fixed workloads and two samples per queue case. Sustained memory consumption, durability under failure, and live cloud performance need separate measurements.

The CSV files contain the reported aggregates and the JSONL files contain the scored individual trials. The connection CSV contains the individual socket probes. HTTP and gRPC `requests` count successful requests, with failures recorded separately in `errors`. Queue `slots` count active execution slots and `jobs` gives the batch size for the trial. The queue case IDs `wm-fiber` and `wm-threads` refer to Fiber with PHP Streams and the Swoole thread pool, respectively.
