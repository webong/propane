package main

import (
	"bytes"
	"encoding/json"
	"flag"
	"io"
	"net"
	"net/http"
	"os"
	"sort"
	"strings"
	"sync"
	"time"
)

type workerResult struct {
	latencies []float64
	errors    int
}

func main() {
	url := flag.String("url", "http://127.0.0.1:8080/bench", "benchmark route")
	duration := flag.Duration("duration", 6*time.Second, "measurement duration")
	concurrency := flag.Int("concurrency", 32, "number of concurrent clients")
	flag.Parse()
	want := []byte(`{"ok":true,"data":"` + strings.Repeat("x", 512) + `"}`)
	transport := &http.Transport{
		DialContext:  (&net.Dialer{Timeout: time.Second}).DialContext,
		MaxIdleConns: *concurrency, MaxIdleConnsPerHost: *concurrency,
		DisableCompression: true,
	}
	client := &http.Client{Transport: transport, Timeout: time.Second}
	start := make(chan struct{})
	results := make(chan workerResult, *concurrency)
	var workers sync.WaitGroup
	var deadline time.Time
	for i := 0; i < *concurrency; i++ {
		workers.Add(1)
		go func() {
			defer workers.Done()
			result := workerResult{}
			req, err := http.NewRequest(http.MethodGet, *url, nil)
			if err != nil {
				panic(err)
			}
			<-start
			for time.Now().Before(deadline) {
				started := time.Now()
				resp, err := client.Do(req)
				if err != nil {
					result.errors++
					continue
				}
				body, err := io.ReadAll(resp.Body)
				resp.Body.Close()
				if err != nil || resp.StatusCode != http.StatusOK || !bytes.Equal(body, want) {
					result.errors++
				} else {
					result.latencies = append(result.latencies, float64(time.Since(started).Nanoseconds())/1e6)
				}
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
	var latencies []float64
	var failures int
	for result := range results {
		latencies = append(latencies, result.latencies...)
		failures += result.errors
	}
	sort.Float64s(latencies)
	percentile := func(pct float64) float64 {
		if len(latencies) == 0 {
			return 0
		}
		return latencies[int(float64(len(latencies)-1)*pct)]
	}
	json.NewEncoder(os.Stdout).Encode(map[string]any{
		"requests": len(latencies), "errors": failures, "seconds": seconds,
		"rps":    float64(len(latencies)) / seconds,
		"p50_ms": percentile(.5), "p95_ms": percentile(.95), "p99_ms": percentile(.99),
	})
}
