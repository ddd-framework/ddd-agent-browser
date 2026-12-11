// browser-egress-proxy: the only way out of the browser renderer's session pods. Every browser context authenticates
// with its own short-lived credential, every destination is resolved once and checked, the connection goes to the
// checked address, and refusals do not tell a blocked address from a name that does not exist.
package main

import (
	"context"
	"errors"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"
)

func main() {
	logger := &jsonLogger{output: os.Stdout}
	config, listen, err := loadConfigFromEnvironment(os.Getenv, os.ReadFile)
	if err != nil {
		logger.log("error", "startup failed", map[string]any{"error": err.Error()})
		os.Exit(1)
	}
	config.OwnAddresses = findOwnAddresses()
	config.LogOutput = os.Stdout
	proxy := NewProxy(config)
	// the pod and Service networks must be blocked ranges: the proxy's own address stands for the pod network,
	// KUBERNETES_SERVICE_HOST for the Service network
	if unblocked := proxy.addresses.findUnblockedClusterAddresses(config.OwnAddresses, os.Getenv("KUBERNETES_SERVICE_HOST")); len(unblocked) > 0 {
		logger.log("error", "startup failed", map[string]any{"error": "cluster addresses outside every blocked range: name the pod and Service networks in EGRESS_PROXY_BLOCKED_CIDRS", "unblocked": unblocked})
		os.Exit(1)
	}
	proxyServer := proxy.NewProxyServer(listen.proxyListenAddress)
	controlServer := proxy.NewControlServer(listen.controlListenAddress)

	serverErrors := make(chan error, 2)
	go func() { serverErrors <- proxyServer.ListenAndServe() }()
	go func() { serverErrors <- controlServer.ListenAndServe() }()
	sweepTicker := time.NewTicker(30 * time.Second)
	defer sweepTicker.Stop()
	go func() {
		for range sweepTicker.C {
			proxy.sweep()
		}
	}()
	logger.log("info", "listening", map[string]any{
		"proxy": listen.proxyListenAddress, "control": listen.controlListenAddress,
		"extraBlockedPrefixes": len(config.ExtraBlockedPrefixes), "ownAddresses": len(config.OwnAddresses),
		"tenantBudgets": len(config.BudgetLimitsByTenant),
	})

	signals := make(chan os.Signal, 1)
	signal.Notify(signals, syscall.SIGTERM, syscall.SIGINT)
	select {
	case err := <-serverErrors:
		if err != nil && !errors.Is(err, http.ErrServerClosed) {
			logger.log("error", "server failed", map[string]any{"error": err.Error()})
			os.Exit(1)
		}
	case received := <-signals:
		logger.log("info", "shutting down", map[string]any{"signal": received.String()})
		shutdownContext, cancel := context.WithTimeout(context.Background(), 20*time.Second)
		defer cancel()
		_ = controlServer.Shutdown(shutdownContext)
		_ = proxyServer.Shutdown(shutdownContext)
	}
}
