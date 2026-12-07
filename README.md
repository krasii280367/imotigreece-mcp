# imotigreece-mcp

Read-only **MCP (Model Context Protocol) server** for property search, market statistics and listing details at [imotigreece.com](https://imotigreece.com) — Halkidiki and Thessaloniki, Greece.

- **Endpoint:** https://imotigreece.com/mcp/ (Streamable HTTP; modern `2026-07-28` and legacy `2025-11-25`)
- **Auth:** `Authorization: Bearer <token>`
- **Registry:** `com.imotigreece/mcp` in the official MCP Registry
- **Manifest:** https://imotigreece.com/.well-known/mcp-manifest.json

## Tools

| Tool | Purpose |
|---|---|
| `search_properties` | Search published listings by `region`, `min_price`, `max_price`, `property_type`, `limit` |
| `get_market_stats` | Listing count, min/max/median price, median €/m², top cities and types for a region |
| `get_property_details` | One property by id: price, size, land, rooms, year, coordinates, gallery, features, description |

Regions: Thessaloniki (Солун), Continental Halkidiki / Nea Kallikratia, Kassandra, Sithonia, Athos coast (Ierissos), Halkidiki, or a city name/slug.

All tools are read-only (`readOnlyHint: true`). Sold listings are excluded from search and stats.

## Requirements

- PHP 8.1+ with `curl`, `json`, `mbstring` (PHP 8.4 is used in production)
- WordPress with Essential Real Estate (`real_estate_*` post meta, `property-*` taxonomies)
- Apache with `mod_rewrite` (or equivalent)

## Install

```bash
composer install --no-dev --optimize-autoloader
```

Place this directory inside the WordPress root, e.g. `public_html/mcp/`, so that `dirname(__DIR__)` is the WordPress root (or set `site_root`/`IG_MCP_SITE_ROOT`).

1. Copy `config.example.php` to `config.php` and set a strong token, **or** set `IG_MCP_TOKEN` and `IG_MCP_SITE_ROOT`.
2. `chmod 600 config.php`; make `mcp_sessions/`, `mcp_data/`, `logs/` writable by PHP.
3. Keep the included `.htaccess`: it forwards `Authorization`, blocks `vendor/`, `mcp_sessions/`, `mcp_data/`, `logs/`, `config.php`, and rewrites `/mcp/` to `mcp-server.php`.
4. Wait for opcache (~30 s on shared hosting) and test.

## Test

The MCP Streamable HTTP flow needs protocol negotiation; a raw `tools/list` without the protocol envelope returns `400 Session ID required`. Use an MCP client/SDK or `server/discover`.

```bash
TOKEN=$(cat ~/.config/imotigreece/mcp-token)
curl -s -X POST https://imotigreece.com/mcp/ \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","method":"server/discover","id":1,"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{},"io.modelcontextprotocol/clientInfo":{"name":"curl","version":"1"}}}'
```

## Stdio bridge (Docker / Glama / MCP Inspector)

The hosted server is Streamable HTTP. For stdio-only clients, `stdio-server.php` exposes the same three tools and forwards calls to the hosted endpoint.

```bash
docker build -t imotigreece-mcp-stdio .
docker run -i --rm -e IG_MCP_TOKEN="<bearer-token>" imotigreece-mcp-stdio
```

- Without `IG_MCP_TOKEN`, `initialize` and `tools/list` still work (useful for Glama introspection); tool calls return a clear configuration error.
- `IG_MCP_ENDPOINT` defaults to `https://imotigreece.com/mcp/`.
- The token is passed at runtime and is never baked into the image.
- Glama: the repository includes `glama.json` and a `Dockerfile` with a stdio entrypoint. The hosted endpoint can also be listed via Glama's hosted connectors/registry sync.

## Public read-only endpoint

For clients that cannot send a Bearer token (for example the OpenAI plugin scan), deploy a tiny wrapper next to the private endpoint:

```php
<?php
define( 'IG_MCP_PUBLIC', true );
require __DIR__ . '/../mcp/mcp-server.php';
```

Put it at `mcp-open/mcp-server.php` with a rewrite that maps `/mcp-open/` to it. Public mode uses the same read-only tools, skips auth and applies a stricter limit (60 req/60 s per IP). Keep `/mcp/` with Bearer for anything sensitive.

Live public endpoint: https://imotigreece.com/mcp-open/

## Security

- Static Bearer token; constant-time comparison; token never logged.
- POST only, body ≤64 KB, rate limit 120 req/60 s per IP.
- Origin allowlist; `config.php`, `vendor/`, sessions, data and logs are denied over HTTP.
- Read-only data; no personal data is exposed.
- Rotate the token by changing `config.php` and restarting clients (~40 s opcache).

## Licence

MIT.
