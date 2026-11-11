#!/usr/bin/env bash
#
# api-elmsync.sh — probe the PeopleSoft/ELM REST "ExecuteQuery" endpoints with curl.
#
# These endpoints are the intended replacement for the Playwright-driven CSV
# downloads in sync/. One public PeopleSoft query = one URL, HTTP Basic auth with
# the ELMSYNC service account, JSON out.
#
# Source: ELM team walkthrough, 2026-08-07 (Postman screenshots + email).
#
# Written for bash 3.2 (stock macOS) — no associative arrays, no mapfile.
#
set -euo pipefail

VERSION="1.0.0"
SELF="$(basename "$0")"
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd -- "$SCRIPT_DIR/.." && pwd)"

# ---------------------------------------------------------------------------
# Defaults (override via flags or environment)
# ---------------------------------------------------------------------------
TARGET="${ELMSYNC_TARGET:-direct}"
QUERY=""
MAXROWS="${ELMSYNC_MAXROWS:-100}"
FORMAT="json"
CONNECTED="n"
OUT_FILE=""
OUT_DIR="${ELMSYNC_OUT_DIR:-$REPO_ROOT/storage/elmsync}"
TO_STDOUT=0
FOLLOW=0
INSECURE=0
VERBOSE=0
TRACE=0
DRY_RUN=0
SESSION=0
SHOW_COLUMNS=0
CHECK_CREDS=0
CONNECT_TIMEOUT="${ELMSYNC_CONNECT_TIMEOUT:-15}"
MAX_TIME="${ELMSYNC_MAX_TIME:-120}"
ENV_FILE="${ELMSYNC_ENV_FILE:-$HOME/.config/elmsync/env}"
EXTRA_PARAMS=""
RAW_URL=""

# Exit codes
EX_USAGE=1     # bad invocation / missing credentials
EX_TRANSPORT=2 # curl could not complete the request (DNS, TLS, timeout)
EX_HTTP=3      # completed, but non-2xx
EX_INTERCEPT=4 # 2xx or 30x, but the body is a SiteMinder login page, not the API
EX_BADBODY=5   # 2xx, but not the JSON we expect

# ---------------------------------------------------------------------------
# Output helpers (all diagnostics to stderr so stdout stays pipeable)
# ---------------------------------------------------------------------------
if [ -t 2 ]; then
    C_RESET=$'\033[0m'; C_DIM=$'\033[2m'; C_RED=$'\033[31m'
    C_GREEN=$'\033[32m'; C_YELLOW=$'\033[33m'; C_BOLD=$'\033[1m'
else
    C_RESET=""; C_DIM=""; C_RED=""; C_GREEN=""; C_YELLOW=""; C_BOLD=""
fi

info() { printf '%s\n' "$*" >&2; }
dim()  { printf '%s%s%s\n' "$C_DIM" "$*" "$C_RESET" >&2; }
ok()   { printf '%s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*" >&2; }
warn() { printf '%s!%s %s\n' "$C_YELLOW" "$C_RESET" "$*" >&2; }
err()  { printf '%s✗%s %s\n' "$C_RED" "$C_RESET" "$*" >&2; }
die()  { err "$1"; exit "${2:-$EX_USAGE}"; }

# ---------------------------------------------------------------------------
# Target and query registries
# ---------------------------------------------------------------------------
# Each target is "<origin>|<integration node>|<note>".
target_spec() {
    case "$1" in
        direct)
            echo 'https://direct.learning.gov.bc.ca|GBCLMPRD|Direct ELM, MFA-bypass (tested in TEN)'
            ;;
        sm|sm-gbclmprd)
            echo 'https://learning.gov.bc.ca|GBCLMPRD|SiteMinder front door, GBCLMPRD node'
            ;;
        sm-chipsplm)
            echo 'https://learning.gov.bc.ca|CHIPSPLM|SiteMinder front door, CHIPSPLM node'
            ;;
        *) return 1 ;;
    esac
}
TARGET_NAMES="direct sm sm-chipsplm"

# Short aliases for the PeopleSoft public queries this app consumes.
resolve_query() {
    case "$1" in
        catalog|learninghub|sync2)         echo 'GBC_LEARNINGHUB_SYNC2' ;;
        keywords|atwork)                   echo 'GBC_ATWORK_CATALOG_KEYWORDS' ;;
        courseinfo|current)                echo 'GBC_CURRENT_COURSE_INFO' ;;
        roster|enrolment|enrollment)       echo 'GBC_ROSTER_EXPANDED' ;;
        GBC_*|gbc_*)                       echo "$1" | tr '[:lower:]' '[:upper:]' ;;
        *) return 1 ;;
    esac
}
QUERY_ALIASES="catalog keywords courseinfo roster"

usage() {
    cat <<EOF
${C_BOLD}$SELF${C_RESET} v$VERSION — curl probe for the ELM ExecuteQuery REST endpoints

${C_BOLD}USAGE${C_RESET}
  $SELF [options] <query>
  $SELF --list
  $SELF --init

${C_BOLD}QUERY${C_RESET}
  An alias ($(echo $QUERY_ALIASES | tr ' ' '|')) or a literal PeopleSoft
  query name (GBC_*). See --list.

${C_BOLD}OPTIONS${C_RESET}
  -t, --target NAME     Endpoint to hit: $(echo $TARGET_NAMES | tr ' ' '|')  (default: $TARGET)
  -n, --maxrows N       maxrows query param (default: $MAXROWS)
  -f, --format FMT      json | xml  (default: $FORMAT)
      --connected       Send isconnectedquery=y instead of n
  -p, --param K=V       Extra query param, repeatable. Values must be
                        pre-encoded (e.g. -p 'BIND1=2026-01-01').
  -u, --url URL         Hit this URL verbatim, ignoring --target/--maxrows.
                        For pasting a one-off URL someone sent you.
  -o, --output FILE     Write the response body here
      --stdout          Write the body to stdout, do not save a file
      --columns         List the column names from the first row
  -L, --follow          Follow redirects (off by default, so a SiteMinder
                        302 is reported instead of silently chased)
  -k, --insecure        Skip TLS verification (diagnostics only)
  -v, --verbose         Show request line and response headers
      --trace           Full curl -v trace. NOTE: this prints the
                        Authorization header to your terminal.
      --session         Keep a cookie jar between runs (PS_TOKEN reuse)
      --dry-run         Print the curl invocation (secret redacted) and exit
      --check-creds     Report the credential's shape (never its value) and exit
      --init            Scaffold $ENV_FILE and exit
      --list            Show known targets and queries, then exit
  -h, --help            This text
      --version         Print version

${C_BOLD}CREDENTIALS${C_RESET}
  Read from \$ELMSYNC_ENV_FILE (default $ENV_FILE),
  which is sourced as shell. Either:

    ELMSYNC_BASIC='<base64 of ELMSYNC:password>'     # a pre-made blob
    # ...or just the password, and the script encodes it (username
    # defaults to ELMSYNC):
    ELMSYNC_PASS='...'

  Environment variables beat the file. If a 401 comes back, run
  '$SELF --check-creds' — it reports the credential's shape without
  printing it.

  The secret is handed to curl on stdin via 'curl --config -', so it never
  appears in argv (nothing to find in \`ps\`) or in your shell history.
  Run '$SELF --init' to create the file with 0600 permissions.

${C_BOLD}EXIT CODES${C_RESET}
  0 success   $EX_USAGE usage/credentials   $EX_TRANSPORT transport (DNS/TLS/timeout)
  $EX_HTTP non-2xx   $EX_INTERCEPT SiteMinder login page   $EX_BADBODY unexpected body

${C_BOLD}EXAMPLES${C_RESET}
  $SELF catalog                        # the 100-row smoke test from the PDF
  $SELF keywords -n 5 --stdout | jq .
  $SELF catalog -t sm-chipsplm -v      # try the MFA front door instead
  $SELF roster -n 0 -o /tmp/roster.json
  $SELF catalog --dry-run
  $SELF --check-creds                  # diagnose a 401

${C_BOLD}NOTES${C_RESET}
  Establishing a session first may be a prerequisite. The MFA-bypass logon
  (partner=fed50, NOT fed67):

    https://logon7.gov.bc.ca/clp-cgi/int/logon.cgi?flags=1000:1,0&partner=fed50&TARGET=\$SM\$https%3a%2f%2flearning%2egov%2ebc%2eca%2fCHIPSPLM%2fsignon%2ehtml

${C_BOLD}OBSERVED FROM SPANBC (2026-08-08)${C_RESET}
  -t direct  → HTTP 401 {"code":"401","message":"Unauthorized"} for EVERY path,
               including / and nonexistent paths, with or without credentials,
               and with no WWW-Authenticate header. The credential is not being
               evaluated; an edge in front of the host is refusing us. Valid
               gov.bc.ca TLS cert, so this is the real host, not interception.
               A 401 here therefore says nothing about the password.
  -t sm      → HTTP 302 to logon7 with partner=fed67, i.e. MFA-enabled. No
  -t sm-*      script can satisfy that interactively. Dead end for automation.

  Net: getting this working is a network/edge authorisation question for the
  ELM team, not a credential-format question. Re-run these probes after they
  change anything; the diagnosis above is what the exit codes encode.
EOF
}

list_registry() {
    printf '%sTargets%s\n' "$C_BOLD" "$C_RESET"
    for t in $TARGET_NAMES; do
        spec="$(target_spec "$t")"
        origin="${spec%%|*}"; rest="${spec#*|}"
        node="${rest%%|*}"; note="${rest#*|}"
        printf '  %-12s %s  %s(node %s — %s)%s\n' \
            "$t" "$origin" "$C_DIM" "$node" "$note" "$C_RESET"
    done
    printf '\n%sQueries%s\n' "$C_BOLD" "$C_RESET"
    for q in $QUERY_ALIASES; do
        printf '  %-12s %s\n' "$q" "$(resolve_query "$q")"
    done
    printf '  %-12s %s\n' 'GBC_*' 'any literal public query name'
    printf '\n%sURL shape%s\n' "$C_BOLD" "$C_RESET"
    printf '  <origin>/PSIGW/RESTListeningConnector/<node>/ExecuteQuery.v1/PUBLIC/<QUERY>/<FORMAT>/NONFILE\n'
    printf '    ?isconnectedquery=n&maxrows=<N>&json_resp=true\n'
}

init_env_file() {
    if [ -e "$ENV_FILE" ]; then
        die "$ENV_FILE already exists — edit it directly."
    fi
    mkdir -p "$(dirname "$ENV_FILE")"
    ( umask 077; cat >"$ENV_FILE" <<'EOF'
# Credentials for scripts/api-elmsync.sh — keep this file at mode 0600.
# Fill in ONE of the following. Uncomment the line you use.

# The ELMSYNC account password (the script base64-encodes it for you):
ELMSYNC_PASS=''

# Only if the account ID is not ELMSYNC:
#ELMSYNC_USER='ELMSYNC'

# Or paste a pre-made base64 blob of user:pass instead of ELMSYNC_PASS:
#ELMSYNC_BASIC=''

# Optional defaults:
#ELMSYNC_TARGET='direct'
#ELMSYNC_MAXROWS='100'
EOF
    )
    chmod 600 "$ENV_FILE"
    ok "Created $ENV_FILE (0600). Add your base64 blob to ELMSYNC_BASIC."
}

# ---------------------------------------------------------------------------
# Argument parsing
# ---------------------------------------------------------------------------
need_value() { [ -n "${2:-}" ] || die "$1 requires a value"; }

while [ $# -gt 0 ]; do
    case "$1" in
        -t|--target)   need_value "$1" "${2:-}"; TARGET="$2"; shift 2 ;;
        --target=*)    TARGET="${1#*=}"; shift ;;
        -n|--maxrows)  need_value "$1" "${2:-}"; MAXROWS="$2"; shift 2 ;;
        --maxrows=*)   MAXROWS="${1#*=}"; shift ;;
        -f|--format)   need_value "$1" "${2:-}"; FORMAT="$2"; shift 2 ;;
        --format=*)    FORMAT="${1#*=}"; shift ;;
        --connected)   CONNECTED="y"; shift ;;
        -p|--param)    need_value "$1" "${2:-}"; EXTRA_PARAMS="$EXTRA_PARAMS&$2"; shift 2 ;;
        --param=*)     EXTRA_PARAMS="$EXTRA_PARAMS&${1#*=}"; shift ;;
        -u|--url)      need_value "$1" "${2:-}"; RAW_URL="$2"; shift 2 ;;
        --url=*)       RAW_URL="${1#*=}"; shift ;;
        -o|--output)   need_value "$1" "${2:-}"; OUT_FILE="$2"; shift 2 ;;
        --output=*)    OUT_FILE="${1#*=}"; shift ;;
        --stdout)      TO_STDOUT=1; shift ;;
        --columns)     SHOW_COLUMNS=1; shift ;;
        -L|--follow)   FOLLOW=1; shift ;;
        -k|--insecure) INSECURE=1; shift ;;
        -v|--verbose)  VERBOSE=1; shift ;;
        --trace)       TRACE=1; VERBOSE=1; shift ;;
        --session)     SESSION=1; shift ;;
        --dry-run)     DRY_RUN=1; shift ;;
        --check-creds) CHECK_CREDS=1; shift ;;
        --init)        init_env_file; exit 0 ;;
        --list)        list_registry; exit 0 ;;
        -h|--help)     usage; exit 0 ;;
        --version)     printf '%s %s\n' "$SELF" "$VERSION"; exit 0 ;;
        --)            shift; break ;;
        -*)            die "Unknown option: $1  (try --help)" ;;
        *)             [ -z "$QUERY" ] || die "Unexpected argument: $1"
                       QUERY="$1"; shift ;;
    esac
done
# Anything after `--`
if [ $# -gt 0 ] && [ -z "$QUERY" ]; then QUERY="$1"; shift; fi
[ $# -eq 0 ] || die "Unexpected argument: $1"

if [ "$CHECK_CREDS" -eq 1 ]; then QUERY="${QUERY:-catalog}"; fi
if [ -z "$QUERY" ] && [ -z "$RAW_URL" ]; then usage; exit "$EX_USAGE"; fi

command -v curl >/dev/null 2>&1 || die "curl not found on PATH"

# ---------------------------------------------------------------------------
# Resolve target, query, format
# ---------------------------------------------------------------------------
case "$(echo "$FORMAT" | tr '[:upper:]' '[:lower:]')" in
    json) FORMAT_SEG="JSON"; FORMAT_EXT="json" ;;
    xml)  FORMAT_SEG="XML";  FORMAT_EXT="xml" ;;
    *)    die "Unknown format '$FORMAT' — json or xml" ;;
esac

if [ -n "$RAW_URL" ]; then
    # Escape hatch: hit a URL verbatim. Everything about it is the caller's
    # problem, but we still recognise the ExecuteQuery shape for reporting.
    case "$RAW_URL" in
        http://*|https://*) ;;
        *) die "--url must start with http:// or https://" ;;
    esac
    URL="$RAW_URL"
    TARGET="raw"
    QUERY_NAME="$(printf '%s' "$RAW_URL" | sed -n 's|.*/ExecuteQuery\.v1/PUBLIC/\([^/]*\)/.*|\1|p')"
    [ -n "$QUERY_NAME" ] || QUERY_NAME="${QUERY:-raw-url}"
    case "$RAW_URL" in
        */XML/*|*/xml/*) FORMAT_SEG="XML"; FORMAT_EXT="xml" ;;
    esac
else
    SPEC="$(target_spec "$TARGET")" \
        || die "Unknown target '$TARGET' — one of: $(echo $TARGET_NAMES | sed 's| |, |g')"
    ORIGIN="${SPEC%%|*}"; _rest="${SPEC#*|}"; NODE="${_rest%%|*}"

    QUERY_NAME="$(resolve_query "$QUERY")" \
        || die "Unknown query '$QUERY' — an alias ($(echo $QUERY_ALIASES | sed 's| |, |g')) or a GBC_* name"

    case "$MAXROWS" in
        ''|*[!0-9]*) die "--maxrows must be an integer (got '$MAXROWS')" ;;
    esac

    QS="isconnectedquery=$CONNECTED&maxrows=$MAXROWS"
    [ "$FORMAT_SEG" = "JSON" ] && QS="$QS&json_resp=true"
    QS="$QS$EXTRA_PARAMS"

    URL="$ORIGIN/PSIGW/RESTListeningConnector/$NODE/ExecuteQuery.v1/PUBLIC/$QUERY_NAME/$FORMAT_SEG/NONFILE?$QS"
fi

# ---------------------------------------------------------------------------
# Credentials
# ---------------------------------------------------------------------------
# What the environment supplied, captured before the file is sourced so an
# empty assignment in the file cannot clobber a real exported value.
PRE_BASIC="${ELMSYNC_BASIC:-}"
PRE_USER="${ELMSYNC_USER:-}"
PRE_PASS="${ELMSYNC_PASS:-}"

FILE_READ=0
if [ -f "$ENV_FILE" ]; then
    perms="$(stat -f '%OLp' "$ENV_FILE" 2>/dev/null || stat -c '%a' "$ENV_FILE" 2>/dev/null || echo '')"
    case "$perms" in
        600|400|'') ;;
        *) warn "$ENV_FILE is mode $perms — tighten it with: chmod 600 '$ENV_FILE'" ;;
    esac
    # shellcheck disable=SC1090
    . "$ENV_FILE"
    FILE_READ=1
fi

# Environment beats file; a non-empty value always beats an empty one.
[ -n "$PRE_BASIC" ] && ELMSYNC_BASIC="$PRE_BASIC"
[ -n "$PRE_USER" ]  && ELMSYNC_USER="$PRE_USER"
[ -n "$PRE_PASS" ]  && ELMSYNC_PASS="$PRE_PASS"

# The account this script exists to talk to. Supplying only a password is the
# common case, so don't make the username mandatory.
CRED_USER="${ELMSYNC_USER:-ELMSYNC}"
CRED_SRC="none"

BASIC="${ELMSYNC_BASIC:-}"
BASIC="${BASIC#Basic }"   # tolerate a pasted "Basic xxxx"
BASIC="$(printf '%s' "$BASIC" | tr -d ' \t\n\r')"   # strip stray whitespace

if [ -n "$BASIC" ]; then
    CRED_SRC="ELMSYNC_BASIC"
elif [ -n "${ELMSYNC_PASS:-}" ]; then
    # printf, not echo: echo would append a newline *inside* the encoded
    # payload and the server would reject the password.
    BASIC="$(printf '%s:%s' "$CRED_USER" "$ELMSYNC_PASS" | base64 | tr -d '\n\r')"
    CRED_SRC="ELMSYNC_USER + ELMSYNC_PASS"
fi

if [ -z "$BASIC" ] && [ "$CHECK_CREDS" -eq 0 ]; then
    err "No credentials found."
    dim "Set ELMSYNC_BASIC (base64 of user:pass), or ELMSYNC_PASS (username defaults"
    dim "to ELMSYNC), in $ENV_FILE or the environment."
    # The commonest mistake: the template lines are still commented out.
    if [ "$FILE_READ" -eq 1 ] && grep -qE '^[[:space:]]*#[[:space:]]*ELMSYNC_(PASS|BASIC)=' "$ENV_FILE" 2>/dev/null; then
        info ""
        warn "$ENV_FILE has ELMSYNC_ lines that are still commented out."
        dim "Remove the leading '#' from the line you filled in."
    fi
    exit "$EX_USAGE"
fi

if [ "$CHECK_CREDS" -eq 0 ]; then
    case "$BASIC" in
        *[!A-Za-z0-9+/=]*) die "Credential is not valid base64 — check for stray quotes. Run '$SELF --check-creds'." ;;
    esac
fi

# ---------------------------------------------------------------------------
# --check-creds: report the credential's *shape* without ever printing it.
# Catches the failure modes that produce an indistinguishable 401: a trailing
# newline baked in by `echo`, a domain-prefixed username, URL-safe base64,
# truncation in transit.
# ---------------------------------------------------------------------------
if [ "$CHECK_CREDS" -eq 1 ]; then
    b64d() { base64 -d 2>/dev/null || base64 -D 2>/dev/null; }
    info ""
    printf '%sCredential check%s\n' "$C_BOLD" "$C_RESET" >&2
    info ""
    printf '  env file    %s\n' "$([ "$FILE_READ" -eq 1 ] && echo "$ENV_FILE" || echo "not present ($ENV_FILE)")" >&2
    printf '  source      %s\n' "$CRED_SRC" >&2
    if [ -n "$PRE_BASIC$PRE_USER$PRE_PASS" ]; then
        dim "              (environment overrode the file)"
    fi

    if [ -z "$BASIC" ]; then
        info ""
        err "No credential resolved — nothing to check."
        if [ "$FILE_READ" -eq 1 ] && grep -qE '^[[:space:]]*#[[:space:]]*ELMSYNC_(PASS|BASIC)=' "$ENV_FILE" 2>/dev/null; then
            warn "$ENV_FILE has ELMSYNC_ lines still commented out — remove the leading '#'."
        fi
        exit "$EX_USAGE"
    fi

    printf '  blob        %d chars\n' "${#BASIC}" >&2
    b64_ok=1
    case "$BASIC" in *[!A-Za-z0-9+/=]*) b64_ok=0 ;; esac
    if [ "$b64_ok" -eq 1 ]; then
        printf '  charset     %svalid base64%s\n' "$C_GREEN" "$C_RESET" >&2
    else
        printf '  charset     %sinvalid%s' "$C_RED" "$C_RESET" >&2
        case "$BASIC" in
            *-*|*_*) printf ' — contains - or _, that is URL-safe base64, not standard\n' >&2 ;;
            *) printf ' — non-base64 characters present (stray quotes? whitespace?)\n' >&2 ;;
        esac
    fi
    len_ok=1
    if [ $(( ${#BASIC} % 4 )) -ne 0 ]; then
        warn "length is not a multiple of 4 — the blob is padded wrong or truncated"
        len_ok=0
    fi

    # Decode via pipes only: command substitution would strip the very
    # trailing newline we are trying to detect.
    total="$(printf '%s' "$BASIC" | b64d | wc -c | tr -d ' ')"
    if [ -z "$total" ] || [ "$total" = "0" ]; then
        info ""
        err "Decode produced no bytes — the blob is not valid base64."
        exit "$EX_USAGE"
    fi
    user_part="$(printf '%s' "$BASIC" | b64d | cut -d: -f1 | tr -d '\n')"
    has_colon=0
    printf '%s' "$BASIC" | b64d | grep -q ':' && has_colon=1
    if [ "$has_colon" -eq 0 ]; then
        info ""
        err "Decodes to $total bytes with no ':' — this is not user:pass."
        dim "It is probably just the password. Put that in ELMSYNC_PASS instead."
        exit "$EX_USAGE"
    fi
    pass_len=$(( total - ${#user_part} - 1 ))
    printf '  username    %s%s%s (%d chars)\n' "$C_BOLD" "$user_part" "$C_RESET" "${#user_part}" >&2
    printf '  password    %d chars (value not shown)\n' "$pass_len" >&2

    # Trailing byte of the whole decoded string = last byte of the password.
    last="$(printf '%s' "$BASIC" | b64d | tail -c 1 | od -An -c | tr -d ' \n')"
    info ""
    problems=0
    case "$user_part" in
        *\\*|*/*) err "Username contains a domain separator — PeopleSoft wants the bare ID, no IDIR\\ prefix."; problems=$((problems+1)) ;;
    esac
    if [ "$user_part" != "$(printf '%s' "$user_part" | tr -d ' \t')" ]; then
        err "Username contains whitespace."; problems=$((problems+1))
    fi
    case "$last" in
        '\n'|'\r'|'\t'|'') err "Password ends in whitespace or a newline — this is the classic 'echo' bug."
                           dim "Rebuild with printf, not echo:  printf '%%s' 'USER:PASS' | base64"
                           problems=$((problems+1)) ;;
    esac
    if [ "$pass_len" -eq 0 ]; then
        err "Password is empty."; problems=$((problems+1))
    fi
    if [ "$problems" -eq 0 ] && [ "$b64_ok" -eq 1 ] && [ "$len_ok" -eq 1 ]; then
        ok "Credential is well-formed. A 401 now means the password itself is wrong,"
        dim "  the account is locked, or it lacks web-service access in ELM."
    fi
    exit 0
fi

# ---------------------------------------------------------------------------
# Assemble the curl invocation
# ---------------------------------------------------------------------------
# Non-secret options go in argv; only the Authorization header is passed on
# stdin via --config, keeping it out of the process table.
set -- --silent --show-error --compressed \
       --connect-timeout "$CONNECT_TIMEOUT" --max-time "$MAX_TIME" \
       --request GET \
       --header "Accept: application/json, application/xml;q=0.8, */*;q=0.5" \
       --header "User-Agent: lsapp-api-elmsync/$VERSION"
[ "$FOLLOW" -eq 1 ]   && set -- "$@" --location
[ "$INSECURE" -eq 1 ] && set -- "$@" --insecure
[ "$TRACE" -eq 1 ]    && set -- "$@" --verbose

if [ "$SESSION" -eq 1 ]; then
    JAR_DIR="${TMPDIR:-/tmp}/elmsync-session"
    mkdir -p "$JAR_DIR"; chmod 700 "$JAR_DIR"
    JAR="$JAR_DIR/$TARGET.cookies"
    set -- "$@" --cookie-jar "$JAR" --cookie "$JAR"
fi

if [ "$DRY_RUN" -eq 1 ]; then
    # Single-quote only what needs it, so the output is copy-pasteable.
    shq() {
        case "$1" in
            *[!A-Za-z0-9._/:=-]*) printf "'%s'" "$(printf '%s' "$1" | sed "s/'/'\\\\''/g")" ;;
            *) printf '%s' "$1" ;;
        esac
    }
    info ""
    line="curl"
    for a in "$@"; do line="$line $(shq "$a")"; done
    printf '%s%s%s \\\n' "$C_BOLD" "$line" "$C_RESET" >&2
    cat >&2 <<EOF
  --config - <<'CFG'
url = "$URL"
header = "Authorization: Basic ***REDACTED***"
CFG
EOF
    info ""
    exit 0
fi

# Response destinations
TMP_BODY="$(mktemp "${TMPDIR:-/tmp}/elmsync-body.XXXXXX")"
TMP_HDRS="$(mktemp "${TMPDIR:-/tmp}/elmsync-hdrs.XXXXXX")"
TMP_META="$(mktemp "${TMPDIR:-/tmp}/elmsync-meta.XXXXXX")"
cleanup() { rm -f "$TMP_BODY" "$TMP_HDRS" "$TMP_META"; }
trap cleanup EXIT INT TERM

set -- "$@" \
    --dump-header "$TMP_HDRS" \
    --output "$TMP_BODY" \
    --write-out '%{http_code}\t%{time_total}\t%{size_download}\t%{content_type}\t%{redirect_url}\t%{ssl_verify_result}\n'

if [ "$VERBOSE" -eq 1 ]; then
    dim "GET $URL"
    dim "auth: Basic (${#BASIC} chars, redacted)"
fi

# ---------------------------------------------------------------------------
# Fire
# ---------------------------------------------------------------------------
CURL_RC=0
curl "$@" --config - >"$TMP_META" <<CFG || CURL_RC=$?
url = "$URL"
header = "Authorization: Basic $BASIC"
CFG

if [ "$CURL_RC" -ne 0 ]; then
    err "curl failed (exit $CURL_RC) — request did not complete."
    case "$CURL_RC" in
        6)  dim "Could not resolve host. Are you on the gov network / VPN?" ;;
        7)  dim "Connection refused or blocked (proxy? firewall?)." ;;
        28) dim "Timed out after ${MAX_TIME}s. Raise it with ELMSYNC_MAX_TIME." ;;
        35|60) dim "TLS problem — likely an inspecting proxy. Try -k to confirm, then fix the CA bundle." ;;
    esac
    exit "$EX_TRANSPORT"
fi

IFS=$'\t' read -r HTTP_CODE TIME_TOTAL SIZE_DL CONTENT_TYPE REDIRECT_URL SSL_VERIFY <"$TMP_META" || true

# ---------------------------------------------------------------------------
# Report
# ---------------------------------------------------------------------------
info ""
printf '%s%s%s  %s→%s  %s\n' "$C_BOLD" "$QUERY_NAME" "$C_RESET" "$C_DIM" "$C_RESET" "$TARGET" >&2
dim "$URL"
info ""

case "$HTTP_CODE" in
    2*) STATUS_COLOR="$C_GREEN" ;;
    3*) STATUS_COLOR="$C_YELLOW" ;;
    *)  STATUS_COLOR="$C_RED" ;;
esac
printf '  status   %s%s%s\n' "$STATUS_COLOR" "$HTTP_CODE" "$C_RESET" >&2
printf '  time     %ss\n' "$TIME_TOTAL" >&2
printf '  size     %s bytes\n' "$SIZE_DL" >&2
printf '  type     %s\n' "${CONTENT_TYPE:-<none>}" >&2

if [ "$VERBOSE" -eq 1 ] && [ -s "$TMP_HDRS" ]; then
    info ""
    dim "--- response headers ---"
    while IFS= read -r line; do dim "  ${line%$'\r'}"; done <"$TMP_HDRS"
    dim "------------------------"
fi

# Did SiteMinder eat the request? Two independent signals, kept separate so a
# legitimate JSON payload that merely contains the word "signon" in a course
# title is never mistaken for an interception.
HEAD_SNIP="$(head -c 600 "$TMP_BODY" 2>/dev/null | tr -d '\0' || true)"
LOOKS_LIKE_HTML=0
case "$HEAD_SNIP" in
    *'<html'*|*'<HTML'*|*'<!DOCTYPE'*|*'<!doctype'*) LOOKS_LIKE_HTML=1 ;;
esac
case "${CONTENT_TYPE:-}" in
    *text/html*) LOOKS_LIKE_HTML=1 ;;
esac

LOOKS_LIKE_LOGIN=0
# Only an HTML body can be a login page...
if [ "$LOOKS_LIKE_HTML" -eq 1 ]; then
    case "$HEAD_SNIP" in
        *logon*|*Logon*|*clp-cgi*|*SMSESSION*|*signon*|*'Sign In'*) LOOKS_LIKE_LOGIN=1 ;;
    esac
fi
# ...or a redirect aimed at the logon host.
case "${REDIRECT_URL:-}" in
    *logon.gov.bc.ca*|*logon7*|*clp-cgi*|*siteminder*) LOOKS_LIKE_LOGIN=1 ;;
esac

save_body() {
    if [ ! -s "$TMP_BODY" ]; then
        printf '  body     %s(empty)%s\n' "$C_DIM" "$C_RESET" >&2
        return 0
    fi
    # Name the file after what we actually got, not what we asked for.
    ext="$FORMAT_EXT"
    [ "$LOOKS_LIKE_HTML" -eq 1 ] && ext="html"
    if [ -n "$OUT_FILE" ]; then
        cp "$TMP_BODY" "$OUT_FILE"
        printf '  saved    %s\n' "$OUT_FILE" >&2
    elif [ "$TO_STDOUT" -eq 0 ]; then
        mkdir -p "$OUT_DIR"
        stamp="$(date -u +%Y%m%dT%H%M%SZ)"
        dest="$OUT_DIR/${QUERY_NAME}-${TARGET}-${stamp}.${ext}"
        cp "$TMP_BODY" "$dest"
        printf '  saved    %s\n' "$dest" >&2
    fi
    [ "$TO_STDOUT" -eq 1 ] && cat "$TMP_BODY"
    return 0
}

case "$HTTP_CODE" in
    3*)
        info ""
        warn "Redirected (not followed). Location: ${REDIRECT_URL:-<none>}"
        if [ "$LOOKS_LIKE_LOGIN" -eq 1 ]; then
            dim "That is the SiteMinder logon — this target is not accepting Basic auth"
            dim "for this account. Establish the fed50 MFA-bypass session first (see --help),"
            dim "or try -t direct."
            save_body; exit "$EX_INTERCEPT"
        fi
        dim "Re-run with -L to follow it."
        save_body; exit "$EX_HTTP"
        ;;
    401|403)
        info ""
        err "Authentication rejected ($HTTP_CODE)."
        dim "Check the ELMSYNC base64 blob, and that the account is unlocked in HCM/ELM."
        save_body; exit "$EX_HTTP"
        ;;
    2*) ;;
    *)
        info ""
        err "HTTP $HTTP_CODE."
        [ -n "$HEAD_SNIP" ] && dim "body starts: $(printf '%s' "$HEAD_SNIP" | head -c 200 | tr '\n' ' ')"
        save_body; exit "$EX_HTTP"
        ;;
esac

if [ "$LOOKS_LIKE_HTML" -eq 1 ]; then
    info ""
    if [ "$LOOKS_LIKE_LOGIN" -eq 1 ]; then
        err "HTTP 200, but the body is a SiteMinder login page — not the API."
        dim "The front door answered, the integration broker did not. Complete the fed50"
        dim "MFA-bypass logon first (see --help), or use -t direct."
    else
        err "HTTP 200, but the body is HTML rather than $FORMAT_SEG."
        dim "Something answered that is not the ExecuteQuery service — check the node"
        dim "(${NODE:-see URL}) and query name in the URL. Body saved for inspection."
    fi
    save_body; exit "$EX_INTERCEPT"
fi

# ---------------------------------------------------------------------------
# JSON shape check — the ETL contract we actually care about
# ---------------------------------------------------------------------------
if [ "$FORMAT_SEG" = "JSON" ] && command -v jq >/dev/null 2>&1; then
    if ! jq -e . "$TMP_BODY" >/dev/null 2>&1; then
        info ""
        err "Response is not valid JSON."
        dim "body starts: $(printf '%s' "$HEAD_SNIP" | head -c 200 | tr '\n' ' ')"
        save_body; exit "$EX_BADBODY"
    fi

    # ELM wraps the payload as .data.query{numrows,queryname,rows}; tolerate
    # .data[0].query in case a different node nests it in an array.
    Q='(.data.query // (.data | if type=="array" then .[0].query else null end))'
    ps_status="$(jq -r '.status // "?"' "$TMP_BODY")"
    qname="$(jq -r "$Q.queryname // \"?\"" "$TMP_BODY")"
    numrows="$(jq -r "$Q.numrows // \"?\"" "$TMP_BODY")"
    rowcount="$(jq -r "($Q.rows // []) | length" "$TMP_BODY")"
    colcount="$(jq -r "($Q.rows // [] | .[0] // {}) | keys_unsorted | length" "$TMP_BODY")"

    info ""
    printf '  psstatus %s\n' "$ps_status" >&2
    printf '  query    %s\n' "$qname" >&2
    printf '  numrows  %s  %s(rows returned: %s, columns: %s)%s\n' \
        "$numrows" "$C_DIM" "$rowcount" "$colcount" "$C_RESET" >&2

    if [ "$qname" != "$QUERY_NAME" ] && [ "$qname" != "?" ]; then
        warn "Response queryname '$qname' != requested '$QUERY_NAME'."
    fi
    if [ "$rowcount" = "0" ]; then
        warn "Zero rows. The endpoint answered but returned nothing — check bind params."
    fi
    if [ "$SHOW_COLUMNS" -eq 1 ] && [ "$colcount" != "0" ]; then
        info ""
        dim "  columns:"
        jq -r "($Q.rows[0] // {}) | keys_unsorted | .[]" "$TMP_BODY" \
            | while IFS= read -r c; do dim "    $c"; done
    fi

    info ""
    save_body
    info ""
    ok "$QUERY_NAME via $TARGET — HTTP $HTTP_CODE, $rowcount rows in ${TIME_TOTAL}s"
    exit 0
fi

if [ "$FORMAT_SEG" = "JSON" ]; then
    warn "jq not installed — skipping response shape check (brew install jq)."
fi

info ""
save_body
info ""
ok "$QUERY_NAME via $TARGET — HTTP $HTTP_CODE in ${TIME_TOTAL}s"
exit 0
