#!/usr/bin/env bash
# Reusable real live Apache + audiocpp_server E2E gate for deployed SYNTH instances.
#
# Validates:
#   1. HTTP 200 on core live endpoints (/health.php, /ui/, POST /api/v1/settings/catalog,
#      /api/v1/edit/npc/spectator/settings, /api/v1/bgl/maps).
#   2. Group-read/traverse permissions on soundcache/, data/voices/, and data/tmp/voice_uploads/
#      (fails if any .wav is 0600 or otherwise unreadable by group www-data).
#   3. Real www-data PHP execution under umask(0077) calling synth_voice_clone_snapshot() on an
#      existing sample in data/voices/, verifying 0640 snapshot permissions, and POSTing that
#      exact voice_ref path to audiocpp_server (:8086) with HTTP 200 + valid RIFF/WAVE header.
#
# Non-destructive: never mutates database rows and cleans up any temporary files it creates.
set -euo pipefail

BASE_URL="http://127.0.0.1:8110/synth"
ROOT="/var/www/html/synth"
AUDIOCPP_URL="http://127.0.0.1:8086"
VOICE_NAME=""

usage() {
    cat <<'EOF'
Usage: live-e2e-gate.sh [options]

Options:
  --base-url URL       Live SYNTH base URL (default: http://127.0.0.1:8110/synth)
  --root DIR           Deployed SYNTH server root (default: /var/www/html/synth)
  --audiocpp-url URL   Local audio.cpp base URL (default: http://127.0.0.1:8086)
  --voice NAME         Voice sample stem under data/voices/ (default: npcfmarcylong or first .wav)
  -h, --help           Show this help message
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --base-url)
            [[ $# -ge 2 ]] || { echo "[FAIL] Missing value for --base-url" >&2; exit 2; }
            BASE_URL="$2"
            shift 2
            ;;
        --base-url=*)
            BASE_URL="${1#*=}"
            shift
            ;;
        --root)
            [[ $# -ge 2 ]] || { echo "[FAIL] Missing value for --root" >&2; exit 2; }
            ROOT="$2"
            shift 2
            ;;
        --root=*)
            ROOT="${1#*=}"
            shift
            ;;
        --audiocpp-url)
            [[ $# -ge 2 ]] || { echo "[FAIL] Missing value for --audiocpp-url" >&2; exit 2; }
            AUDIOCPP_URL="$2"
            shift 2
            ;;
        --audiocpp-url=*)
            AUDIOCPP_URL="${1#*=}"
            shift
            ;;
        --voice)
            [[ $# -ge 2 ]] || { echo "[FAIL] Missing value for --voice" >&2; exit 2; }
            VOICE_NAME="$2"
            shift 2
            ;;
        --voice=*)
            VOICE_NAME="${1#*=}"
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "[FAIL] Unknown argument: $1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

BASE_URL="${BASE_URL%/}"
ROOT="${ROOT%/}"
AUDIOCPP_URL="${AUDIOCPP_URL%/}"

PASSES=0
FAILS=0
TMP_DIR="$(mktemp -d /tmp/synth-live-e2e-gate.XXXXXX)"
CREATED_SNAPSHOT=""

cleanup() {
    if [[ -n "${CREATED_SNAPSHOT}" && -f "${CREATED_SNAPSHOT}" ]]; then
        rm -f -- "${CREATED_SNAPSHOT}" 2>/dev/null || sudo -n -u www-data rm -f -- "${CREATED_SNAPSHOT}" 2>/dev/null || true
    fi
    if [[ -n "${TMP_DIR}" && -d "${TMP_DIR}" ]]; then
        rm -rf -- "${TMP_DIR}" 2>/dev/null || true
    fi
}
trap cleanup EXIT

pass() {
    PASSES=$((PASSES + 1))
    printf '[OK] %s\n' "$1"
}

fail() {
    FAILS=$((FAILS + 1))
    printf '[FAIL] %s\n' "$1" >&2
}

info() {
    printf '[INFO] %s\n' "$1"
}

format_ms() {
    local seconds="$1"
    awk -v s="${seconds}" 'BEGIN { printf "%.1f", s * 1000.0 }'
}

run_as_www_data() {
    local current_user
    current_user="$(id -un)"
    if [[ "${current_user}" == "www-data" ]]; then
        "$@"
    elif [[ "${EUID}" -eq 0 ]]; then
        if command -v runuser >/dev/null 2>&1; then
            runuser -u www-data -- "$@"
        else
            sudo -u www-data -- "$@"
        fi
    else
        sudo -n -u www-data -- "$@"
    fi
}

check_http_200() {
    local label="$1"
    local method="$2"
    local url="$3"
    local body="${4:-}"
    local resp_file="${TMP_DIR}/http_$(printf '%s' "${label}" | tr -c 'A-Za-z0-9_' '_').out"
    local meta http_code time_total latency_ms

    local -a curl_args=(
        -sS
        --connect-timeout 5
        --max-time 15
        -X "${method}"
        -o "${resp_file}"
        -w '%{http_code} %{time_total}'
    )
    if [[ -n "${body}" ]]; then
        curl_args+=(-H 'Content-Type: application/json' -d "${body}")
    fi

    if ! meta="$(curl "${curl_args[@]}" "${url}" 2>"${resp_file}.err")"; then
        local err_msg
        err_msg="$(tr '\r\n' ' ' < "${resp_file}.err" | cut -c1-160)"
        fail "${label}: curl failed (${err_msg})"
        return
    fi

    http_code="${meta%% *}"
    time_total="${meta#* }"
    latency_ms="$(format_ms "${time_total}")"

    if [[ "${http_code}" == "200" ]]; then
        pass "${label}: HTTP 200 (${latency_ms} ms)"
    else
        fail "${label}: expected HTTP 200, got HTTP ${http_code} (${latency_ms} ms)"
    fi
}

check_dir_and_wav_perms() {
    local dir="$1"
    local required="$2"
    local label="$3"

    if [[ ! -d "${dir}" ]]; then
        if [[ "${required}" == "1" ]]; then
            fail "Permissions (${label}): directory missing (${dir})"
        else
            info "Permissions (${label}): directory not created yet (${dir})"
        fi
        return
    fi

    local dir_mode
    dir_mode="$(stat -c '%a' -- "${dir}" 2>/dev/null || echo '000')"
    if (( (8#${dir_mode} & 8#050) != 8#050 )); then
        fail "Permissions (${label}): directory ${dir} mode is ${dir_mode} (missing group r-x)"
    else
        pass "Permissions (${label}): directory ${dir} mode ${dir_mode} is group-traversable"
    fi

    local wav_count=0
    local bad_count=0
    local bad_samples=""
    while IFS= read -r -d '' wav_file; do
        wav_count=$((wav_count + 1))
        local file_mode
        file_mode="$(stat -c '%a' -- "${wav_file}" 2>/dev/null || echo '000')"
        if (( (8#${file_mode} & 8#040) == 0 )); then
            bad_count=$((bad_count + 1))
            if [[ "${bad_count}" -le 5 ]]; then
                bad_samples="${bad_samples} $(basename -- "${wav_file}")(${file_mode})"
            fi
        fi
    done < <(find "${dir}" -maxdepth 1 -type f -name '*.wav' -print0 2>/dev/null)

    if [[ "${bad_count}" -gt 0 ]]; then
        fail "Permissions (${label}): ${bad_count}/${wav_count} .wav files missing group-read:${bad_samples}"
    else
        pass "Permissions (${label}): all ${wav_count} .wav files are group-readable"
    fi
}

check_voice_clone_e2e() {
    local voices_dir="${ROOT}/data/voices"
    local sample_path=""

    if [[ ! -d "${voices_dir}" ]]; then
        fail "Voice clone E2E: voices directory missing (${voices_dir})"
        return
    fi

    if [[ -n "${VOICE_NAME}" ]]; then
        local stem="${VOICE_NAME%.wav}"
        sample_path="${voices_dir}/${stem}.wav"
        if [[ ! -f "${sample_path}" ]]; then
            fail "Voice clone E2E: requested voice sample not found (${sample_path})"
            return
        fi
    elif [[ -f "${voices_dir}/npcfmarcylong.wav" ]]; then
        sample_path="${voices_dir}/npcfmarcylong.wav"
    else
        sample_path="$(find "${voices_dir}" -maxdepth 1 -type f -name '*.wav' ! -name '.*' | LC_ALL=C sort | head -n 1 || true)"
        if [[ -z "${sample_path}" ]]; then
            if ! run_as_www_data test -w "${voices_dir}"; then
                fail "Fresh install: data/voices is not writable by www-data (${voices_dir})"
                return
            fi
            pass "Fresh install: data/voices writable by www-data, testing audiocpp /health + built-in alba voice"
            check_http_200 "GET ${AUDIOCPP_URL}/health" "GET" "${AUDIOCPP_URL}/health"

            local fresh_payload fresh_wav fresh_meta fresh_code fresh_time fresh_ms fresh_size fresh_header
            fresh_payload='{"model":"pocket-tts","input":"SYNTH voice clone live gate check.","language":"en","response_format":"wav","voice":"alba"}'
            fresh_wav="${TMP_DIR}/audiocpp_fresh_alba.wav"
            if ! fresh_meta="$(curl -sS --connect-timeout 5 --max-time 30 \
                -X POST \
                -H 'Content-Type: application/json' \
                -H 'Accept: audio/wav' \
                -d "${fresh_payload}" \
                -o "${fresh_wav}" \
                -w '%{http_code} %{time_total}' \
                "${AUDIOCPP_URL}/v1/audio/speech" 2>"${TMP_DIR}/audiocpp_fresh.err")"; then
                local fresh_err
                fresh_err="$(tr '\r\n' ' ' < "${TMP_DIR}/audiocpp_fresh.err" | cut -c1-160)"
                fail "Voice clone E2E: POST ${AUDIOCPP_URL}/v1/audio/speech (alba) curl failed (${fresh_err})"
                return
            fi

            fresh_code="${fresh_meta%% *}"
            fresh_time="${fresh_meta#* }"
            fresh_ms="$(format_ms "${fresh_time}")"
            if [[ "${fresh_code}" != "200" ]]; then
                local fresh_body
                fresh_body="$(head -c 200 "${fresh_wav}" 2>/dev/null | tr '\000-\037\177' ' ')"
                fail "Voice clone E2E: audiocpp returned HTTP ${fresh_code} (${fresh_ms} ms) for built-in voice=alba (${fresh_body})"
                return
            fi

            fresh_size="$(stat -c '%s' -- "${fresh_wav}" 2>/dev/null || echo 0)"
            fresh_header="$(php -r '$b=@file_get_contents($argv[1], false, null, 0, 12); echo (is_string($b) && strlen($b)===12 && substr($b,0,4)==="RIFF" && substr($b,8,4)==="WAVE") ? "RIFF_WAVE" : "INVALID";' -- "${fresh_wav}")"
            if [[ "${fresh_header}" != "RIFF_WAVE" || "${fresh_size}" -lt 44 ]]; then
                fail "Voice clone E2E: audiocpp HTTP 200 response for voice=alba is not a valid RIFF/WAVE (bytes=${fresh_size}, header=${fresh_header})"
                return
            fi
            pass "Voice clone E2E: audiocpp HTTP 200 RIFF/WAVE (${fresh_size} bytes, ${fresh_ms} ms, built-in voice=alba)"
            return
        fi
    fi

    local sample_sha expected_snapshot snapshot_preexisted
    sample_sha="$(sha256sum -- "${sample_path}" | awk '{print $1}')"
    expected_snapshot="${ROOT}/data/tmp/voice_uploads/${sample_sha}.wav"
    if [[ -e "${expected_snapshot}" ]]; then
        snapshot_preexisted=1
    else
        snapshot_preexisted=0
    fi

    info "Voice clone E2E: testing sample $(basename -- "${sample_path}") (sha256=${sample_sha:0:12}...)"

    local php_snippet php_out snap_path snap_sha
    php_snippet='
$root = $argv[1];
$sample = $argv[2];
umask(0077);
require_once $root . "/managers/TtsStudio/Native/voice_clone_resolver.php";
$snapshot = synth_voice_clone_snapshot($sample, $root);
if (!is_array($snapshot) || !is_string($snapshot["path"] ?? null) || !is_string($snapshot["sha256"] ?? null)) {
    fwrite(STDERR, "synth_voice_clone_snapshot returned null\n");
    exit(2);
}
echo $snapshot["path"] . "\n" . $snapshot["sha256"] . "\n";
'
    if ! php_out="$(run_as_www_data php -r "${php_snippet}" -- "${ROOT}" "${sample_path}" 2>"${TMP_DIR}/snapshot.err")"; then
        local php_err
        php_err="$(tr '\r\n' ' ' < "${TMP_DIR}/snapshot.err" | cut -c1-200)"
        fail "Voice clone E2E: www-data umask(0077) synth_voice_clone_snapshot failed (${php_err})"
        return
    fi

    snap_path="$(printf '%s\n' "${php_out}" | sed -n '1p')"
    snap_sha="$(printf '%s\n' "${php_out}" | sed -n '2p')"

    if [[ -z "${snap_path}" || ! -f "${snap_path}" || "${snap_sha}" != "${sample_sha}" ]]; then
        fail "Voice clone E2E: invalid snapshot output (path=${snap_path}, sha=${snap_sha})"
        return
    fi

    if [[ "${snapshot_preexisted}" -eq 0 ]]; then
        CREATED_SNAPSHOT="${snap_path}"
    fi

    local tmp_mode uploads_mode snap_mode
    tmp_mode="$(stat -c '%a' -- "${ROOT}/data/tmp" 2>/dev/null || echo '000')"
    uploads_mode="$(stat -c '%a' -- "${ROOT}/data/tmp/voice_uploads" 2>/dev/null || echo '000')"
    snap_mode="$(stat -c '%a' -- "${snap_path}" 2>/dev/null || echo '000')"

    if (( (8#${tmp_mode} & 8#777) != 8#750 )); then
        fail "Voice clone E2E: data/tmp mode is ${tmp_mode} after umask(0077) snapshot (expected 750)"
        return
    fi
    if (( (8#${uploads_mode} & 8#777) != 8#750 )); then
        fail "Voice clone E2E: data/tmp/voice_uploads mode is ${uploads_mode} after umask(0077) snapshot (expected 750)"
        return
    fi
    if (( (8#${snap_mode} & 8#777) != 8#640 )); then
        fail "Voice clone E2E: snapshot ${snap_path} mode is ${snap_mode} after umask(0077) (expected 640)"
        return
    fi
    pass "Voice clone E2E: www-data umask(0077) snapshot created/healed with mode 640 (${snap_path})"

    # Verify audiocpp_server health before synthesis POST.
    check_http_200 "GET ${AUDIOCPP_URL}/health" "GET" "${AUDIOCPP_URL}/health"

    local payload wav_out meta http_code time_total latency_ms wav_size wav_header
    payload="$(php -r 'echo json_encode(["model"=>"pocket-tts","input"=>"SYNTH voice clone live gate check.","language"=>"en","response_format"=>"wav","voice_ref"=>$argv[1]], JSON_UNESCAPED_SLASHES);' -- "${snap_path}")"
    wav_out="${TMP_DIR}/audiocpp_voice_clone.wav"

    if ! meta="$(curl -sS --connect-timeout 5 --max-time 30 \
        -X POST \
        -H 'Content-Type: application/json' \
        -H 'Accept: audio/wav' \
        -d "${payload}" \
        -o "${wav_out}" \
        -w '%{http_code} %{time_total}' \
        "${AUDIOCPP_URL}/v1/audio/speech" 2>"${TMP_DIR}/audiocpp.err")"; then
        local err_msg
        err_msg="$(tr '\r\n' ' ' < "${TMP_DIR}/audiocpp.err" | cut -c1-160)"
        fail "Voice clone E2E: POST ${AUDIOCPP_URL}/v1/audio/speech curl failed (${err_msg})"
        return
    fi

    http_code="${meta%% *}"
    time_total="${meta#* }"
    latency_ms="$(format_ms "${time_total}")"

    if [[ "${http_code}" != "200" ]]; then
        local err_body
        err_body="$(head -c 200 "${wav_out}" 2>/dev/null | tr '\000-\037\177' ' ')"
        fail "Voice clone E2E: audiocpp returned HTTP ${http_code} (${latency_ms} ms) for voice_ref=${snap_path} (${err_body})"
        return
    fi

    wav_size="$(stat -c '%s' -- "${wav_out}" 2>/dev/null || echo 0)"
    wav_header="$(php -r '$b=@file_get_contents($argv[1], false, null, 0, 12); echo (is_string($b) && strlen($b)===12 && substr($b,0,4)==="RIFF" && substr($b,8,4)==="WAVE") ? "RIFF_WAVE" : "INVALID";' -- "${wav_out}")"

    if [[ "${wav_header}" != "RIFF_WAVE" || "${wav_size}" -lt 44 ]]; then
        fail "Voice clone E2E: audiocpp HTTP 200 response is not a valid RIFF/WAVE (bytes=${wav_size}, header=${wav_header})"
        return
    fi

    pass "Voice clone E2E: audiocpp HTTP 200 RIFF/WAVE (${wav_size} bytes, ${latency_ms} ms, voice_ref=$(basename -- "${snap_path}"))"
}

info "Running SYNTH live E2E gate against base=${BASE_URL} root=${ROOT} audiocpp=${AUDIOCPP_URL}"

# 1. Core live Apache HTTP 200 checks
check_http_200 "GET /health.php" "GET" "${BASE_URL}/health.php"
check_http_200 "GET /ui/" "GET" "${BASE_URL}/ui/"
check_http_200 "POST /api/v1/settings/catalog" "POST" "${BASE_URL}/api/v1/settings/catalog" '{"op":"globals.catalog"}'
check_http_200 "GET /api/v1/edit/npc/spectator/settings" "GET" "${BASE_URL}/api/v1/edit/npc/spectator/settings"
check_http_200 "GET /api/v1/bgl/maps" "GET" "${BASE_URL}/api/v1/bgl/maps"

# 2. Group-read permission audit on live media/voice directories
check_dir_and_wav_perms "${ROOT}/soundcache" "1" "soundcache"
check_dir_and_wav_perms "${ROOT}/data/voices" "1" "data/voices"
if [[ -d "${ROOT}/data/voices" ]]; then
    if run_as_www_data test -w "${ROOT}/data/voices"; then
        pass "Permissions (data/voices): writable by www-data"
    else
        fail "Permissions (data/voices): NOT writable by www-data (${ROOT}/data/voices)"
    fi
fi
check_dir_and_wav_perms "${ROOT}/data/tmp" "0" "data/tmp"
check_dir_and_wav_perms "${ROOT}/data/tmp/voice_uploads" "0" "data/tmp/voice_uploads"

# 3. Real www-data umask(0077) snapshot + audiocpp voice_ref synthesis E2E
check_voice_clone_e2e

if [[ "${FAILS}" -eq 0 ]]; then
    printf '[OK] Live E2E gate PASSED (%d passed, 0 failed)\n' "${PASSES}"
    exit 0
else
    printf '[FAIL] Live E2E gate FAILED (%d passed, %d failed)\n' "${PASSES}" "${FAILS}" >&2
    exit 1
fi
