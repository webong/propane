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

func get(url string) *http.Request {
	request, err := http.NewRequest(http.MethodGet, url, nil)
	if err != nil {
		panic(err)
	}
	return request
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
	var fast, slow measurement.Results

	for i := 0; i < *slowClients; i++ {
		slowWait.Go(func() {
			for time.Now().Before(end) {
				started := time.Now()
				result := measurement.Request(slowClient, get(root+"/reports/slow"), started)
				finished := time.Now()
				if !finished.Before(scored) && finished.Before(end) {
					slowMutex.Lock()
					slow.Add(result)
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
			result := measurement.Request(fastClient, get(root+"/bench"), tick)
			if !tick.Before(scored) {
				fastMutex.Lock()
				fast.Add(result)
				fastMutex.Unlock()
			}
		})
	}
	fastWait.Wait()
	slowWait.Wait()
	json.NewEncoder(os.Stdout).Encode(map[string]measurement.Summary{
		"fast":    fast.Summarize(duration.Seconds()),
		"reports": slow.Summarize(duration.Seconds()),
	})
}
