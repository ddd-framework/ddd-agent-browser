<?php

declare(strict_types=1);

namespace DDD\Domain\AI\Services\Browser;

use DDD\Domain\AI\Entities\AgentSpaces\AgentSpace;
use DDD\Domain\AI\Entities\Browser\Origins\BrowserOriginTexts;
use DDD\Infrastructure\Services\Service;

/**
 * Where a URL or a text the model wants to send may come from without the operator's yes. A URL runs when its host is a
 * known host of the agent space ({@see findKnownHostsOfAgentSpace()}, a host hook), it stands in an operator message,
 * is the bare start page of a host an operator message or a tool result names (`example.com`, `www.example.com`), or
 * appeared in full (host, path, query; `www.` or not) in a result. A typed text runs when it stands in an operator
 * message. Anything else needs the operator's consent; without an operator (schedule, sub-agent) it is refused.
 */
class BrowserOriginRulesService extends Service
{
    /**
     * @param string $url
     * @param BrowserOriginTexts $browserOriginTexts
     * @return bool
     */
    public function isUrlOfKnownOrigin(string $url, BrowserOriginTexts $browserOriginTexts): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }
        if ($this->isUrlOfKnownHost($url, $browserOriginTexts)) {
            return true;
        }
        $urlForms = $this->buildUrlForms($url);
        foreach ($browserOriginTexts->operatorTexts as $operatorText) {
            if ($this->containsOneOf($operatorText, $urlForms)) {
                return true;
            }
        }
        if ($this->isBareStartPage($url) && $this->extractPortForm($url) === '') {
            $host = $this->extractHost($url);
            // the operator's words, or a tool result's (a profile, a search hit, a page naming its site): never a model's
            foreach (array_merge($browserOriginTexts->operatorTexts, $browserOriginTexts->resultTexts) as $namingText) {
                if ($host !== null && $this->namesHost($namingText, $host)) {
                    return true;
                }
            }
        }
        $host = $this->extractHost($url);
        $pathForm = $this->buildPathForm($url);
        foreach ($browserOriginTexts->getResultTextsWithSubAgentAnswers() as $resultText) {
            if ($this->containsOneOf($resultText, $urlForms)) {
                return true;
            }
            if ($host !== null && $this->showsPathOfHostInFull($resultText, $host, $this->extractPortForm($url), $pathForm)) {
                return true;
            }
        }
        return $this->isUrlOfNamedHostSeenOnSessionPage($url, $browserOriginTexts);
    }

    /**
     * The host hook: the hosts the application knows as the agent space's own (its website, its listing pages on other
     * sites). Every address on such a host, on the default port, runs without the operator's question. Entries may be
     * hosts (`example.com`, `www.example.com`) or addresses (`https://www.example.com/`); the host of each counts,
     * `www.` or not. Default: none. An application overrides it in its same-path subclass of this service and reads
     * its own records of the space.
     *
     * Security: the origin rule keeps a model from sending what it read to a site inside an address (path, query); on a
     * known host that guard is off for every path. Return only hosts the space itself controls, never a host many
     * parties publish on (a marketplace, a social network, a review or map platform).
     * @return string[]
     */
    public function findKnownHostsOfAgentSpace(AgentSpace $agentSpace): array
    {
        return [];
    }

    /**
     * The hosts of the hook's entries, lower case without `www.`; entries without a host a browser reads alike
     * (a backslash, user info, a control character) are left out.
     * @param string[] $hostsOrUrls
     * @return string[]
     */
    public function normalizeKnownHosts(array $hostsOrUrls): array
    {
        $knownHosts = [];
        foreach ($hostsOrUrls as $hostOrUrl) {
            $hostOrUrl = trim((string)$hostOrUrl);
            if ($hostOrUrl === '') {
                continue;
            }
            $host = $this->extractHost(preg_match('~^[a-z][a-z0-9+.-]*://~i', $hostOrUrl) === 1 ? $hostOrUrl : 'https://' . $hostOrUrl);
            if ($host !== null) {
                $knownHosts[$host] = $host;
            }
        }
        return array_values($knownHosts);
    }

    /** Whether the URL's host is a known host of the agent space (on the default port: none, 80 or 443) */
    public function isUrlOfKnownHost(string $url, BrowserOriginTexts $browserOriginTexts): bool
    {
        $host = $this->extractHost($url);
        return $host !== null && $this->extractPortForm($url) === '' && in_array($host, $browserOriginTexts->knownHosts, true);
    }

    /** The path and query of a URL as the rules compare them (`/` for none) */
    protected function buildPathForm(string $url): string
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);
        return ($path !== '' ? $path : '/') . (is_string($query) && $query !== '' ? '?' . $query : '');
    }

    /**
     * An address of a host the operator named, on the host of the browser session's page, that a result of the
     * conversation showed as the page's own link or file (a snapshot shows a link of the same site as its path:
     * `→ /files/price.pdf`, `](/files/price.pdf)`) or as a full address of that host (a file link is shown in full:
     * `→ https://www.example.com/files/price.pdf`; WordPress content links are absolute, often `http://`): the session
     * page linked or loaded it. Host and path count, not the spelling: `www.` or not, `http` or `https`, percent-encoded
     * or not; the port must be the same (none, 80 and 443 count as one). The scheme is left out on purpose: this rule
     * only spares the operator's question (consent), it is no transport rule; the fetch keeps its own http(s) rules and
     * the address guard still checks every hop.
     */
    public function isUrlOfNamedHostSeenOnSessionPage(string $url, BrowserOriginTexts $browserOriginTexts): bool
    {
        $host = $this->extractHost($url);
        $sessionPageHost = $browserOriginTexts->sessionPageUrl !== null ? $this->extractHost($browserOriginTexts->sessionPageUrl) : null;
        if ($host === null || $sessionPageHost !== $host || $this->extractPortForm($url) !== $this->extractPortForm($browserOriginTexts->sessionPageUrl ?? '')) {
            return false;
        }
        $isNamedHost = false;
        foreach ($browserOriginTexts->operatorTexts as $operatorText) {
            if ($this->namesHost($operatorText, $host)) {
                $isNamedHost = true;
                break;
            }
        }
        if (!$isNamedHost) {
            return false;
        }
        $pathForm = $this->buildPathForm($url);
        if ($pathForm === '/') {
            return false;
        }
        foreach ($browserOriginTexts->getResultTextsWithSubAgentAnswers() as $resultText) {
            if (preg_match('/(?<=[\s(])' . preg_quote($pathForm, '/') . '(?=$|[\s"\'<>)\]},;|]|[.,!?:](?:\s|$))/u', $resultText) === 1) {
                return true;
            }
            if ($this->showsPathOfHostInFull($resultText, $host, $this->extractPortForm($url), $pathForm)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a text shows an address of the host (`www.` or not, `http` or `https`) on the same port with this path
     * and query; the comparison reads percent-encoding, a JSON-escaped (`https:\/\/`) or HTML-escaped (`&amp;`) address
     * counts. A shown address counts only for its own host: a page can make an address of its host known, never one of
     * another host.
     */
    protected function showsPathOfHostInFull(string $text, string $host, string $portForm, string $pathForm): bool
    {
        if (preg_match_all('~https?:(?://|\\\\/\\\\/)[^\s"\'<>()\[\]{}|…]+~iu', $text, $urlMatches) < 1) {
            return false;
        }
        $wantedPathForm = rawurldecode($pathForm);
        foreach ($urlMatches[0] as $shownUrl) {
            $shownUrl = html_entity_decode(rtrim(str_replace('\\/', '/', $shownUrl), '.,!?:;'), ENT_QUOTES | ENT_HTML5);
            if ($this->extractHost($shownUrl) !== $host || $this->extractPortForm($shownUrl) !== $portForm) {
                continue;
            }
            $shownPath = (string)parse_url($shownUrl, PHP_URL_PATH);
            $shownQuery = parse_url($shownUrl, PHP_URL_QUERY);
            $shownPathForm = ($shownPath !== '' ? $shownPath : '/') . (is_string($shownQuery) && $shownQuery !== '' ? '?' . $shownQuery : '');
            if (rawurldecode($shownPathForm) === $wantedPathForm) {
                return true;
            }
        }
        return false;
    }

    /** Whether an operator message names the host (as a word or inside a URL; `www.` optional) */
    public function isHostNamedByOperator(string $host, BrowserOriginTexts $browserOriginTexts): bool
    {
        foreach ($browserOriginTexts->operatorTexts as $operatorText) {
            if ($host !== '' && $this->namesHost($operatorText, $host)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $text
     * @param BrowserOriginTexts $browserOriginTexts
     * @return bool
     */
    public function isTextFromOperator(string $text, BrowserOriginTexts $browserOriginTexts): bool
    {
        $text = trim($text);
        if ($text === '') {
            return true;
        }
        foreach ($browserOriginTexts->operatorTexts as $operatorText) {
            if (str_contains($operatorText, $text)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The host of a URL, lower case, without a leading `www.`; null for a URL without one, and for a URL whose host a
     * browser may read differently: a backslash (`https://evil.example\@example.com/` is `evil.example` to a browser,
     * `example.com` to `parse_url()`), a control character, or user info before the host.
     * @param string $url
     * @return string|null
     */
    public function extractHost(string $url): ?string
    {
        if (str_contains($url, '\\') || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }
        if (parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower($host);
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** The port of a URL as the rules compare it: empty for none, 80 and 443 (the scheme does not count), else the number */
    protected function extractPortForm(string $url): string
    {
        $port = parse_url($url, PHP_URL_PORT);
        return !is_int($port) || $port === 80 || $port === 443 ? '' : (string)$port;
    }

    /**
     * @param string $url
     * @return bool true for `https://host` or `https://host/` without query or fragment
     */
    public function isBareStartPage(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);
        return ($path === null || $path === '' || $path === '/')
            && parse_url($url, PHP_URL_QUERY) === null
            && parse_url($url, PHP_URL_FRAGMENT) === null;
    }

    /**
     * The spellings of a URL a text may hold it in: as is, without a trailing slash, HTML- and JSON-escaped.
     * @param string $url
     * @return string[]
     */
    protected function buildUrlForms(string $url): array
    {
        $urlForms = [$url, htmlspecialchars($url, ENT_QUOTES), str_replace('/', '\\/', $url)];
        $urlWithoutTrailingSlash = rtrim($url, '/');
        if ($urlWithoutTrailingSlash !== $url && parse_url($url, PHP_URL_QUERY) === null) {
            $urlForms[] = $urlWithoutTrailingSlash;
        }
        return array_values(array_unique($urlForms));
    }

    /** Whether one of the texts shows the URL in full (also JSON- or HTML-escaped) */
    public function isUrlShownInOneOfTexts(string $url, array $texts): bool
    {
        $urlForms = $this->buildUrlForms(trim($url));
        foreach ($texts as $text) {
            if ($this->containsOneOf((string)$text, $urlForms)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $text
     * @param string[] $needles
     * @return bool
     */
    protected function containsOneOf(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && $this->containsUrl($text, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** A URL inside a text, not as the beginning of a longer URL (`/a` must not match `/ab`) */
    protected function containsUrl(string $text, string $url): bool
    {
        // the URL ends where the text ends, at a space or quote or bracket, or at sentence punctuation before a space
        return preg_match('/' . preg_quote($url, '/') . '(?=$|[\s"\'<>)\]},;|]|[.,!?:](?:\s|$))/u', $text) === 1;
    }

    /** Whether a text names a host (as a word: `example.com`, `www.example.com`, or inside a URL) */
    protected function namesHost(string $text, string $host): bool
    {
        return preg_match('/(?<![A-Za-z0-9.-])(www\.)?' . preg_quote($host, '/') . '(?![A-Za-z0-9-])/i', $text) === 1;
    }
}
