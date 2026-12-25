# Knowledge check 1.3.2

Version: 1.3.2
Since: v1.3.1

## Changelog entries

- **fix(renderer, screenshots): a tall page is captured at the full `viewportWidth` on the stateless route.** Chrome runs headed in Xvfb and drew a classic 15 px scrollbar: the page was laid out at `viewportWidth` − 15 for `clientWidth` and the window value, the full-page capture laid it out again without the scrollbar and cut the image to the narrower document (a 390 px render gave a 375 px PNG, 15 px of content missing on the right). The stateless route now hides scrollbars (`Emulation.setScrollbarsHidden`): `clientWidth` = `innerWidth` = `viewportWidth`, the value and the image see the same layout, the PNG is `viewportWidth` × density wide. Sessions keep their scrollbars. Renderer image only. Host step: deploy the renderer image of this release on the stateless deployment. — skill `ddd-module-agent-browser-specialist` (Symptom table, row "a full-page image (`renderOwnPage()`, page screenshots) is 15 px narrower than `viewportWidth` and cut on the right"), renderer/README.md › "Screenshot" (the `viewport` paragraph: scrollbars hidden on the stateless route through `Emulation.setScrollbarsHidden`, `clientWidth` = `innerWidth`, the image `viewportWidth` wide, the 1.3.1-and-older behaviour; the sample answer now shows `clientWidth` 1024)

## New symbols

None: no public symbol is new since v1.3.1.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` updated — one Symptom row
  (full-page image 15 px narrower than `viewportWidth`, window value measured `clientWidth` = width − 15 → renderer
  1.3.1 and older drew a scrollbar in Xvfb, fixed from 1.3.2, deploy the renderer image). The description already names
  page screenshots, own pages (`renderOwnPage`), a window value and a renderer image mismatch; no change needed. No new
  skill.
- References and READMEs updated: renderer/README.md › "Screenshot" (the `viewport` paragraph rewritten, the sample
  `clientWidth` 1009 → 1024) and the `npm run test:local` line in the development section (a page with a scrollbar);
  CHANGELOG `## Unreleased` with the host step (deploy the renderer image on the stateless deployment; renderer image
  only, no PHP change, no setting). README.md › stateless route lists the `viewport` fields
  `{innerWidth, innerHeight, clientWidth, devicePixelRatio}` without claiming a difference between them and points to
  renderer/README.md › "Screenshot"; no change needed.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none renamed or
  removed; no new public symbol, the change is one CDP call in the renderer. Checked README.md and renderer/README.md
  for a remaining claim that `clientWidth` differs from `innerWidth` on the stateless route or that images include
  scrollbars: the old "scrollbars included, as media queries count it; `clientWidth` without them" sentence and the
  sample value 1009 were replaced in the same commit; nothing else found. Sessions keep their scrollbars, and nothing
  in the session sections claims otherwise. The docblock of the viewport reader in `renderer/lib/renderer.mjs` still
  says `innerWidth` counts scrollbars "as media queries count it": true in general and harmless now that none are
  drawn on the stateless route, no contradiction.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "Our full-page screenshot via `renderOwnPage()` at `viewportWidth` 390 comes back 375 px wide and the right edge
    is cut; the window value reports `clientWidth` 375 — why?" → `ddd-module-agent-browser-specialist` (Symptom
    table, full-page image row; renderer/README.md › "Screenshot").
  - "On the stateless screenshot route, is `viewport.clientWidth` smaller than `innerWidth` because of the scrollbar?"
    → `ddd-module-agent-browser-specialist` (renderer/README.md › "Screenshot": no, scrollbars are hidden there since
    1.3.2, `clientWidth` = `innerWidth` = `viewportWidth`; sessions keep their scrollbars).
