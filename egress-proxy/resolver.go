package main

import (
	"context"
	"errors"
	"net/netip"
	"sync"
	"time"
)

// One DNS cache per tenant: a tenant's lookups never fill or reveal another tenant's cache entries.

const (
	maxCachedHostsPerTenant = 1024
	maxCachedTenants        = 4096
)

var errNoAddresses = errors.New("no addresses")

type resolveFunc func(ctx context.Context, host string) ([]netip.Addr, error)

type cachedResolution struct {
	addresses  []netip.Addr
	failed     bool
	resolvedAt time.Time
}

type tenantResolver struct {
	mu       sync.Mutex
	resolve  resolveFunc
	ttl      time.Duration
	now      func() time.Time
	byTenant map[string]map[string]cachedResolution
}

func newTenantResolver(resolve resolveFunc, ttl time.Duration, now func() time.Time) *tenantResolver {
	return &tenantResolver{resolve: resolve, ttl: ttl, now: now, byTenant: map[string]map[string]cachedResolution{}}
}

// lookupHost resolves a host for a tenant, through the tenant's own cache (negative answers cached too).
func (resolver *tenantResolver) lookupHost(ctx context.Context, tenant, host string) ([]netip.Addr, error) {
	resolver.mu.Lock()
	cache := resolver.byTenant[tenant]
	if entry, found := cache[host]; found && resolver.now().Sub(entry.resolvedAt) < resolver.ttl {
		resolver.mu.Unlock()
		if entry.failed {
			return nil, errNoAddresses
		}
		return entry.addresses, nil
	}
	resolver.mu.Unlock()

	addresses, err := resolver.resolve(ctx, host)
	failed := err != nil || len(addresses) == 0
	if failed && ctx.Err() != nil {
		return nil, errNoAddresses
	}

	resolver.mu.Lock()
	defer resolver.mu.Unlock()
	cache = resolver.byTenant[tenant]
	if cache == nil {
		if len(resolver.byTenant) >= maxCachedTenants {
			for someTenant := range resolver.byTenant {
				delete(resolver.byTenant, someTenant)
				break
			}
		}
		cache = map[string]cachedResolution{}
		resolver.byTenant[tenant] = cache
	}
	if len(cache) >= maxCachedHostsPerTenant {
		for someHost := range cache {
			delete(cache, someHost)
			break
		}
	}
	cache[host] = cachedResolution{addresses: addresses, failed: failed, resolvedAt: resolver.now()}
	if failed {
		return nil, errNoAddresses
	}
	return addresses, nil
}
