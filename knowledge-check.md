# Knowledge check 0.12.0

Version: 0.12.0
Since: v0.11.0

## Changelog entries

- **feat(agents): `browserListAssets` answers a small list instead of a long one.** — references/web-tooling.md ›
  "Saving what the page shows" (feature commit; this pass rewrote the bullet and split it in two: what `match` reads,
  the refusal rule, the backtracking refusal, the filter note, the line fields, the URL modes by constant);
  references/web-downloads.md › tool table row `browserListAssets` (stale in the feature commit: "bytes, ref", no
  filters; fixed in this pass); SKILL.md › new "Symptom → where" row (added in this pass); README › tool table
  (feature commit); agent skill `config/app/AI/Skills/Agent/Web/Downloads.md` (feature commit).
  - `match` / `regions`, `BrowserPageAssetsFilter`, `BrowserRendererContract::ASSET_REGIONS`, scan limits
    (`AgentWebAssetsMCPPackage::MAX_FILTER_SCAN_PAGES`, `AgentWebAssetsMCPPackage::FILTER_SCAN_SECONDS`), default
    limits — web-tooling.md.
  - `urls` relative / full / none, data URIs, not-buffered assets keep their address — web-tooling.md, README.
  - Leaner lines — web-tooling.md (line fields), web-downloads.md (tool row).
  - One untrusted passage for the whole list — web-tooling.md.
  - `BrowserRendererContract::MAX_ASSET_PAGE_SIZE`, `buildAssetListText()` / `buildAssetLine()` parameters —
    web-tooling.md (the constant); the new parameters are optional with defaults and change no caller.
  - Shorter guidance (`AgentWebAssetsMCPPackage::LIST_GUIDANCE`) — the text itself; no knowledge quoted the old one.
  - Agent skill `Agent.Web.Downloads` logo recipe — the agent skill file itself (feature commit).

## New symbols

| Symbol | Knowledge |
|---|---|
| `BrowserPageAssetsFilter` (with `BrowserPageAssetsFilter::MAX_PATTERN_LENGTH`) | references/web-tooling.md |
| `BrowserPageAssets::$filterNote` | references/web-tooling.md (added in this pass) |
| `BrowserRendererContract::ASSET_REGIONS`, `BrowserRendererContract::MAX_ASSET_PAGE_SIZE` | references/web-tooling.md |
| `AgentWebAssetsMCPPackage::URL_MODES`, `URL_MODE_RELATIVE`, `URL_MODE_FULL`, `URL_MODE_NONE` | references/web-tooling.md (the three modes added in this pass) |
| `AgentWebAssetsMCPPackage::DEFAULT_LIMIT`, `DEFAULT_FILTERED_LIMIT`, `MAX_FILTER_SCAN_PAGES`, `FILTER_SCAN_SECONDS` | references/web-tooling.md (`DEFAULT_LIMIT` added in this pass) |
| `AgentWebAssetsMCPPackage::MAX_ALT_CHARACTERS`, `MAX_SHOWN_PATH_CHARACTERS`, `MAX_SHOWN_QUERY_CHARACTERS`, `SHORT_TYPES` | references/web-tooling.md (added in this pass) |
| `AgentWebAssetsMCPPackage::buildShownAddress()`, `buildShortType()`, `findOriginOfUrl()` | references/web-tooling.md (the last two added in this pass) |
| `PageAssetsListRequestDto::$match`, `$regions`, `$urls` | left out by `knowledge-check.json` (`*RequestDto`: the tool's generated schema); the fields are named in README and web-tooling.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `e32a75a` since v0.11.0 reviewed against the code and `## Unreleased` by a session that did not
  build it.
- **Developer skill:** the reference bullet existed but said a pattern with `|` or `\` is refused (it is refused only
  when it also does not compile) and named neither the URL mode constants, the line fields nor the backtracking
  refusal; rewritten. The web-downloads.md tool row still listed "bytes, ref" and no filters; fixed. A symptom row
  for `match` refusals, an early-stopped scan and a logo missing from the list added to SKILL.md.
  `metadata.version` 0.12.0.
- **Skill description:** unchanged (1,021 characters, quoted, no `#`); `browserListAssets` is named in it, and the
  feature adds no new routing topic. No new skill.
- **Stale knowledge:** no remaining "bytes", "ref e14", "shown …×…" or "Route: see it" description of the list in the
  README, the skill, its references or the agent skill. `BrowserStorageFactsProviderService::FETCH_ONLY_WHAT_IS_NEEDED_NOTE`
  ("List before you save") still holds. The renderer README is unchanged and correct (the renderer is unchanged).
- **ddd-standards / untrusted input:** no token, link, secret, setting or env variable.
  - (a) `match`: every unescaped `~` is escaped before the pattern is wrapped in `~…~imu`, so no delimiter or
    modifier of the caller's reaches PHP (probed: `logo~e`, `logo~imu`, `a~x`, trailing `\`, `\Q~\E`, NUL); a
    pattern that does not compile is plain text (`preg_quote`) or, with `|` / `\`, a `BadRequestException`.
    Catastrophic patterns (`(a+)+$`, `((a*)*)*b`, `(.*a){20}` over a 5,000-character path) end in
    `BadRequestException` "Backtrack limit exhausted" within milliseconds; inline flags and callouts compile but run
    nothing. The scan is bounded by 5 renderer pages and 30 s.
  - (b) every asset line (address in every mode, alt text flattened to one line, region) sits in one
    `ToolResultUntrustedSegments::wrap()` passage, which neutralises a closing mark inside it (test
    `testEveryLineSitsInOneUntrustedPassageAndAPageCannotCloseIt`). Outside it: the header with the session's page
    address and its origin (as in every session tool of the package and as in 0.11.0), the kinds and counts, the
    caller's own filter; the outcome uses `shortenAddress()`.
  - (c) `relative` strips the origin only when scheme, host and port equal the page's (case-insensitive); a foreign
    host, another scheme or port, `user@evil` forms, a non-http(s) address and an unparsable one stay whole; a
    not-buffered asset is always shown in full. Probed: `https://evil.com\@example.com/a.png` parses in PHP as host
    `example.com` and would be shown as `/a.png`; the renderer emits only `new URL(…).href` addresses
    (renderer/lib/analysis/asset-list.mjs), where the backslash is already normalised, so this does not reach the
    list. Not blocking.
- **Version fields (not changed in this pass, for the release):** `composer.json`, `metadata.version` (set to 0.12.0
  here), `BrowserRendererContract::CONTRACT_VERSION`, renderer/package.json and package-lock.json,
  renderer/deploy/k8s/sessions/kustomization.yaml, web/package.json, web/i18n-keys.json. The renderer is unchanged.

## Trigger questions

- "The agent wants only the logo out of a page with 300 assets; how does it ask `browserListAssets` for just the
  candidates without the whole list?" → `ddd-module-agent-browser-specialist` (references/web-tooling.md › asset
  list: `kinds: [image, svg, icon]`, `match: "logo"`, `regions`, default 20 lines; agent skill `Agent.Web.Downloads`).
- "`browserListAssets` answered `match "(a+)+$" failed on this page (Backtrack limit exhausted)` — a bug?" → same skill
  (SKILL.md › "Symptom → where" row, web-tooling.md: a backtracking pattern ends in a 400 by design).

## Findings of this pass

- No blocking finding.
- Not blocking: `AgentWebAssetsMCPPackage::buildShownAddress()` trusts PHP's `parse_url()`; an address that PHP and
  WHATWG parse to different hosts (a backslash before `@`) would lose its foreign host in `relative` mode. Unreachable
  today (the renderer normalises every address); a guard (`str_contains($url, '\\')` → whole address) would make it
  independent of the renderer.
- Not blocking: the header names `$browserSession->currentUrl` (page-influenced, e.g. via `history.pushState`) outside
  the untrusted passage, as all session tools of the package do; a package-wide question, not of this change.

## Checks

- `vendor/bin/phpunit`: 284 tests OK, 1944 assertions.
- `vendor/bin/ddd-knowledge-check release --since v0.11.0 --dir .` (composer.json version set to 0.12.0 for the run,
  restored after): 22 new symbols (21 of them members of classes the tag had), 19 named, 3 left out with a reason,
  0 not named; consistency 557 symbols and 3 links, 0 findings; OK.
