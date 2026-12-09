# Knowledge check 0.10.5

Version: 0.10.5
Since: v0.10.4

## Changelog entries

- fix(renderer): a click download announced over the cap is refused before its body. A click with `download: true` on a link to a 100 MB `application/octet-stream` of another host was refused `TOO_LARGE` correctly, but only after about 43 MB had reached the renderer's downloads directory (the size watch looked at the file every 200 ms). Now, with click downloads on, every document response is paused at its headers (`Fetch` at the response stage): one the browser would download (attachment, or a type it does not show) whose `Content-Length` (or `Content-Range` total) is over the cap is failed there and reported as refused (`TOO_LARGE` or `SESSION_DOWNLOAD_LIMIT`, `via: "headers"`, `size` = the announced size); not a byte reaches the disk. A total Chrome announces later (`Page.downloadProgress`) cancels the download at that event. — renderer/README.md › Click downloads (refused at the headers, document responses only); references/web-downloads.md › Size cap and fetch failures (click downloads paragraph)
- fix(renderer): a download without an announced size is watched on disk every 20 ms (was 200 ms) and at every progress event of Chrome, and cancelled over the cap; the integration suite measures the on-disk peak of a chunked stream at 50 MB/s against a 5 MiB cap (within 2 MiB over the cap; measured about 1.2 MB) and at loopback speed. — renderer/README.md › Click downloads (watch every 20 ms and at every progress event, measured margin); references/web-downloads.md › Size cap and fetch failures, Troubleshooting (renderer image before 0.10.5)
- feat(renderer): one renderer log line `click download` per click download: `host` (no path, no query), `totalBytes`, `receivedBytes`, `outcome` (`STORED`, `TOO_LARGE`, `CANCELLED` with its `reason`, `FAILED`, `SIZE_UNWATCHABLE`), `via`, `durationMs` (`clickDownloadLogFields()`). — renderer/README.md › Click downloads (the `click download` line with an example); references/web-downloads.md › Size cap and fetch failures
- fix(renderer): a paused request whose handler throws is never left paused and never ends the process (an unhandled rejection would take every session of the pod with it): a request at its request stage is then failed (the address guard fails closed), a document response paused at its headers goes on (the size watch of the download still caps it); log line `paused request not handled` with the stage (`settlePausedRequest()`). — renderer/README.md › Click downloads (fail behaviour of the handler)

## New symbols

None: no public symbol is new since v0.10.4.

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `d3ab757`, `2edbaf4` since v0.10.4 reviewed adversarially against the code and the standards
  (`ddd-standards`, `ddd-untrusted-input-specialist`); one renderer fix of this pass (below). Renderer image rebuilt
  with `--no-cache`, integration suite green; renderer `npm test` 137 of 137; phpunit 254 tests (PHP unchanged).
  `ddd-knowledge-check release --since v0.10.4`: no new public PHP symbol.
- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` — reference
  `web-downloads.md` (click downloads under the same cap: refused at the headers, the watch, the log line; a
  troubleshooting row for a renderer image before 0.10.5). The `description` already names click downloads, the cap
  and the renderer image: no change needed. No agent skill text changes (the refusal sentence is the same).
- References and READMEs updated: renderer/README.md › Click downloads (headers stage, scope of the pause, fail
  behaviour of the handler, 20 ms watch, measured margin, the `click download` log line); CHANGELOG.
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "watched while it
  arrives (every 200 ms)" replaced in renderer/README.md; no other package links the changed sections. No symbol
  renamed or removed (`POLL_MS` was module-private, now the exported `DOWNLOAD_SIZE_POLL_MS`).
- Review results:
  - Scope: the response-stage pattern is `resourceType: 'Document'` and only while `acceptClickDownloads` is on; no
    subresource, media range request, WebSocket, EventSource, CORS preflight (Fetch never pauses one) or cached
    answer is paused. Cost: one CDP round trip per document (main frame and frames), none per subresource, so a page
    with hundreds of subresources pays nothing extra.
  - Breakage: only a 2xx answer that is an attachment or a type Chrome does not show AND announces a size over the
    cap is failed; 3xx (the redirect then runs through the request-stage guard per hop as before), 304, 4xx/5xx,
    shown types and a response without a size go on via `continueRequest` without changing headers. A streamed
    document without `Content-Length` is never refused here. The request-stage guard (SSRF per hop, hop limit,
    submission rule, Referer of the request) runs before and is untouched; the response stage only reads headers.
  - Detection: a lying `Content-Type` (e.g. `text/html` with `attachment`) is caught by the attachment; a missing type
    or a missing size (Chrome sniffs, or chunked with attachment) passes the headers and is caught by the watch
    (`receivedBytes > cap`, every 20 ms and per progress event). A false refusal needs a non-shown 2xx document over
    the cap, which Chrome would have downloaded anyway.
  - Log line: `host` from `URL.hostname` (no path, query or user info; the parser never yields CR/LF), sizes are
    numbers, `outcome` / `reason` are renderer constants; the log is one JSON object per line. No site text.
  - Poll: one `stat` (or a directory read before the file is claimed) per 20 ms per running download, only for its
    lifetime (≤ the download wait); `setInterval`, the wait timer, the size watch and the progress listeners are all
    released in `finally`, also on every early refusal.
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "A click download of a 100 MB file is refused TOO_LARGE, but the renderer pod's disk filled with 40 MB first —
     how do we stop it before the body?" → `ddd-module-agent-browser-specialist` (click downloads, renderer image) →
     references/web-downloads.md › Troubleshooting (renderer image before 0.10.5) and renderer/README.md › Click
     downloads (refused at the headers).
  2. "Which hosts did the agent's click downloads come from, and how large were they?" →
     `ddd-module-agent-browser-specialist` → renderer/README.md › Click downloads (the `click download` log line:
     host, totalBytes, receivedBytes, outcome, durationMs).

## Findings of this pass

1. Fixed (`fix:` commit `40d12c4`, renderer): `Fetch.requestPaused` ran `onRequestPaused()` as `void` without a catch. A throw
   (in the new response-stage handler or the request-stage guard) left the request paused for good (the page hangs)
   and raised an unhandled rejection, which ends the Node process with every session of the pod. Now
   `settlePausedRequest()` catches it: request stage → `failRequest` (`BlockedByClient`, the guard fails closed),
   response stage → `continueRequest` (fail-open to the size watch, which still caps the download); log line
   `paused request not handled` with the stage. Test in `test/limits.test.mjs`.
2. Note: `Page.downloadWillBegin` / `Page.downloadProgress` are deprecated CDP events in favour of the `Browser.*`
   ones; while Chrome still sends them the announced total cancels at once, without them the 20 ms disk watch alone
   caps the download (no fail-open).
