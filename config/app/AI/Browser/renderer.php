<?php

declare(strict_types=1);

/**
 * Agent browser module: the browser renderer (image `ghcr.io/ddd-framework/ddd-agent-browser-renderer`, built from `renderer/`
 * of the module's repository; contract in its README › "Renderer contract"). Sessions run on their own deployment of
 * the same image (role `session`), so the session endpoint is separate from the stateless one.
 *
 * A config file replaces the module's default file as a whole: keep every key.
 */
return [
    // absolute base URL of the stateless renderer (screenshots, content, analyses), e.g. http://browser-renderer:8080
    'endpoint' => null,
    // name of an env variable with an absolute base URL that replaces `endpoint`; null = none
    'endpointEnv' => 'AI_BROWSER_RENDERER_URL',
    // absolute base URL of the sessions deployment; null = `endpoint`
    'sessionEndpoint' => null,
    // name of an env variable with an absolute base URL that replaces `sessionEndpoint`; null = none
    'sessionEndpointEnv' => 'AI_BROWSER_RENDERER_SESSION_URL',
    // name of the env variable with the caller token sent as X-Render-Token (it names the caller class); null or empty = no header
    'tokenEnv' => 'AI_BROWSER_RENDERER_TOKEN',
    // headers of a gateway in front of the renderer, sent with every call (sessions, screenshots, fetch, health), e.g.
    // ['X-Gateway-Token' => '…']; the package's own headers win on a clash
    'extraHeaders' => [],
    // name of an env variable with a JSON object ({"X-Gateway-Token": "…"}) that replaces `extraHeaders`; null = none
    'extraHeadersEnv' => 'AI_BROWSER_RENDERER_EXTRA_HEADERS',
    // seconds PHP waits for one session action; above the renderer's own deadlines (navigate 45 s, analyse 60 s)
    'sessionActionTimeoutSeconds' => 65,
    // seconds PHP waits for one page screenshot of the page tools (Agent.Web.Pages); the renderer allows 45 s of page load
    'screenshotTimeoutSeconds' => 40,
    // seconds the health probe of app:agent-browser:check-renderer may take
    'healthTimeoutSeconds' => 10,
    // non-public hosts of the backend's OWN pages (a draft preview on an internal name), e.g. ['preview.example.internal']:
    // exact host names or IP literals, no wildcards; 'host' is reached on 80 and 443, 'host:port' / '[ipv6]:port' on that
    // port alone. Honoured only by BrowserRendererService::renderOwnPage(), which sends
    // a signed own-page token; never for a URL of a conversation, a tool argument or a model. The renderer opens a host
    // only when its own RENDER_OWN_PAGE_HOSTS names it too (README › "Own pages on non-public hosts")
    'backendAllowedPrivateHosts' => [],
    // seconds PHP waits for one own-page render (page load, the window value's wait, a tall capture)
    'ownPageTimeoutSeconds' => 90,
];
