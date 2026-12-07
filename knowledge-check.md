# Knowledge check 0.9.4

Version: 0.9.4
Since: v0.9.2 (0.9.3 was tagged without its web version; its renderer image and npm package were never published)

## Changelog entries

- fix(assets): the logo export keeps no generic icon as a second logo — candidate scoring in the renderer
  (`lib/analysis/design-page.mjs`: own words of the element and its file name over words of its link or wrapper, the
  declared logo of schema.org / `og:logo`, generic `icon-*` and GIF penalties, a background wrapper with images of its
  own skipped), the decision on `logo-original.<ext>` (`lib/analysis/logo-select.mjs` `decideLogoOriginal()`:
  `logo-original.<ext>` is the very served file `logo.png` was rendered from, kept in its served format only when
  `logo.png` was drawn from it on the canvas, it is still, at most `MAX_ORIGINAL_LOGO_BYTES`, wider than twice the
  logo's width on the page, same aspect ratio within `ASPECT_RATIO_TOLERANCE`), the declared logo as `logo.<ext>` when no element qualifies (`findDeclaredLogoCandidates()`,
  `isUsableDeclaredLogo()`, `readImageFacts()`), design tokens `logo.declaredAs` and `ogLogo` (`lib/analysis/design.mjs`).
  — renderer/README.md › `assets` and the design tokens; README › "Renderer contract" (names) and the file sink step;
  `BrowserFileSink` docblock; `references/web-downloads.md` › "Where the files land"; SKILL.md (Refs line).
- test(assets): `renderer/test/logo-select.test.mjs` (header facts, the original decision, declared candidates),
  integration test "assets logo" with the fixture pages of `renderer/test/fixtures/logo-pictures.mjs`
  (`/logo-icon-beside`, `/logo-large-original`, `/logo-declared-only`). — test files; CHANGELOG.md only.

## New symbols

No new PHP symbols. New renderer module `renderer/lib/analysis/logo-select.mjs` (not part of the PHP or npm surface),
named in CHANGELOG.md and this file: `readImageFacts()`, `decideLogoOriginal()`, `findDeclaredLogoCandidates()`,
`isUsableDeclaredLogo()`, `MAX_ORIGINAL_LOGO_BYTES`, `MAX_DECLARED_LOGO_BYTES`, `ASPECT_RATIO_TOLERANCE`.

## Knowledge pass (a session that did not build the change)

- Checked by: the maintainer session, which did not build the change; read `git diff v0.9.2..b9c28a0`
  (`renderer/lib/analysis/design-page.mjs`, `assets.mjs`, `design.mjs`, `logo-select.mjs`, `logo-page.mjs` unchanged
  but read for what `logo.png` is, `lib/fetch.mjs`, the unit and integration tests and fixtures) against the CHANGELOG,
  README › "Renderer contract", renderer/README.md › `assets`, the `BrowserFileSink` docblock,
  `references/web-downloads.md` › "Where the files land" and SKILL.md; fuzzed `readImageFacts()` with every truncation
  and 160,000 random mutations of PNG, GIF, JPEG and WebP headers (no exception, no slow input).
- Skills new or updated, their `description` triggers: no new skill; SKILL.md (Refs line) and
  `references/web-downloads.md` name the logo files. The description is unchanged: `browserExportAssets` and web
  downloads are already named; no new tool, setting or refusal reason.
- Stale knowledge removed: "`logo-original.<ext>` whenever the logo is a served raster file" is gone everywhere; the
  phrase "`logo.png` was drawn from exactly these bytes" (read literally, `logo-original` would be a duplicate) is
  replaced in CHANGELOG, README, renderer/README.md, `BrowserFileSink`, the reference, SKILL.md and the comments of
  `logo-select.mjs` and `assets.mjs`.
- Findings of this pass (docs fixed here): what the code checks for `logo-original` — `logo.png` is the logo
  element's served file (network buffer, else guarded fetch, at most 5 MB) drawn on a canvas at 2 × the logo's box on
  the page (plus a surface); `decideLogoOriginal()` keeps that same file unchanged when `logo.png` came from the canvas
  (not the screenshot fallback, not an inline SVG), the bytes are PNG / GIF / JPEG / WebP, not animated, ≤ 2,000,000
  bytes, wider than 2 × the logo's CSS width (the drawing in `logo.png`; with a surface `logo.png` itself is wider) and
  within 4 % of the shown aspect ratio. The docs now say this. The declared-logo fallback can fetch addresses the page
  never loaded (og:logo, schema.org, apple-touch-icon): it takes the page's network buffer first, else `guardedFetch`
  (address guard on every hop), as the export's header comment already states; renderer/README.md now says so.
  Header parsing: every read is bounds-checked (PNG ≥ 24 bytes and `offset + 8 ≤ length`, GIF `?? 0` and loops that
  always advance, JPEG `offset + 9 < length` with segment lengths 0 / 1 still advancing, WebP length checks per chunk
  type); headers only, nothing decoded. Code findings (not changed in this pass, not blocking): the declared fallback
  called `guardedFetch` with the default cap of 25 MB and 20 s per candidate — fixed after the pass: a fetch of its own
  for a declared candidate stops at `MAX_DECLARED_LOGO_BYTES` and 10 s; a background wrapper's
  `new URL()` now runs for every visible `[style*="background-image"]` element before the score cut (was only above
  it), unguarded as before — computed `url()` values are absolute, so a throw is unlikely; a served AVIF / ICO logo is
  no longer kept as `logo-original` (`NOT_RASTER`), `logo.png` still is.
- Trigger questions:
  1. "The agent saved logo.png and logo-original.gif, and the second one is an animated AI icon — why?" →
     `ddd-module-agent-browser-specialist`; SKILL.md Refs line → renderer/README.md › `assets` (scoring, the
     `logo-original` rule; fixed in 0.9.3, needs the renderer image).
  2. "Is logo-original.png a duplicate of logo.png?" → renderer/README.md › `assets`: no, it is the file `logo.png` was
     rendered from in its served size, kept only when larger than the drawing.

## Open points

- None for the tag. The renderer image of the release must be deployed before the PHP (`logo.<ext>` with `declared`
  and the new `logo-original` rule come only from it).
- For a later release: cap the declared-logo fetch at `MAX_DECLARED_LOGO_BYTES`.
