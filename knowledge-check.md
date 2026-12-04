# Knowledge check 0.7.4

Version: 0.7.4
Since: v0.7.3

## Changelog entries

- feat: headers of a gateway in front of the renderer: `AI.Browser.renderer.extraHeaders` / env
  `AGENT_BROWSER_RENDERER_EXTRA_HEADERS` (JSON object), sent with every renderer call (session actions, page
  screenshots, the streamed file fetch, the health probe); the package's own headers win on a clash
  (`BrowserRendererService::getExtraHeaders()`); new optional last argument of `ArgusBrowserSessionAnswer::call()`,
  `ArgusBrowserRendererHealth::probe()`, `ArgusBrowserPageScreenshot::prepareCall()`; a copied `renderer.php` adds
  `extraHeaders` / `extraHeadersEnv`; an overriding `buildRequestHeaders()` adds `$this->extraHeaders`. — skill
  `ddd-module-agent-browser-specialist`: SKILL.md › Config / env row (env, `getExtraHeaders()`, the override rule) and
  description trigger "the renderer … sits behind a gateway"; README.md › Install step 2 (env, JSON shape, every call,
  config key), › Customising the renderer call (hook table row `buildRequestHeaders()`: default includes the gateway
  headers, an override keeps `+ $this->extraHeaders`; the example's note that it drops them on purpose), › Renderer
  contract › Caller classes (PHP sends the gateway headers on every call); `config/app/AI/Browser/renderer.php`
  (commented keys). The new optional arguments and the config-copy step are in CHANGELOG.md only (call sites inside
  the package; an upgrade note, not standing knowledge).

## New symbols

None: no public symbol is new since v0.7.3 (report: 0 new symbols). The new public method
`BrowserRendererService::getExtraHeaders()` of an existing class is named in SKILL.md and README.md.

## Knowledge pass (a fresh session, not the one that built the change)

- Checked by: a fresh session that did not build the change; read `git diff v0.7.3..HEAD` (`BrowserRendererService`,
  `ArgusBrowserSessionAnswer`, `ArgusBrowserRendererHealth`, `ArgusBrowserPageScreenshot`, `renderer.php`,
  `BrowserRendererExtraHeadersTest`) and checked the SKILL.md and README statements against it.
- Skills new or updated, their `description` triggers: no new skill. `ddd-module-agent-browser-specialist`
  description gained the trigger "the renderer image must match or sits behind a gateway" (1022 chars, no `#`; two
  parentheticals shortened to make room). Body: Config / env row (by the builder); this pass fixed the namespace of the
  page screenshot call (`Repo\Argus\Browser\Pages\…`).
- References and READMEs updated: README.md › Install step 2 (by the builder); this pass: › Customising the renderer
  call (hook table default and override rule for `buildRequestHeaders()`, note on the example), › Renderer contract ›
  Caller classes. `references/web-downloads.md` needs no change (the streamed fetch's headers are not described
  there); `renderer/README.md` unchanged (the renderer is not changed); `web/README.md` unchanged (no web change).
- Stale knowledge removed: README hook table said the default headers are "JSON + `X-Render-Token`" only — now
  includes the gateway headers; SKILL.md named the page screenshot class under `Repo\Argus\Pages\` (wrong namespace,
  older than this release).
- Finding of this pass, fixed before the tag: the session and screenshot calls merged the gateway headers with `+`
  (exact-case only); they now use `BrowserRendererService::addExtraHeaders()`, so a package header wins in any case, as in
  the streamed file fetch. The health probe sends the gateway headers alone (it has no own headers).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "Our renderer sits behind an API gateway that wants an `X-Gateway-Token` header — how do I configure that?" →
     `ddd-module-agent-browser-specialist` (description: "the renderer … sits behind a gateway"); answer in SKILL.md ›
     Config / env and README › Install step 2 (`AGENT_BROWSER_RENDERER_EXTRA_HEADERS`, `extraHeaders`).
  2. "My subclass of `ArgusBrowserPageScreenshot` overrides `buildRequestHeaders()` and the gateway now answers 401 —
     why?" → same skill (description: "override ArgusBrowserPageScreenshot"); SKILL.md › Config / env and README ›
     Customising the renderer call (keep `+ $this->extraHeaders`).
