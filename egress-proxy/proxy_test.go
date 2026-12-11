package main

import (
	"bufio"
	"context"
	"crypto/tls"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"net/url"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"testing"
	"time"
)

// The tests resolve test names to public addresses and let the dial function carry the pinned connection to the test
// servers on loopback, so the address policy itself stays unchanged.

const (
	testControlToken = "control-token-0123456789"
	otherContextID   = "fedcba9876543210fedcba9876543210"
)

type proxyTestHarness struct {
	proxy         *Proxy
	proxyAddress  string
	signingKey    []byte
	dialAttempts  atomic.Int64
	dialTargets   map[string]string
	resolverHosts map[string][]netip.Addr
}

type harnessOptions struct {
	quantum       time.Duration
	defaultLimits tenantBudgetLimits
}

func startProxyHarness(t *testing.T, options harnessOptions) *proxyTestHarness {
	t.Helper()
	harness := &proxyTestHarness{
		signingKey:    deriveSigningKey([]byte(testBaseKey)),
		dialTargets:   map[string]string{},
		resolverHosts: map[string][]netip.Addr{},
	}
	if options.quantum == 0 {
		options.quantum = 50 * time.Millisecond
	}
	if options.defaultLimits == (tenantBudgetLimits{}) {
		options.defaultLimits = tenantBudgetLimits{BytesPerMinute: 1 << 34, MaxConnections: 64, RequestsPerMinute: 10000}
	}
	var mu sync.Mutex
	harness.proxy = NewProxy(Config{
		SigningKey:            harness.signingKey,
		ControlToken:          []byte(testControlToken),
		DefaultBudgetLimits:   options.defaultLimits,
		RefusalQuantum:        options.quantum,
		MaxCredentialLifetime: 24 * time.Hour,
		ConnectTimeout:        2 * time.Second,
		Resolve: func(ctx context.Context, host string) ([]netip.Addr, error) {
			mu.Lock()
			defer mu.Unlock()
			if addresses, found := harness.resolverHosts[host]; found {
				return addresses, nil
			}
			return nil, &net.DNSError{Err: "no such host", Name: host, IsNotFound: true}
		},
		Dial: func(ctx context.Context, network, address string) (net.Conn, error) {
			harness.dialAttempts.Add(1)
			mu.Lock()
			target, found := harness.dialTargets[address]
			mu.Unlock()
			if !found {
				return nil, &net.OpError{Op: "dial", Net: network, Err: syscall.ECONNREFUSED}
			}
			var dialer net.Dialer
			return dialer.DialContext(ctx, network, target)
		},
	})
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	server := harness.proxy.NewProxyServer("")
	go func() { _ = server.Serve(listener) }()
	t.Cleanup(func() { _ = server.Close() })
	harness.proxyAddress = listener.Addr().String()
	return harness
}

func (harness *proxyTestHarness) credentialHeader(tenant, contextID string) string {
	return buildProxyAuthorizationHeader(harness.signingKey, tenant, contextID, time.Now().Unix()+600)
}

func (harness *proxyTestHarness) credentialURL(tenant, contextID string) *url.URL {
	expiresAt := time.Now().Unix() + 600
	return &url.URL{
		Scheme: "http",
		User:   url.UserPassword(buildCredentialUsername(tenant, contextID, expiresAt), computeCredentialPassword(harness.signingKey, tenant, contextID, expiresAt)),
		Host:   harness.proxyAddress,
	}
}

// rawExchange writes a raw request on a new connection and reads the whole answer (the proxy closes or times out).
func (harness *proxyTestHarness) rawExchange(t *testing.T, request string) (string, time.Duration) {
	t.Helper()
	connection, err := net.Dial("tcp", harness.proxyAddress)
	if err != nil {
		t.Fatal(err)
	}
	defer connection.Close()
	startedAt := time.Now()
	if _, err := io.WriteString(connection, request); err != nil {
		t.Fatal(err)
	}
	response, err := http.ReadResponse(bufio.NewReader(connection), nil)
	if err != nil {
		t.Fatalf("no answer: %v", err)
	}
	elapsed := time.Since(startedAt)
	defer response.Body.Close()
	body, _ := io.ReadAll(response.Body)
	var dump strings.Builder
	fmt.Fprintf(&dump, "%d\n", response.StatusCode)
	_ = response.Header.Write(&dump)
	dump.Write(body)
	return dump.String(), elapsed
}

func TestRefusalsAreIndistinguishable(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{quantum: 120 * time.Millisecond})
	harness.resolverHosts["private.example"] = []netip.Addr{netip.MustParseAddr("10.0.0.7")}
	harness.resolverHosts["mixed.example"] = []netip.Addr{netip.MustParseAddr("1.2.3.4"), netip.MustParseAddr("127.0.0.1")}
	harness.resolverHosts["refusing.example"] = []netip.Addr{netip.MustParseAddr("1.2.3.6")}
	harness.resolverHosts["wire.example"] = []netip.Addr{netip.MustParseAddr("168.63.129.16")}
	// a Service name the cluster resolver would answer: refused by its name, never resolved
	harness.resolverHosts["kubernetes.default.svc"] = []netip.Addr{netip.MustParseAddr("1.2.3.4")}
	credential := harness.credentialHeader("acme-prod", testContextID)
	requests := map[string]string{
		"connect nxdomain":     "CONNECT missing.example:443 HTTP/1.1\r\nHost: missing.example:443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"connect blocked":      "CONNECT private.example:443 HTTP/1.1\r\nHost: private.example:443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"connect mixed":        "CONNECT mixed.example:443 HTTP/1.1\r\nHost: mixed.example:443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"connect port":         "CONNECT public.example:8443 HTTP/1.1\r\nHost: public.example:8443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"connect refused":      "CONNECT refusing.example:443 HTTP/1.1\r\nHost: refusing.example:443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"connect literal":      "CONNECT 127.0.0.1:443 HTTP/1.1\r\nHost: 127.0.0.1:443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"connect metadata":     "CONNECT 169.254.169.254:443 HTTP/1.1\r\nHost: 169.254.169.254:443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"connect localhost":    "CONNECT localhost:443 HTTP/1.1\r\nHost: localhost:443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"connect self-test":    "CONNECT selftest.egress-proxy.invalid:443 HTTP/1.1\r\nHost: selftest.egress-proxy.invalid:443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http nxdomain":        "GET http://missing.example/ HTTP/1.1\r\nHost: missing.example\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http blocked":         "GET http://private.example/ HTTP/1.1\r\nHost: private.example\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http port":            "GET http://public.example:8080/ HTTP/1.1\r\nHost: public.example:8080\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http loopback ipv6":   "GET http://[::1]:80/ HTTP/1.1\r\nHost: [::1]\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http refused":         "GET http://refusing.example/ HTTP/1.1\r\nHost: refusing.example\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"https absolute":       "GET https://public.example/ HTTP/1.1\r\nHost: public.example\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"origin form":          "GET / HTTP/1.1\r\nHost: public.example\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http upgrade":         "GET http://refusing.example/ HTTP/1.1\r\nHost: refusing.example\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http self-test nonce": "GET http://selftest.egress-proxy.invalid/x HTTP/1.1\r\nHost: selftest.egress-proxy.invalid\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http wireserver":      "GET http://168.63.129.16/machine?comp=goalstate HTTP/1.1\r\nHost: 168.63.129.16\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http wireserver dns":  "GET http://wire.example/ HTTP/1.1\r\nHost: wire.example\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"connect wireserver":   "CONNECT wire.example:443 HTTP/1.1\r\nHost: wire.example:443\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http teredo":          "GET http://[2001:0:4136:e378:8000:63bf:3fff:fdd2]/ HTTP/1.1\r\nHost: [2001:0:4136:e378:8000:63bf:3fff:fdd2]\r\nProxy-Authorization: " + credential + "\r\n\r\n",
		"http service name":    "GET http://kubernetes.default.svc/ HTTP/1.1\r\nHost: kubernetes.default.svc\r\nProxy-Authorization: " + credential + "\r\n\r\n",
	}
	var reference string
	for name, request := range requests {
		answer, elapsed := harness.rawExchange(t, request)
		if !strings.HasPrefix(answer, "403\n") || !strings.HasSuffix(answer, uniformRefusalBody) {
			t.Errorf("%s: not the uniform refusal: %q", name, answer)
		}
		if reference == "" {
			reference = answer
		} else if answer != reference {
			t.Errorf("%s: answer differs:\n%q\n%q", name, answer, reference)
		}
		// one timing class: the answer is written at the first quantum boundary (requests here take far less)
		if elapsed < 110*time.Millisecond || elapsed > 600*time.Millisecond {
			t.Errorf("%s: answered after %v, outside the first quantum", name, elapsed)
		}
	}
}

func TestConnectToAPortOtherThan443NeverDials(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	harness.resolverHosts["public.example"] = []netip.Addr{netip.MustParseAddr("1.2.3.4")}
	answer, _ := harness.rawExchange(t, "CONNECT public.example:8443 HTTP/1.1\r\nHost: public.example:8443\r\nProxy-Authorization: "+harness.credentialHeader("acme-prod", testContextID)+"\r\n\r\n")
	if !strings.HasPrefix(answer, "403\n") || harness.dialAttempts.Load() != 0 {
		t.Fatalf("answer %q, dials %d", answer, harness.dialAttempts.Load())
	}
}

func TestUnauthenticatedRequestsGet407(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	for _, header := range []string{"", "Proxy-Authorization: Basic Zm9vOmJhcg==\r\n", "Proxy-Authorization: " + buildProxyAuthorizationHeader(deriveSigningKey([]byte("another-base-key-of-at-least-32-bytes!!")), "acme-prod", testContextID, time.Now().Unix()+60) + "\r\n"} {
		answer, _ := harness.rawExchange(t, "GET http://selftest.egress-proxy.invalid/abcdefgh HTTP/1.1\r\nHost: selftest.egress-proxy.invalid\r\n"+header+"\r\n")
		if !strings.HasPrefix(answer, "407\n") || !strings.Contains(answer, `Proxy-Authenticate: Basic realm="egress"`) {
			t.Errorf("answer %q", answer)
		}
	}
	if harness.dialAttempts.Load() != 0 {
		t.Fatal("an unauthenticated request dialled")
	}
}

func TestSelfTestHostAnswersWithoutUpstream(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	answer, _ := harness.rawExchange(t, "GET http://selftest.egress-proxy.invalid/Nonce12345 HTTP/1.1\r\nHost: selftest.egress-proxy.invalid\r\nProxy-Authorization: "+harness.credentialHeader("acme-prod", testContextID)+"\r\n\r\n")
	if !strings.HasPrefix(answer, "200\n") || !strings.HasSuffix(answer, "ok Nonce12345\n") || !strings.Contains(answer, "X-Egress-Proxy-Tenant: acme-prod") {
		t.Fatalf("answer %q", answer)
	}
	if harness.dialAttempts.Load() != 0 {
		t.Fatal("the self-test dialled")
	}
}

// startCountingUpstream serves http and counts new connections and the Proxy-Authorization headers it saw.
func startCountingUpstream(t *testing.T, body string) (*httptest.Server, *atomic.Int64, *atomic.Int64) {
	t.Helper()
	var newConnections, proxyAuthorizationSeen atomic.Int64
	upstream := httptest.NewUnstartedServer(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		if request.Header.Get("Proxy-Authorization") != "" || request.Header.Get("Proxy-Connection") != "" {
			proxyAuthorizationSeen.Add(1)
		}
		_, _ = io.WriteString(writer, body)
	}))
	upstream.Config.ConnState = func(connection net.Conn, state http.ConnState) {
		if state == http.StateNew {
			newConnections.Add(1)
		}
	}
	upstream.Start()
	t.Cleanup(upstream.Close)
	return upstream, &newConnections, &proxyAuthorizationSeen
}

func TestPlainHTTPIsForwardedAndPooledPerCredentialOnly(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	upstream, newConnections, proxyAuthorizationSeen := startCountingUpstream(t, "hello")
	harness.resolverHosts["site.example"] = []netip.Addr{netip.MustParseAddr("1.2.3.4")}
	harness.dialTargets["1.2.3.4:80"] = upstream.Listener.Addr().String()

	fetch := func(client *http.Client) string {
		response, err := client.Get("http://site.example/page")
		if err != nil {
			t.Fatal(err)
		}
		defer response.Body.Close()
		body, _ := io.ReadAll(response.Body)
		return string(body)
	}
	clientA := &http.Client{Transport: &http.Transport{Proxy: http.ProxyURL(harness.credentialURL("acme-prod", testContextID))}}
	clientB := &http.Client{Transport: &http.Transport{Proxy: http.ProxyURL(harness.credentialURL("acme-prod", otherContextID))}}
	if fetch(clientA) != "hello" || fetch(clientA) != "hello" {
		t.Fatal("first credential not forwarded")
	}
	if newConnections.Load() != 1 {
		t.Fatalf("one credential used %d upstream connections (expected the pool to reuse one)", newConnections.Load())
	}
	if fetch(clientB) != "hello" {
		t.Fatal("second credential not forwarded")
	}
	if newConnections.Load() != 2 {
		t.Fatalf("two credentials shared an upstream connection (%d connections)", newConnections.Load())
	}
	if proxyAuthorizationSeen.Load() != 0 {
		t.Fatal("the upstream saw a proxy header")
	}
}

func TestSecondCredentialOnOneConnectionClosesIt(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	connection, err := net.Dial("tcp", harness.proxyAddress)
	if err != nil {
		t.Fatal(err)
	}
	defer connection.Close()
	reader := bufio.NewReader(connection)
	send := func(contextID string) (*http.Response, error) {
		_, _ = io.WriteString(connection, "GET http://selftest.egress-proxy.invalid/abcdefgh HTTP/1.1\r\nHost: selftest.egress-proxy.invalid\r\nProxy-Authorization: "+harness.credentialHeader("acme-prod", contextID)+"\r\n\r\n")
		return http.ReadResponse(reader, nil)
	}
	response, err := send(testContextID)
	if err != nil || response.StatusCode != 200 {
		t.Fatalf("first: %v", err)
	}
	_, _ = io.ReadAll(response.Body)
	response, err = send(testContextID)
	if err != nil || response.StatusCode != 200 {
		t.Fatalf("same credential again: %v", err)
	}
	_, _ = io.ReadAll(response.Body)
	_ = connection.SetReadDeadline(time.Now().Add(2 * time.Second))
	if _, err := send(otherContextID); err == nil {
		t.Fatal("a second credential on the connection was answered")
	}
	// the closed connection left the revocation registry (a hijacked connection reports no StateClosed)
	deadline := time.Now().Add(2 * time.Second)
	for {
		harness.proxy.connections.mu.Lock()
		remaining := len(harness.proxy.connections.byContext)
		harness.proxy.connections.mu.Unlock()
		if remaining == 0 {
			break
		}
		if time.Now().After(deadline) {
			t.Fatalf("%d contexts still hold the closed connection in the registry", remaining)
		}
		time.Sleep(20 * time.Millisecond)
	}
}

func TestPlainHTTPToAnIPv6LiteralDialsPort80(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	upstream, _, _ := startCountingUpstream(t, "v6")
	harness.dialTargets["[2606:4700:4700::1111]:80"] = upstream.Listener.Addr().String()
	client := &http.Client{Transport: &http.Transport{Proxy: http.ProxyURL(harness.credentialURL("acme-prod", testContextID))}}
	response, err := client.Get("http://[2606:4700:4700::1111]/")
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	body, _ := io.ReadAll(response.Body)
	if response.StatusCode != 200 || string(body) != "v6" {
		t.Fatalf("status %d body %q (the last group read as the port?)", response.StatusCode, body)
	}
}

// startEchoServer echoes every byte back.
func startEchoServer(t *testing.T) net.Listener {
	t.Helper()
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = listener.Close() })
	go func() {
		for {
			connection, err := listener.Accept()
			if err != nil {
				return
			}
			go func() {
				defer connection.Close()
				_, _ = io.Copy(connection, connection)
			}()
		}
	}()
	return listener
}

func openTunnel(t *testing.T, harness *proxyTestHarness, authority, credential string) (net.Conn, *bufio.Reader, int) {
	t.Helper()
	connection, err := net.Dial("tcp", harness.proxyAddress)
	if err != nil {
		t.Fatal(err)
	}
	_, _ = io.WriteString(connection, "CONNECT "+authority+" HTTP/1.1\r\nHost: "+authority+"\r\nProxy-Authorization: "+credential+"\r\n\r\n")
	reader := bufio.NewReader(connection)
	response, err := http.ReadResponse(reader, &http.Request{Method: http.MethodConnect})
	if err != nil {
		t.Fatal(err)
	}
	return connection, reader, response.StatusCode
}

func TestTunnelPassesBytesUntouchedAndRevocationClosesIt(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	echo := startEchoServer(t)
	harness.resolverHosts["echo.example"] = []netip.Addr{netip.MustParseAddr("1.2.3.5")}
	harness.dialTargets["1.2.3.5:443"] = echo.Addr().String()
	credential := harness.credentialHeader("acme-prod", testContextID)
	connection, reader, status := openTunnel(t, harness, "echo.example:443", credential)
	defer connection.Close()
	if status != 200 {
		t.Fatalf("tunnel status %d", status)
	}
	// a page's own Proxy-Authorization inside the tunnel is just bytes for the origin
	payload := "GET / HTTP/1.1\r\nProxy-Authorization: Basic cGFnZTpzZWNyZXQ=\r\n\r\n"
	_, _ = io.WriteString(connection, payload)
	echoed := make([]byte, len(payload))
	if _, err := io.ReadFull(reader, echoed); err != nil || string(echoed) != payload {
		t.Fatalf("tunnel changed the bytes: %q %v", echoed, err)
	}

	control := httptest.NewServer(harness.proxy.ControlHandler())
	defer control.Close()
	revoke := func(token string) int {
		request, _ := http.NewRequest(http.MethodPost, control.URL+"/revocations", strings.NewReader(fmt.Sprintf(`{"contextId":%q,"expiresAt":%d}`, testContextID, time.Now().Unix()+600)))
		request.Header.Set("Authorization", "Bearer "+token)
		response, err := http.DefaultClient.Do(request)
		if err != nil {
			t.Fatal(err)
		}
		response.Body.Close()
		return response.StatusCode
	}
	if revoke("wrong-token-0123456789") != 401 {
		t.Fatal("revocation without the control token accepted")
	}
	if revoke(testControlToken) != 204 {
		t.Fatal("revocation refused")
	}
	_ = connection.SetReadDeadline(time.Now().Add(2 * time.Second))
	var timeoutError net.Error
	if _, err := reader.ReadByte(); err == nil || (errors.As(err, &timeoutError) && timeoutError.Timeout()) {
		t.Fatalf("the revoked tunnel stays open: %v", err)
	}
	_, _, status = openTunnel(t, harness, "echo.example:443", credential)
	if status != 407 {
		t.Fatalf("a revoked credential got %d", status)
	}
}

func TestConnectTunnelReachesATLSServer(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	upstream := httptest.NewTLSServer(http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		_, _ = io.WriteString(writer, "secure hello")
	}))
	defer upstream.Close()
	harness.resolverHosts["secure.example"] = []netip.Addr{netip.MustParseAddr("2606:4700::6810:1"), netip.MustParseAddr("1.2.3.7")}
	harness.dialTargets["1.2.3.7:443"] = upstream.Listener.Addr().String()
	client := &http.Client{Transport: &http.Transport{
		Proxy:           http.ProxyURL(harness.credentialURL("acme-prod", testContextID)),
		TLSClientConfig: &tls.Config{InsecureSkipVerify: true},
	}}
	response, err := client.Get("https://secure.example/")
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	body, _ := io.ReadAll(response.Body)
	if string(body) != "secure hello" {
		t.Fatalf("body %q", body)
	}
}

func TestConnectionAndRequestBudgets(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{defaultLimits: tenantBudgetLimits{BytesPerMinute: 1 << 30, MaxConnections: 1, RequestsPerMinute: 4}})
	echo := startEchoServer(t)
	harness.resolverHosts["echo.example"] = []netip.Addr{netip.MustParseAddr("1.2.3.5")}
	harness.dialTargets["1.2.3.5:443"] = echo.Addr().String()
	first, _, status := openTunnel(t, harness, "echo.example:443", harness.credentialHeader("acme-prod", testContextID))
	defer first.Close()
	if status != 200 {
		t.Fatalf("first tunnel %d", status)
	}
	second, _, status := openTunnel(t, harness, "echo.example:443", harness.credentialHeader("acme-prod", otherContextID))
	defer second.Close()
	if status != 429 {
		t.Fatalf("a second connection over the budget got %d", status)
	}
	// another tenant has its own budget
	other, _, status := openTunnel(t, harness, "echo.example:443", harness.credentialHeader("other-tenant", otherContextID))
	defer other.Close()
	if status != 200 {
		t.Fatalf("another tenant was refused: %d", status)
	}
	// requests per minute: 2 of 4 used, the self-test requests count too
	for attempt := 0; attempt < 2; attempt++ {
		answer, _ := harness.rawExchange(t, "GET http://selftest.egress-proxy.invalid/abcdefgh HTTP/1.1\r\nHost: selftest.egress-proxy.invalid\r\nProxy-Authorization: "+harness.credentialHeader("acme-prod", testContextID)+"\r\n\r\n")
		if !strings.HasPrefix(answer, "200\n") {
			t.Fatalf("request %d refused: %q", attempt, answer)
		}
	}
	answer, _ := harness.rawExchange(t, "GET http://selftest.egress-proxy.invalid/abcdefgh HTTP/1.1\r\nHost: selftest.egress-proxy.invalid\r\nProxy-Authorization: "+harness.credentialHeader("acme-prod", testContextID)+"\r\n\r\n")
	if !strings.HasPrefix(answer, "429\n") || !strings.Contains(answer, "Retry-After: 60") || !strings.HasSuffix(answer, budgetExceededBody) {
		t.Fatalf("over the request budget: %q", answer)
	}
}

func TestByteBudgetThrottles(t *testing.T) {
	// 32 KiB per second, one second of burst: 96 KiB take about two seconds
	harness := startProxyHarness(t, harnessOptions{defaultLimits: tenantBudgetLimits{BytesPerMinute: 60 * 32 * 1024, MaxConnections: 8, RequestsPerMinute: 100}})
	upstream, _, _ := startCountingUpstream(t, strings.Repeat("x", 96*1024))
	harness.resolverHosts["large.example"] = []netip.Addr{netip.MustParseAddr("1.2.3.4")}
	harness.dialTargets["1.2.3.4:80"] = upstream.Listener.Addr().String()
	client := &http.Client{Transport: &http.Transport{Proxy: http.ProxyURL(harness.credentialURL("acme-prod", testContextID))}}
	startedAt := time.Now()
	response, err := client.Get("http://large.example/")
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(response.Body)
	response.Body.Close()
	elapsed := time.Since(startedAt)
	if len(body) != 96*1024 {
		t.Fatalf("body %d bytes", len(body))
	}
	if elapsed < 1500*time.Millisecond || elapsed > 8*time.Second {
		t.Fatalf("96 KiB at 32 KiB/s took %v", elapsed)
	}
}

func TestControlPort(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	control := httptest.NewServer(harness.proxy.ControlHandler())
	defer control.Close()
	get := func(path, token string) (int, string) {
		request, _ := http.NewRequest(http.MethodGet, control.URL+path, nil)
		if token != "" {
			request.Header.Set("Authorization", "Bearer "+token)
		}
		response, err := http.DefaultClient.Do(request)
		if err != nil {
			t.Fatal(err)
		}
		defer response.Body.Close()
		body, _ := io.ReadAll(response.Body)
		return response.StatusCode, string(body)
	}
	if status, body := get("/healthz", ""); status != 200 || body != `{"status":"ok"}` {
		t.Fatalf("healthz %d %s", status, body)
	}
	if status, _ := get("/metrics", ""); status != 401 {
		t.Fatal("metrics without token")
	}
	harness.rawExchange(t, "GET http://selftest.egress-proxy.invalid/abcdefgh HTTP/1.1\r\nHost: selftest.egress-proxy.invalid\r\nProxy-Authorization: "+harness.credentialHeader("acme-prod", testContextID)+"\r\n\r\n")
	if status, body := get("/metrics", testControlToken); status != 200 || !strings.Contains(body, `egress_proxy_requests_total{tenant="acme-prod",kind="http",outcome="ok"} 1`) {
		t.Fatalf("metrics %d %s", status, body)
	}
	if status, _ := get("/other", testControlToken); status != 404 {
		t.Fatal("unknown path")
	}
	request, _ := http.NewRequest(http.MethodPost, control.URL+"/revocations", strings.NewReader(`{"contextId":"nope","expiresAt":1}`))
	request.Header.Set("Authorization", "Bearer "+testControlToken)
	response, _ := http.DefaultClient.Do(request)
	response.Body.Close()
	if response.StatusCode != 400 {
		t.Fatalf("bad revocation got %d", response.StatusCode)
	}
}

func TestSweepForgetsExpiredRevocationsAndIdleTransports(t *testing.T) {
	harness := startProxyHarness(t, harnessOptions{})
	harness.proxy.revocations.revokeContext(testContextID, time.Now().Unix()-1)
	harness.proxy.transports.transportForCredential(contextCredential{tenant: "acme-prod", contextID: otherContextID, expiresAt: time.Now().Unix() - 1})
	harness.proxy.sweep()
	if harness.proxy.revocations.countRevocations() != 0 || harness.proxy.transports.countTransports() != 0 {
		t.Fatal("sweep kept expired entries")
	}
}
