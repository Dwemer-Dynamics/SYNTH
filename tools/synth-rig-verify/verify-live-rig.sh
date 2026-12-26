#!/usr/bin/env bash
# SYNTH Live Rig Health & Parity Verification Script (WSL / LaptopRig / Linux)
#
# Verifies live SYNTH server + audiocpp (:8086) endpoints, iframe framing headers,
# voice clone directory permissions, and live PocketTTS WAV synthesis.
#
# Environment overrides:
#   SYNTH_URL         (default: http://127.0.0.1:8110/synth)
#   AUDIOCPP_URL      (default: http://127.0.0.1:8086)
#   SYNTH_SERVER_ROOT (optional: auto-detects /var/www/html/SYNTH or /var/www/html/synth)
#   SKIP_PERMS=1      (skip local filesystem data/voices ownership check on remote rigs)

set -u

SYNTH_URL="${SYNTH_URL:-http://127.0.0.1:8110/synth}"
SYNTH_URL="${SYNTH_URL%/}"
AUDIOCPP_URL="${AUDIOCPP_URL:-http://127.0.0.1:8086}"
AUDIOCPP_URL="${AUDIOCPP_URL%/}"
SYNTH_SERVER_ROOT="${SYNTH_SERVER_ROOT:-}"

PASS=0
FAIL=0

pass() {
    PASS=$((PASS + 1))
    printf '  PASS  %s\n' "$1"
}

fail() {
    FAIL=$((FAIL + 1))
    printf '  FAIL  %s\n' "$1" >&2
}

check_http_json() {
    local label="$1"
    local url="$2"
    local tmp_body
    tmp_body="$(mktemp)"
    local code
    code="$(curl -sS -o "$tmp_body" -w '%{http_code}' --max-time 10 "$url" 2>/dev/null || echo "000")"
    if [ "$code" = "200" ] && python3 -c "import json,sys; json.load(open(sys.argv[1]))" "$tmp_body" 2>/dev/null; then
        pass "$label (HTTP $code, valid JSON)"
    else
        fail "$label (HTTP $code from $url)"
    fi
    rm -f "$tmp_body"
}

check_http_post_json() {
    local label="$1"
    local url="$2"
    local body="$3"
    local tmp_body
    tmp_body="$(mktemp)"
    local code
    code="$(curl -sS -o "$tmp_body" -w '%{http_code}' --max-time 10 \
        -X POST -H 'Content-Type: application/json' -d "$body" "$url" 2>/dev/null || echo "000")"
    if [ "$code" = "200" ] && python3 -c "import json,sys; json.load(open(sys.argv[1]))" "$tmp_body" 2>/dev/null; then
        pass "$label (HTTP $code, valid JSON)"
    else
        fail "$label (HTTP $code from $url)"
    fi
    rm -f "$tmp_body"
}

check_frameable_html() {
    local label="$1"
    local url="$2"
    local tmp_hdr tmp_body
    tmp_hdr="$(mktemp)"
    tmp_body="$(mktemp)"
    local code
    code="$(curl -sS -D "$tmp_hdr" -o "$tmp_body" -w '%{http_code}' --max-time 10 "$url" 2>/dev/null || echo "000")"
    if [ "$code" != "200" ]; then
        fail "$label (HTTP $code from $url)"
    elif grep -iq '^x-frame-options:[[:space:]]*deny' "$tmp_hdr"; then
        fail "$label returned X-Frame-Options: DENY (blocks PrismaUI browser.html iframe)"
    else
        pass "$label (HTTP $code, frameable)"
    fi
    rm -f "$tmp_hdr" "$tmp_body"
}

printf '[synth-live-rig] SYNTH_URL=%s\n' "$SYNTH_URL"
printf '[synth-live-rig] AUDIOCPP_URL=%s\n' "$AUDIOCPP_URL"

# 1. Core SYNTH server endpoints
check_http_json "GET /health.php" "${SYNTH_URL}/health.php"
check_frameable_html "GET /ui/ (Server Home)" "${SYNTH_URL}/ui/"
check_frameable_html "GET /ui/configuration?tab=player&ingame=1 (Player)" "${SYNTH_URL}/ui/configuration?tab=player&ingame=1"
check_http_post_json "POST /api/v1/settings/catalog (globals.catalog)" "${SYNTH_URL}/api/v1/settings/catalog" '{"op":"globals.catalog"}'
check_http_json "GET /api/v1/bgl/maps" "${SYNTH_URL}/api/v1/bgl/maps"
check_http_json "GET /api/v1/edit/npc/spectator/settings" "${SYNTH_URL}/api/v1/edit/npc/spectator/settings"

# 2. Voice directory permissions (www-data:www-data 2770, writable by www-data & group-readable by dwemer)
if [ "${SKIP_PERMS:-0}" = "1" ]; then
    pass "data/voices permissions check (skipped via SKIP_PERMS=1)"
else
    VOICES_DIR=""
    if [ -n "$SYNTH_SERVER_ROOT" ] && [ -d "${SYNTH_SERVER_ROOT}/data/voices" ]; then
        VOICES_DIR="${SYNTH_SERVER_ROOT}/data/voices"
    else
        for candidate in /var/www/html/SYNTH/data/voices /var/www/html/synth/data/voices /var/www/html/HerikaServer/data/voices; do
            if [ -d "$candidate" ]; then
                VOICES_DIR="$candidate"
                break
            fi
        done
    fi

    if [ -z "$VOICES_DIR" ]; then
        fail "data/voices directory not found (set SYNTH_SERVER_ROOT or SKIP_PERMS=1)"
    else
        OWNER="$(stat -c '%U' "$VOICES_DIR" 2>/dev/null || echo "")"
        GROUP="$(stat -c '%G' "$VOICES_DIR" 2>/dev/null || echo "")"
        MODE="$(stat -c '%a' "$VOICES_DIR" 2>/dev/null || echo "")"
        if [ "$OWNER" = "www-data" ] && [ "$GROUP" = "www-data" ] && [ "$MODE" = "2770" ]; then
            pass "data/voices permissions OK ($VOICES_DIR ${OWNER}:${GROUP} ${MODE})"
        else
            fail "data/voices permissions invalid ($VOICES_DIR ${OWNER}:${GROUP} ${MODE}; require www-data:www-data 2770)"
        fi
    fi
fi

# 3. audiocpp (:8086) health + live PocketTTS WAV synthesis
AUDIOCPP_CODE="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 5 "${AUDIOCPP_URL}/health" 2>/dev/null || echo "000")"
if [ "$AUDIOCPP_CODE" = "200" ]; then
    pass "audiocpp GET /health (HTTP 200)"
else
    fail "audiocpp GET /health (HTTP $AUDIOCPP_CODE from ${AUDIOCPP_URL}/health)"
fi

WAV_TMP="$(mktemp)"
TTS_CODE="$(curl -sS -o "$WAV_TMP" -w '%{http_code}' --max-time 25 \
    -H 'Content-Type: application/json' \
    -H 'Accept: audio/wav' \
    -d '{"model":"pocket-tts","input":"Vault-Tec rig check online.","voice":"alba","response_format":"wav"}' \
    "${AUDIOCPP_URL}/v1/audio/speech" 2>/dev/null || echo "000")"
WAV_SIZE="$(stat -c '%s' "$WAV_TMP" 2>/dev/null || echo 0)"
WAV_MAGIC="$(head -c 4 "$WAV_TMP" 2>/dev/null | tr -cd 'A-Za-z')"
if [ "$TTS_CODE" = "200" ] && [ "$WAV_SIZE" -gt 44 ] && [ "$WAV_MAGIC" = "RIFF" ]; then
    pass "audiocpp PocketTTS live WAV synthesis (HTTP 200, RIFF WAV ${WAV_SIZE} bytes)"
else
    fail "audiocpp PocketTTS live WAV synthesis failed (HTTP $TTS_CODE, size=${WAV_SIZE}, magic=${WAV_MAGIC})"
fi
rm -f "$WAV_TMP"

printf '\n[synth-live-rig] Summary: %d passed, %d failed.\n' "$PASS" "$FAIL"
if [ "$FAIL" -gt 0 ]; then
    exit 1
fi
exit 0
