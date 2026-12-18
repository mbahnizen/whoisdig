<p align="center">
  <img src="docs/logo.svg" alt="WHOISDIG" width="80" />
</p>

<h1 align="center">WHOISDIG</h1>

<p align="center">
  <strong>Intelligent WHOIS, RDAP & DNS Lookup Engine</strong><br/>
  A fast, hybrid domain intelligence tool with IP geolocation, circuit breakers, and smart caching.<br><br>
  🚀 <b>Live Demo:</b> <a href="https://whoisdig.nizen.my.id">https://whoisdig.nizen.my.id</a>
</p>

<p align="center">
  <a href="https://github.com/mbahnizen/whoisdig/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/mbahnizen/whoisdig/ci.yml?branch=main&style=flat-square&label=CI" alt="CI" /></a>
  <img src="https://img.shields.io/badge/PHP-8.1%E2%80%938.4-8892BF?style=flat-square&logo=php" alt="PHP Version" />
  <img src="https://img.shields.io/badge/license-MIT-green?style=flat-square" alt="License" />
  <img src="https://img.shields.io/badge/status-stable-brightgreen?style=flat-square" alt="Status" />
  <img src="https://img.shields.io/badge/RDAP-supported-blue?style=flat-square" alt="RDAP" />
  <img src="https://img.shields.io/badge/Docker-ready-2496ED?style=flat-square&logo=docker" alt="Docker" />
</p>

---

## ✨ Features

| Feature | Description |
|---|---|
| **Hybrid Resolution** | WHOIS (Port 43) + RDAP (REST/JSON) with automatic fallback |
| **IANA Server Discovery** | Dynamically resolves authoritative WHOIS/RDAP servers per TLD |
| **Referral Chaining** | Follows WHOIS referrals up to 2 levels deep for accurate results |
| **IP Intelligence** | RDAP network data + GeoIP enrichment (location, ASN, ISP, proxy detection) |
| **Circuit Breaker** | Automatic fault isolation — prevents cascading failures from slow WHOIS servers |
| **Smart Cache (SWR)** | Stale-While-Revalidate file cache with file locking for high concurrency |
| **Bulk Processing** | Process up to 100 domains/IPs per run with progressive real-time UI updates |
| **Public Suffix List** | Accurate multi-level TLD resolution via Mozilla's PSL (auto-updated) |
| **DNS Dig** | Full DNS record lookup — A, AAAA, MX, NS, CNAME, TXT, SOA, SRV, PTR |
| **Rate Limiting** | File-based sliding window rate limiter with automatic garbage collection |
| **DNSSEC Detection** | Real-time DNSSEC status (Signed/Unsigned) with visual badges |
| **TLD Availability Check** | Instantly check alternative TLD availability (.com, .net, .org, .id, etc.) in one click |
| **Copy Summary** | Extract perfectly aligned monospaced summaries of domains and IPs for clean sharing |
| **Dark / Light Mode** | Responsive, glassmorphism UI built with Tailwind CSS |

---

## 📸 Screenshots

<details open>
<summary><strong>Click to hide screenshots</strong></summary>

### Domain WHOIS Lookup (Expanded)

![WHOIS Lookup Expanded](docs/screenshots/whois-expanded.png)

### IP Intelligence (Expanded Details)

![IP Details](docs/screenshots/ip-expanded.png)

### DNS Dig

![DNS Dig](docs/screenshots/dns-dig.png)

</details>

---

## 🚀 Quick Start

### Requirements

- PHP 8.1 or newer (8.3 in the Docker image)
- Extensions: `curl`, `intl` (IDN support), `mbstring`
- Outbound TCP port 43 for raw WHOIS (RDAP-only TLDs work without it)

### Installation

```bash
# Clone the repository
git clone https://github.com/mbahnizen/whoisdig.git
cd whoisdig

# Option 1: PHP built-in server (quick local testing)
php -S localhost:8000 -t public/
# → http://localhost:8000

# Option 2: Docker
docker compose up -d --build
# → http://localhost:8080

# Run the test suite (offline, deterministic)
php tests/run_tests.php
```

In production, point the web server's document root at `public/` and make `storage/` writable.

---

## 📡 API Usage

All endpoints are served from `public/api.php`.

### Domain WHOIS Lookup

```bash
GET /api.php?action=whois-single&domain=google.com
```

<details>
<summary><strong>Example Response</strong></summary>

```json
{
  "success": true,
  "domain": "google.com",
  "tld": "com",
  "registrar": "MarkMonitor Inc.",
  "whois_server": "whois.markmonitor.com",
  "created": "1997-09-15T04:00:00+0000",
  "updated": "2019-09-09T15:39:04+0000",
  "expires": "2028-09-13T07:00:00+0000",
  "status": ["clientDeleteProhibited", "clientTransferProhibited", "clientUpdateProhibited", "serverDeleteProhibited", "serverTransferProhibited", "serverUpdateProhibited"],
  "nameservers": ["ns1.google.com", "ns2.google.com", "ns3.google.com", "ns4.google.com"],
  "lifecycle": {
    "age_days": 10077,
    "days_until_expiry": 880
  },
  "raw": "<base64-encoded raw WHOIS output>"
}
```

</details>

### IP Intelligence

```bash
GET /api.php?action=whois-single&domain=8.8.8.8
```

<details>
<summary><strong>Example Response</strong></summary>

```json
{
  "success": true,
  "is_ip": true,
  "domain": "8.8.8.8",
  "organization": "Google LLC",
  "country": "US",
  "network_name": "GOGL",
  "cidr": "8.8.8.0/24",
  "ip_version": "v4",
  "asn": "AS15169",
  "asn_name": "GOOGLE",
  "hostname": "dns.google",
  "geo": {
    "country_name": "United States",
    "region": "Virginia",
    "city": "Ashburn",
    "isp": "Google LLC",
    "is_proxy": false,
    "is_hosting": true,
    "is_mobile": false
  },
  "ip_decimal": "134744072",
  "ip_hex": "08.08.08.08"
}
```

</details>

### Bulk WHOIS

```bash
POST /api.php?action=whois-bulk
Content-Type: application/json

{
  "domains": ["google.com", "github.com", "8.8.8.8"],
  "refresh": false
}
```

### DNS Dig

```bash
GET /api.php?action=dig&domain=google.com&type=MX
```

<details>
<summary><strong>Example Response</strong></summary>

```json
{
  "success": true,
  "domain": "google.com",
  "record_type": "MX",
  "results": ["10 smtp.google.com", "20 smtp2.google.com"]
}
```

</details>

### Force Refresh (bypass cache)

```bash
GET /api.php?action=whois-single&domain=example.com&refresh=1
```

---

## ☁️ Deployment

WHOISDIG ships as a Docker image and runs on any host that allows outbound HTTPS and TCP port 43.

| Target | Notes |
|---|---|
| **Linux VPS + nginx + Cloudflare** (recommended) | Full feature set, always warm. Step-by-step guide in [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md). |
| **Render** | `render.yaml` Blueprint included. Free tier sleeps when idle. |
| **Google Cloud Run** | `gcloud run deploy --source .` works; requires billing. |

Runtime settings are environment variables (rate limit, bulk size, CORS, trusted proxy header).
See `.env.example` and the configuration table in [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

Every push runs [CI](.github/workflows/ci.yml): PHP lint and tests on PHP 8.1–8.4, plus a Docker build and smoke test.

---

## 🏗️ Architecture

```
public/
├── index.php           # Frontend SPA
├── api.php             # API router (single entry point)
├── js/app.js           # Frontend logic (progressive loading)
└── css/app.css         # Styles (glassmorphism, dark/light)

config/
└── app.php             # Global config, autoloader, rate limiting

src/
├── Clients/
│   ├── WhoisClient.php     # Raw WHOIS (Port 43) with retry + circuit breaker
│   ├── RdapClient.php      # RDAP REST client with circuit breaker
│   └── GeoIpClient.php     # GeoIP enrichment (multi-provider fallback)
├── Parsers/
│   ├── WhoisParser.php     # Regex-based WHOIS response parser
│   ├── RdapParser.php      # Structured RDAP JSON parser
│   └── ReferralParser.php  # WHOIS referral server extractor
├── Resolvers/
│   ├── WhoisService.php    # Core orchestrator (hybrid resolution engine)
│   ├── WHOISChecker.php    # Public facade / entry point
│   ├── DigChecker.php      # DNS record resolver
│   └── IanaResolver.php    # IANA WHOIS/RDAP server discovery
└── Utils/
    ├── TargetValidator.php # Input normalization, strict hostname/IP validation, SSRF guard
    ├── TldResolver.php     # TLD detection via Mozilla PSL
    ├── Cache.php           # File-based SWR cache with flock()
    ├── CircuitBreaker.php  # Fault isolation for external services
    ├── SystemHelper.php    # Cross-platform file locking helpers
    └── Metrics.php         # JSONL performance logging

tests/                  # Deterministic test suite (php tests/run_tests.php)
docs/DEPLOYMENT.md      # VPS, Render and Cloud Run deployment guide

storage/
├── cache/              # Cached WHOIS/RDAP/GeoIP results
└── logs/               # Activity logs, metrics, rate-limit data
```

### How a lookup works

```
Browser → api.php → rate limit → WHOISChecker → WhoisService → TargetValidator
                                       ├── Is IP? → RDAP /ip → GeoIP enrichment → merge
                                       └── Is Domain? → TLD resolve → IANA discover
                                              ├── RDAP /domain (IANA bootstrap → rdap.org) → parse
                                              └── Fallback → WHOIS Port 43 → referral chain → parse
                                       Cache ←→ (all steps)
                                       CircuitBreaker ←→ (all external calls)
```

---

## ⚙️ Design Philosophy

### Why hybrid resolution?

Legacy WHOIS (Port 43) has the widest coverage, but modern TLDs (`.dev`, `.app`, `.page`) only support RDAP, and RDAP returns structured JSON. WHOISDIG tries **RDAP first** (official IANA bootstrap, then rdap.org) and falls back to **WHOIS over port 43** with referral chasing when no RDAP data is available.

### Why Stale-While-Revalidate cache?

WHOIS servers are slow (500ms–7s) and rate-limited. SWR ensures:

- **Instant responses** from cache for repeat queries
- **Background revalidation** when cache is stale
- **No thundering herd** — file locking prevents duplicate fetches

### Why circuit breakers?

External WHOIS/RDAP servers can be unreliable. The circuit breaker:

- Tracks failures per server
- Temporarily blocks requests to failing servers (cooldown period)
- Automatically recovers when the server comes back online

---

## 🔒 Security

- **Strict input validation** — Targets are normalized (pasted URLs, ports and trailing dots are stripped) and must be a valid hostname or IP address before any WHOIS, RDAP or DNS query is made. This blocks CRLF injection into port 43 queries and path tampering in RDAP URLs.
- **SSRF guard** — WHOIS referral servers and RDAP hosts must resolve to public IP addresses; the socket connects to the vetted IP, and RDAP requests are limited to HTTP(S).
- **Output encoding** — All dynamic values are HTML-escaped in the frontend, including quotes inside attributes.
- **Rate limiting** — Sliding window per client IP (default 300 units/hour). Each domain in a bulk or TLD check costs one unit. Behind a proxy, the real client IP is read from a configurable trusted header.
- **Short negative caching** — Failed upstream lookups are cached for 60 seconds only, so a transient outage is not served for an hour.
- **Hardening headers** — `X-Content-Type-Options`, `X-Frame-Options` and `Referrer-Policy`; Apache and PHP version banners are disabled in the image.
- **Storage protection** — `storage/` sits outside the document root; logs strip control characters.
- **Error isolation** — Internal errors are logged; clients receive generic messages.

---

## 🗺️ Roadmap

- [ ] IPv6 PTR lookup support
- [ ] WHOIS response diffing (track changes over time)
- [ ] Webhook notifications for domain expiry
- [ ] REST API authentication (API keys)
- [x] Docker image & Container support (with local `docker-compose` and Cloud Run deployment)
- [ ] Export results (CSV / JSON)
- [ ] Batch upload via file (CSV/TXT)

---

## 🤝 Contributing

Contributions are welcome! Please follow these steps:

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/amazing-feature`)
3. Commit your changes (`git commit -m 'Add amazing feature'`)
4. Push to the branch (`git push origin feature/amazing-feature`)
5. Open a Pull Request

Please ensure your code:

- Follows the existing code structure
- Includes appropriate error handling
- Does not introduce new external dependencies without discussion

---

## 📄 License

This project is licensed under the **MIT License** — see the [LICENSE](LICENSE) file for details.

---

<p align="center">
  Built with ❤️ for the domain intelligence community
</p>
