package main

import (
	"context"
	"errors"
	"io"
	"net"
	"net/http"
	"net/netip"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

// The proxy port: authenticated CONNECT to port 443 and absolute-form plain http to port 80, every destination
// resolved once per request through the tenant's DNS cache, every resolved address checked, the connection made only to
// a checked address. Refusals of a destination all look and time alike.

const (
	selfTestHost          = "selftest.egress-proxy.invalid"
	uniformRefusalBody    = "egress refused\n"
	budgetExceededBody    = "egress budget exceeded\n"
	authenticationBody    = "proxy authentication required\n"
	maxConnectAttempts    = 3
	copyBufferBytes       = 32 * 1024
	contextLogPrefixChars = 8
)

var selfTestNoncePattern = regexp.MustCompile(`^[A-Za-z0-9]{8,64}$`)

// hopByHopHeaderNames are never forwarded in either direction.
var hopByHopHeaderNames = []string{
	"Connection", "Keep-Alive", "Proxy-Authenticate", "Proxy-Authorization", "Proxy-Connection", "Te", "Trailer",
	"Transfer-Encoding", "Upgrade",
}

type dialFunc func(ctx context.Context, network, address string) (net.Conn, error)

// Config is everything a Proxy needs; loadConfigFromEnvironment builds it for production.
type Config struct {
	SigningKey            []byte
	ControlToken          []byte
	ExtraBlockedPrefixes  []netip.Prefix
	OwnAddresses          []netip.Addr
	DefaultBudgetLimits   tenantBudgetLimits
	BudgetLimitsByTenant  map[string]tenantBudgetLimits
	DNSCacheTTL           time.Duration
	RefusalQuantum        time.Duration
	MaxCredentialLifetime time.Duration
	ConnectTimeout        time.Duration
	TunnelIdleTimeout     time.Duration
	TransportIdleTimeout  time.Duration
	Resolve               resolveFunc
	Dial                  dialFunc
	Now                   func() time.Time
	LogOutput             io.Writer
	// AllowAddressForTest lets tests reach their own servers on loopback; never set in production.
	AllowAddressForTest func(netip.Addr) bool
}

// Proxy serves the proxy port (ServeHTTP) and the control port (ControlHandler).
type Proxy struct {
	config      Config
	verifier    *credentialVerifier
	addresses   *addressPolicy
	resolver    *tenantResolver
	budgets     *tenantBudgets
	revocations *revocationList
	connections *connectionRegistry
	transports  *upstreamTransportPool
	metrics     *proxyMetrics
	logger      *jsonLogger
}

// NewProxy builds a proxy from a config, filling the defaults the config leaves at zero.
func NewProxy(config Config) *Proxy {
	if config.Now == nil {
		config.Now = time.Now
	}
	if config.Resolve == nil {
		config.Resolve = func(ctx context.Context, host string) ([]netip.Addr, error) {
			return net.DefaultResolver.LookupNetIP(ctx, "ip", absoluteHostName(host))
		}
	}
	if config.Dial == nil {
		dialer := &net.Dialer{}
		config.Dial = dialer.DialContext
	}
	if config.DNSCacheTTL <= 0 {
		config.DNSCacheTTL = 30 * time.Second
	}
	if config.RefusalQuantum <= 0 {
		config.RefusalQuantum = 250 * time.Millisecond
	}
	if config.MaxCredentialLifetime <= 0 {
		config.MaxCredentialLifetime = 24 * time.Hour
	}
	if config.ConnectTimeout <= 0 {
		config.ConnectTimeout = 10 * time.Second
	}
	if config.TunnelIdleTimeout <= 0 {
		config.TunnelIdleTimeout = 10 * time.Minute
	}
	if config.TransportIdleTimeout <= 0 {
		config.TransportIdleTimeout = 2 * time.Minute
	}
	proxy := &Proxy{
		config:      config,
		verifier:    &credentialVerifier{signingKey: config.SigningKey, maxCredentialLength: config.MaxCredentialLifetime},
		addresses:   &addressPolicy{extraBlockedPrefixes: config.ExtraBlockedPrefixes, ownAddresses: config.OwnAddresses, allowAddressForTest: config.AllowAddressForTest},
		resolver:    newTenantResolver(config.Resolve, config.DNSCacheTTL, config.Now),
		budgets:     newTenantBudgets(config.DefaultBudgetLimits, config.BudgetLimitsByTenant, config.Now),
		revocations: newRevocationList(),
		connections: newConnectionRegistry(),
		metrics:     newProxyMetrics(),
		logger:      &jsonLogger{output: config.LogOutput},
	}
	proxy.transports = newUpstreamTransportPool(proxy)
	return proxy
}

// ---- client connections and their binding to one credential

type clientConnectionStateKey struct{}

// clientConnectionState is the state of one TCP connection from a browser: the context it is bound to.
type clientConnectionState struct {
	connection     net.Conn
	mu             sync.Mutex
	boundContextID string
}

// bindToContext binds the connection to a context on first use. ok is false when it is bound to another context.
func (state *clientConnectionState) bindToContext(contextID string) (ok bool, newlyBound bool) {
	state.mu.Lock()
	defer state.mu.Unlock()
	if state.boundContextID == "" {
		state.boundContextID = contextID
		return true, true
	}
	return state.boundContextID == contextID, false
}

func (state *clientConnectionState) currentContextID() string {
	state.mu.Lock()
	defer state.mu.Unlock()
	return state.boundContextID
}

// connectionContext stores the connection's state in the request context (http.Server.ConnContext).
func (proxy *Proxy) connectionContext(ctx context.Context, connection net.Conn) context.Context {
	return context.WithValue(ctx, clientConnectionStateKey{}, &clientConnectionState{connection: connection})
}

// connectionStateChanged forgets a closed connection in the revocation registry (http.Server.ConnState).
func (proxy *Proxy) connectionStateChanged(connection net.Conn, state http.ConnState) {
	if state != http.StateClosed {
		return
	}
	proxy.connections.mu.Lock()
	for contextID, connections := range proxy.connections.byContext {
		if _, found := connections[connection]; found {
			delete(connections, connection)
			if len(connections) == 0 {
				delete(proxy.connections.byContext, contextID)
			}
		}
	}
	proxy.connections.mu.Unlock()
}

// NewProxyServer returns the HTTP server of the proxy port.
func (proxy *Proxy) NewProxyServer(listenAddress string) *http.Server {
	return &http.Server{
		Addr:              listenAddress,
		Handler:           proxy,
		ReadHeaderTimeout: 30 * time.Second,
		IdleTimeout:       2 * time.Minute,
		MaxHeaderBytes:    64 * 1024,
		ConnContext:       proxy.connectionContext,
		ConnState:         proxy.connectionStateChanged,
		ErrorLog:          newDiscardingErrorLog(),
	}
}

// ---- answers

// waitForRefusalQuantum waits until the next multiple of the refusal quantum since the request arrived.
func (proxy *Proxy) waitForRefusalQuantum(ctx context.Context, arrivedAt time.Time) {
	quantum := proxy.config.RefusalQuantum
	elapsed := time.Since(arrivedAt)
	target := (elapsed/quantum + 1) * quantum
	timer := time.NewTimer(target - elapsed)
	defer timer.Stop()
	select {
	case <-timer.C:
	case <-ctx.Done():
	}
}

func writePlainAnswer(writer http.ResponseWriter, statusCode int, body string, extraHeaders map[string]string) {
	headers := writer.Header()
	for name := range headers {
		delete(headers, name)
	}
	headers["Date"] = nil
	headers.Set("Content-Type", "text/plain; charset=utf-8")
	headers.Set("Content-Length", strconv.Itoa(len(body)))
	for name, value := range extraHeaders {
		headers.Set(name, value)
	}
	writer.WriteHeader(statusCode)
	_, _ = io.WriteString(writer, body)
}

// refuseUniformly answers every refusal of a destination the same way: same status, headers, body and timing class.
func (proxy *Proxy) refuseUniformly(writer http.ResponseWriter, request *http.Request, arrivedAt time.Time) {
	proxy.waitForRefusalQuantum(request.Context(), arrivedAt)
	writePlainAnswer(writer, http.StatusForbidden, uniformRefusalBody, nil)
}

func (proxy *Proxy) answerAuthenticationRequired(writer http.ResponseWriter) {
	writePlainAnswer(writer, http.StatusProxyAuthRequired, authenticationBody, map[string]string{"Proxy-Authenticate": `Basic realm="egress"`})
}

func (proxy *Proxy) answerBudgetExceeded(writer http.ResponseWriter) {
	writePlainAnswer(writer, http.StatusTooManyRequests, budgetExceededBody, map[string]string{"Retry-After": "60"})
}

// closeClientConnection drops the client connection without an answer.
func closeClientConnection(writer http.ResponseWriter) {
	hijacker, ok := writer.(http.Hijacker)
	if ok {
		if connection, _, err := hijacker.Hijack(); err == nil {
			_ = connection.Close()
			return
		}
	}
	panic(http.ErrAbortHandler)
}

func contextLogPrefix(contextID string) string {
	if len(contextID) > contextLogPrefixChars {
		return contextID[:contextLogPrefixChars]
	}
	return contextID
}

func (proxy *Proxy) logRequest(credential contextCredential, kind, host, port, outcome string, byteCount int64, arrivedAt time.Time) {
	level := "info"
	if outcome != "ok" {
		level = "warn"
	}
	proxy.metrics.countRequest(credential.tenant, kind, outcome)
	proxy.logger.log(level, "egress", map[string]any{
		"tenant": credential.tenant, "context": contextLogPrefix(credential.contextID), "kind": kind, "host": host, "port": port,
		"outcome": outcome, "bytes": byteCount, "ms": time.Since(arrivedAt).Milliseconds(),
	})
}

// ---- the proxy port

// ServeHTTP handles one request on the proxy port.
func (proxy *Proxy) ServeHTTP(writer http.ResponseWriter, request *http.Request) {
	arrivedAt := time.Now()
	kind := "http"
	if request.Method == http.MethodConnect {
		kind = "connect"
	}
	credential, err := proxy.verifier.verifyProxyAuthorization(request.Header.Get("Proxy-Authorization"), proxy.config.Now())
	if err == nil && proxy.revocations.isContextRevoked(credential.contextID) {
		err = errors.New("credential revoked")
	}
	if err != nil {
		proxy.metrics.countRequest("", kind, "unauthenticated")
		proxy.answerAuthenticationRequired(writer)
		return
	}
	connectionState, _ := request.Context().Value(clientConnectionStateKey{}).(*clientConnectionState)
	if connectionState == nil {
		proxy.answerAuthenticationRequired(writer)
		return
	}
	bound, newlyBound := connectionState.bindToContext(credential.contextID)
	if !bound {
		// one credential per client connection: a second one closes the connection, nothing is forwarded. The
		// connection is hijacked to close it (no StateClosed follows), so it leaves the registry here
		proxy.connections.unregisterConnection(connectionState.currentContextID(), connectionState.connection)
		proxy.logRequest(credential, kind, "", "", "credentialSwitch", 0, arrivedAt)
		closeClientConnection(writer)
		return
	}
	if newlyBound {
		proxy.connections.registerConnection(credential.contextID, connectionState.connection)
	}
	budget := proxy.budgets.budgetOfTenant(credential.tenant)
	if !budget.allowRequest(proxy.config.Now()) {
		proxy.logRequest(credential, kind, "", "", "requestBudget", 0, arrivedAt)
		proxy.answerBudgetExceeded(writer)
		return
	}
	if kind == "connect" {
		proxy.serveConnect(writer, request, credential, budget, arrivedAt)
		return
	}
	proxy.servePlainHTTP(writer, request, credential, budget, arrivedAt)
}

// findCheckedAddresses resolves a host once for the tenant and returns its addresses in connect order, only when
// every one of them is allowed.
func (proxy *Proxy) findCheckedAddresses(ctx context.Context, tenant, host string) ([]netip.Addr, bool) {
	if literal, err := netip.ParseAddr(host); err == nil {
		if !proxy.addresses.isAddressAllowed(literal) {
			return nil, false
		}
		return []netip.Addr{literal.Unmap()}, true
	}
	if isRefusedHostName(host) {
		return nil, false
	}
	resolved, err := proxy.resolver.lookupHost(ctx, tenant, host)
	if err != nil || len(resolved) == 0 {
		return nil, false
	}
	for _, address := range resolved {
		if !proxy.addresses.isAddressAllowed(address) {
			return nil, false
		}
	}
	return orderAddressesForConnect(resolved), true
}

// dialCheckedAddresses connects to the first reachable checked address (at most maxConnectAttempts).
func (proxy *Proxy) dialCheckedAddresses(ctx context.Context, addresses []netip.Addr, port uint16) (net.Conn, error) {
	lastError := errors.New("no address to connect to")
	for attempt, address := range addresses {
		if attempt >= maxConnectAttempts {
			break
		}
		attemptContext, cancel := context.WithTimeout(ctx, proxy.config.ConnectTimeout)
		connection, err := proxy.config.Dial(attemptContext, "tcp", netip.AddrPortFrom(address, port).String())
		cancel()
		if err == nil {
			return connection, nil
		}
		lastError = err
		if ctx.Err() != nil {
			break
		}
	}
	return nil, lastError
}

// splitAuthority returns the normalized host and the port of `host:port`.
func splitAuthority(authority string) (string, string, bool) {
	host, port, err := net.SplitHostPort(authority)
	if err != nil {
		return "", "", false
	}
	return normalizeHostName(host), port, true
}

func (proxy *Proxy) serveConnect(writer http.ResponseWriter, request *http.Request, credential contextCredential, budget *tenantBudget, arrivedAt time.Time) {
	host, port, ok := splitAuthority(request.Host)
	if !ok || port != "443" || host == selfTestHost {
		proxy.logRequest(credential, "connect", host, port, "refused", 0, arrivedAt)
		proxy.refuseUniformly(writer, request, arrivedAt)
		return
	}
	addresses, ok := proxy.findCheckedAddresses(request.Context(), credential.tenant, host)
	if !ok {
		proxy.logRequest(credential, "connect", host, port, "refused", 0, arrivedAt)
		proxy.refuseUniformly(writer, request, arrivedAt)
		return
	}
	if !budget.acquireConnection() {
		proxy.logRequest(credential, "connect", host, port, "connectionBudget", 0, arrivedAt)
		proxy.answerBudgetExceeded(writer)
		return
	}
	defer budget.releaseConnection()
	upstream, err := proxy.dialCheckedAddresses(request.Context(), addresses, 443)
	if err != nil {
		proxy.logRequest(credential, "connect", host, port, "refused", 0, arrivedAt)
		proxy.refuseUniformly(writer, request, arrivedAt)
		return
	}
	hijacker, ok := writer.(http.Hijacker)
	if !ok {
		_ = upstream.Close()
		proxy.refuseUniformly(writer, request, arrivedAt)
		return
	}
	client, clientBuffer, err := hijacker.Hijack()
	if err != nil {
		_ = upstream.Close()
		return
	}
	proxy.connections.registerConnection(credential.contextID, client)
	proxy.connections.registerConnection(credential.contextID, upstream)
	defer proxy.connections.unregisterConnection(credential.contextID, client)
	defer proxy.connections.unregisterConnection(credential.contextID, upstream)
	defer client.Close()
	defer upstream.Close()
	// revoked between the check and the hijack: the registry missed this tunnel
	if proxy.revocations.isContextRevoked(credential.contextID) {
		return
	}
	if _, err := io.WriteString(client, "HTTP/1.1 200 Connection Established\r\n\r\n"); err != nil {
		return
	}
	tunnelContext, cancelTunnel := context.WithCancel(context.Background())
	defer cancelTunnel()
	var transferredBytes atomic.Int64
	var copies sync.WaitGroup
	copies.Add(2)
	copyDirection := func(destination net.Conn, source io.Reader, sourceConnection net.Conn) {
		defer copies.Done()
		defer cancelTunnel()
		count, _ := proxy.copyThrottled(tunnelContext, destination, &idleDeadlineReader{connection: sourceConnection, reader: source, idleTimeout: proxy.config.TunnelIdleTimeout}, credential.tenant, budget)
		transferredBytes.Add(count)
		// one side ended: end the other as well
		_ = client.Close()
		_ = upstream.Close()
	}
	go copyDirection(upstream, clientBuffer.Reader, client)
	go copyDirection(client, upstream, upstream)
	copies.Wait()
	proxy.logRequest(credential, "connect", host, port, "ok", transferredBytes.Load(), arrivedAt)
}

// idleDeadlineReader renews the read deadline before every read (tunnel idle timeout).
type idleDeadlineReader struct {
	connection  net.Conn
	reader      io.Reader
	idleTimeout time.Duration
}

func (reader *idleDeadlineReader) Read(buffer []byte) (int, error) {
	_ = reader.connection.SetReadDeadline(time.Now().Add(reader.idleTimeout))
	return reader.reader.Read(buffer)
}

// copyThrottled copies with the tenant's byte budget taken before every write.
func (proxy *Proxy) copyThrottled(ctx context.Context, destination io.Writer, source io.Reader, tenant string, budget *tenantBudget) (int64, error) {
	buffer := make([]byte, copyBufferBytes)
	var total int64
	flusher, _ := destination.(http.Flusher)
	for {
		readCount, readError := source.Read(buffer)
		if readCount > 0 {
			if err := budget.waitForBytes(ctx, readCount, proxy.config.Now()); err != nil {
				return total, err
			}
			writeCount, writeError := destination.Write(buffer[:readCount])
			total += int64(writeCount)
			proxy.metrics.countBytes(tenant, int64(writeCount))
			if flusher != nil {
				flusher.Flush()
			}
			if writeError != nil {
				return total, writeError
			}
		}
		if readError != nil {
			if errors.Is(readError, io.EOF) {
				return total, nil
			}
			return total, readError
		}
	}
}

// throttledBody is a request body read under the tenant's byte budget.
type throttledBody struct {
	ctx    context.Context
	body   io.ReadCloser
	proxy  *Proxy
	tenant string
	budget *tenantBudget
}

func (body *throttledBody) Read(buffer []byte) (int, error) {
	if len(buffer) > copyBufferBytes {
		buffer = buffer[:copyBufferBytes]
	}
	count, err := body.body.Read(buffer)
	if count > 0 {
		if waitError := body.budget.waitForBytes(body.ctx, count, body.proxy.config.Now()); waitError != nil {
			return 0, waitError
		}
		body.proxy.metrics.countBytes(body.tenant, int64(count))
	}
	return count, err
}

func (body *throttledBody) Close() error {
	return body.body.Close()
}

func removeHopByHopHeaders(headers http.Header) {
	for _, connectionValue := range headers.Values("Connection") {
		for _, name := range strings.Split(connectionValue, ",") {
			if name = strings.TrimSpace(name); name != "" {
				headers.Del(name)
			}
		}
	}
	for _, name := range hopByHopHeaderNames {
		headers.Del(name)
	}
}

type checkedDestinationKey struct{}

// checkedDestination travels with a forwarded request to the transport's dial: the host that was checked and its
// checked addresses. The dial connects only to these.
type checkedDestination struct {
	host      string
	addresses []netip.Addr
}

func (proxy *Proxy) servePlainHTTP(writer http.ResponseWriter, request *http.Request, credential contextCredential, budget *tenantBudget, arrivedAt time.Time) {
	if !strings.HasPrefix(strings.ToLower(request.RequestURI), "http://") || request.URL.Scheme != "http" || request.URL.Host == "" {
		proxy.logRequest(credential, "http", "", "", "refused", 0, arrivedAt)
		proxy.refuseUniformly(writer, request, arrivedAt)
		return
	}
	host := normalizeHostName(request.URL.Hostname())
	port := request.URL.Port()
	if (port != "" && port != "80") || request.Header.Get("Upgrade") != "" {
		proxy.logRequest(credential, "http", host, port, "refused", 0, arrivedAt)
		proxy.refuseUniformly(writer, request, arrivedAt)
		return
	}
	if host == selfTestHost {
		proxy.serveSelfTest(writer, request, credential, arrivedAt)
		return
	}
	addresses, ok := proxy.findCheckedAddresses(request.Context(), credential.tenant, host)
	if !ok {
		proxy.logRequest(credential, "http", host, "80", "refused", 0, arrivedAt)
		proxy.refuseUniformly(writer, request, arrivedAt)
		return
	}
	if !budget.acquireConnection() {
		proxy.logRequest(credential, "http", host, "80", "connectionBudget", 0, arrivedAt)
		proxy.answerBudgetExceeded(writer)
		return
	}
	defer budget.releaseConnection()

	forwardContext := context.WithValue(request.Context(), checkedDestinationKey{}, checkedDestination{host: host, addresses: addresses})
	outbound := request.Clone(forwardContext)
	outbound.RequestURI = ""
	// an IPv6 literal needs its brackets back (`[2606:4700::1111]:80`), else its last group reads as the port
	outbound.URL.Host = net.JoinHostPort(host, "80")
	outbound.Host = request.Host
	removeHopByHopHeaders(outbound.Header)
	if request.Body != nil && request.Body != http.NoBody {
		outbound.Body = &throttledBody{ctx: request.Context(), body: request.Body, proxy: proxy, tenant: credential.tenant, budget: budget}
	}
	transport := proxy.transports.transportForCredential(credential)
	response, err := transport.RoundTrip(outbound)
	if err != nil {
		proxy.logRequest(credential, "http", host, "80", "refused", 0, arrivedAt)
		proxy.refuseUniformly(writer, request, arrivedAt)
		return
	}
	defer response.Body.Close()
	removeHopByHopHeaders(response.Header)
	for name, values := range response.Header {
		writer.Header()[name] = values
	}
	writer.WriteHeader(response.StatusCode)
	copied, _ := proxy.copyThrottled(request.Context(), writer, response.Body, credential.tenant, budget)
	proxy.logRequest(credential, "http", host, "80", "ok", copied, arrivedAt)
}

// serveSelfTest answers the renderer's start self-test without any upstream: proof that the request reached this
// proxy with this credential.
func (proxy *Proxy) serveSelfTest(writer http.ResponseWriter, request *http.Request, credential contextCredential, arrivedAt time.Time) {
	nonce := strings.TrimPrefix(request.URL.Path, "/")
	if !selfTestNoncePattern.MatchString(nonce) {
		proxy.logRequest(credential, "http", selfTestHost, "80", "refused", 0, arrivedAt)
		proxy.refuseUniformly(writer, request, arrivedAt)
		return
	}
	writePlainAnswer(writer, http.StatusOK, "ok "+nonce+"\n", map[string]string{"X-Egress-Proxy-Tenant": credential.tenant, "Cache-Control": "no-store"})
	proxy.logRequest(credential, "http", selfTestHost, "80", "ok", 0, arrivedAt)
}

// ---- upstream transports: one per credential, never shared

type upstreamTransport struct {
	transport  *http.Transport
	credential contextCredential
	lastUsedAt atomic.Int64
}

type upstreamTransportPool struct {
	mu        sync.Mutex
	proxy     *Proxy
	byContext map[string]*upstreamTransport
}

func newUpstreamTransportPool(proxy *Proxy) *upstreamTransportPool {
	return &upstreamTransportPool{proxy: proxy, byContext: map[string]*upstreamTransport{}}
}

// trackedUpstreamConnection unregisters itself from the revocation registry when it closes.
type trackedUpstreamConnection struct {
	net.Conn
	registry  *connectionRegistry
	contextID string
	closeOnce sync.Once
}

func (connection *trackedUpstreamConnection) Close() error {
	connection.closeOnce.Do(func() { connection.registry.unregisterConnection(connection.contextID, connection) })
	return connection.Conn.Close()
}

// transportForCredential returns the credential's own transport (its pool is keyed by destination inside it).
func (pool *upstreamTransportPool) transportForCredential(credential contextCredential) *http.Transport {
	pool.mu.Lock()
	defer pool.mu.Unlock()
	existing := pool.byContext[credential.contextID]
	if existing == nil {
		proxy := pool.proxy
		contextID := credential.contextID
		existing = &upstreamTransport{credential: credential}
		existing.transport = &http.Transport{
			Proxy: nil,
			DialContext: func(ctx context.Context, network, address string) (net.Conn, error) {
				destination, ok := ctx.Value(checkedDestinationKey{}).(checkedDestination)
				host, port, splitOK := splitAuthority(address)
				if !ok || !splitOK || host != destination.host || port != "80" {
					return nil, errors.New("dial without a checked destination")
				}
				connection, err := proxy.dialCheckedAddresses(ctx, destination.addresses, 80)
				if err != nil {
					return nil, err
				}
				tracked := &trackedUpstreamConnection{Conn: connection, registry: proxy.connections, contextID: contextID}
				proxy.connections.registerConnection(contextID, tracked)
				if proxy.revocations.isContextRevoked(contextID) {
					_ = tracked.Close()
					return nil, errors.New("context revoked")
				}
				return tracked, nil
			},
			DisableCompression:    true,
			ForceAttemptHTTP2:     false,
			MaxIdleConnsPerHost:   8,
			IdleConnTimeout:       90 * time.Second,
			ResponseHeaderTimeout: 2 * time.Minute,
			ExpectContinueTimeout: time.Second,
		}
		pool.byContext[contextID] = existing
	}
	existing.lastUsedAt.Store(time.Now().UnixNano())
	return existing.transport
}

func (pool *upstreamTransportPool) dropTransportOfContext(contextID string) {
	pool.mu.Lock()
	existing := pool.byContext[contextID]
	delete(pool.byContext, contextID)
	pool.mu.Unlock()
	if existing != nil {
		existing.transport.CloseIdleConnections()
	}
}

// sweepTransports drops transports idle for longer than the idle timeout or of an expired credential.
func (pool *upstreamTransportPool) sweepTransports(now time.Time) {
	idleLimit := pool.proxy.config.TransportIdleTimeout
	pool.mu.Lock()
	var dropped []*upstreamTransport
	for contextID, existing := range pool.byContext {
		idleFor := time.Since(time.Unix(0, existing.lastUsedAt.Load()))
		if idleFor > idleLimit || now.Unix() > existing.credential.expiresAt {
			dropped = append(dropped, existing)
			delete(pool.byContext, contextID)
		}
	}
	pool.mu.Unlock()
	for _, existing := range dropped {
		existing.transport.CloseIdleConnections()
	}
}

func (pool *upstreamTransportPool) countTransports() int {
	pool.mu.Lock()
	defer pool.mu.Unlock()
	return len(pool.byContext)
}

// revokeContext revokes a context: refused from now on, its connections closed, its transport dropped.
func (proxy *Proxy) revokeContext(contextID string, expiresAt int64) int {
	proxy.revocations.revokeContext(contextID, expiresAt)
	closed := proxy.connections.closeConnectionsOfContext(contextID)
	proxy.transports.dropTransportOfContext(contextID)
	proxy.logger.log("info", "context revoked", map[string]any{"context": contextLogPrefix(contextID), "closedConnections": closed})
	return closed
}

// sweep forgets expired revocations and idle transports.
func (proxy *Proxy) sweep() {
	now := proxy.config.Now()
	proxy.revocations.sweepExpiredRevocations(now)
	proxy.transports.sweepTransports(now)
}
