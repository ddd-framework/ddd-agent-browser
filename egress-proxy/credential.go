package main

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"errors"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// A context credential binds one browser context of one tenant to the proxy for a bounded time. The renderer signs it,
// the proxy verifies it without any state: username `v1.<tenant>.<contextId>.<expiresAt>`, password the base64url MAC
// (no padding) of `v1|<tenant>|<contextId>|<expiresAt>` under the signing key. The signing key is derived from the
// shared base key for this one purpose, so the base key itself never signs anything.

const (
	credentialVersion = "v1"
	signingKeyPurpose = "ddd-egress-proxy:context-credential"
)

var (
	tenantPattern    = regexp.MustCompile(`^[a-z0-9][a-z0-9-]{0,62}$`)
	contextIDPattern = regexp.MustCompile(`^[0-9a-f]{32}$`)
	expiresAtPattern = regexp.MustCompile(`^[0-9]{1,12}$`)
)

var (
	errCredentialMissing   = errors.New("credential missing")
	errCredentialMalformed = errors.New("credential malformed")
	errCredentialForged    = errors.New("credential signature wrong")
	errCredentialExpired   = errors.New("credential expired")
	errCredentialTooLong   = errors.New("credential lifetime above the maximum")
)

// contextCredential is a verified credential.
type contextCredential struct {
	tenant    string
	contextID string
	expiresAt int64
}

// deriveSigningKey returns HMAC-SHA256(key = baseKey, message = signingKeyPurpose).
func deriveSigningKey(baseKey []byte) []byte {
	mac := hmac.New(sha256.New, baseKey)
	mac.Write([]byte(signingKeyPurpose))
	return mac.Sum(nil)
}

// computeCredentialMAC returns the raw MAC of one credential.
func computeCredentialMAC(signingKey []byte, tenant, contextID string, expiresAt int64) []byte {
	mac := hmac.New(sha256.New, signingKey)
	mac.Write([]byte(credentialVersion + "|" + tenant + "|" + contextID + "|" + strconv.FormatInt(expiresAt, 10)))
	return mac.Sum(nil)
}

// computeCredentialPassword returns the password the renderer sends for one credential.
func computeCredentialPassword(signingKey []byte, tenant, contextID string, expiresAt int64) string {
	return base64.RawURLEncoding.EncodeToString(computeCredentialMAC(signingKey, tenant, contextID, expiresAt))
}

// buildCredentialUsername returns the username of one credential.
func buildCredentialUsername(tenant, contextID string, expiresAt int64) string {
	return credentialVersion + "." + tenant + "." + contextID + "." + strconv.FormatInt(expiresAt, 10)
}

// buildProxyAuthorizationHeader returns the full header value (used by tests and the self-check).
func buildProxyAuthorizationHeader(signingKey []byte, tenant, contextID string, expiresAt int64) string {
	username := buildCredentialUsername(tenant, contextID, expiresAt)
	password := computeCredentialPassword(signingKey, tenant, contextID, expiresAt)
	return "Basic " + base64.StdEncoding.EncodeToString([]byte(username+":"+password))
}

// credentialVerifier checks credentials statelessly.
type credentialVerifier struct {
	signingKey          []byte
	maxCredentialLength time.Duration
}

// verifyProxyAuthorization parses and checks a Proxy-Authorization header value at the time now.
func (verifier *credentialVerifier) verifyProxyAuthorization(header string, now time.Time) (contextCredential, error) {
	if strings.TrimSpace(header) == "" {
		return contextCredential{}, errCredentialMissing
	}
	scheme, encoded, found := strings.Cut(strings.TrimSpace(header), " ")
	if !found || !strings.EqualFold(scheme, "basic") || len(encoded) > 1024 {
		return contextCredential{}, errCredentialMalformed
	}
	decoded, err := base64.StdEncoding.DecodeString(strings.TrimSpace(encoded))
	if err != nil {
		return contextCredential{}, errCredentialMalformed
	}
	username, password, found := strings.Cut(string(decoded), ":")
	if !found {
		return contextCredential{}, errCredentialMalformed
	}
	parts := strings.Split(username, ".")
	if len(parts) != 4 || parts[0] != credentialVersion || !tenantPattern.MatchString(parts[1]) ||
		!contextIDPattern.MatchString(parts[2]) || !expiresAtPattern.MatchString(parts[3]) {
		return contextCredential{}, errCredentialMalformed
	}
	expiresAt, err := strconv.ParseInt(parts[3], 10, 64)
	if err != nil {
		return contextCredential{}, errCredentialMalformed
	}
	presentedMAC, err := base64.RawURLEncoding.DecodeString(password)
	if err != nil {
		return contextCredential{}, errCredentialMalformed
	}
	expectedMAC := computeCredentialMAC(verifier.signingKey, parts[1], parts[2], expiresAt)
	if !hmac.Equal(presentedMAC, expectedMAC) {
		return contextCredential{}, errCredentialForged
	}
	nowSeconds := now.Unix()
	if nowSeconds > expiresAt {
		return contextCredential{}, errCredentialExpired
	}
	if expiresAt-nowSeconds > int64(verifier.maxCredentialLength/time.Second) {
		return contextCredential{}, errCredentialTooLong
	}
	return contextCredential{tenant: parts[1], contextID: parts[2], expiresAt: expiresAt}, nil
}
