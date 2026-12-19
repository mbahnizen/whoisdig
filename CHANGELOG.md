# Changelog

All notable changes to WHOISDIG are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.2.1] — 2026-12-19

### Fixed
- Docker image: the `intl` extension failed to load because purging `libicu-dev` also removed the ICU runtime library. Runtime libraries of compiled extensions are now kept, and the build fails if `intl`, `curl` or `mbstring` is missing. Internationalized domains (`bücher.de`) work again in WHOIS and DNS Dig.
- DNS Dig reports the DNS response code: a name that does not exist shows `NXDOMAIN`, and `SERVFAIL`/`REFUSED` answers are shown as errors instead of an empty "No records found".
- DNS Dig no longer shows the parent zone's SOA from the Authority section as if it were an answer.
- CNAME targets met on the way to the requested type are listed separately (`via CNAME ...`) instead of being mixed into A/AAAA results.
- `ANY` queries fall back to the next DNS-over-HTTPS resolver when one does not support them (RFC 8482); each answer is labelled with its record type.
- IPv6 PTR lookups are supported (`ip6.arpa`).
- An IP address queried with a type other than PTR returns a clear error instead of an empty result.
- Unsupported record type errors include the queried domain.
- Frontend: internationalized domains are read whole (`bücher.de` was read as `cher.de`), IPv6 addresses are recognised, invalid IPv4 such as `999.999.999.999` is ignored, and Dig shows a message instead of doing nothing when no input fits the selected record type.
- Dig cards show the name as typed next to the punycode or reverse name that was queried.

---

## [2.2.0] — 2026-12-18

### Security
- Strict validation of every lookup target (`TargetValidator`): only valid hostnames or IP addresses reach WHOIS sockets, RDAP URLs or DNS queries. Blocks CRLF injection into port 43 queries and RDAP path tampering.
- Frontend `escapeHtml()` now escapes quotes, closing an attribute-injection XSS through values such as registrar names or the queried domain.
- SSRF guard: WHOIS referral servers and RDAP hosts must resolve to public IPs; WHOIS sockets connect to the vetted IP; RDAP requests (and redirects) are limited to HTTP(S).
- Rate limiting now charges one unit per domain for bulk, DNS bulk and TLD checks, and can read the real client IP from a trusted proxy header (`WHOISDIG_TRUSTED_PROXY_HEADER`).
- TLD availability check validates the base name and every requested suffix.
- Log lines strip control characters; lookup exceptions are no longer returned to clients.
- Security headers on the page and API; Apache/PHP version banners disabled in the image.

### Changed
- Docker image moved to PHP 8.3 with the production `php.ini`.
- `docker-compose.yml` binds to `127.0.0.1` and reads settings from `.env` (see `.env.example`).
- Limits are configurable: `WHOISDIG_RATE_LIMIT` (default 300/hour), `WHOISDIG_RATE_WINDOW`, `WHOISDIG_MAX_BULK` (default 100).
- Failed lookups are cached for 60 seconds instead of an hour.
- Pasted URLs (`https://example.com/path`), ports and trailing dots are accepted and normalized.
- All API and UI text is in English.
- Deployment docs rewritten (`docs/DEPLOYMENT.md`): VPS + nginx + Cloudflare as the primary target, Render and Cloud Run as alternatives.

### Fixed
- WHOIS referral parser no longer reads `https://...` referral values as a host named `https`.
- RDAP client rejects non-JSON success responses.
- Test suite is fully offline (mocked IANA resolver); stale negative-cache and live DNS assertions corrected.

### Removed
- Cloud Run deploy workflow and Firebase Hosting config (the GCP project is no longer active). Replaced by a CI workflow that lints, tests on PHP 8.1–8.4 and smoke-tests the Docker image.

---

## [2.1.0] — 2026-04-18

### Added
- Complete Wasmer Edge deployment configuration (`app.yaml`, `wasmer.toml`)
- Persistent storage volume integration for Wasmer Edge
- TLD Preference Memory — learns and caches RDAP preference per-TLD when WHOIS fails

### Changed
- Reverted to `command: run` for Wasmer Edge to bypass `staticfile` auto-detection
- Removed `LOCK_EX` and file locking (`flock`) across all utilities (Cache, Metrics, CircuitBreaker) to fix `errno 29` (ESPIPE) errors on WASI S3 volumes
- Replaced `fopen` and `fwrite` with atomic `file_put_contents` for S3 object compatibility

### Fixed
- Wasmer Edge auto-detection aggressively switching to `static-web-server` by renaming `index.html` to `index.php`
- UI ghost gaps when information cards expand by collapsing padding and borders
- Suppressed filesystem warnings for restrictive WASI environments

---

## [2.0.0] — 2026-04-18

### Added
- Security hardening: XSS prevention, CORS configuration, error isolation
- Storage protection via `.htaccess`
- `.gitignore` for clean repository hygiene
- Configurable CORS origin via `WHOISDIG_CORS_ORIGIN` environment variable
- `LOCK_EX` on all file writes for concurrency safety

### Changed
- Unified cache system — removed redundant `SimpleCache`, using single SWR `Cache` only
- `sanitizeInput()` no longer applies `htmlspecialchars()` (moved to output layer)
- Refresh flag now properly passes through all layers (API → Checker → Service)
- Bulk endpoints capped at `set_time_limit(300)` instead of unlimited
- Exception messages are no longer exposed to API clients
- RDAP URL construction uses regex-based path normalization
- `ip2long()` uses unsigned conversion for 32-bit PHP compatibility

### Fixed
- DNS constant crash for unsupported record types (`AXFR` removed)
- IPv6 address handling in IP decimal/hex conversion
- RDAP URL double-path issue (`/domain/domain/...`)
- Integration test updated for IP lookup support (no longer stale)

### Removed
- `SimpleCache` class from `config/app.php`
- `AXFR` from valid DNS record types
- Inline `onclick` handlers from frontend (replaced with `addEventListener`)

---

## [1.3.0] — 2026-04-18

### Added
- Dark/light theme toggle with persistent preference
- Glassmorphism card UI with smooth micro-animations
- Summary row collapse on card expand
- Progressive loading with skeleton cards
- Smart input parser (auto-detects domains vs IPs)
- Domain/IP counter in input area
- Force Refresh checkbox in UI

### Changed
- Frontend refactored into separate HTML, CSS, and JS files
- Card components redesigned for information density
- Filter bar with status-based filtering (Registered / Available / Error)

---

## [1.2.0] — 2026-04-17

### Added
- Hybrid WHOIS + RDAP resolution engine
- RDAP-first strategy for modern TLDs (`.dev`, `.app`, `.page`, `.google`)
- WHOIS referral chaining (up to 2 levels deep)
- IANA-based WHOIS server discovery
- RDAP bootstrap JSON fallback for server resolution
- Circuit breaker pattern for external service resilience
- Stale-While-Revalidate (SWR) cache with file locking
- Public Suffix List integration (auto-download + fallback)
- Domain lifecycle analysis (age, days until expiry)
- Metrics logging (JSONL format)

### Changed
- Architecture refactored into modular service layers (Clients, Parsers, Resolvers, Utils)
- Cache moved from `SimpleCache` to purpose-built `Cache` class with SWR semantics

---

## [1.1.0] — 2026-04-17

### Added
- IP address intelligence via RDAP `/ip` endpoint
- GeoIP enrichment with multi-provider fallback (ip-api.com → ipwho.is)
- ASN, ISP, and proxy/VPN/hosting detection
- Reverse DNS (PTR) lookup for IP addresses
- IP technical details (decimal, hex conversion)
- Dedicated IP intelligence card in frontend
- Negative caching for failed GeoIP lookups

### Changed
- `WhoisService` now auto-detects IP vs domain input
- Frontend dynamically renders IP cards vs domain cards

---

## [1.0.0] — 2026-04-17

### Added
- Core WHOIS domain lookup via Port 43
- DNS record lookup (A, AAAA, MX, NS, CNAME, TXT, SOA, SRV, PTR)
- Bulk domain processing (up to 500 domains)
- File-based rate limiting (120 requests/hour per IP)
- Input validation and sanitization
- Activity logging
- Responsive frontend interface
- API router with 4 endpoints (`whois-single`, `whois-bulk`, `dig`, `dig-bulk`)
