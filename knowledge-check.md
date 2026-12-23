# Knowledge check 1.3.0

Version: 1.3.0
Since: v1.2.2

## Changelog entries

- **feat(renderer, pages): a window value and the image of one load, and the backend's own pages on non-public hosts.** A host's backend renders its own draft preview, reads a measurement the page writes into a window property and gets the full-page image of the same load. Additive: no field changes meaning, an older renderer ignores the new fields. - Renderer, stateless route: `readWindowValue` (ONE property name: an identifier of at most 64 characters, no dots, brackets or code; reserved names refused, 400), `readWindowValueTimeoutMs`, `readWindowValueMaxBytes` (never above `RENDER_WINDOW_VALUE_TIMEOUT_MS`, 10 s, ceiling 30 s, and `RENDER_WINDOW_VALUE_MAX_BYTES`, 256 KiB, ceiling 1 MiB). The answer carries `windowValue {name, reason, json, bytes, waitedMs}` — reasons `OK`, `WINDOW_VALUE_NOT_SET`, `WINDOW_VALUE_TOO_LARGE`, `WINDOW_VALUE_NOT_SERIALIZABLE`, `WINDOW_VALUE_TIMEOUT`; the image comes either way — and `viewport {innerWidth, innerHeight, clientWidth, devicePixelRatio}` of the capture (desktop: `innerWidth` is exactly the requested width, tested at 1440 and 390 px; density 1 = 1x). `RENDER_SCREENSHOT_MAX_HEIGHT` is capped at 30,000; a 10,000 px page fits the default 20,000. `/healthz` features `windowValue` and, while configured, `ownPageHosts`; `limits` name `screenshotMaxHeight`, `windowValueTimeoutMs`, `windowValueMaxBytes`. - Renderer, own pages: `ownPageToken` opens ONE non-public host when the deployment's `RENDER_OWN_PAGE_HOSTS` names it and the token (a `JWTPayload` purpose token `agentbrowser.own-page` of the backend, claim `url` = the request URL, ≤ 900 s) verifies with `RENDER_OWN_PAGE_TOKEN_KEY(_FILE)`, the purpose's derived key. The host's addresses are pinned at the start of the render (loopback, link-local and metadata never), the main document stays on the host (`REDIRECT_BLOCKED`), Chrome only. Refusal `OWN_PAGE_REFUSED` with `refusal`. With the egress proxy the context reaches that host directly. - PHP: `BrowserRendererService::renderOwnPage(BrowserOwnPageRenderRequest)` → `BrowserPageScreenshot` with `windowValueJson`, `windowValueReason`, `viewportInnerWidth`, `devicePixelRatio`, `getWindowValue()`; never cached. Setting `AI.Browser.renderer.backendAllowedPrivateHosts` (default `[]`, exact hosts) honoured only there; `ownPageTimeoutSeconds` (90). `getStatelessFeatures()` / `hasStatelessFeature()`; `ArgusBrowserPageScreenshot` sends `maxPageHeight`, `readWindowValue…` and `ownPageToken` only when set. Contract constants `FEATURE_WINDOW_VALUE`, `FEATURE_OWN_PAGE_HOSTS`, the `REASON_WINDOW_VALUE_*` and `REASON_OWN_PAGE_REFUSED`, `OWN_PAGE_TOKEN_PURPOSE`, `isValidWindowValueName()`; `BrowserPageScreenshot::REASON_FEATURE_UNAVAILABLE`. Sessions, page tools, downloads and every URL of a conversation, a tool or a model keep refusing these hosts. - **Host steps (only to use own pages):** list the hosts in `AI.Browser.renderer.backendAllowedPrivateHosts` and in the stateless renderer's `RENDER_OWN_PAGE_HOSTS`; mount the derived key (renderer/README.md › "Screenshot" › Own pages: `openssl dgst -sha256 -hmac "$APP_SECURITY_JWT_SIGNING_KEY"` over `ddd-jwt-purpose:agentbrowser.own-page`) as `RENDER_OWN_PAGE_TOKEN_KEY_FILE`; allow the renderer pods' egress to the host's address and port in the NetworkPolicy. Deploy the renderer image first, then the PHP release. No schema change. — skill `ddd-module-agent-browser-specialist` (row "Own pages (host code)", security rule 2), README.md › "Own pages on non-public hosts" (network rule, deploy order), renderer/README.md › "Security fences" › Own pages and "Screenshot" › Window value / Own pages (token, derived key, `RENDER_OWN_PAGE_HOSTS`, refusals), "Environment" (`RENDER_OWN_PAGE_*`, `RENDER_WINDOW_VALUE_*`, `RENDER_SCREENSHOT_MAX_HEIGHT`), AGENTS.md security rule

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `ArgusBrowserPageScreenshot::$maxPageHeight` | src/Domain/AI/Repo/Argus/Browser/Pages/ArgusBrowserPageScreenshot.php | README.md |
| `ArgusBrowserPageScreenshot::$readWindowValue` | src/Domain/AI/Repo/Argus/Browser/Pages/ArgusBrowserPageScreenshot.php | README.md |
| `ArgusBrowserPageScreenshot::$readWindowValueMaxBytes` | src/Domain/AI/Repo/Argus/Browser/Pages/ArgusBrowserPageScreenshot.php | README.md |
| `ArgusBrowserPageScreenshot::$readWindowValueTimeoutMilliseconds` | src/Domain/AI/Repo/Argus/Browser/Pages/ArgusBrowserPageScreenshot.php | README.md |
| `ArgusBrowserPageScreenshot::hasOwnPageToken()` | src/Domain/AI/Repo/Argus/Browser/Pages/ArgusBrowserPageScreenshot.php | README.md |
| `ArgusBrowserPageScreenshot::setOwnPageToken()` | src/Domain/AI/Repo/Argus/Browser/Pages/ArgusBrowserPageScreenshot.php | README.md |
| `BrowserOwnPageRenderRequest` | src/Domain/AI/Entities/Browser/Pages/BrowserOwnPageRenderRequest.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserPageScreenshot::$devicePixelRatio` | src/Domain/AI/Entities/Browser/Pages/BrowserPageScreenshot.php | README.md |
| `BrowserPageScreenshot::$viewportInnerWidth` | src/Domain/AI/Entities/Browser/Pages/BrowserPageScreenshot.php | README.md |
| `BrowserPageScreenshot::$windowValueJson` | src/Domain/AI/Entities/Browser/Pages/BrowserPageScreenshot.php | README.md |
| `BrowserPageScreenshot::$windowValueReason` | src/Domain/AI/Entities/Browser/Pages/BrowserPageScreenshot.php | README.md |
| `BrowserPageScreenshot::REASON_FEATURE_UNAVAILABLE` | src/Domain/AI/Entities/Browser/Pages/BrowserPageScreenshot.php | README.md |
| `BrowserPageScreenshot::WINDOW_VALUE_MAX_DEPTH` | src/Domain/AI/Entities/Browser/Pages/BrowserPageScreenshot.php | README.md |
| `BrowserPageScreenshot::getWindowValue()` | src/Domain/AI/Entities/Browser/Pages/BrowserPageScreenshot.php | README.md |
| `BrowserRendererContract::FEATURE_OWN_PAGE_HOSTS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::FEATURE_WINDOW_VALUE` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::OWN_PAGE_TOKEN_PURPOSE` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::OWN_PAGE_TOKEN_SECONDS` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::REASON_OWN_PAGE_REFUSED` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::REASON_WINDOW_VALUE_NOT_SERIALIZABLE` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::REASON_WINDOW_VALUE_NOT_SET` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::REASON_WINDOW_VALUE_TIMEOUT` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::REASON_WINDOW_VALUE_TOO_LARGE` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::RESERVED_WINDOW_VALUE_NAMES` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::WINDOW_VALUE_NAME_MAX_LENGTH` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::WINDOW_VALUE_NAME_PATTERN` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | README.md |
| `BrowserRendererContract::isValidWindowValueName()` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |
| `BrowserRendererService::DEFAULT_OWN_PAGE_TIMEOUT_SECONDS` | src/Domain/AI/Services/Browser/BrowserRendererService.php | README.md |
| `BrowserRendererService::SETTING_BACKEND_ALLOWED_PRIVATE_HOSTS` | src/Domain/AI/Services/Browser/BrowserRendererService.php | README.md |
| `BrowserRendererService::SETTING_OWN_PAGE_TIMEOUT_SECONDS` | src/Domain/AI/Services/Browser/BrowserRendererService.php | README.md |
| `BrowserRendererService::getBackendAllowedPrivateHosts()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | README.md |
| `BrowserRendererService::getStatelessFeatures()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | README.md |
| `BrowserRendererService::hasStatelessFeature()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | README.md |
| `BrowserRendererService::isBackendAllowedPrivateHost()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | README.md |
| `BrowserRendererService::renderOwnPage()` | src/Domain/AI/Services/Browser/BrowserRendererService.php | .claude/skills/ddd-module-agent-browser-specialist/SKILL.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` updated — new table row
  "Own pages (host code)" and security rule 2 (the one exception, never a model URL); description now names
  `own pages (renderOwnPage)` and the triggers "a draft on an internal host", "a window value" (1021 characters; the
  trigger "a host writes the sink" was folded into `BrowserFileSink` of "Covers" to stay under 1,024). No new skill.
- References and READMEs updated: README.md › "Own pages on non-public hosts" (PHP API, setting
  `AI.Browser.renderer.backendAllowedPrivateHosts`, network rule — added in this pass: the egress rule is the pod's, so
  own pages only behind the egress proxy or on their own stateless deployment, never `RENDER_ROLE=all`; deploy order
  renderer first); renderer/README.md › "Security fences" (own pages exception), "Screenshot" (window value, own pages,
  derived key command, key rotation; added in this pass: the pod-wide reach of the egress rule), "Features", "Limits",
  "Environment"; AGENTS.md security rule; CHANGELOG `## Unreleased` with host steps and deploy order.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none renamed or
  removed. Checked against `ddd-standards`: the token is a Core `JWTPayload` purpose token (no own HMAC format, no
  secret per feature); the renderer holds only the derived key of purpose `agentbrowser.own-page`
  (`hash_hmac('sha256', 'ddd-jwt-purpose:' . $purpose, APP_SECURITY_JWT_SIGNING_KEY, true)`, matched byte for byte by
  the documented `openssl dgst -hmac` command and the 64-hex check). The renderer README sentence "the NetworkPolicy
  (80 / 443, public ranges) fences WebSockets" no longer holds on an own-page pod without the egress proxy: qualified
  by the added paragraph.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Our backend renders a draft preview on `preview.internal` and needs the screenshot plus a measurement the page
    writes into `window.pageMetrics` — how?" → `ddd-module-agent-browser-specialist` (row "Own pages (host code)",
    README › "Own pages on non-public hosts").
  - "The renderer answers `OWN_PAGE_REFUSED` / `renderOwnPage()` returns `FEATURE_UNAVAILABLE` — what is missing?" →
    `ddd-module-agent-browser-specialist` (renderer/README.md › "Screenshot" › Own pages: `RENDER_OWN_PAGE_HOSTS`,
    `RENDER_OWN_PAGE_TOKEN_KEY_FILE`, `/healthz` features).
  - "How do I compute `RENDER_OWN_PAGE_TOKEN_KEY` from our JWT signing key?" → `ddd-module-agent-browser-specialist`
    (renderer/README.md › Own pages, derived key); the purpose-token rule itself → `ddd-standards`.
  - "`windowValue.reason` is `WINDOW_VALUE_TOO_LARGE` / `NOT_SET`" → `ddd-module-agent-browser-specialist`
    (renderer/README.md › Window value, `RENDER_WINDOW_VALUE_*`).
