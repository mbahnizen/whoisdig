# Deploying WHOISDIG

WHOISDIG is a PHP 8.3 application packaged as a Docker image. This guide covers the
recommended setup (a Linux VPS behind Cloudflare) and two fallbacks.

## Runtime requirements

| Requirement | Used for | If missing |
| :--- | :--- | :--- |
| PHP 8.1+ (8.3 in the image) with `curl`, `intl`, `mbstring` | Everything | App does not start / IDN lookups fail |
| Outbound TCP **port 43** | Raw WHOIS for TLDs without RDAP | Those TLDs fail; RDAP TLDs still work |
| Outbound HTTPS | RDAP, DNS-over-HTTPS, GeoIP, Public Suffix List | Core lookups fail |
| Writable `storage/` | Cache, logs, rate-limit counters | Cache and rate limiting stop working |
| Document root = `public/` | Keeps source code private | Source code exposed |

Many shared hosting plans block outbound port 43 or disable `fsockopen`, so a VPS or a
Docker host is preferred.

---

## Option A (recommended): Linux VPS + Docker + nginx + Cloudflare

Target layout:

```
Browser ──HTTPS──> Cloudflare (proxied DNS) ──HTTPS──> nginx on the VPS ──HTTP──> 127.0.0.1:8080 (WHOISDIG container)
```

The container is published on `127.0.0.1` only, so nothing reaches it except nginx.

### 1. Pre-flight checks (do not change anything yet)

Run these on the VPS and note the results. Other sites may already live on this server,
so do not stop, replace or reconfigure existing services.

```bash
cat /etc/os-release | head -3                    # OS and version
free -h && df -h /                               # memory and disk (the app needs ~300 MB RAM)
sudo ss -ltnp                                    # ports in use and which process owns them
systemctl is-active nginx apache2 caddy 2>/dev/null
docker --version && docker compose version       # Docker installed?
ls /etc/nginx/sites-enabled/ 2>/dev/null         # existing nginx sites
timeout 5 bash -c '</dev/tcp/whois.iana.org/43' && echo "port 43 OK" || echo "port 43 BLOCKED"
```

Decide from the results:

- **Port 80/443 owner.** If nginx already serves other sites, add one new server block (step 4).
  If Apache, Caddy or Traefik owns 80/443, add the equivalent virtual host there instead of
  installing nginx.
- **Host port.** If `8080` is taken, pick a free one (e.g. `8090`) and set `WHOISDIG_HOST_PORT`.
- **Port 43.** If blocked, WHOISDIG still works for RDAP TLDs. Check the provider's firewall.

### 2. Install Docker (only if missing)

Ubuntu/Debian, using Docker's official repository:

```bash
sudo apt-get update
sudo apt-get install -y ca-certificates curl
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo $VERSION_CODENAME) stable" \
  | sudo tee /etc/apt/sources.list.d/docker.list > /dev/null
sudo apt-get update
sudo apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

### 3. Run the container

```bash
sudo mkdir -p /opt/whoisdig && sudo chown "$USER" /opt/whoisdig
git clone https://github.com/mbahnizen/whoisdig.git /opt/whoisdig
cd /opt/whoisdig
cp .env.example .env
# Edit .env:
#   WHOISDIG_HOST_PORT=8080            (or the free port chosen in step 1)
#   WHOISDIG_TRUSTED_PROXY_HEADER=X-Real-IP
#   WHOISDIG_CORS_ORIGIN=https://whoisdig.nizen.my.id
docker compose up -d --build
curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8080/      # expect 200
curl -s "http://127.0.0.1:8080/api.php?action=whois-single&domain=example.com" | head -c 300
```

### 4. Cloudflare DNS record

In the Cloudflare dashboard for `nizen.my.id` → **DNS → Records → Add record**:

| Type | Name | Content | Proxy status | TTL |
| :--- | :--- | :--- | :--- | :--- |
| `A` | `whoisdig` | `<VPS public IPv4>` | Proxied (orange cloud) | Auto |
| `AAAA` (only if the VPS has IPv6) | `whoisdig` | `<VPS public IPv6>` | Proxied | Auto |

This publishes `https://whoisdig.nizen.my.id`.

### 5. TLS between Cloudflare and the VPS (Origin Certificate)

1. Cloudflare → **SSL/TLS → Origin Server → Create Certificate** for
   `whoisdig.nizen.my.id` (RSA, 15 years). Save the certificate and private key on the VPS:
   ```bash
   sudo mkdir -p /etc/ssl/cloudflare
   sudo nano /etc/ssl/cloudflare/whoisdig.pem     # paste the certificate
   sudo nano /etc/ssl/cloudflare/whoisdig.key     # paste the private key
   sudo chmod 600 /etc/ssl/cloudflare/whoisdig.key
   ```
2. Cloudflare → **SSL/TLS → Overview**: set the mode to **Full (strict)**.
   Check first that no other subdomain on this zone relies on Flexible mode; if one does,
   use a Configuration Rule to set Full (strict) for `whoisdig.nizen.my.id` only.

### 6. nginx server block

Install nginx only if nothing else owns ports 80/443 (`sudo apt-get install -y nginx`).

Create `/etc/nginx/conf.d/cloudflare-realip.conf` from Cloudflare's published ranges, so
nginx trusts the visitor IP only when the request really comes from Cloudflare:

```bash
{
  for ip in $(curl -fsS https://www.cloudflare.com/ips-v4) $(curl -fsS https://www.cloudflare.com/ips-v6); do
    echo "set_real_ip_from $ip;"
  done
  echo "real_ip_header CF-Connecting-IP;"
} | sudo tee /etc/nginx/conf.d/cloudflare-realip.conf
```

Create `/etc/nginx/sites-available/whoisdig`:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name whoisdig.nizen.my.id;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;    # nginx < 1.25: remove this line and use "listen 443 ssl http2;"
    server_name whoisdig.nizen.my.id;

    ssl_certificate     /etc/ssl/cloudflare/whoisdig.pem;
    ssl_certificate_key /etc/ssl/cloudflare/whoisdig.key;

    # Bulk lookups can take a while
    proxy_read_timeout 300s;
    client_max_body_size 1m;

    location / {
        proxy_pass http://127.0.0.1:8080;     # match WHOISDIG_HOST_PORT
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;   # overwrites any client-supplied value
        proxy_set_header X-Forwarded-Proto https;
    }
}
```

Enable and reload (the test must pass before reloading, so other sites are not affected):

```bash
sudo ln -s /etc/nginx/sites-available/whoisdig /etc/nginx/sites-enabled/whoisdig
sudo nginx -t && sudo systemctl reload nginx
```

### 7. Verify

```bash
curl -s -o /dev/null -w "%{http_code}\n" https://whoisdig.nizen.my.id/           # 200
curl -s "https://whoisdig.nizen.my.id/api.php?action=whois-single&domain=google.com" | head -c 200
```

Then in a browser:

1. Look up `google.com` → registrar, dates and nameservers appear.
2. Look up a ccTLD served over WHOIS only (for example a `.id` domain) → proves port 43 works.
3. Switch to **DNS Dig**, query `google.com` MX → records appear.
4. Paste 3 domains at once → results stream in one by one.

### 8. Updating

```bash
cd /opt/whoisdig && git pull && docker compose up -d --build
```

### Without Docker (nginx + PHP-FPM)

If Docker is not wanted, install `php8.3-fpm php8.3-curl php8.3-intl php8.3-mbstring`, clone
to `/opt/whoisdig`, make `storage/` writable by `www-data`, and point nginx at it with
`root /opt/whoisdig/public;` and a standard `location ~ \.php$ { fastcgi_pass unix:/run/php/php8.3-fpm.sock; include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; }`
block. Keep the `cloudflare-realip.conf` file from step 6: nginx then hands PHP the real visitor IP
in `REMOTE_ADDR`, so `WHOISDIG_TRUSTED_PROXY_HEADER` stays empty.

---

## Option B: Render (free Docker hosting)

`render.yaml` is a ready Blueprint: Render Dashboard → **New → Blueprint** → select this repo.

- Free instances sleep after inactivity, so the first visit can take 30–60 seconds.
- Add the custom domain in Render, then in Cloudflare create
  `CNAME whoisdig → <service>.onrender.com` (DNS only at first, until Render issues the certificate).
- Set `WHOISDIG_TRUSTED_PROXY_HEADER=X-Forwarded-For` only if the service is reached exclusively
  through Render's proxy.

## Option C: Google Cloud Run

The Dockerfile reads `$PORT`, so `gcloud run deploy whoisdig --source . --allow-unauthenticated`
still works. Cloud Run requires an active billing account.

---

## Configuration reference

| Variable | Default | Purpose |
| :--- | :--- | :--- |
| `PORT` | `8080` | Port Apache listens on inside the container |
| `WHOISDIG_HOST_PORT` | `8080` | Host port (docker compose, bound to 127.0.0.1) |
| `WHOISDIG_CORS_ORIGIN` | `*` | `Access-Control-Allow-Origin` for the API |
| `WHOISDIG_TRUSTED_PROXY_HEADER` | empty | Header holding the client IP behind a trusted proxy |
| `WHOISDIG_RATE_LIMIT` | `300` | Lookup units per client per window |
| `WHOISDIG_RATE_WINDOW` | `3600` | Rate-limit window in seconds |
| `WHOISDIG_MAX_BULK` | `100` | Maximum domains per bulk request |
