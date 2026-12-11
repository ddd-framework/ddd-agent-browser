package main

import (
	"io"
	"sync"
	"time"
)

// connectionRegistry holds every open connection (client side and upstream side) of each context, so a revocation
// closes them at once.
type connectionRegistry struct {
	mu        sync.Mutex
	byContext map[string]map[io.Closer]struct{}
}

func newConnectionRegistry() *connectionRegistry {
	return &connectionRegistry{byContext: map[string]map[io.Closer]struct{}{}}
}

func (registry *connectionRegistry) registerConnection(contextID string, connection io.Closer) {
	registry.mu.Lock()
	defer registry.mu.Unlock()
	connections := registry.byContext[contextID]
	if connections == nil {
		connections = map[io.Closer]struct{}{}
		registry.byContext[contextID] = connections
	}
	connections[connection] = struct{}{}
}

func (registry *connectionRegistry) unregisterConnection(contextID string, connection io.Closer) {
	registry.mu.Lock()
	defer registry.mu.Unlock()
	connections := registry.byContext[contextID]
	delete(connections, connection)
	if len(connections) == 0 {
		delete(registry.byContext, contextID)
	}
}

// closeConnectionsOfContext closes and forgets every connection of a context; returns how many.
func (registry *connectionRegistry) closeConnectionsOfContext(contextID string) int {
	registry.mu.Lock()
	connections := registry.byContext[contextID]
	delete(registry.byContext, contextID)
	registry.mu.Unlock()
	for connection := range connections {
		_ = connection.Close()
	}
	return len(connections)
}

// revocationList holds revoked contexts until their credential would have expired anyway.
type revocationList struct {
	mu                 sync.Mutex
	expiresAtByContext map[string]int64
}

func newRevocationList() *revocationList {
	return &revocationList{expiresAtByContext: map[string]int64{}}
}

func (revocations *revocationList) revokeContext(contextID string, expiresAt int64) {
	revocations.mu.Lock()
	defer revocations.mu.Unlock()
	revocations.expiresAtByContext[contextID] = expiresAt
}

func (revocations *revocationList) isContextRevoked(contextID string) bool {
	revocations.mu.Lock()
	defer revocations.mu.Unlock()
	_, revoked := revocations.expiresAtByContext[contextID]
	return revoked
}

func (revocations *revocationList) sweepExpiredRevocations(now time.Time) {
	revocations.mu.Lock()
	defer revocations.mu.Unlock()
	for contextID, expiresAt := range revocations.expiresAtByContext {
		if now.Unix() > expiresAt {
			delete(revocations.expiresAtByContext, contextID)
		}
	}
}

func (revocations *revocationList) countRevocations() int {
	revocations.mu.Lock()
	defer revocations.mu.Unlock()
	return len(revocations.expiresAtByContext)
}
