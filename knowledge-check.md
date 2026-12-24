# Knowledge check 1.3.1

Version: 1.3.1
Since: v1.3.0

## Changelog entries

- **fix(renderer, own pages): an own page over http on a private host loads its own stylesheets, scripts, fonts and pictures.** On 1.3.0 such a render answered `OK` with status 200, but Chrome's Local Network Access check refused every subresource of the page's own origin (the page is no secure context, its resources lie in a more private address space), so the image showed the bare page. Chrome now starts with `--unsafely-treat-insecure-origin-as-secure` for the http origins of `RENDER_OWN_PAGE_HOSTS` (`ownPageSecureOriginsOf()`); every other page keeps the check. Renderer image only: no PHP change, no setting. Host step: deploy the renderer image of this release on the own-page deployment. — skill `ddd-module-agent-browser-specialist` (Symptom table, row "an own page (`renderOwnPage()`) on a private http host answers `OK` but the image lacks its CSS, fonts and pictures"), renderer/README.md › "Screenshot" › Own pages (the `--unsafely-treat-insecure-origin-as-secure` paragraph: which origins, why, https unaffected, the page's own WebSocket still fails)

## New symbols

None: no public symbol is new since v1.3.0.

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` updated — one Symptom row
  (own page renders `OK` without its CSS, fonts and pictures → renderer 1.3.0 Local Network Access, fixed from 1.3.1,
  deploy the renderer image). The description already names own pages (`renderOwnPage`) and "a draft on an internal
  host"; no change needed. No new skill.
- References and READMEs updated: renderer/README.md › "Screenshot" › Own pages (new paragraph on the Chrome switch and
  the origins it names); CHANGELOG `## Unreleased` with the host step (deploy the renderer image on the own-page
  deployment; no PHP change, no setting). README.md › "Own pages on non-public hosts" needs no change: it points to
  renderer/README.md › "Screenshot" › Own pages for the renderer side, and the PHP API is unchanged.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): none renamed or
  removed; `ownPageSecureOriginsOf()` is a renderer (JavaScript) export, not PHP surface. Checked: "Security fences" ›
  Own pages and the `RENDER_OWN_PAGE_HOSTS` row in "Environment" stay true (the switch widens nothing the fence
  promises: only the granted own-page origins, every other page keeps the Local Network Access check, the check itself
  is not disabled). An entry without a port (80 and 443) yields `http://<host>` and `http://<host>:443`, consistent
  with the documented "`http://<host>:<port>` for every other port". No contradiction found.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "`renderOwnPage()` of our draft preview on an internal http host answers `OK`, but the screenshot shows the bare
    page without styles, fonts or images — why?" → `ddd-module-agent-browser-specialist` (Symptom table, own page row;
    renderer/README.md › "Screenshot" › Own pages).
  - "Does the renderer turn off Chrome's Local Network Access check for every page now?" →
    `ddd-module-agent-browser-specialist` (renderer/README.md › "Screenshot" › Own pages: only the http origins of
    `RENDER_OWN_PAGE_HOSTS`, every other page keeps the check).
