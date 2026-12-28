# Edge image: Caddy with the production Caddyfile and the static build of the web app (web/.output/public).
# Built by .github/workflows/deploy-env.yml per environment (the web app's API host is set at build time), with
# infra/prod as the context after the workflow copies the build into web/.
FROM caddy:2.11.9-alpine
COPY Caddyfile /etc/caddy/Caddyfile
COPY web /srv/web
# Fail the build on a Caddyfile error (placeholder hosts; the real ones come from the environment at run time).
RUN API_HOST=api.example.test SITE_HOST=example.test ACME_EMAIL=ops@example.test \
    caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
# The shared-host mode (plain HTTP behind another edge proxy) must parse too.
RUN CADDY_SITE_PREFIX=http:// EDGE_TRUSTED_PROXIES=172.31.241.0/24 API_HOST=api.example.test SITE_HOST=example.test \
    ACME_EMAIL=ops@example.test caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
