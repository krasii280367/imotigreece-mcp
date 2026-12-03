# Stdio bridge image for stdio-only MCP clients (Glama introspection, Inspector).
# It exposes the same tool catalogue as https://imotigreece.com/mcp/ and
# forwards tool calls to that hosted Streamable HTTP endpoint.

FROM composer:2 AS deps
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --optimize-autoloader

FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libonig-dev \
    && docker-php-ext-install curl mbstring \
    && apt-get purge -y --auto-remove libcurl4-openssl-dev libonig-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY --from=deps /app/vendor ./vendor
COPY stdio-server.php ./

ENV IG_MCP_ENDPOINT=https://imotigreece.com/mcp/
# IG_MCP_TOKEN is intentionally NOT baked into the image. Pass it at runtime:
#   docker run -i --rm -e IG_MCP_TOKEN=... imotigreece-mcp-stdio

ENTRYPOINT ["php", "stdio-server.php"]
