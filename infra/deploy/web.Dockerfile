# The entry image: the web app's static build, served by Caddy. Built from the repository's top folder.
FROM node:22-bookworm-slim AS build
RUN corepack enable
WORKDIR /src
# Some of the web app's tests and scripts read beside it; the build itself needs only this folder.
COPY apps/web/ ./
RUN pnpm install --frozen-lockfile
# The addresses and names are written into the pages, so they are needed here. The privacy policy and the terms must say
# who runs the service and how to reach them: an empty value stops the build.
ARG NUXT_PUBLIC_API_BASE
ARG NUXT_PUBLIC_SITE_URL
ARG NUXT_PUBLIC_CONTACT_EMAIL
ARG NUXT_PUBLIC_OPERATOR_NAME
RUN case "$NUXT_PUBLIC_API_BASE" in https://*) ;; *) echo "NUXT_PUBLIC_API_BASE must be an https address"; exit 1 ;; esac \
 && case "$NUXT_PUBLIC_SITE_URL" in https://*) ;; *) echo "NUXT_PUBLIC_SITE_URL must be an https address"; exit 1 ;; esac \
 && [ -n "$NUXT_PUBLIC_CONTACT_EMAIL" ] && [ -n "$NUXT_PUBLIC_OPERATOR_NAME" ] \
 && NUXT_PUBLIC_API_BASE="$NUXT_PUBLIC_API_BASE" NUXT_PUBLIC_SITE_URL="$NUXT_PUBLIC_SITE_URL" \
    NUXT_PUBLIC_CONTACT_EMAIL="$NUXT_PUBLIC_CONTACT_EMAIL" NUXT_PUBLIC_OPERATOR_NAME="$NUXT_PUBLIC_OPERATOR_NAME" pnpm build

FROM caddy:2.11.9-alpine
COPY infra/deploy/Caddyfile /etc/caddy/Caddyfile
COPY --from=build /src/.output/public /srv/web
# Fail the build on a Caddyfile error (placeholder hosts; the real ones come from the environment at run time).
RUN API_HOST=api.example.test SITE_HOST=example.test EDGE_SUBNET=172.31.241.0/24 \
    caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
