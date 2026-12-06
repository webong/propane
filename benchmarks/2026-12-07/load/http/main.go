package main

import (
	"encoding/json"
	"flag"
	"net"
	"net/http"
	"os"
	"sync"
	"time"

	"propane.local/benchmark/load/internal/measurement"
)

func main() {
	url := flag.String("url", "http://127.0.0.1:8080/bench", "benchmark route")
	duration := flag.Duration("duration", 6*time.Second, "measurement duration")
	concurrency := flag.Int("concurrency", 32, "number of concurrent clients")
	flag.Parse()
	transport := &http.Transport{
		DialContext:  (&net.Dialer{Timeout: time.Second}).DialContext,
		MaxIdleConns: *concurrency, MaxIdleConnsPerHost: *concurrency,
		DisableCompression: true,
	}
	client := &http.Client{Transport: transport, Timeout: time.Second}
	start := make(chan struct{})
	results := make(chan measurement.Results, *concurrency)
	var workers sync.WaitGroup
	var deadline time.Time
	for i := 0; i < *concurrency; i++ {
		workers.Add(1)
		go func() {
			defer workers.Done()
			var result measurement.Results
			req, err := http.NewRequest(http.MethodGet, *url, nil)
			if err != nil {
				panic(err)
			}
			<-start
			for time.Now().Before(deadline) {
				result.Add(measurement.Request(client, req, time.Now()))
			}
			results <- result
		}()
	}
	started := time.Now()
	deadline = started.Add(*duration)
	close(start)
	workers.Wait()
	seconds := time.Since(started).Seconds()
	close(results)
	var total measurement.Results
	for result := range results {
		total.Merge(result)
	}
	json.NewEncoder(os.Stdout).Encode(total.Summarize(seconds))
}
