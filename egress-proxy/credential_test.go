package main

import (
	"encoding/base64"
	"encoding/hex"
	"errors"
	"testing"
	"time"
)

const (
	testBaseKey   = "egress-proxy-test-base-key-0123456789abcdef"
	testContextID = "0123456789abcdef0123456789abcdef"
)

func TestCredentialVectorMatchesTheRendererSide(t *testing.T) {
	signingKey := deriveSigningKey([]byte(testBaseKey))
	if got := hex.EncodeToString(signingKey); got != "9d62fc725b93ec5636dbd2a5525c17cff71a3b05ecc1b3423fb5c89632627abb" {
		t.Fatalf("signing key %s", got)
	}
	if got := computeCredentialPassword(signingKey, "acme-prod", testContextID, 1893456000); got != "eCKtlG3-uJRdfdTcVcT6PAnXDsbPcLYwO8VbVdcd8qY" {
		t.Fatalf("password %s", got)
	}
	if got := buildCredentialUsername("acme-prod", testContextID, 1893456000); got != "v1.acme-prod."+testContextID+".1893456000" {
		t.Fatalf("username %s", got)
	}
}

func TestCredentialVerification(t *testing.T) {
	signingKey := deriveSigningKey([]byte(testBaseKey))
	verifier := &credentialVerifier{signingKey: signingKey, maxCredentialLength: time.Hour}
	now := time.Unix(1_800_000_000, 0)
	valid := buildProxyAuthorizationHeader(signingKey, "acme-prod", testContextID, now.Unix()+600)
	credential, err := verifier.verifyProxyAuthorization(valid, now)
	if err != nil || credential.tenant != "acme-prod" || credential.contextID != testContextID {
		t.Fatalf("valid credential refused: %v %+v", err, credential)
	}

	otherKey := deriveSigningKey([]byte("another-base-key-of-at-least-32-bytes!!"))
	basic := func(text string) string { return "Basic " + base64.StdEncoding.EncodeToString([]byte(text)) }
	cases := map[string]struct {
		header string
		want   error
	}{
		"missing":       {"", errCredentialMissing},
		"other scheme":  {"Bearer abc", errCredentialMalformed},
		"not base64":    {"Basic %%%", errCredentialMalformed},
		"no colon":      {basic("v1.acme-prod." + testContextID + ".1800000600"), errCredentialMalformed},
		"bad tenant":    {basic("v1.Acme." + testContextID + ".1800000600:x"), errCredentialMalformed},
		"bad context":   {basic("v1.acme-prod.XYZ.1800000600:x"), errCredentialMalformed},
		"bad version":   {basic("v2.acme-prod." + testContextID + ".1800000600:x"), errCredentialMalformed},
		"forged":        {buildProxyAuthorizationHeader(otherKey, "acme-prod", testContextID, now.Unix()+600), errCredentialForged},
		"expired":       {buildProxyAuthorizationHeader(signingKey, "acme-prod", testContextID, now.Unix()-1), errCredentialExpired},
		"too long":      {buildProxyAuthorizationHeader(signingKey, "acme-prod", testContextID, now.Unix()+7200), errCredentialTooLong},
		"tenant swap":   {basic("v1.other." + testContextID + ".1800000600:" + computeCredentialPassword(signingKey, "acme-prod", testContextID, now.Unix()+600)), errCredentialForged},
		"expiry raised": {basic("v1.acme-prod." + testContextID + ".1800000700:" + computeCredentialPassword(signingKey, "acme-prod", testContextID, now.Unix()+600)), errCredentialForged},
	}
	for name, testCase := range cases {
		if _, err := verifier.verifyProxyAuthorization(testCase.header, now); !errors.Is(err, testCase.want) {
			t.Errorf("%s: got %v, want %v", name, err, testCase.want)
		}
	}
}
