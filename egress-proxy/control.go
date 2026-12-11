package main

import (
	"crypto/sha256"
	"crypto/subtle"
	"encoding/json"
	"io"
	"log"
	"net/http"
	"strings"
	"time"
)

// The control port: GET /healthz (no auth), POST /revocations and GET /metrics (Bearer control token).

type revocationRequest struct {
	ContextID string `json:"contextId"`
	ExpiresAt int64  `json:"expiresAt"`
}

// isControlTokenPresented compares the presented Bearer token in constant time (digests of equal length).
func (proxy *Proxy) isControlTokenPresented(request *http.Request) bool {
	header := request.Header.Get("Authorization")
	if !strings.HasPrefix(header, "Bearer ") || len(proxy.config.ControlToken) == 0 {
		return false
	}
	presentedDigest := sha256.Sum256([]byte(strings.TrimPrefix(header, "Bearer ")))
	expectedDigest := sha256.Sum256(proxy.config.ControlToken)
	return subtle.ConstantTimeCompare(presentedDigest[:], expectedDigest[:]) == 1
}

// ControlHandler returns the handler of the control port.
func (proxy *Proxy) ControlHandler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /healthz", func(writer http.ResponseWriter, request *http.Request) {
		writer.Header().Set("Content-Type", "application/json")
		_, _ = io.WriteString(writer, `{"status":"ok"}`)
	})
	mux.HandleFunc("GET /metrics", func(writer http.ResponseWriter, request *http.Request) {
		if !proxy.isControlTokenPresented(request) {
			http.Error(writer, "control token required", http.StatusUnauthorized)
			return
		}
		writer.Header().Set("Content-Type", "text/plain; version=0.0.4")
		_, _ = io.WriteString(writer, proxy.metrics.renderMetricsPage(proxy.budgets.openConnectionsByTenant(), proxy.revocations.countRevocations()))
	})
	mux.HandleFunc("POST /revocations", func(writer http.ResponseWriter, request *http.Request) {
		if !proxy.isControlTokenPresented(request) {
			http.Error(writer, "control token required", http.StatusUnauthorized)
			return
		}
		var revocation revocationRequest
		decoder := json.NewDecoder(io.LimitReader(request.Body, 4096))
		decoder.DisallowUnknownFields()
		if err := decoder.Decode(&revocation); err != nil || !contextIDPattern.MatchString(revocation.ContextID) || revocation.ExpiresAt <= 0 {
			http.Error(writer, "body must be {\"contextId\": 32 hex, \"expiresAt\": unix seconds}", http.StatusBadRequest)
			return
		}
		proxy.revokeContext(revocation.ContextID, revocation.ExpiresAt)
		writer.WriteHeader(http.StatusNoContent)
	})
	mux.HandleFunc("/", func(writer http.ResponseWriter, request *http.Request) {
		http.NotFound(writer, request)
	})
	return mux
}

// NewControlServer returns the HTTP server of the control port.
func (proxy *Proxy) NewControlServer(listenAddress string) *http.Server {
	return &http.Server{
		Addr:              listenAddress,
		Handler:           proxy.ControlHandler(),
		ReadHeaderTimeout: 10 * time.Second,
		ReadTimeout:       30 * time.Second,
		WriteTimeout:      30 * time.Second,
		ErrorLog:          newDiscardingErrorLog(),
	}
}

func newDiscardingErrorLog() *log.Logger {
	return log.New(io.Discard, "", 0)
}
