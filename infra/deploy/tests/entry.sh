#!/usr/bin/env bash
# Starts Malyaty's entry behind a stand-in for the server's front door, the way a server has them, and checks what the
# two hand on. .github/workflows/images.yml runs it. Never on a server: it makes and removes networks and containers.
#
#   entry.sh <entry image>
#
# The API is a stand-in that answers with the client address and scheme it was told: with those wrong, the rate limits
# would count everybody as one visitor, and sign-in cookies would not be secure.
set -euo pipefail
IMAGE="${1:?entry image}"
FROM="$(cd "$(dirname "$0")/.." && pwd)"
CADDY="$(sed -n 's/^FROM \(caddy:.*\)/\1/p' "$FROM/web.Dockerfile")"
WORK="$(mktemp -d)"
PROJECT=malyaty-entry-test
FRONT=18080
export VERSION=v0.0.0 REGISTRY=unused NETWORK_SUBNET=172.31.250.0/24 EDGE_SUBNET=172.31.251.0/24 EDGE_NETWORK="$PROJECT-edge"
export SITE_HOST=malyaty.example.test API_HOST=api.malyaty.example.test POSTGRES_ADMIN_PASSWORD=x POSTGRES_APP_PASSWORD=x REDIS_PASSWORD=x

cp "$FROM/compose.yaml" "$WORK/"
touch "$WORK/app.env"
cat > "$WORK/stub.yaml" <<YAML
services:
  entry: { image: "$IMAGE", depends_on: !reset [] }
  app:
    image: "$CADDY"
    depends_on: !reset []
    healthcheck: !override { test: ["CMD-SHELL", "wget -q -O /dev/null http://127.0.0.1:8080/"], interval: 2s, retries: 20 }
    command: ["caddy", "respond", "--listen", ":8080", "--body", "client={http.request.header.X-Forwarded-For} scheme={http.request.header.X-Forwarded-Proto}"]
YAML
cat > "$WORK/front.Caddyfile" <<'CADDY'
{
	auto_https off
}
:80 {
	reverse_proxy malyaty-edge:80 {
		# This test has no TLS. The real front door says https by itself.
		header_up X-Forwarded-Proto https
	}
}
CADDY
dc() { docker compose -p "$PROJECT" --project-directory "$WORK" -f "$WORK/compose.yaml" -f "$WORK/stub.yaml" "$@"; }
down() {
  docker rm -f "$PROJECT-front" > /dev/null 2>&1 || true
  dc down -v > /dev/null 2>&1 || true
  docker network rm "$EDGE_NETWORK" > /dev/null 2>&1 || true
}
trap 'down; rm -rf "$WORK"' EXIT
get() { curl -fsS -m 5 --retry 10 --retry-delay 1 --retry-all-errors -H "Host: $1" "${@:3}" "http://127.0.0.1:$FRONT$2"; }
expect() { # <what> <expected part> <found>
  [[ "$3" == *"$2"* ]] || { echo "$1: expected '$2', found '$3'" >&2; docker logs --tail 20 "$PROJECT-front" >&2; dc logs --tail 20 >&2; exit 1; }
  echo "$1: ok"
}

docker network create --subnet "$EDGE_SUBNET" "$EDGE_NETWORK" > /dev/null
docker run -d --name "$PROJECT-front" --network "$EDGE_NETWORK" -p "127.0.0.1:$FRONT:80" -v "$WORK/front.Caddyfile:/etc/caddy/Caddyfile:ro" "$CADDY" > /dev/null
dc up -d --wait entry app
expect "the site" "<title" "$(get "$SITE_HOST" /)"
expect "the product's shell for a page that is not pre-rendered" "<" "$(get "$SITE_HOST" /app/accounts)"
expect "the product is not for search engines" "noindex" "$(get "$SITE_HOST" /app -o /dev/null -D -)"
expect "the site cannot be framed" "DENY" "$(get "$SITE_HOST" / -o /dev/null -D -)"
answer="$(get "$API_HOST" /api/v1/x -H 'X-Forwarded-For: 203.0.113.9')"
expect "the API gets the scheme" "scheme=https" "$answer"
client="${EDGE_SUBNET%.0/24}.1" # this machine itself, as Docker's network shows it to the front door
dc config --format json > "$WORK/config.json"
# As Laravel reads it: from the right, the first address that is not one of the trusted proxies is the visitor.
python3 -I - "$WORK/config.json" "$answer" "$client" <<'PY'
import ipaddress, json, sys
config, answer, client = json.load(open(sys.argv[1])), sys.argv[2], sys.argv[3]
hops = [h.strip() for h in answer.split("client=")[1].split(" scheme=")[0].split(",")]
if hops[0] != client or "203.0.113.9" in hops:
    sys.exit(f"the API would take {hops[0]} for the visitor, not {client} (X-Forwarded-For: {hops})")
trusted = [ipaddress.ip_network(n) for n in config["services"]["app"]["environment"]["TRUSTED_PROXIES"].split(",")]
bad = [h for h in hops[1:] if not any(ipaddress.ip_address(h) in n for n in trusted)]
if bad:
    sys.exit(f"the API would not trust its own proxies {bad}")
print("the API gets the visitor's address, and a visitor cannot name a false one: ok")
if any(s.get("ports") for s in config["services"].values()):
    sys.exit("a service would take a port of the server")
print("no port of the server is taken: ok")
PY
