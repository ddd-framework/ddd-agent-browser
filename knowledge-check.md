# Knowledge check 0.10.4

Version: 0.10.4
Since: v0.10.3

## Changelog entries

- fix(renderer): a click on a large file of a public speed-test host ended `FETCH_FAILED` with 0 bytes in about 300 ms. Root cause: the file server cuts the connection (TCP reset right after the request, before any answer) when a client whose TLS handshake is no browser's sends a browser's User-Agent, and also when it sends none; a plain Node fetch passed because it names itself (`node`). Not the address family: Node's connect already tries every address (`autoSelectFamily`). Now a hop whose connection is cut in the http phase before any answer (`ECONNRESET`) is asked once more under the renderer's own name `Mozilla/5.0 (compatible; ddd-agent-browser-renderer/<version>)`, which is also the User-Agent of a fetch that names none (`RENDERER_USER_AGENT`, log field `userAgentRepeated`). For every guarded fetch: the click-navigated file, `/browser/fetch`, logo pictures, assets. — renderer/README.md › File fetch › User-Agent; references/web-downloads.md › Size cap and fetch failures
- fix(renderer): the guarded connect is explicit about address families: every address of the host is checked (one private address refuses the host, as before), the connect gets all of them IPv4 first (`orderAddressesForConnect()`, `createPublicOnlyLookup()`) with `autoSelectFamily`, so a pod without an IPv6 route reaches a host with A and AAAA records over IPv4 and the next checked address is tried on `ENETUNREACH`, `EHOSTUNREACH`, `ECONNREFUSED` or a connect without answer. — renderer/README.md › File fetch › Addresses and families
- feat(renderer): `FETCH_FAILED` and `TIMEOUT` name their cause `{phase: dns|connect|tls|http, code, family, address, tried}` in the JSON outcome of `/browser/fetch`, the log line `fetch`, and a refused click download (`cause`, and in `message`: `the renderer could not fetch the file the click opened (connect ENETUNREACH IPv6 [2001:db8::1])`). PHP shows it after the reason (`BrowserFetchFailureCause`, `BrowserFetchedFile::$cause`, `BrowserFetchedFile::describeFailure()`). — renderer/README.md › File fetch › Cause of a failure; references/web-downloads.md › Size cap and fetch failures (`BrowserFetchFailureCause`, `BrowserFetchedFile::describeFailure()`)
- fix: `/browser/fetch` had no byte cap: a 100 MB file was streamed whole although `maxDownloadBytes` is 50 MiB, and twice (the tool call fetched it inside its window, could not store it before the window ended and handed it to the worker, which starts again at offset 0 because it does not share the tool call's disk; only the drive refused it). Now the request carries `maxBytes` (`fetchToFile()` sends `AI.Browser.downloads.maxDownloadBytes`, new optional parameter `$maxBytes`), capped by the renderer's `RENDER_FETCH_MAX_BYTES` (default 50 MiB, also without `maxBytes`; `/healthz` `limits.fetchMaxBytes`): a size announced over the cap is `TOO_LARGE` before the body is read, a stream without a size is cut at the cap (never as a complete answer; `X-Fetch-Max-Bytes` names the cap), and PHP never writes more than the cap (`BrowserFetchStreamWriter::$isOverCap`); a stream without an announced size that reaches the cap is `TOO_LARGE` even when it ends cleanly (a proxy may close the renderer's cut answer as complete). `TOO_LARGE` fails the file at once with the sentence of a click download over its cap (`TOO_LARGE (the file is larger than the cap per download)`), so there is no second transfer. — references/web-downloads.md › Size cap and fetch failures (cases table, behaviour change); renderer/README.md › File fetch › Byte cap, Environment (`RENDER_FETCH_MAX_BYTES`); config/app/AI/Browser/downloads.php (`maxDownloadBytes`); skill Agent/Web/Downloads.md and the `saveWebFile` tool text

## New symbols

| Symbol | Declared in | Knowledge |
|---|---|---|
| `BrowserFetchFailureCause` | src/Domain/AI/Entities/Browser/Files/BrowserFetchFailureCause.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserFetchStreamWriter::$isOverCap` | src/Domain/AI/Entities/Browser/Files/BrowserFetchStreamWriter.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserFetchedFile::$cause` | src/Domain/AI/Entities/Browser/Files/BrowserFetchedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserFetchedFile::$maxBytes` | src/Domain/AI/Entities/Browser/Files/BrowserFetchedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserFetchedFile::REASON_TOO_LARGE` | src/Domain/AI/Entities/Browser/Files/BrowserFetchedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserFetchedFile::TOO_LARGE_MESSAGE` | src/Domain/AI/Entities/Browser/Files/BrowserFetchedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserFetchedFile::describeFailure()` | src/Domain/AI/Entities/Browser/Files/BrowserFetchedFile.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |
| `BrowserRendererContract::FETCH_HEADER_MAX_BYTES` | src/Domain/AI/Entities/Browser/Renderer/BrowserRendererContract.php | .claude/skills/ddd-module-agent-browser-specialist/references/web-downloads.md |

## Knowledge pass (a fresh session, not the one that built the change)

- Status: DONE — `752b4dd`, `b307cb2`, `091d0a7`, `aaedbd7` since v0.10.3 reviewed adversarially against the code and
  the standards (`ddd-standards`, `ddd-untrusted-input-specialist`); one PHP fix of this pass (below).
  `ddd-knowledge-check release --since v0.10.3`: 8 new symbols, 8 named, 0 left out, 0 not named. phpunit 254 tests;
  renderer `npm test` 131 of 131. No renderer code changed in this pass (no image rebuild needed for it); persistence
  untouched: no MariaDB / PostgreSQL run needed.
- Skills new or updated, their `description` triggers: `ddd-module-agent-browser-specialist` — reference
  `web-downloads.md` (Size cap and fetch failures: cases table incl. the clean end at the cap of this pass, behaviour
  change, `describeFailure()`); the agent skill `Agent/Web/Downloads.md` (`saveWebFile` "each up to the download cap"
  instead of "any size"). The `description` already names `saveWebFile`, download jobs and the renderer image: no
  change needed.
- References and READMEs updated: renderer/README.md (File fetch: byte cap, addresses and families, User-Agent, cause;
  Environment `RENDER_FETCH_MAX_BYTES`), config `downloads.php`, CHANGELOG (behaviour change with the two settings a
  host raises together: `AI.Browser.downloads.maxDownloadBytes` and `RENDER_FETCH_MAX_BYTES`).
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): "any size" is gone
  from the tool description, the tool summary, the agent skill and the config comment; no other package links the
  changed sections. No symbol renamed or removed.
- Review results:
  - Fallback order: `createPublicOnlyLookup()` resolves all addresses and refuses the host when one is not public
    (`allowed.length !== addresses.length`), then hands only the checked addresses to the connect
    (`orderAddressesForConnect()`, IPv4 first); `autoSelectFamily` tries only these, so a fallback never reaches a
    private or reserved address and the connect uses the pinned addresses (no rebinding window). IP-literal URLs are
    classified by `classifyUrl()` before the hop as before.
  - Retry: `askHop()` asks at most twice per hop, only for `FETCH_FAILED` without status code in the http phase with
    `ECONNRESET` / `EPIPE` (no response byte; a TLS reset is phase `tls` and not repeated), never when the request
    already carried `RENDERER_USER_AGENT`. Every fetch is a body-less GET. The repeat runs through the same guarded
    lookup. The User-Agent is the fixed string plus the package.json version, no host data.
  - Cap: renderer `capStream()` passes a chunk while `held + length <= maxBytes` (a file of exactly the cap is
    complete, one byte more is over); an announced size uses `>`; offset past the cap is `TOO_LARGE` on both sides.
    Redirect hops do not count (their bodies are never stored). No `Accept-Encoding` is sent and neither Node's
    `http` nor PHP's curl (no `CURLOPT_ENCODING`) decodes: the cap counts wire bytes = stored bytes, there is no
    decompression and so no gzip bomb on either side. `TOO_LARGE` reaches `BrowserDownloadWorkService::streamFile()`
    as a non-OK, non-transport reason: the temporary file is unlinked and the file row failed.
  - Cause fields: `BrowserFetchFailureCause::fromRendererData()` keeps a phase from `PHASES`, a code
    `^[A-Z][A-Z0-9_]{1,39}$`, a family from the two constants, an address only through `FILTER_VALIDATE_IP`, `tried`
    2..64; anything else is dropped (tested with an instruction-shaped code). The renderer side sanitises the code the
    same way and takes addresses only from the socket or `net.isIP()`. No site text can reach the description.
  - Behaviour change: stated in the CHANGELOG with both settings to raise; the tool text changed (surface snapshot).
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  1. "saveWebFile of a 120 MB video now fails with TOO_LARGE (the file is larger than the cap per download); how do we
     allow larger files?" → `ddd-module-agent-browser-specialist` (saveWebFile, downloads) →
     references/web-downloads.md › Size cap and fetch failures (`AI.Browser.downloads.maxDownloadBytes` together
     with the renderer's `RENDER_FETCH_MAX_BYTES`).
  2. "A download job's file shows FETCH_FAILED: connect ENETUNREACH IPv6 [2001:db8::1] — what does that mean and what
     do we fix?" → `ddd-module-agent-browser-specialist` → references/web-downloads.md › Size cap and fetch failures
     (`BrowserFetchFailureCause`) and renderer/README.md › File fetch › Addresses and families (renderer image of the
     release: IPv4 first).
  3. "A click on a file link answers FETCH_FAILED after 300 ms with 0 bytes, curl from the pod gets the file" →
     `ddd-module-agent-browser-specialist` (click downloads, renderer image) → renderer/README.md › File fetch ›
     User-Agent (`userAgentRepeated` in the log).

## Findings of this pass

1. Fixed (`fix:` commit `d44ebbc`): `fetchToFile()` stored a stream without an announced size that reached exactly the
   cap as complete when the transfer ended cleanly. The renderer's own cut ends without the chunked terminator (curl
   fails, read as `TOO_LARGE`), but a proxy or gateway between PHP and the renderer may close it as a complete answer,
   and a truncated file was then stored. Now a stream that reaches the cap without `X-Fetch-Total-Size` is
   `TOO_LARGE` however it ended (fail-closed; a file of exactly the cap with an announced size stays complete). Tests
   `testAStreamOfExactlyTheCapWithoutASizeIsTooLargeEvenWhenItEndsCleanly`,
   `testAFileOfExactlyTheCapWithItsSizeIsComplete` (stub cases `proxied`, `exact`); CHANGELOG and web-downloads.md
   name it.
2. Not fixed, pre-existing since before 0.10.3 (renderer, owned separately): a 3xx answer's body is drained with
   `response.resume()` in `requestOnce()` / `openStream()` while the next hop starts; a redirect with an endless,
   trickling body keeps that connection reading (and discarding) until the socket's idle timeout. Nothing is stored,
   the cap is not affected; `response.destroy()` there would end it. Left for a renderer change with an image rebuild.
3. Note: the JSON `TOO_LARGE` path takes the renderer's `maxBytes` into `BrowserFetchedFile::$maxBytes` without the
   `min()` the stream path uses (only shown, no decision depends on it).
