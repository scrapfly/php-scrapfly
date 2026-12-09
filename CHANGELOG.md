# Changelog

## 0.3.0 (2026-12-09)

- `BrowserConfig(basicAuth: true)` sends the Cloud Browser API key in an `Authorization: Basic` header instead of the
  `api_key` query parameter: `cloudBrowserHeaders($config)` returns the header, and `cloudBrowserUrl($config)` a URL
  without the key.
- `cloudBrowserSession($sessionId)`: one running Cloud Browser session of the key's project and environment, with its
  `run_id`.
- `cloudBrowserRunInfo($runId)`: a Cloud Browser run's state, its time and bandwidth, and the API credits it costs.
- `cloudBrowserRunStop($runId)`: terminates a Cloud Browser run by its run id. It is sent once.
- `cloudBrowserSessionStop($sessionId)` is sent once: a failed connection throws at once, not sent again, since a
  stop that went through answers 404 when it is sent again.
- `startCrawl()` is sent once: a failed connection, an empty reply among them, throws at once, not sent again, since a
  replay starts a second crawl of the same seed.
- A Cloud Browser call whose 2xx answer is not a JSON object (an HTML page, an empty body, a JSON string or `null`)
  throws a `ScrapflyException` with the status: it returned `['message' => ...]` as if it were the answer.
  `crawlPromptAnswer()` and `crawlExtract()` throw it too for a JSON answer that is not an object.
- Every call that puts an id into its path (a Cloud Browser session, run, extension, vault or vault item, a crawl, a
  schedule) throws a `ConfigException` before any request for an id of `""`, `"."` or `".."`, which the HTTP client
  resolved to another route: `cloudBrowserExtensionDelete('..')` sent its `DELETE` to `/`.

## 0.2.0 (2026-12-04)

- The `axtree` format, a compact outline of the page's accessibility tree: `Format::Axtree` for a scrape (its
  `FormatOption`s apply: `axtree:no_links,only_content`) and `CrawlerContentFormat::Axtree` for a crawler's
  `contentFormats`.

## 0.1.0 (2026-11-30)

- PHP 8.6 support.
- `guzzlehttp/promises` is a declared dependency, `^2.6.0`: `scrapeBatchAsync()` returns its `PromiseInterface`, and
  2.6.0 is its first release that raises no deprecation on PHP 8.6. It was installed through `guzzlehttp/guzzle`
  already.
  To do: if your lock holds `guzzlehttp/promises` 2.5 or older, update it.
- The archive Composer installs no longer holds the tests, the examples and the development files.
- `BrowserConfig`'s `shareCdp` joins an existing named browser on a new tab.
- `BrowserConfig`'s `networkPolicy` takes a `NetworkPolicy`, which allows or blocks domains (with their subdomains) and
  IP addresses for the session: `NetworkPolicy::allow('web-scraping.dev')`, `NetworkPolicy::block('httpbin.dev')`.
  An allow rule blocks every host it does not match.

## 0.0.2 (2026-11-15)

- The docs name the proxy pools the API takes: `ProxyPool::PublicDatacenterPool` (the default), `PublicResidentialPool`
  and `PublicTorPool`, which are no longer marked deprecated. `ProxyPool::Basic`, `Unblocker`, `UnblockerUltra` and
  `Auto` stay, documented as pools the API does not accept yet (`ERR::PROXY::POOL_NOT_FOUND`).
- `unblocker` is no longer documented as deprecated. `asp` stays its deprecated alias.
- The `proxyPool` of `ScreenshotConfig` is documented as a value the Screenshot API ignores.
- The README and `examples/scrape.php` turn the Unblocker on with `unblocker: true` and name no pool the API does not
  accept yet.
- The version constant, sent in the `user-agent`, is the only code change since 0.0.1; the rest are docblocks.

## 0.0.1 (2026-11-03)

First release.

- Web Scraping API: `scrape()`, `scrapeProxified()` and `concurrentScrape()`, large objects fetched in place.
- Proxy pools: `ProxyPool::Basic`, `Unblocker`, `UnblockerUltra`, `Auto` and `PublicTorPool`. The `unblocker` and
  `asp` arguments are kept, deprecated, and sent as `asp`.
- Screenshot API and Extraction API.
- Batch: `scrapeBatch()` streams each result as its scrape finishes, JSON or msgpack parts, proxified parts as the
  target's response; `scrapeBatchAsync()` does the same on Guzzle's promises.
- Crawler API: start, status, URLs, contents, WARC (with `pages()`) and HAR artifacts, cancel, refresh, search,
  streamed and buffered prompt, JSON Schema extraction, and the `Crawl` helper.
- Cloud Browser API: the CDP URL builder, unblock, sessions, extensions, credential vaults and their linked
  service, debug recordings.
- Schedules, Monitoring API and `classify()`.
- Webhook signature verification.
- Typed exceptions carrying the API error code. A transport error never prints the API key.
