# Knowledge check 1.0.0

Version: 1.0.0
Since: v0.13.0

## Changelog entries

- **BREAKING: env variables renamed, no fallback** (`AGENT_BROWSER_RENDERER_ENDPOINT` → `AI_BROWSER_RENDERER_URL`,
  `…_SESSION_ENDPOINT` → `AI_BROWSER_RENDERER_SESSION_URL`, `…_TOKEN` → `AI_BROWSER_RENDERER_TOKEN`, `…_EXTRA_HEADERS`
  → `AI_BROWSER_RENDERER_EXTRA_HEADERS`). Taught by: CHANGELOG `## Unreleased` (table and host steps), `renames.json`
  (four `envVar` entries, version 1.0.0, consumed by `vendor/bin/ddd-renames`), README › Install step 2 and
  "Renderer contract" › caller classes, SKILL.md › "Config / env" row, the comments in
  `config/app/AI/Browser/renderer.php`, the k8s comment in `renderer/deploy/k8s/sessions/service.yaml`, the admin
  card text (`BrowserRendererCard`, i18n key and hint renamed together; `npm run i18n:check` passes).
- **Config keys `endpointEnv`, `sessionEndpointEnv`, `tokenEnv`, `extraHeadersEnv` keep their names, defaults are the
  new names**: `config/app/AI/Browser/renderer.php` (comment per key) and README Install step 2 ("A host that keeps
  other env names overrides the `*Env` keys").
- **Requires ddd 4.0, ddd-argus 2.0, ddd-agents 1.0**: CHANGELOG; README › Install step 1 and the SKILL.md host
  checklist named ddd-agents ≥ 0.46 only — updated in this pass.
- **Renderer keeps `RENDER_*` / `RENDER_TOKENS_<CLASS>`, image needs no change for the rename**: renderer/README.md
  env table (unchanged, still correct); `renames.json` note on the token entry.
- **Test bootstrap no longer sets `LAZYLOAD_DEFAULT_REPO_TYPE`** (Core 4.0 setting `Base.LazyLoad.defaultRepoType`):
  comment in `tests/bootstrap.php`; no knowledge outside tests needed.

## New symbols

None since v0.13.0 (`ddd-knowledge-check`: 0 new symbols).

## Trigger questions

| Question | Skill picked |
|---|---|
| "After moving to ddd-agent-browser 1.0 the agents have no browser: `AGENT_BROWSER_RENDERER_ENDPOINT` is set — what changed?" | `ddd-module-agent-browser-specialist` (Config / env row → `AI_BROWSER_RENDERER_URL`; CHANGELOG 1.0.0, `ddd-renames`) |
| "Which env variables does the browser module read for the renderer token and gateway headers?" | `ddd-module-agent-browser-specialist` (Config / env row) |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: `9fa97bf` since v0.13.0 reviewed against the code and `## Unreleased` by a session that did not build it.
  **One blocking code finding (below): fix it before the tag.**
- Old names: none read anywhere (PHP, config, renderer, k8s, Dockerfile, web); only CHANGELOG and `renames.json` name
  them. `BrowserRendererService::readEnv()` reads one name (Dotenv, then the process env of the same name); no reader
  chains two env names.
- `renames.json`: `ddd-renames validate` passes (6 renames, 0 problems; the 1.0.0 warnings vanish with the bump); it
  covers all four renames. The renderer has no renamed variables.
- Renderer image: no code or Dockerfile change since v0.13.0 (only a k8s comment).
- Skill description: 1,022 characters, quoted, no problem.
- Tests: PHP 299 OK; web typecheck, 17 tests, `i18n:check` OK.
- `ddd-standards`: no own token format or secret per feature; the four values are a URL pair, a secret and gateway
  headers (secret), read from env; settings stay in `AI.Browser.*`.
- **Blocking: renderer contract major.** The release workflow writes the tag's version into `renderer/package.json` and
  checks `BrowserRendererContract::CONTRACT_VERSION` against it, so 1.0.0 makes `CONTRACT_VERSION` and the image's
  `/healthz` `contractVersion` 1.0.0. `isCompatibleContractVersion()` accepts only the major of
  `MINIMUM_CONTRACT_VERSION` (`0.1.0`, `src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php:20`,
  `:252`): PHP 1.0.0 would refuse the 1.0.0 image (and `tests/Domain/Browser/BrowserRendererContractTest.php:16`
  fails after the bump). Decide before the tag: either accept 0.x and 1.x (the contract did not break) or raise the
  minimum to 1.0.0 and say in the CHANGELOG that the renderer image must be the 1.0.0 one (which contradicts "image
  needs no change"); adjust the test (`:19` asserts 1.0.0 is refused).
- Non-blocking: the Composer `conflict` on `mgamadeus/ddd-agents <0.46.0` stays; ddd 4.0 already excludes older
  ddd-agents. The release replaces the `dev-env-cut as …` requirements with `^4.0` / `^2.0` / `^1.0`.
