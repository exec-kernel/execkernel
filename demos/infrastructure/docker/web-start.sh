#!/bin/sh
set -eu
umask 077
path=/run/showcase/api-token
# A single gateway is the initializer. Readers mount the volume read-only.
if [ -L "$path" ]; then echo 'Invalid token path' >&2; exit 1; fi
if [ ! -e "$path" ]; then
  tmp="$(mktemp /run/showcase/.token.XXXXXX)"
  trap 'rm -f "$tmp"' EXIT
  od -An -v -tx1 -N32 /dev/urandom | tr -d ' \n' > "$tmp"
  printf '\n' >> "$tmp"
  if ! grep -Eq '^[a-f0-9]{64}$' "$tmp" || [ "$(wc -c < "$tmp")" -ne 65 ]; then echo 'Token generation failed' >&2; exit 1; fi
  chmod 0444 "$tmp"
  mv "$tmp" "$path"
  trap - EXIT
fi
if [ ! -f "$path" ] || ! grep -Eq '^[a-f0-9]{64}$' "$path" || [ "$(wc -c < "$path")" -ne 65 ]; then echo 'Invalid existing token' >&2; exit 1; fi
# Bind the private listener exclusively to the engine HTTP network address.
ip=''
for attempt in $(seq 1 30); do
  ip="$(getent hosts showcase-engine-http | awk '$1 ~ /^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$/ {print $1;exit}')"
  [ -n "$ip" ] && break
  sleep 1
done
[ -n "$ip" ] || { echo 'Private listener address unavailable' >&2; exit 1; }
webhook_ip=''
for attempt in $(seq 1 30); do
  webhook_ip="$(getent hosts showcase-webhook-http | awk '$1 ~ /^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$/ {print $1;exit}')"
  [ -n "$webhook_ip" ] && break
  sleep 1
done
[ -n "$webhook_ip" ] && [ "$webhook_ip" != "$ip" ] || { echo 'Webhook listener address unavailable' >&2; exit 1; }
sed -e "s/@ENGINE_HTTP_IP@/$ip/g" -e "s/@WEBHOOK_HTTP_IP@/$webhook_ip/g" /etc/nginx/showcase.conf.template > /tmp/showcase.conf
nginx -t -c /tmp/showcase.conf
exec nginx -c /tmp/showcase.conf -g 'daemon off;'
