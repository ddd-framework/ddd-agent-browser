package main

import (
	"context"
	"sync"
	"time"
)

// Per-tenant budgets: open connections, requests per minute, and bytes per minute as a token bucket shared by all of
// the tenant's connections. The byte budget throttles (copying waits for tokens); the other two refuse with 429.

type tenantBudgetLimits struct {
	BytesPerMinute    int64 `json:"bytesPerMinute"`
	MaxConnections    int   `json:"maxConnections"`
	RequestsPerMinute int   `json:"requestsPerMinute"`
}

type tenantBudget struct {
	mu                 sync.Mutex
	limits             tenantBudgetLimits
	openConnections    int
	requestWindowStart time.Time
	requestsInWindow   int
	byteTokens         float64
	byteTokensAt       time.Time
}

type tenantBudgets struct {
	mu             sync.Mutex
	defaultLimits  tenantBudgetLimits
	limitsByTenant map[string]tenantBudgetLimits
	budgetByTenant map[string]*tenantBudget
	now            func() time.Time
}

func newTenantBudgets(defaultLimits tenantBudgetLimits, limitsByTenant map[string]tenantBudgetLimits, now func() time.Time) *tenantBudgets {
	return &tenantBudgets{defaultLimits: defaultLimits, limitsByTenant: limitsByTenant, budgetByTenant: map[string]*tenantBudget{}, now: now}
}

// budgetOfTenant returns the budget of a tenant, created on first use.
func (budgets *tenantBudgets) budgetOfTenant(tenant string) *tenantBudget {
	budgets.mu.Lock()
	defer budgets.mu.Unlock()
	budget := budgets.budgetByTenant[tenant]
	if budget == nil {
		limits, found := budgets.limitsByTenant[tenant]
		if !found {
			limits = budgets.defaultLimits
		}
		now := budgets.now()
		budget = &tenantBudget{limits: limits, requestWindowStart: now, byteTokens: byteBucketCapacity(limits), byteTokensAt: now}
		budgets.budgetByTenant[tenant] = budget
	}
	return budget
}

// openConnectionsByTenant returns the open connections of every tenant seen so far.
func (budgets *tenantBudgets) openConnectionsByTenant() map[string]int {
	budgets.mu.Lock()
	tenants := make(map[string]*tenantBudget, len(budgets.budgetByTenant))
	for tenant, budget := range budgets.budgetByTenant {
		tenants[tenant] = budget
	}
	budgets.mu.Unlock()
	open := make(map[string]int, len(tenants))
	for tenant, budget := range tenants {
		budget.mu.Lock()
		open[tenant] = budget.openConnections
		budget.mu.Unlock()
	}
	return open
}

func byteRatePerSecond(limits tenantBudgetLimits) float64 {
	return float64(limits.BytesPerMinute) / 60
}

// byteBucketCapacity is one second of the rate (at least one byte).
func byteBucketCapacity(limits tenantBudgetLimits) float64 {
	capacity := byteRatePerSecond(limits)
	if capacity < 1 {
		return 1
	}
	return capacity
}

// allowRequest counts one request in the current minute window; false when the window is full.
func (budget *tenantBudget) allowRequest(now time.Time) bool {
	budget.mu.Lock()
	defer budget.mu.Unlock()
	if now.Sub(budget.requestWindowStart) >= time.Minute {
		budget.requestWindowStart = now
		budget.requestsInWindow = 0
	}
	if budget.requestsInWindow >= budget.limits.RequestsPerMinute {
		return false
	}
	budget.requestsInWindow++
	return true
}

// acquireConnection takes one connection slot; false when the tenant is at its maximum.
func (budget *tenantBudget) acquireConnection() bool {
	budget.mu.Lock()
	defer budget.mu.Unlock()
	if budget.openConnections >= budget.limits.MaxConnections {
		return false
	}
	budget.openConnections++
	return true
}

func (budget *tenantBudget) releaseConnection() {
	budget.mu.Lock()
	defer budget.mu.Unlock()
	if budget.openConnections > 0 {
		budget.openConnections--
	}
}

// waitForBytes takes byteCount tokens and waits while the bucket is in debt (the aggregate rate of all of a tenant's
// connections stays at its budget). Returns the context's error when the connection closes while waiting.
func (budget *tenantBudget) waitForBytes(ctx context.Context, byteCount int, now time.Time) error {
	budget.mu.Lock()
	rate := byteRatePerSecond(budget.limits)
	elapsed := now.Sub(budget.byteTokensAt).Seconds()
	if elapsed > 0 {
		budget.byteTokens += elapsed * rate
		if capacity := byteBucketCapacity(budget.limits); budget.byteTokens > capacity {
			budget.byteTokens = capacity
		}
		budget.byteTokensAt = now
	}
	budget.byteTokens -= float64(byteCount)
	deficit := -budget.byteTokens
	budget.mu.Unlock()
	if deficit <= 0 {
		return nil
	}
	wait := time.Duration(deficit / rate * float64(time.Second))
	timer := time.NewTimer(wait)
	defer timer.Stop()
	select {
	case <-timer.C:
		return nil
	case <-ctx.Done():
		return ctx.Err()
	}
}
