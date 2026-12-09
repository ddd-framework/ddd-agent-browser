# Knowledge check 0.10.6

Version: 0.10.6
Since: v0.10.5

## Changelog entries

- fix(renderer): the guarded fetch verifies TLS certificates. `fetchFile` / `saveWebFile`, the guarded fetch of a click-navigated file (inline PDF), logo pictures and assets connected with `rejectUnauthorized: false` and so accepted any certificate. Every hop now verifies the server's certificate like a browser; a server whose certificate is expired, self-signed, has an incomplete chain or names another host is refused `TLS_INVALID` with its cause (`tls CERT_HAS_EXPIRED …`; renderer `CERTIFICATE_ERROR_CODES`, `isCertificateError()`). No switch and no fallback without the check. PHP: `BrowserRendererContract::REASON_TLS_INVALID` with its tool sentence; a click download names it as refusal reason `TLS_INVALID`. — renderer/README.md › `POST /browser/fetch` (**TLS.** paragraph: every hop verified, `TLS_INVALID` with `cause`, `CERTIFICATE_ERROR_CODES` / `isCertificateError()`, no switch, scope incl. click-navigated files, logo pictures, assets, and what is not covered) and › Click downloads (refusal reason `TLS_INVALID`); references/web-downloads.md › Size cap and fetch failures (`BrowserRendererContract::REASON_TLS_INVALID`, `TLS_INVALID` carries `BrowserFetchedFile::$cause`) and › Troubleshooting (row `TLS_INVALID: tls <code> …`); SKILL.md › Troubleshooting (download row names `TLS_INVALID`); the tool sentence in `BrowserAgentAnswersService::buildRefusalText()`.

## New symbols

- `BrowserRendererContract::REASON_TLS_INVALID` — references/web-downloads.md › Size cap and fetch failures.
- renderer `CERTIFICATE_ERROR_CODES`, `isCertificateError()` (exports of `renderer/lib/fetch.mjs`, the renderer is no
  npm package) — renderer/README.md › `POST /browser/fetch` › TLS.

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `9dca370` since v0.10.5 reviewed against the code and the standards (`ddd-standards`,
  `ddd-untrusted-input-specialist`). Renderer `node --test test/fetch.test.mjs test/downloads.test.mjs` 24 of 24;
  phpunit 254 tests green. `ddd-knowledge-check release --since v0.10.5` green (below).
- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` — the `description` now
  routes "a file fails TLS_INVALID (certificate)" (1,021 characters, within 1,024; no '#'); its Troubleshooting row for
  download jobs names `TLS_INVALID`; reference `web-downloads.md` (fetch failures, troubleshooting).
- References and READMEs updated: renderer/README.md (TLS paragraph, click-download refusal reasons, cause of a
  failure); references/web-downloads.md; CHANGELOG.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here):
  - `renderer/lib/fetch.mjs` comment of `hopRequestOptions` still said "no cert check" → "the server certificate
    verified".
  - `renderer/server.mjs` docblock of `handleFetch`: "FETCH_FAILED and TIMEOUT carry `cause`" → with `TLS_INVALID`.
  - `BrowserFetchedFile::$cause` and the `BrowserFetchFailureCause` class docblock: the outcomes with a cause now name
    `TLS_INVALID`.
  - references/web-downloads.md, `FETCH_FAILED` troubleshooting row: phase `tls` is a broken handshake; a certificate
    that does not verify is `TLS_INVALID`.
  - Lists checked and left as they are: `BrowserFetchedFile::$reason` and README.md › click downloads /
    `buildRefusalText()` lists end in "…" (not complete); README.md › session reasons list is the session acts'
    reasons, which never yield `TLS_INVALID` (page loads run with `ignoreHTTPSErrors`). No symbol renamed or removed;
    no other package links the changed sections.
- Standards: no own variant of a concern with a standard. The SSRF guard (public-only lookup, per-hop address check,
  hop limit, byte cap) is unchanged; the certificate check is fixed — no setting, env variable or host switch to turn
  it off, no fallback without the check.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "saveWebFile of a supplier's price list fails with `TLS_INVALID: tls CERT_HAS_EXPIRED` — can we switch the
     certificate check off for that host?" → `ddd-module-agent-browser-specialist` (description: "a file fails
     TLS_INVALID (certificate)") → references/web-downloads.md › Troubleshooting (`TLS_INVALID` row: no switch, tell
     the owner) and renderer/README.md › TLS.
  2. "A click download of a PDF the click opened answers refused `TLS_INVALID` — what does that mean?" →
     `ddd-module-agent-browser-specialist` → renderer/README.md › Click downloads (refusal reasons) and › TLS.

## Findings of this pass

1. Not blocking, for the owner: the certificate check covers the renderer's guarded fetch only. Pages the browser loads
   (renders, sessions) and a click download Chrome takes itself still run with `ignoreHTTPSErrors: true`
   (`renderer/lib/renderer.mjs`, `renderer/lib/session/session.mjs`), so a file reached by a click on a site with a
   broken certificate is downloaded, while the same file by `saveWebFile` is refused `TLS_INVALID`. Documented as the
   current scope in renderer/README.md › TLS; whether the browser contexts should verify too is a design decision.
