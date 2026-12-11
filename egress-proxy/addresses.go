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
	// ::/96 holds ::, ::1 and the IPv4-compatible addresses; ::ffff:0:0/96 is judged by the embedded IPv4 address
	"::/96", "::1/128", "fc00::/7", "fe80::/10", "ff00::/8", "2001:db8::/32", "100::/64", "64:ff9b::/96",
	"64:ff9b:1::/48", "2002::/16",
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
	for _, suffix := range []string{".localhost", ".local", ".internal", ".cluster.local"} {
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
