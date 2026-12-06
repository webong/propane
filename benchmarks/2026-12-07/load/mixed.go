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

type sample struct {
	ms float64
	ok bool
}

type stats struct {
	Requests int     `json:"requests"`
	Errors   int     `json:"errors"`
	Seconds  float64 `json:"seconds"`
	RPS      float64 `json:"rps"`
	P50      float64 `json:"p50_ms"`
	P95      float64 `json:"p95_ms"`
	P99      float64 `json:"p99_ms"`
}

var want = []byte("{\"ok\":true,\"data\":\"" + strings.Repeat("x", 512) + "\"}")

func newClient() *http.Client {
	return &http.Client{
		Timeout: 4 * time.Second,
		Transport: &http.Transport{
			DialContext:         (&net.Dialer{Timeout: time.Second}).DialContext,
			MaxIdleConns:        64,
			MaxIdleConnsPerHost: 64,
			DisableCompression:  true,
		},
	}
}

func call(client *http.Client, url string, start time.Time) sample {
	resp, err := client.Get(url)
	if err != nil {
		return sample{}
	}
	body, err := io.ReadAll(resp.Body)
	resp.Body.Close()
	return sample{float64(time.Since(start)) / float64(time.Millisecond),
		err == nil && resp.StatusCode == http.StatusOK && bytes.Equal(body, want)}
}

func summarize(results []sample, seconds float64) stats {
	latencies := make([]float64, 0, len(results))
	for _, result := range results {
		if result.ok {
			latencies = append(latencies, result.ms)
		}
	}
	sort.Float64s(latencies)
	percentile := func(p float64) float64 {
		if len(latencies) == 0 {
			return 0
		}
		return latencies[int(p*float64(len(latencies)-1))]
	}
	count := len(latencies)
	return stats{count, len(results) - count, seconds, float64(count) / seconds,
		percentile(.50), percentile(.95), percentile(.99)}
}

func main() {
	seconds := flag.Int("seconds", 6, "scored wall-clock seconds")
	fastRPS := flag.Int("fast-rps", 125, "offered fast requests per second")
	slowClients := flag.Int("slow-clients", 12, "concurrent clients for the reports route")
	flag.Parse()
	fastClient, slowClient := newClient(), newClient()
	const root = "http://127.0.0.1:8080"
	start := time.Now()
	scored := start.Add(2 * time.Second)
	duration := time.Duration(*seconds) * time.Second
	end := scored.Add(duration)
	var slowWait, fastWait sync.WaitGroup
	var slowMutex, fastMutex sync.Mutex
	var fast, slow []sample

	for i := 0; i < *slowClients; i++ {
		slowWait.Go(func() {
			for time.Now().Before(end) {
				result := call(slowClient, root+"/reports/slow", time.Now())
				finished := time.Now()
				if !finished.Before(scored) && finished.Before(end) {
					slowMutex.Lock()
					slow = append(slow, result)
					slowMutex.Unlock()
				}
			}
		})
	}

	ticker := time.NewTicker(time.Second / time.Duration(*fastRPS))
	for tick := range ticker.C {
		if !tick.Before(end) {
			ticker.Stop()
			break
		}
		fastWait.Go(func() {
			result := call(fastClient, root+"/bench", tick)
			if !tick.Before(scored) {
				fastMutex.Lock()
				fast = append(fast, result)
				fastMutex.Unlock()
			}
		})
	}
	fastWait.Wait()
	slowWait.Wait()
	json.NewEncoder(os.Stdout).Encode(map[string]stats{
		"fast":    summarize(fast, duration.Seconds()),
		"reports": summarize(slow, duration.Seconds()),
	})
}
