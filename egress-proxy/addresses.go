package main

import (
	"net/netip"
	"strings"
)

// The address policy: a destination is reached only when EVERY address its name resolves to is a public unicast
// address outside the blocked set. Names that never denote a public host are refused before any resolution.

var builtInBlockedPrefixTexts = []string{
	"0.0.0.0/8", "10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8", "169.254.0.0/16", "172.16.0.0/12", "192.0.0.0/24",
	"192.0.2.0/24", "192.168.0.0/16", "198.18.0.0/15", "198.51.100.0/24", "203.0.113.0/24", "224.0.0.0/4",
	"240.0.0.0/4", "255.255.255.255/32",
	// Azure's WireServer (platform metadata and VM provisioning, reachable from every Azure VM on port 80) is a public
	// address by its range, so it is named on its own
	"168.63.129.16/32",
	// ::/96 holds ::, ::1 and the IPv4-compatible addresses; ::ffff:0:0/96 is judged by the embedded IPv4 address;
	// ::ffff:0:0:0/96 the IPv4-translated addresses (SIIT), fec0::/10 the deprecated site-local range, 2001::/23 the
	// IETF protocol assignments with Teredo (2001::/32, which embeds an IPv4 address of any range)
	"::/96", "::1/128", "::ffff:0:0:0/96", "fc00::/7", "fe80::/10", "fec0::/10", "ff00::/8", "2001::/23",
	"2001:db8::/32", "100::/64", "64:ff9b::/96", "64:ff9b:1::/48", "2002::/16",
}

func mustParsePrefixes(texts []string) []netip.Prefix {
	prefixes := make([]netip.Prefix, 0, len(texts))
	for _, text := range texts {
		prefixes = append(prefixes, netip.MustParsePrefix(text))
	}
	return prefixes
}

var builtInBlockedPrefixes = mustParsePrefixes(builtInBlockedPrefixTexts)

// addressPolicy decides which addresses the proxy may connect to.
type addressPolicy struct {
	extraBlockedPrefixes []netip.Prefix
	ownAddresses         []netip.Addr
	// allowAddressForTest lets tests reach their own servers; never set outside tests.
	allowAddressForTest func(netip.Addr) bool
}

// isAddressAllowed reports whether the proxy may connect to the address.
func (policy *addressPolicy) isAddressAllowed(address netip.Addr) bool {
	if !address.IsValid() || address.Zone() != "" {
		return false
	}
	if policy.allowAddressForTest != nil && policy.allowAddressForTest(address) {
		return true
	}
	if address.Is4In6() {
		return policy.isAddressAllowed(address.Unmap())
	}
	for _, prefix := range builtInBlockedPrefixes {
		if prefix.Contains(address) {
			return false
		}
	}
	for _, prefix := range policy.extraBlockedPrefixes {
		if prefix.Contains(address.Unmap()) || prefix.Contains(address) {
			return false
		}
	}
	for _, ownAddress := range policy.ownAddresses {
		if ownAddress.Unmap() == address.Unmap() {
			return false
		}
	}
	return address.IsGlobalUnicast()
}

// normalizeHostName lower-cases a host, drops IPv6 brackets and a trailing dot.
func normalizeHostName(host string) string {
	host = strings.TrimSuffix(strings.TrimPrefix(host, "["), "]")
	return strings.TrimSuffix(strings.ToLower(host), ".")
}

// isRefusedHostName reports names that never denote a public host.
func isRefusedHostName(host string) bool {
	if host == "" || host == "localhost" || !strings.Contains(host, ".") {
		return true
	}
	// `.svc` and `.cluster.local`: Kubernetes Service names (`kubernetes.default.svc`), never a public host
	for _, suffix := range []string{".localhost", ".local", ".internal", ".cluster.local", ".svc"} {
		if strings.HasSuffix(host, suffix) {
			return true
		}
	}
	return false
}

// orderAddressesForConnect returns the IPv4 addresses first, then IPv6, each in the resolver's order.
func orderAddressesForConnect(addresses []netip.Addr) []netip.Addr {
	ordered := make([]netip.Addr, 0, len(addresses))
	for _, address := range addresses {
		if address.Unmap().Is4() {
			ordered = append(ordered, address.Unmap())
		}
	}
	for _, address := range addresses {
		if !address.Unmap().Is4() {
			ordered = append(ordered, address)
		}
	}
	return ordered
}

// absoluteHostName returns the host as a fully qualified name (a trailing dot): the resolver then never appends the
// pod's search domains (`grafana.monitoring` → `grafana.monitoring.svc.cluster.local`). An IP literal stays as it is.
func absoluteHostName(host string) string {
	if _, err := netip.ParseAddr(host); err == nil || host == "" || strings.HasSuffix(host, ".") {
		return host
	}
	return host + "."
}

// isBlockedByPrefixes reports whether an address lies in a built-in or configured blocked range (not counting the
// proxy's own interface addresses, which are refused one by one).
func (policy *addressPolicy) isBlockedByPrefixes(address netip.Addr) bool {
	address = address.Unmap()
	for _, prefix := range builtInBlockedPrefixes {
		if prefix.Contains(address) {
			return true
		}
	}
	for _, prefix := range policy.extraBlockedPrefixes {
		if prefix.Contains(address) {
			return true
		}
	}
	return false
}

// findUnblockedClusterAddresses returns the cluster addresses no blocked range covers: the pod's own addresses (its pod
// network) and the API server's Service address (KUBERNETES_SERVICE_HOST, the Service network). A cluster whose pod or
// Service network lies outside the built-in ranges must name it in EGRESS_PROXY_BLOCKED_CIDRS, else a page reaches
// cluster services on 80 / 443; the start ends instead.
func (policy *addressPolicy) findUnblockedClusterAddresses(ownAddresses []netip.Addr, kubernetesServiceHost string) []string {
	var unblocked []string
	for _, address := range ownAddresses {
		if !policy.isBlockedByPrefixes(address) {
			unblocked = append(unblocked, "pod address "+address.String())
		}
	}
	if host := strings.TrimSpace(kubernetesServiceHost); host != "" {
		address, err := netip.ParseAddr(strings.TrimSuffix(strings.TrimPrefix(host, "["), "]"))
		if err != nil {
			unblocked = append(unblocked, "KUBERNETES_SERVICE_HOST "+host+" (no address)")
		} else if !policy.isBlockedByPrefixes(address) {
			unblocked = append(unblocked, "KUBERNETES_SERVICE_HOST "+address.String())
		}
	}
	return unblocked
}
