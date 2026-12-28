#!/usr/bin/env bash
# Starts Malyaty's edge beside another site, behind a proxy that both share, in the two ways of README.md ("Shared
# server"), and checks that the two sites do not disturb each other. .github/workflows/images.yml runs it.
#
#   shared-host.sh <edge image>
#
# The API is a stand-in that answers with the client address and scheme it was told: with those wrong, the rate limits
# would count everybody as one visitor, and sign-in cookies would not be secure.
set -euo pipefail
IMAGE="${1:?edge image}"
PROD="$(cd "$(dirname "$0")/.." && pwd)"
CADDY="$(sed -n 's/^FROM //p' "$PROD/web.Dockerfile")"
WORK="$(mktemp -d)"
PROJECT=malyaty-shared-test
# A port of its own on the neighbour's side, so that the test also runs where port 80 is taken.
FRONT=18080

export COMPOSE_PROJECT_NAME="$PROJECT" NETWORK_SUBNET=172.31.250.0/24 EDGE_SUBNET=172.31.251.0/24 EDGE_NETWORK="$PROJECT-edge"
export EDGE_PORT=18480 REGISTRY=unused IMAGE_TAG=unused SITE_HOST=malyaty.example.test API_HOST=api.malyaty.example.test
export ACME_EMAIL=ops@example.test POSTGRES_ADMIN_PASSWORD=x POSTGRES_APP_PASSWORD=x REDIS_PASSWORD=x

cp "$PROD"/compose*.yaml "$WORK/"
touch "$WORK/app.env"
cat > "$WORK/stub.yaml" <<YAML
services:
  caddy: { image: "$IMAGE", depends_on: !reset [] }
  app:
    image: "$CADDY"
    depends_on: !reset []
    command: ["caddy", "respond", "--listen", ":8080", "--body", "client={http.request.header.X-Forwarded-For} scheme={http.request.header.X-Forwarded-Proto}"]
YAML
cat > "$WORK/front.Caddyfile" <<'CADDY'
{
	auto_https off
}
http://other.example.test {
	respond "the other site"
}
http://malyaty.example.test, http://api.malyaty.example.test {
	reverse_proxy {$UPSTREAM} {
		# This test has no TLS. A proxy with TLS says https by itself.
		header_up X-Forwarded-Proto https
	}
}
CADDY

dc() { docker compose --project-directory "$WORK" -f "$WORK/compose.yaml" -f "$WORK/compose.shared-host.yaml" -f "$WORK/$edge" -f "$WORK/stub.yaml" "$@"; }
down() {
  docker rm -f "$PROJECT-front" > /dev/null 2>&1 || true
  [[ -z "${edge:-}" ]] || dc down -v > /dev/null 2>&1 || true
  docker network rm "$EDGE_NETWORK" > /dev/null 2>&1 || true
}
trap 'down; rm -rf "$WORK"' EXIT

get() { curl -fsS -m 5 --retry 10 --retry-delay 1 --retry-all-errors -H "Host: $1" "http://127.0.0.1:$FRONT$2"; }
expect() { # <what> <expected part> <found>
  [[ "$3" == *"$2"* ]] || { echo "$mode: $1: expected '$2', found '$3'" >&2; docker logs --tail 20 "$PROJECT-front" >&2; dc logs --tail 20 >&2; exit 1; }
  echo "$mode: $1: ok"
}

for mode in network port; do
  edge="compose.edge-$mode.yaml"
  docker network create --subnet "$EDGE_SUBNET" "$EDGE_NETWORK" > /dev/null
  if [[ $mode == network ]]; then
    front=(--network "$EDGE_NETWORK" -p "127.0.0.1:$FRONT:80" -e UPSTREAM=malyaty-edge:80)
  else
    # On the server itself: the host's network, as a Caddy installed with apt has it.
    front=(--network host -e "UPSTREAM=127.0.0.1:$EDGE_PORT")
    sed -i "s#^{\$#{\n\thttp_port $FRONT#;t" "$WORK/front.Caddyfile"
  fi
  docker run -d --name "$PROJECT-front" "${front[@]}" -v "$WORK/front.Caddyfile:/etc/caddy/Caddyfile:ro" "$CADDY" > /dev/null
  expect "the other site before" "the other site" "$(get other.example.test /)"
  dc up -d caddy app > /dev/null 2>&1

  expect "the site" "<title>" "$(get malyaty.example.test /)"
  answer="$(get api.malyaty.example.test /api/v1/x)"
  expect "the API gets the scheme" "scheme=https" "$answer"
  # The proxy names the client first; what follows are Malyaty's own proxies, which the app is told to trust.
  client="$(docker network inspect "$EDGE_NETWORK" --format '{{(index .IPAM.Config 0).Gateway}}')"
  [[ $mode == network ]] || client=127.0.0.1
  expect "the API gets the client" "client=$client" "$answer"
  dc config --format json > "$WORK/config.json"
  python3 -I - "$WORK/config.json" "${answer#*client=}" <<'PY'
import ipaddress, json, sys
trusted = [ipaddress.ip_network(n) for n in json.load(open(sys.argv[1]))["services"]["app"]["environment"]["TRUSTED_PROXIES"].split(",")]
hops = [h.strip() for h in sys.argv[2].split(" scheme=")[0].split(",")]
bad = [h for h in hops[1:] if not any(ipaddress.ip_address(h) in n for n in trusted)]
if bad: sys.exit(f"the app would take {bad} for the visitor (X-Forwarded-For: {hops})")
PY
  expect "the other site after" "the other site" "$(get other.example.test /)"

  ports="$(docker ps --filter "label=com.docker.compose.project=$PROJECT" --format '{{.Ports}}' | grep -oE '[0-9.:\[]+\]?:[0-9]+->' | sort -u | tr -d '\n' || true)"
  [[ $mode == network ]] && allowed="" || allowed="127.0.0.1:$EDGE_PORT->"
  [[ "$ports" == "$allowed" ]] || { echo "$mode: takes the ports '$ports' of the server, expected '$allowed'" >&2; exit 1; }
  published="$(python3 -I -c 'import json, sys; print([n for n, s in json.load(open(sys.argv[1]))["services"].items() if s.get("ports") and n != "caddy"])' "$WORK/config.json")"
  [[ "$published" == "[]" ]] || { echo "$mode: $published would take a port of the server" >&2; exit 1; }
  echo "$mode: no port of the server but '$allowed': ok"
  down
done
echo "both ways work beside another site"
