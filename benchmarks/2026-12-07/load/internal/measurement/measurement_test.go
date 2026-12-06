package measurement

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func TestRequestRequiresSuccessfulStatusAndExactBody(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/bad-status":
			w.WriteHeader(http.StatusServiceUnavailable)
		case "/bad-body":
			w.Write([]byte("ok"))
			return
		}
		w.Write([]byte(`{"ok":true,"data":"` + strings.Repeat("x", 512) + `"}`))
	}))
	defer server.Close()

	var results Results
	for _, path := range []string{"/success", "/bad-status", "/bad-body"} {
		request, err := http.NewRequest(http.MethodGet, server.URL+path, nil)
		if err != nil {
			t.Fatal(err)
		}
		results.Add(Request(server.Client(), request, time.Now()))
	}

	got := results.Summarize(2)
	if got.Successful != 1 || got.Errors != 2 || got.RPS != .5 {
		t.Fatalf("unexpected counts: %+v", got)
	}
}

func TestSummaryPreservesBenchmarkPercentiles(t *testing.T) {
	var first, second Results
	first.Add(Sample{milliseconds: 40, successful: true})
	first.Add(Sample{milliseconds: 10, successful: true})
	first.Add(Sample{})
	second.Add(Sample{milliseconds: 30, successful: true})
	second.Add(Sample{milliseconds: 20, successful: true})
	first.Merge(second)

	want := Summary{Successful: 4, Errors: 1, Seconds: 2, RPS: 2, P50: 20, P95: 30, P99: 30}
	if got := first.Summarize(2); got != want {
		t.Fatalf("got %+v, want %+v", got, want)
	}
}
