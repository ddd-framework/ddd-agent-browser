package main

import (
	"encoding/json"
	"fmt"
	"net"
	"net/netip"
	"strconv"
	"strings"
	"time"
)

const (
	minimumBaseKeyBytes      = 32
	minimumControlTokenBytes = 16
)

type environmentLookup func(name string) string
type fileReader func(path string) ([]byte, error)

func readSecretFile(readFile fileReader, variableName, path string, minimumBytes int) ([]byte, error) {
	if strings.TrimSpace(path) == "" {
		return nil, fmt.Errorf("%s is required", variableName)
	}
	content, err := readFile(path)
	if err != nil {
		return nil, fmt.Errorf("%s: the file cannot be read: %v", variableName, err)
	}
	secret := []byte(strings.TrimRight(string(content), "\r\n"))
	if len(secret) < minimumBytes {
		return nil, fmt.Errorf("%s: the secret must have at least %d bytes, it has %d", variableName, minimumBytes, len(secret))
	}
	return secret, nil
}

func positiveIntegerFromEnvironment(lookup environmentLookup, name string, fallback int64) (int64, error) {
	raw := strings.TrimSpace(lookup(name))
	if raw == "" {
		return fallback, nil
	}
	value, err := strconv.ParseInt(raw, 10, 64)
	if err != nil || value <= 0 {
		return 0, fmt.Errorf("%s must be a whole number above 0, not %q", name, raw)
	}
	return value, nil
}

// parseBlockedAddressList parses a comma-separated list of CIDRs and single addresses.
func parseBlockedAddressList(raw string) ([]netip.Prefix, error) {
	var prefixes []netip.Prefix
	for _, entry := range strings.Split(raw, ",") {
		entry = strings.TrimSpace(entry)
		if entry == "" {
			continue
		}
		if strings.Contains(entry, "/") {
			prefix, err := netip.ParsePrefix(entry)
			if err != nil {
				return nil, fmt.Errorf("EGRESS_PROXY_BLOCKED_CIDRS: %q is no CIDR", entry)
			}
			prefixes = append(prefixes, prefix.Masked())
			continue
		}
		address, err := netip.ParseAddr(entry)
		if err != nil {
			return nil, fmt.Errorf("EGRESS_PROXY_BLOCKED_CIDRS: %q is no address", entry)
		}
		prefixes = append(prefixes, netip.PrefixFrom(address.Unmap(), address.Unmap().BitLen()))
	}
	return prefixes, nil
}

type optionalBudgetLimits struct {
	BytesPerMinute    *int64 `json:"bytesPerMinute"`
	MaxConnections    *int   `json:"maxConnections"`
	RequestsPerMinute *int   `json:"requestsPerMinute"`
}

type budgetsFile struct {
	Tenants map[string]optionalBudgetLimits `json:"tenants"`
}

// parseBudgetsFile reads per-tenant budgets; keys left out take the defaults, a value at or below 0 is an error.
func parseBudgetsFile(content []byte, defaults tenantBudgetLimits) (map[string]tenantBudgetLimits, error) {
	var parsed budgetsFile
	decoder := json.NewDecoder(strings.NewReader(string(content)))
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(&parsed); err != nil {
		return nil, fmt.Errorf("EGRESS_PROXY_TENANT_BUDGETS_FILE: %v", err)
	}
	limitsByTenant := map[string]tenantBudgetLimits{}
	for tenant, optional := range parsed.Tenants {
		if !tenantPattern.MatchString(tenant) {
			return nil, fmt.Errorf("EGRESS_PROXY_TENANT_BUDGETS_FILE: %q is no tenant name", tenant)
		}
		limits := defaults
		if optional.BytesPerMinute != nil {
			if *optional.BytesPerMinute <= 0 {
				return nil, fmt.Errorf("EGRESS_PROXY_TENANT_BUDGETS_FILE: %s bytesPerMinute must be above 0", tenant)
			}
			limits.BytesPerMinute = *optional.BytesPerMinute
		}
		if optional.MaxConnections != nil {
			if *optional.MaxConnections <= 0 {
				return nil, fmt.Errorf("EGRESS_PROXY_TENANT_BUDGETS_FILE: %s maxConnections must be above 0", tenant)
			}
			limits.MaxConnections = *optional.MaxConnections
		}
		if optional.RequestsPerMinute != nil {
			if *optional.RequestsPerMinute <= 0 {
				return nil, fmt.Errorf("EGRESS_PROXY_TENANT_BUDGETS_FILE: %s requestsPerMinute must be above 0", tenant)
			}
			limits.RequestsPerMinute = *optional.RequestsPerMinute
		}
		limitsByTenant[tenant] = limits
	}
	return limitsByTenant, nil
}

// findOwnAddresses returns the addresses of this host's interfaces (the proxy never connects to itself).
func findOwnAddresses() []netip.Addr {
	interfaceAddresses, err := net.InterfaceAddrs()
	if err != nil {
		return nil
	}
	var own []netip.Addr
	for _, interfaceAddress := range interfaceAddresses {
		if prefix, err := netip.ParsePrefix(interfaceAddress.String()); err == nil {
			own = append(own, prefix.Addr().Unmap())
		}
	}
	return own
}

// listenSettings are the two listen addresses.
type listenSettings struct {
	proxyListenAddress   string
	controlListenAddress string
}

// loadConfigFromEnvironment builds the production config; any invalid value is an error (the start ends).
func loadConfigFromEnvironment(lookup environmentLookup, readFile fileReader) (Config, listenSettings, error) {
	listen := listenSettings{proxyListenAddress: ":3128", controlListenAddress: ":3129"}
	if value := strings.TrimSpace(lookup("EGRESS_PROXY_LISTEN")); value != "" {
		listen.proxyListenAddress = value
	}
	if value := strings.TrimSpace(lookup("EGRESS_PROXY_CONTROL_LISTEN")); value != "" {
		listen.controlListenAddress = value
	}
	for name, address := range map[string]string{"EGRESS_PROXY_LISTEN": listen.proxyListenAddress, "EGRESS_PROXY_CONTROL_LISTEN": listen.controlListenAddress} {
		if _, port, err := net.SplitHostPort(address); err != nil || port == "" {
			return Config{}, listen, fmt.Errorf("%s must be host:port or :port, not %q", name, address)
		}
	}
	if listen.proxyListenAddress == listen.controlListenAddress {
		return Config{}, listen, fmt.Errorf("EGRESS_PROXY_LISTEN and EGRESS_PROXY_CONTROL_LISTEN must differ")
	}
	baseKey, err := readSecretFile(readFile, "EGRESS_PROXY_KEY_FILE", lookup("EGRESS_PROXY_KEY_FILE"), minimumBaseKeyBytes)
	if err != nil {
		return Config{}, listen, err
	}
	controlToken, err := readSecretFile(readFile, "EGRESS_PROXY_CONTROL_TOKEN_FILE", lookup("EGRESS_PROXY_CONTROL_TOKEN_FILE"), minimumControlTokenBytes)
	if err != nil {
		return Config{}, listen, err
	}
	extraBlocked, err := parseBlockedAddressList(lookup("EGRESS_PROXY_BLOCKED_CIDRS"))
	if err != nil {
		return Config{}, listen, err
	}
	bytesPerMinute, err := positiveIntegerFromEnvironment(lookup, "EGRESS_PROXY_TENANT_BYTES_PER_MINUTE", 1073741824)
	if err != nil {
		return Config{}, listen, err
	}
	maxConnections, err := positiveIntegerFromEnvironment(lookup, "EGRESS_PROXY_TENANT_MAX_CONNECTIONS", 256)
	if err != nil {
		return Config{}, listen, err
	}
	requestsPerMinute, err := positiveIntegerFromEnvironment(lookup, "EGRESS_PROXY_TENANT_REQUESTS_PER_MINUTE", 6000)
	if err != nil {
		return Config{}, listen, err
	}
	dnsCacheSeconds, err := positiveIntegerFromEnvironment(lookup, "EGRESS_PROXY_DNS_CACHE_SECONDS", 30)
	if err != nil {
		return Config{}, listen, err
	}
	refusalQuantumMilliseconds, err := positiveIntegerFromEnvironment(lookup, "EGRESS_PROXY_REFUSAL_QUANTUM_MS", 250)
	if err != nil {
		return Config{}, listen, err
	}
	maxCredentialSeconds, err := positiveIntegerFromEnvironment(lookup, "EGRESS_PROXY_MAX_CREDENTIAL_SECONDS", 86400)
	if err != nil {
		return Config{}, listen, err
	}
	defaults := tenantBudgetLimits{BytesPerMinute: bytesPerMinute, MaxConnections: int(maxConnections), RequestsPerMinute: int(requestsPerMinute)}
	limitsByTenant := map[string]tenantBudgetLimits{}
	if path := strings.TrimSpace(lookup("EGRESS_PROXY_TENANT_BUDGETS_FILE")); path != "" {
		content, err := readFile(path)
		if err != nil {
			return Config{}, listen, fmt.Errorf("EGRESS_PROXY_TENANT_BUDGETS_FILE: the file cannot be read: %v", err)
		}
		if limitsByTenant, err = parseBudgetsFile(content, defaults); err != nil {
			return Config{}, listen, err
		}
	}
	return Config{
		SigningKey:            deriveSigningKey(baseKey),
		ControlToken:          controlToken,
		ExtraBlockedPrefixes:  extraBlocked,
		DefaultBudgetLimits:   defaults,
		BudgetLimitsByTenant:  limitsByTenant,
		DNSCacheTTL:           time.Duration(dnsCacheSeconds) * time.Second,
		RefusalQuantum:        time.Duration(refusalQuantumMilliseconds) * time.Millisecond,
		MaxCredentialLifetime: time.Duration(maxCredentialSeconds) * time.Second,
	}, listen, nil
}
