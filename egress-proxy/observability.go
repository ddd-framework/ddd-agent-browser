package main

import (
	"encoding/json"
	"fmt"
	"io"
	"sort"
	"strings"
	"sync"
	"time"
)

// jsonLogger writes one JSON object per line. Callers pass host and port, never paths, queries or credentials.
type jsonLogger struct {
	mu     sync.Mutex
	output io.Writer
}

func (logger *jsonLogger) log(level, message string, fields map[string]any) {
	if logger == nil || logger.output == nil {
		return
	}
	line := map[string]any{"time": time.Now().UTC().Format(time.RFC3339Nano), "level": level, "message": message}
	for key, value := range fields {
		line[key] = value
	}
	encoded, err := json.Marshal(line)
	if err != nil {
		return
	}
	logger.mu.Lock()
	defer logger.mu.Unlock()
	_, _ = logger.output.Write(append(encoded, '\n'))
}

type requestMetricKey struct {
	tenant  string
	kind    string
	outcome string
}

// proxyMetrics counts requests by outcome and bytes per tenant.
type proxyMetrics struct {
	mu                sync.Mutex
	requestCounts     map[requestMetricKey]int64
	byteCountByTenant map[string]int64
}

func newProxyMetrics() *proxyMetrics {
	return &proxyMetrics{requestCounts: map[requestMetricKey]int64{}, byteCountByTenant: map[string]int64{}}
}

func (metrics *proxyMetrics) countRequest(tenant, kind, outcome string) {
	metrics.mu.Lock()
	defer metrics.mu.Unlock()
	metrics.requestCounts[requestMetricKey{tenant: tenant, kind: kind, outcome: outcome}]++
}

func (metrics *proxyMetrics) countBytes(tenant string, byteCount int64) {
	metrics.mu.Lock()
	defer metrics.mu.Unlock()
	metrics.byteCountByTenant[tenant] += byteCount
}

func escapeLabelValue(value string) string {
	return strings.NewReplacer(`\`, `\\`, `"`, `\"`, "\n", `\n`).Replace(value)
}

// renderMetricsPage returns the Prometheus text exposition.
func (metrics *proxyMetrics) renderMetricsPage(openConnectionsByTenant map[string]int, revocationCount int) string {
	metrics.mu.Lock()
	requestLines := make([]string, 0, len(metrics.requestCounts))
	for key, count := range metrics.requestCounts {
		requestLines = append(requestLines, fmt.Sprintf("egress_proxy_requests_total{tenant=\"%s\",kind=\"%s\",outcome=\"%s\"} %d",
			escapeLabelValue(key.tenant), escapeLabelValue(key.kind), escapeLabelValue(key.outcome), count))
	}
	byteLines := make([]string, 0, len(metrics.byteCountByTenant))
	for tenant, count := range metrics.byteCountByTenant {
		byteLines = append(byteLines, fmt.Sprintf("egress_proxy_bytes_total{tenant=\"%s\"} %d", escapeLabelValue(tenant), count))
	}
	metrics.mu.Unlock()
	openLines := make([]string, 0, len(openConnectionsByTenant))
	for tenant, open := range openConnectionsByTenant {
		openLines = append(openLines, fmt.Sprintf("egress_proxy_open_connections{tenant=\"%s\"} %d", escapeLabelValue(tenant), open))
	}
	sort.Strings(requestLines)
	sort.Strings(byteLines)
	sort.Strings(openLines)
	var page strings.Builder
	page.WriteString("# TYPE egress_proxy_requests_total counter\n")
	for _, line := range requestLines {
		page.WriteString(line + "\n")
	}
	page.WriteString("# TYPE egress_proxy_bytes_total counter\n")
	for _, line := range byteLines {
		page.WriteString(line + "\n")
	}
	page.WriteString("# TYPE egress_proxy_open_connections gauge\n")
	for _, line := range openLines {
		page.WriteString(line + "\n")
	}
	page.WriteString("# TYPE egress_proxy_revocations gauge\n")
	page.WriteString(fmt.Sprintf("egress_proxy_revocations %d\n", revocationCount))
	return page.String()
}
