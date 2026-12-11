package main

import (
	"net/netip"
	"testing"
)

func TestAddressPolicyRefusesEveryNonPublicAddress(t *testing.T) {
	policy := &addressPolicy{
		extraBlockedPrefixes: []netip.Prefix{netip.MustParsePrefix("93.184.0.0/16")},
		ownAddresses:         []netip.Addr{netip.MustParseAddr("8.8.4.4")},
	}
	blocked := []string{
		"0.0.0.0", "10.1.2.3", "100.64.0.1", "127.0.0.1", "127.1.2.3", "169.254.169.254", "172.16.0.1", "172.31.255.255",
		"192.0.0.8", "192.0.2.1", "192.168.1.1", "198.18.0.1", "198.51.100.1", "203.0.113.9", "224.0.0.1", "240.0.0.1",
		"255.255.255.255", "::", "::1", "::127.0.0.1", "::ffff:127.0.0.1", "::ffff:10.0.0.1", "::ffff:169.254.169.254",
		"fc00::1", "fd12::1", "fe80::1", "ff02::1", "2001:db8::1", "100::1", "64:ff9b::7f00:1", "64:ff9b:1::1",
		"2002:7f00:1::1", "93.184.215.14", "8.8.4.4",
	}
	for _, text := range blocked {
		if policy.isAddressAllowed(netip.MustParseAddr(text)) {
			t.Errorf("%s allowed", text)
		}
	}
	for _, text := range []string{"1.1.1.1", "8.8.8.8", "::ffff:1.1.1.1", "2606:4700:4700::1111"} {
		if !policy.isAddressAllowed(netip.MustParseAddr(text)) {
			t.Errorf("%s refused", text)
		}
	}
	if policy.isAddressAllowed(netip.MustParseAddr("fe80::1%eth0")) {
		t.Error("zoned address allowed")
	}
}

func TestAllowAddressForTestOverride(t *testing.T) {
	policy := &addressPolicy{allowAddressForTest: func(address netip.Addr) bool { return address == netip.MustParseAddr("127.0.0.1") }}
	if !policy.isAddressAllowed(netip.MustParseAddr("127.0.0.1")) || policy.isAddressAllowed(netip.MustParseAddr("127.0.0.2")) {
		t.Fatal("test override not applied exactly")
	}
}

func TestRefusedHostNames(t *testing.T) {
	for _, host := range []string{"localhost", "a.localhost", "printer.local", "db.internal", "svc.ns.svc.cluster.local", "intranet", ""} {
		if !isRefusedHostName(host) {
			t.Errorf("%q not refused", host)
		}
	}
	if isRefusedHostName("example.com") {
		t.Error("example.com refused")
	}
	if normalizeHostName("[::1]") != "::1" || normalizeHostName("Example.COM.") != "example.com" {
		t.Error("normalization")
	}
}

func TestConnectOrderIsIPv4First(t *testing.T) {
	ordered := orderAddressesForConnect([]netip.Addr{netip.MustParseAddr("2606:4700::1"), netip.MustParseAddr("1.1.1.1")})
	if ordered[0].String() != "1.1.1.1" || ordered[1].String() != "2606:4700::1" {
		t.Fatalf("order %v", ordered)
	}
}

func TestBudgetsFileAndEnvironment(t *testing.T) {
	defaults := tenantBudgetLimits{BytesPerMinute: 10, MaxConnections: 2, RequestsPerMinute: 3}
	limits, err := parseBudgetsFile([]byte(`{"tenants":{"acme-prod":{"maxConnections":9}}}`), defaults)
	if err != nil || limits["acme-prod"] != (tenantBudgetLimits{BytesPerMinute: 10, MaxConnections: 9, RequestsPerMinute: 3}) {
		t.Fatalf("budgets %v %v", limits, err)
	}
	for _, bad := range []string{`{"tenants":{"Bad":{}}}`, `{"tenants":{"a":{"maxConnections":0}}}`, `{"other":1}`, `nope`} {
		if _, err := parseBudgetsFile([]byte(bad), defaults); err == nil {
			t.Errorf("%s accepted", bad)
		}
	}
	files := map[string][]byte{"/key": []byte(testBaseKey + "\n"), "/token": []byte("control-token-0123456789\n"), "/short": []byte("short")}
	readFile := func(path string) ([]byte, error) {
		if content, found := files[path]; found {
			return content, nil
		}
		return nil, errNoAddresses
	}
	environment := func(values map[string]string) environmentLookup {
		return func(name string) string { return values[name] }
	}
	config, listen, err := loadConfigFromEnvironment(environment(map[string]string{
		"EGRESS_PROXY_KEY_FILE": "/key", "EGRESS_PROXY_CONTROL_TOKEN_FILE": "/token", "EGRESS_PROXY_BLOCKED_CIDRS": "10.96.0.0/12, 203.0.114.7",
	}), readFile)
	if err != nil || listen.proxyListenAddress != ":3128" || len(config.ExtraBlockedPrefixes) != 2 || string(config.ControlToken) != "control-token-0123456789" {
		t.Fatalf("config %v %+v", err, listen)
	}
	for name, values := range map[string]map[string]string{
		"no key":        {"EGRESS_PROXY_CONTROL_TOKEN_FILE": "/token"},
		"short key":     {"EGRESS_PROXY_KEY_FILE": "/short", "EGRESS_PROXY_CONTROL_TOKEN_FILE": "/token"},
		"bad cidr":      {"EGRESS_PROXY_KEY_FILE": "/key", "EGRESS_PROXY_CONTROL_TOKEN_FILE": "/token", "EGRESS_PROXY_BLOCKED_CIDRS": "nope"},
		"bad number":    {"EGRESS_PROXY_KEY_FILE": "/key", "EGRESS_PROXY_CONTROL_TOKEN_FILE": "/token", "EGRESS_PROXY_TENANT_MAX_CONNECTIONS": "-1"},
		"same ports":    {"EGRESS_PROXY_KEY_FILE": "/key", "EGRESS_PROXY_CONTROL_TOKEN_FILE": "/token", "EGRESS_PROXY_LISTEN": ":9", "EGRESS_PROXY_CONTROL_LISTEN": ":9"},
		"missing token": {"EGRESS_PROXY_KEY_FILE": "/key", "EGRESS_PROXY_CONTROL_TOKEN_FILE": "/none"},
	} {
		if _, _, err := loadConfigFromEnvironment(environment(values), readFile); err == nil {
			t.Errorf("%s accepted", name)
		}
	}
}
