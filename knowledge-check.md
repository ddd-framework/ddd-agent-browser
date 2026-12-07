# Knowledge check 0.9.3

Version: 0.9.3
Since: v0.9.2

## Changelog entries

- fix(assets): the logo export keeps no generic icon as a second logo — candidate scoring in the renderer
  (`lib/analysis/design-page.mjs`: own words of the element and its file name over words of its link or wrapper, the
  declared logo of schema.org / `og:logo`, generic `icon-*` and GIF penalties, a background wrapper with images of its
  own skipped), the decision on `logo-original.<ext>` (`lib/analysis/logo-select.mjs` `decideLogoOriginal()`:
  drawn from these bytes, still, at most `MAX_ORIGINAL_LOGO_BYTES`, wider than `logo.png`, same aspect ratio within
  `ASPECT_RATIO_TOLERANCE`), the declared logo as `logo.<ext>` when no element qualifies (`findDeclaredLogoCandidates()`,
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

- Status: PENDING — to be done by a session that did not build the change, before the tag.
- Checked by: —
- Skills new or updated, their `description` triggers: —
- Stale knowledge removed: —
- Findings of this pass: —
- Trigger questions: —

## Open points

- The knowledge pass above.
- The renderer image of the release must be deployed before the PHP (`logo.<ext>` with `declared` comes only from it).
