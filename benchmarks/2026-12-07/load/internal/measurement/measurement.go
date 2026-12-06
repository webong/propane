package measurement

import (
	"bytes"
	"io"
	"net/http"
	"slices"
	"strings"
	"time"
)

var expectedBody = []byte("{\"ok\":true,\"data\":\"" + strings.Repeat("x", 512) + "\"}")

type Sample struct {
	milliseconds float64
	successful   bool
}

// Request records latency only for responses that satisfy the benchmark's response contract.
func Request(client *http.Client, request *http.Request, started time.Time) Sample {
	response, err := client.Do(request)
	if err != nil {
		return Sample{}
	}
	body, err := io.ReadAll(response.Body)
	response.Body.Close()

	return Sample{
		milliseconds: float64(time.Since(started)) / float64(time.Millisecond),
		successful:   err == nil && response.StatusCode == http.StatusOK && bytes.Equal(body, expectedBody),
	}
}

type Results struct {
	latencies []float64
	failures  int
}

func (results *Results) Add(sample Sample) {
	if sample.successful {
		results.latencies = append(results.latencies, sample.milliseconds)
	} else {
		results.failures++
	}
}

func (results *Results) Merge(worker Results) {
	results.latencies = append(results.latencies, worker.latencies...)
	results.failures += worker.failures
}

type Summary struct {
	Successful int     `json:"successful"`
	Errors     int     `json:"errors"`
	Seconds    float64 `json:"seconds"`
	RPS        float64 `json:"rps"`
	P50        float64 `json:"p50_ms"`
	P95        float64 `json:"p95_ms"`
	P99        float64 `json:"p99_ms"`
}

func (results Results) Summarize(seconds float64) Summary {
	slices.Sort(results.latencies)
	percentile := func(p float64) float64 {
		if len(results.latencies) == 0 {
			return 0
		}
		return results.latencies[int(p*float64(len(results.latencies)-1))]
	}

	return Summary{
		Successful: len(results.latencies),
		Errors:     results.failures,
		Seconds:    seconds,
		RPS:        float64(len(results.latencies)) / seconds,
		P50:        percentile(.50),
		P95:        percentile(.95),
		P99:        percentile(.99),
	}
}
