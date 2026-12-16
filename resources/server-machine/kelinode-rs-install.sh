#!/usr/bin/env bash
set -euo pipefail
trap 'exit 143' TERM

red='\033[0;31m'
green='\033[0;32m'
yellow='\033[0;33m'
plain='\033[0m'

INSTALL_DIR="/usr/local/kelinode"
CONFIG_DIR="/etc/kelinode"
CONFIG_FILE="${CONFIG_DIR}/config.yml"
SERVICE_NAME="kelinode"
BINARY_NAME="kelinode"
LEGACY_SERVICE_NAME="v2node"
VERSION_ARG=""
MACHINE_URL_ARG=""
MACHINE_ID_ARG=""
MACHINE_TOKEN_ARG=""
MACHINE_NAME_ARG=""
PANEL_FIRST_INSTALL=""
PANEL_COPY_INSTALL=false
PANEL_COPY_FRESH=false
RELEASE_BASE_URL_ARG="${KELINODE_RELEASE_BASE_URL:-}"
ACTION="install"
PURGE_CONFIG="false"
SKIP_GEO_RULES="false"
LOCK_DIR="/tmp/keli-native-node-install.lock"

keli_install_stage() {
    if declare -F keli_provision_stage >/dev/null; then keli_provision_stage "$1" || true; fi
}

keli_install_exit() {
    if declare -F keli_provision_exit >/dev/null; then keli_provision_exit "$1" "$2" || true; fi
    exit "$1"
}

native_installer_exit() {
    local code=$?
    trap - EXIT
    if [[ "$code" != 0 && "$ROLLBACK_READY" == true ]]; then
        if ! restore_previous_install; then
            echo "Rollback failed; retained private backup at $WORK_DIR" >&2
            rm -rf "$LOCK_DIR" 2>/dev/null || true
            exit "$code"
        fi
    fi
    if declare -F keli_provision_exit >/dev/null; then keli_provision_exit "$code" "" || true; fi
    rm -rf "$LOCK_DIR" "$WORK_DIR" 2>/dev/null || true
    exit "$code"
}

usage() {
    cat <<'EOF'
Usage:
  install.sh [install] [--version v0.1.59] --machine-url URL --machine-id ID --machine-token TOKEN [--machine-name NAME]
    install.sh upgrade --version VERSION [--skip-geo-rules]
  install.sh uninstall [--purge-config]

Options:
  --version VERSION        kelinode-rs release version. Defaults to the latest GitHub release.
  --machine-url URL       keliboard API URL.
  --machine-id ID         server machine ID.
  --machine-token TOKEN   server machine token.
  --machine-name NAME     local profile name.
  --release-base-url URL  release API base URL. Defaults to GitHub releases.
  --skip-geo-rules        verify existing Geo lists without downloading missing files.
  --purge-config          uninstall only: also remove /etc/kelinode.
EOF
}

parse_args() {
    if [[ $# -gt 0 ]]; then
        case "$1" in
            install)
                ACTION="install"; shift ;;
            upgrade)
                ACTION="upgrade"; shift ;;
            uninstall|remove)
                ACTION="uninstall"; shift ;;
        esac
    fi

    while [[ $# -gt 0 ]]; do
        case "$1" in
            --version)
                VERSION_ARG="${2:-}"; shift 2 ;;
            --machine-url)
                MACHINE_URL_ARG="${2:-}"; shift 2 ;;
            --machine-id)
                MACHINE_ID_ARG="${2:-}"; shift 2 ;;
            --machine-token)
                MACHINE_TOKEN_ARG="${2:-}"; shift 2 ;;
            --machine-name)
                MACHINE_NAME_ARG="${2:-}"; shift 2 ;;
            --panel-first-install)
                [[ "${2:-}" =~ ^[a-f0-9]{32}$ ]] || keli_install_exit 1 "$LINENO"
                PANEL_FIRST_INSTALL="$2"; shift 2 ;;
            --panel-copy-install)
                PANEL_COPY_INSTALL=true; shift ;;
            --release-base-url)
                RELEASE_BASE_URL_ARG="${2:-}"; shift 2 ;;
            --skip-geo-rules)
                SKIP_GEO_RULES="true"; shift ;;
            --purge-config)
                PURGE_CONFIG="true"; shift ;;
            --uninstall|--remove)
                ACTION="uninstall"; shift ;;
            -h|--help)
                usage; keli_install_exit 0 "$LINENO" ;;
            --*)
                echo -e "${red}Unknown option: $1${plain}" >&2
                usage
                keli_install_exit 1 "$LINENO" ;;
            *)
                if [[ -z "$VERSION_ARG" ]]; then
                    VERSION_ARG="$1"
                fi
                shift ;;
        esac
    done
}

validate_args() {
    if [[ "$ACTION" == "uninstall" ]]; then
        return
    fi

    if [[ "$ACTION" == upgrade ]]; then
        # Carry the exact installed configuration (including scoped terminal grants).
        [[ -s "$CONFIG_FILE" && -x "$INSTALL_DIR/$BINARY_NAME" && -n "$VERSION_ARG" &&
           -z "$MACHINE_URL_ARG$MACHINE_NAME_ARG" &&
           ( -z "$RELEASE_BASE_URL_ARG" || ( -n "$MACHINE_ID_ARG" && -n "$MACHINE_TOKEN_ARG" ) ) ]] || {
            echo "upgrade requires an installed node, its config, and an explicit version" >&2
            keli_install_exit 1 "$LINENO"
        }
        return
    fi
    if [[ -z "$MACHINE_URL_ARG" || -z "$MACHINE_ID_ARG" || -z "$MACHINE_TOKEN_ARG" ]]; then
        echo -e "${red}machine mode requires --machine-url, --machine-id, and --machine-token${plain}" >&2
        usage
        keli_install_exit 1 "$LINENO"
    fi
    if ! [[ "$MACHINE_ID_ARG" =~ ^[0-9]+$ ]] || [[ "$MACHINE_ID_ARG" -le 0 ]]; then
        echo -e "${red}--machine-id must be a positive integer${plain}" >&2
        keli_install_exit 1 "$LINENO"
    fi
}

require_root() {
    if [[ "${EUID}" -ne 0 ]]; then
        echo -e "${red}This installer must run as root.${plain}" >&2
        keli_install_exit 1 "$LINENO"
    fi
}

acquire_lock() {
    local waited=0
    local max_wait=120
    while ! mkdir "$LOCK_DIR" 2>/dev/null; do
        if [[ $waited -ge $max_wait ]]; then
            echo -e "${red}Another Keli native node install is still running. Try again later.${plain}" >&2
            keli_install_exit 1 "$LINENO"
        fi
        echo -e "${yellow}Waiting for another install task... (${waited}/${max_wait}s)${plain}"
        sleep 2
        waited=$((waited + 2))
    done
    trap native_installer_exit EXIT
}

# BEGIN KELI_APT_DEPENDENCIES (keep in sync with the panel dependency helper)
# Debian 11 archive fallback is isolated to this dependency installation.
keli_apt_root() {
  if [ "$(id -u)" -eq 0 ]; then
    "$@"
  elif command -v sudo >/dev/null 2>&1; then
    sudo "$@"
  else
    printf '%s\n' "Dependency installation requires root or sudo." >&2
    return 1
  fi
}

keli_apt_is_bullseye() {
  [ -r /etc/os-release ] || return 1
  local ID="" VERSION_ID="" VERSION_CODENAME=""
  . /etc/os-release
  [ "$ID" = "debian" ] && { [ "$VERSION_CODENAME" = "bullseye" ] || [ "$VERSION_ID" = "11" ]; }
}

keli_apt_archive_keyring() {
  printf '%s\n' /usr/share/keyrings/debian-archive-keyring.gpg
}

keli_apt_install() (
  set -o pipefail
  export LC_ALL=C
  local missing=() package status
  for package in "$@"; do
    status="$(dpkg-query -W -f='${Status}' "$package" 2>/dev/null || true)"
    [ "$status" = "install ok installed" ] || missing+=("$package")
  done
  if [ "${#missing[@]}" -eq 0 ]; then
    printf '%s\n' "Required packages are already installed; keeping existing versions."
    return 0
  fi

  local work tmp_base keyring
  tmp_base="${TMPDIR:-/tmp}"
  case "$tmp_base" in /*) ;; *) printf '%s\n' "Temporary directory must be absolute." >&2; return 1 ;; esac
  tmp_base="$(cd "$tmp_base" && pwd -P)" || return 1
  [ "$tmp_base" != / ] || return 1
  work="$(mktemp -d "$tmp_base/kelicloud-apt.XXXXXX")" || return 1
  [ "${work%/*}" = "$tmp_base" ] || return 1
  trap '[ "${work%/*}" = "$tmp_base" ] && rm -rf -- "$work"' EXIT

  if keli_apt_root apt-get -o APT::Update::Error-Mode=any update 2>&1 | tee "$work/apt.log"; then
    if keli_apt_root env DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l apt-get install -y \
      --no-install-recommends --no-upgrade --no-remove "${missing[@]}" 2>&1 | tee "$work/apt.log"; then
      return 0
    fi
  fi

  if ! keli_apt_is_bullseye \
    || ! awk '/404|does not have a Release file|no longer has a Release file|Release file.*expired/ && /security\.debian\.org|deb\.debian\.org/ { found=1 } END { exit !found }' "$work/apt.log"; then
    printf '%s\n' "Dependency installation failed; not changing system repositories or continuing node installation." >&2
    return 1
  fi
  if grep -Eqi 'NO_PUBKEY|EXPKEYSIG|BADSIG|not signed|signature.*(invalid|could not)' "$work/apt.log"; then
    printf '%s\n' "Repository signature verification failed; archive fallback is not permitted." >&2
    return 1
  fi

  keyring="$(keli_apt_archive_keyring)"
  [ -s "$keyring" ] || { printf '%s\n' "Debian archive keyring is unavailable; cannot verify archived packages." >&2; return 1; }
  printf '%s\n' "Debian 11 repositories are retired; using the signed Debian archive for this installation only." >&2
  printf '%s\n' "Debian 11 no longer receives Debian LTS security updates. Plan an OS upgrade separately." >&2
  mkdir -p "$work/empty" "$work/lists/partial" "$work/cache/archives/partial" || return 1
  chmod 0755 "$work" "$work/empty" "$work/lists" "$work/cache" "$work/cache/archives" || return 1
  printf 'deb [signed-by=%s check-valid-until=no] http://archive.debian.org/debian bullseye main\n' "$keyring" > "$work/sources.list"
  printf 'deb [signed-by=%s check-valid-until=no] http://archive.debian.org/debian-security bullseye-security main\n' "$keyring" >> "$work/sources.list"

  local options=(
    -o "Dir::Etc::sourcelist=$work/sources.list"
    -o "Dir::Etc::sourceparts=$work/empty"
    -o "Dir::State::lists=$work/lists"
    -o "Dir::Cache=$work/cache"
    -o APT::Update::Error-Mode=any
    -o Acquire::AllowInsecureRepositories=false
    -o Acquire::AllowDowngradeToInsecureRepositories=false
    -o APT::Get::AllowUnauthenticated=false
  )
  keli_apt_root apt-get "${options[@]}" update || return 1
  keli_apt_root env DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l apt-get "${options[@]}" install -y \
    --no-install-recommends --no-upgrade --no-remove "${missing[@]}" || return 1
)
# END KELI_APT_DEPENDENCIES

# BEGIN KELI_PING_DEPENDENCY (keep in sync with the panel dependency helper)
# Optional ICMP support; never change capabilities or block the node installer.
keli_iputils_ping_version() {
  [ -x "$1" ] || return 1
  "$1" -V 2>/dev/null
}

keli_iputils_ping_ready() {
  local binary version
  for binary in /usr/bin/ping /bin/ping; do
    version="$(keli_iputils_ping_version "$binary")" || continue
    case "$version" in *iputils*) return 0 ;; esac
  done
  return 1
}

keli_install_optional_ping() {
  keli_iputils_ping_ready && return 0

  local installed=false package="" status="" install=()
  if command -v apt-get >/dev/null 2>&1; then
    package=iputils-ping
    status="$(dpkg-query -W -f='${Status}' "$package" 2>/dev/null || true)"
    [ "$status" != "install ok installed" ] || installed=true
    install=(keli_apt_install "$package")
  elif command -v dnf >/dev/null 2>&1; then
    package=iputils
    if rpm -q "$package" >/dev/null 2>&1; then installed=true; fi
    install=(keli_apt_root dnf install -y --setopt=install_weak_deps=False "$package")
  elif command -v yum >/dev/null 2>&1; then
    package=iputils
    if rpm -q "$package" >/dev/null 2>&1; then installed=true; fi
    install=(keli_apt_root yum install -y "$package")
  elif command -v apk >/dev/null 2>&1; then
    package=iputils-ping
    if apk info -e "$package" >/dev/null 2>&1; then installed=true; fi
    install=(keli_apt_root apk add --no-cache --no-upgrade "$package")
  elif command -v pacman >/dev/null 2>&1; then
    package=iputils
    if pacman -Q "$package" >/dev/null 2>&1; then installed=true; fi
    install=(keli_apt_root pacman -S --noconfirm --needed "$package")
  else
    printf '%s\n' '[WARN] No supported package manager: install iputils ping for domestic reachability probes. Continuing node installation.' >&2
    return 0
  fi

  if [ "$installed" = true ]; then
    printf '%s\n' "[WARN] $package is installed but /usr/bin/ping or /bin/ping does not report iputils. Not reinstalling or changing permissions; probes remain unavailable. Continuing node installation." >&2
    return 0
  fi

  printf '%s\n' "[INFO] Installing optional $package for domestic reachability probes."
  if "${install[@]}"; then
    if keli_iputils_ping_ready; then
      printf '%s\n' '[INFO] iputils ping is available. Probes remain disabled until configured in the panel.'
    else
      printf '%s\n' '[WARN] iputils ping is still unavailable at /usr/bin/ping or /bin/ping; probes will report an error. Continuing node installation.' >&2
    fi
  else
    printf '%s\n' "[WARN] Optional $package installation failed; probes will report an error until it is installed. Continuing node installation." >&2
  fi
  return 0
}
# END KELI_PING_DEPENDENCY

install_base_packages() {
    local missing=()
    for cmd in curl tar iptables ip6tables; do
        command -v "$cmd" >/dev/null 2>&1 || missing+=("$cmd")
    done
    command -v update-ca-certificates >/dev/null 2>&1 || missing+=("ca-certificates")

    if [[ ${#missing[@]} -eq 0 ]]; then
        return
    fi

    echo -e "${yellow}Installing required packages: ${missing[*]}${plain}"
    if command -v apt-get >/dev/null 2>&1; then
        keli_apt_install curl tar ca-certificates iptables
        update-ca-certificates >/dev/null 2>&1 || true
    elif command -v dnf >/dev/null 2>&1; then
        dnf install -y curl tar ca-certificates iptables >/dev/null
        update-ca-trust force-enable >/dev/null 2>&1 || true
    elif command -v yum >/dev/null 2>&1; then
        yum install -y curl tar ca-certificates iptables >/dev/null
        update-ca-trust force-enable >/dev/null 2>&1 || true
    elif command -v apk >/dev/null 2>&1; then
        apk add --no-cache curl tar ca-certificates iptables >/dev/null
        update-ca-certificates >/dev/null 2>&1 || true
    elif command -v pacman >/dev/null 2>&1; then
        pacman -Sy --noconfirm --needed curl tar ca-certificates iptables >/dev/null
    else
        echo -e "${red}Missing required commands: ${missing[*]}; install them and retry.${plain}" >&2
        keli_install_exit 1 "$LINENO"
    fi
}

detect_target() {
    local arch
    arch="$(uname -m)"
    case "$arch" in
        x86_64|amd64)
            printf 'linux-x86_64' ;;
        *)
            echo -e "${red}Unsupported architecture: ${arch}. Current native release supports linux-x86_64 only.${plain}" >&2
            keli_install_exit 1 "$LINENO" ;;
    esac
}

release_query() {
    printf "machine_id=${MACHINE_ID_ARG}&machine_token=${MACHINE_TOKEN_ARG}"
}

release_manifest_url() {
    local component="$1"
    local version="$2"
    local target="$3"
    if [[ -n "$RELEASE_BASE_URL_ARG" ]]; then
        printf '%s/%s/%s/%s/manifest.json?%s' "${RELEASE_BASE_URL_ARG%/}" "$component" "$version" "$target" "$(release_query)"
        return
    fi

    local asset="keli-native-node-${version}-${target}"
    printf 'https://github.com/keli-123456/kelinode-rs/releases/download/%s/%s.manifest.json' "$version" "$asset"
}

release_archive_url() {
    local component="$1"
    local version="$2"
    local target="$3"
    if [[ -n "$RELEASE_BASE_URL_ARG" ]]; then
        printf '%s/%s/%s/%s/archive.tar.gz?%s' "${RELEASE_BASE_URL_ARG%/}" "$component" "$version" "$target" "$(release_query)"
        return
    fi

    local asset="keli-native-node-${version}-${target}"
    printf 'https://github.com/keli-123456/kelinode-rs/releases/download/%s/%s.tar.gz' "$version" "$asset"
}

resolve_version() {
    local version="$VERSION_ARG" query
    if [[ -z "$version" && -n "$RELEASE_BASE_URL_ARG" ]]; then
        query="$(release_query)"
        if [[ "$PANEL_COPY_FRESH" == true && "${RELEASE_BASE_URL_ARG%/}" == "${MACHINE_URL_ARG%/}/api/v2/server/machine/releases" ]]; then
            query+='&default_only=1'
        fi
        version="$(curl -fsSL "${RELEASE_BASE_URL_ARG%/}/kelinode-rs/$(detect_target)/latest?$query" \
            | sed -n 's/.*"latest_version"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' \
            | head -n 1)" || version=""
    elif [[ -z "$version" ]]; then
        version="$(curl -fsSL 'https://api.github.com/repos/keli-123456/kelinode-rs/releases/latest' \
            | sed -n 's/.*"tag_name"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' \
            | head -n 1)" || version=""
    fi
    if [[ "$PANEL_COPY_FRESH" == true ]]; then
        # Scoped terminal grants require a compatible release, not a hard-coded install version.
        if ! [[ "$version" =~ ^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]] ||
            [[ "$version" =~ ^v0\.0\. ]] ||
            { [[ "$version" =~ ^v0\.1\.([0-9]{1,3})$ ]] && (( 10#${BASH_REMATCH[1]} < 391 )); }; then
            echo "Fresh install requires an available default kelinode-rs release supporting scoped terminals (v0.1.391 or newer)." >&2
            keli_install_exit 1 "$LINENO"
        fi
    fi
    if [[ -z "$version" ]]; then
        echo -e "${red}Failed to resolve latest kelinode-rs version. Pass --version manually.${plain}" >&2
        keli_install_exit 1 "$LINENO"
    fi
    printf '%s' "$version"
}

normalize_version_label() {
    printf '%s' "$1" | sed 's/^[vV]//'
}

installed_native_node_version() {
    local installed=""

    if [[ -f "${INSTALL_DIR}/.kelinode-rs_version" ]]; then
        read -r installed < "${INSTALL_DIR}/.kelinode-rs_version" || true
    elif [[ -f "${INSTALL_DIR}/.installed_version" ]]; then
        read -r installed < "${INSTALL_DIR}/.installed_version" || true
    fi

    if [[ -z "$installed" && -x "${INSTALL_DIR}/${BINARY_NAME}" ]]; then
        installed=$("${INSTALL_DIR}/${BINARY_NAME}" version 2>/dev/null | awk '{print $2}' | head -n 1 || true)
    fi

    printf '%s' "$installed"
}

is_native_node_installed_version() {
    local expected="$1"
    local installed

    [[ -x "${INSTALL_DIR}/${BINARY_NAME}" ]] || return 1
    installed="$(installed_native_node_version)"
    [[ "$(normalize_version_label "$installed")" == "$(normalize_version_label "$expected")" ]]
}

write_installed_version_markers() {
    local version="$1"

    mkdir -p "$INSTALL_DIR"
    printf '%s\n' "$version" > "${INSTALL_DIR}/.installed_version"
    printf '%s\n' "$version" > "${INSTALL_DIR}/.kelinode-rs_version"
}

yaml_quote() {
    local value="$1"
    value="${value//\\/\\\\}"
    value="${value//\"/\\\"}"
    printf '"%s"' "$value"
}

trim_value() {
    local value="$1"
    value="${value#"${value%%[![:space:]]*}"}"
    value="${value%"${value##*[![:space:]]}"}"
    printf '%s' "$value"
}

yaml_unquote() {
    local value
    value="$(trim_value "$1")"
    value="${value%%#*}"
    value="$(trim_value "$value")"
    if [[ "$value" == \"*\" && "$value" == *\" ]]; then
        value="${value:1:${#value}-2}"
    elif [[ "$value" == \'*\' && "$value" == *\' ]]; then
        value="${value:1:${#value}-2}"
    fi
    value="${value//\\\"/\"}"
    value="${value//\\\\/\\}"
    printf '%s' "$value"
}

normalize_machine_url() {
    local value
    value="$(trim_value "$1")"
    while [[ "$value" == */ ]]; do
        value="${value%/}"
    done
    printf '%s' "$value"
}

machine_profile_name() {
    local name="$MACHINE_NAME_ARG"
    if [[ -z "$name" ]]; then
        name="machine-${MACHINE_ID_ARG}"
    fi
    printf '%s' "$name"
}

extract_machine_profiles() {
    local config_file="$1"
    local line in_profiles=false in_profile=false
    local name="" url="" token="" machine_id="" timeout="" config_dir=""

    flush_profile() {
        if [[ -n "$url" && -n "$machine_id" ]]; then
            [[ -z "$timeout" ]] && timeout=15
            printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$name" "$url" "$token" "$machine_id" "$timeout" "$config_dir"
        fi
        in_profile=false
        name=""
        url=""
        token=""
        machine_id=""
        timeout=""
        config_dir=""
    }

    [[ -f "$config_file" ]] || return 0

    while IFS= read -r line || [[ -n "$line" ]]; do
        if [[ "$line" =~ ^[[:space:]]*profiles:[[:space:]]*$ ]]; then
            in_profiles=true
            continue
        fi
        if [[ "$in_profiles" != true ]]; then
            continue
        fi
        if [[ "$line" =~ ^[[:alnum:]_]+: ]]; then
            flush_profile
            in_profiles=false
            continue
        fi
        if [[ "$line" =~ ^[[:space:]]*-[[:space:]]*name:[[:space:]]*(.*)$ ]]; then
            flush_profile
            in_profile=true
            name=$(yaml_unquote "${BASH_REMATCH[1]}")
            continue
        fi
        if [[ "$line" =~ ^[[:space:]]*-[[:space:]]*url:[[:space:]]*(.*)$ ]]; then
            flush_profile
            in_profile=true
            url=$(normalize_machine_url "$(yaml_unquote "${BASH_REMATCH[1]}")")
            continue
        fi
        if [[ "$in_profile" == true && "$line" =~ ^[[:space:]]*url:[[:space:]]*(.*)$ ]]; then
            url=$(normalize_machine_url "$(yaml_unquote "${BASH_REMATCH[1]}")")
            continue
        fi
        if [[ "$in_profile" == true && "$line" =~ ^[[:space:]]*token:[[:space:]]*(.*)$ ]]; then
            token=$(yaml_unquote "${BASH_REMATCH[1]}")
            continue
        fi
        if [[ "$in_profile" == true && "$line" =~ ^[[:space:]]*machine_id:[[:space:]]*([0-9]+) ]]; then
            machine_id="${BASH_REMATCH[1]}"
            continue
        fi
        if [[ "$in_profile" == true && "$line" =~ ^[[:space:]]*timeout:[[:space:]]*([0-9]+) ]]; then
            timeout="${BASH_REMATCH[1]}"
            continue
        fi
        if [[ "$in_profile" == true && "$line" =~ ^[[:space:]]*config_dir:[[:space:]]*(.*)$ ]]; then
            config_dir=$(yaml_unquote "${BASH_REMATCH[1]}")
            continue
        fi
    done < "$config_file"

    flush_profile
}

write_machine_config_from_profiles() {
    local profiles_file="$1"
    local name url token machine_id timeout config_dir

    {
        echo "machine:"
        echo "  enabled: true"
        echo "  continue_on_error: true"
        echo "  profiles:"
        while IFS=$'\t' read -r name url token machine_id timeout config_dir; do
            [[ -z "$url" || -z "$machine_id" ]] && continue
            [[ -z "$name" ]] && name="machine-${machine_id}"
            [[ -z "$timeout" ]] && timeout=15
            echo "    - name: $(yaml_quote "$name")"
            echo "      url: $(yaml_quote "$url")"
            echo "      token: $(yaml_quote "$token")"
            echo "      machine_id: ${machine_id}"
            echo "      timeout: ${timeout}"
            if [[ -n "$config_dir" ]]; then
                echo "      config_dir: $(yaml_quote "$config_dir")"
            fi
        done < "$profiles_file"
        echo
        echo "kernel:"
        echo "  type: keli-core-rs"
        echo "  config_dir: $(yaml_quote "$CONFIG_DIR")"
        echo "  log_level: \"warning\""
        echo "  ip_strategy: \"UseIPv4\""
        echo "  dns_servers:"
        echo "    - \"1.1.1.1\""
        echo "    - \"8.8.8.8\""
        echo "  dns_block_private_ips: true"
        echo
        echo "log:"
        echo "  level: \"warning\""
        echo "  output: \"\""
        echo "  access: \"none\""
        echo
        echo "runtime:"
        echo "  gomemlimit: \"\""
        echo "  gogc: 0"
        echo "  auto_hy2_port_forward: true"
        echo
        echo "health_port: 0"
        echo "pprof_port: 0"
    }
}

panel_first_identity_matches() {
    local marker="$CONFIG_DIR/report-instance-id"
    [[ -d "$CONFIG_DIR" && ! -L "$CONFIG_DIR" && -O "$CONFIG_DIR" &&
       -f "$marker" && ! -L "$marker" && -O "$marker" &&
       "$(cat "$marker")" == "$PANEL_FIRST_INSTALL" &&
       ! -e "$CONFIG_FILE" && ! -L "$CONFIG_FILE" &&
       "$MACHINE_URL_ARG" =~ ^https://[a-zA-Z0-9.-]+$ &&
       "$MACHINE_ID_ARG" =~ ^[1-9][0-9]*$ && -n "$MACHINE_TOKEN_ARG" &&
       ! "$MACHINE_TOKEN_ARG$MACHINE_NAME_ARG" =~ [[:cntrl:]] ]]
}

# The archive installs its binary and creates CONFIG_DIR before configuration.
# Decide freshness before unpacking, then recheck the directory before publishing.
safe_install_dir() {
    [[ ! -L "$1" ]] || return 1
    [[ -e "$1" ]] || return 0
    [[ -d "$1" && -O "$1" && -r "$1" && -x "$1" ]] || return 1
    local mode
    mode=$(stat -c %a -- "$1") && [[ "$mode" =~ ^[0-7]{3,4}$ ]] && (( (8#$mode & 022) == 0 ))
}

empty_install_dir() (
    safe_install_dir "$1" || return 1
    shopt -s dotglob nullglob
    local entries=("$1"/*)
    [[ ${#entries[@]} == 0 ]]
)

prepare_panel_copy() {
    [[ "$PANEL_COPY_INSTALL" == true ]] || return 0
    [[ -z "$PANEL_FIRST_INSTALL" && ! -L "$CONFIG_FILE" ]] &&
        safe_install_dir "$CONFIG_DIR" && safe_install_dir "$INSTALL_DIR" || keli_install_exit 1 "$LINENO"
    if empty_install_dir "$CONFIG_DIR" && empty_install_dir "$INSTALL_DIR" &&
        [[ "$MACHINE_URL_ARG" =~ ^https://[a-zA-Z0-9.-]+(:[0-9]+)?$ && "$MACHINE_ID_ARG" =~ ^[1-9][0-9]*$ &&
           ! "$MACHINE_TOKEN_ARG$MACHINE_NAME_ARG" =~ [[:cntrl:]] ]]; then
        PANEL_COPY_FRESH=true
        printf 'Fresh installation: enabling terminal capability for %s, machine %s; panel access is controlled separately.\n' "$MACHINE_URL_ARG" "$MACHINE_ID_ARG"
    elif [[ -z "$VERSION_ARG" && -f "$CONFIG_FILE" && -x "$INSTALL_DIR/$BINARY_NAME" ]] &&
        grep -Eq '^[[:space:]]+managed_terminal:[[:space:]]*$' "$CONFIG_FILE"; then
        # A copied reinstall must not fall back to a default release that predates scoped terminals.
        local installed
        installed=$(normalize_version_label "$(installed_native_node_version)")
        [[ "$installed" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || keli_install_exit 1 "$LINENO"
        VERSION_ARG="v$installed"
    fi
}

write_scoped_first_config() (
    local staged
    staged=$(mktemp "${CONFIG_FILE%/*}/.first-config.XXXXXXXX")
    trap 'rm -f -- "$staged"' EXIT
    write_machine_config_from_profiles <(printf '%s\t%s\t%s\t%s\t15\n' \
        "$(machine_profile_name)" "$MACHINE_URL_ARG" "$MACHINE_TOKEN_ARG" "$MACHINE_ID_ARG") > "$staged"
    printf '\nrealtime:\n  enabled: true\n  managed_terminal:\n    panel_origin: %s\n    machine_id: %s\n' \
        "$(yaml_quote "$MACHINE_URL_ARG")" "$MACHINE_ID_ARG" >> "$staged"
    ln -T -- "$staged" "$CONFIG_FILE"
)

write_machine_config() {
    local existing_profiles merged_profiles new_config backup profile_count machine_url machine_name

    if [[ -n "$PANEL_FIRST_INSTALL" ]]; then
        panel_first_identity_matches || keli_install_exit 1 "$LINENO"
        write_scoped_first_config
        return
    fi
    if [[ "$PANEL_COPY_FRESH" == true ]]; then
        mkdir -p -m 0700 -- "$CONFIG_DIR"
        empty_install_dir "$CONFIG_DIR" || keli_install_exit 1 "$LINENO"
        write_scoped_first_config
        return
    fi

    mkdir -p "$CONFIG_DIR"
    existing_profiles="$(mktemp)"
    merged_profiles="$(mktemp)"
    new_config="$(mktemp)"
    machine_url="$(normalize_machine_url "$MACHINE_URL_ARG")"
    machine_name="$(machine_profile_name)"

    extract_machine_profiles "$CONFIG_FILE" > "$existing_profiles"
    awk -F '\t' \
        -v name="$machine_name" \
        -v url="$machine_url" \
        -v token="$MACHINE_TOKEN_ARG" \
        -v machine_id="$MACHINE_ID_ARG" \
        'BEGIN { updated = 0 }
         {
             if (($2 == url && $4 == machine_id) || ($3 == token && $4 == machine_id)) {
                 if (!updated) {
                     print name "\t" url "\t" token "\t" machine_id "\t15\t" $6
                     updated = 1
                 }
                 next
             }
             print $0
         }
         END {
             if (!updated) {
                 print name "\t" url "\t" token "\t" machine_id "\t15\t"
             }
         }' "$existing_profiles" > "$merged_profiles"

    if [[ "$PANEL_COPY_INSTALL" == true && -s "$existing_profiles" ]] && cmp -s "$existing_profiles" "$merged_profiles"; then
        rm -f "$existing_profiles" "$merged_profiles" "$new_config"
        return
    fi
    write_machine_config_from_profiles "$merged_profiles" > "$new_config"
    if [[ -f "$CONFIG_FILE" ]] && cmp -s "$new_config" "$CONFIG_FILE"; then
        rm -f "$existing_profiles" "$merged_profiles" "$new_config"
        chmod 600 "$CONFIG_FILE" 2>/dev/null || true
        echo -e "${green}Machine config unchanged in ${CONFIG_FILE}.${plain}"
        return
    fi

    if [[ -f "$CONFIG_FILE" ]]; then
        backup="${CONFIG_FILE}.bak.$(date +%Y%m%d%H%M%S)"
        cp "$CONFIG_FILE" "$backup"
        echo -e "${yellow}Previous config backup: ${backup}${plain}"
    fi
    mv "$new_config" "$CONFIG_FILE"
    chmod 600 "$CONFIG_FILE" 2>/dev/null || true
    rm -f "$existing_profiles" "$merged_profiles"
    profile_count="$(extract_machine_profiles "$CONFIG_FILE" | wc -l | tr -d ' ')"
    echo -e "${green}Wrote native machine config to ${CONFIG_FILE}; profiles=${profile_count}.${plain}"
}

geo_rule_safe_name() {
    [[ "$1" =~ ^[A-Za-z0-9._-]+$ ]]
}

GEOSITE_DOWNLOADED=" "

download_geosite_rule() {
    local rule="$1"
    local base="${KELI_GEOSITE_SOURCE_BASE:-https://raw.githubusercontent.com/v2fly/domain-list-community/master/data}"
    local target_dir="${CONFIG_DIR}/geosite"
    local target="${target_dir}/${rule}.txt"
    local tmp="${target}.tmp"

    geo_rule_safe_name "$rule" || return 0
    case "$GEOSITE_DOWNLOADED" in
        *" ${rule} "*) return 0 ;;
    esac
    GEOSITE_DOWNLOADED="${GEOSITE_DOWNLOADED}${rule} "

    if ! curl -fsSL --retry 2 --connect-timeout 10 "${base}/${rule}" -o "$tmp"; then
        rm -f "$tmp"
        echo -e "${yellow}Warning: failed to download geosite:${rule}; route will rely on built-ins or existing files.${plain}" >&2
        return 0
    fi
    mv "$tmp" "$target"

    local line clean include
    while IFS= read -r line; do
        clean="${line%%#*}"
        clean="${clean#"${clean%%[![:space:]]*}"}"
        clean="${clean%%[[:space:]]*}"
        if [[ "$clean" == include:* ]]; then
            include="${clean#include:}"
            geo_rule_safe_name "$include" && download_geosite_rule "$include"
        fi
    done < "$target"
}

download_geoip_rule() {
    local rule="$1"
    local base="${KELI_GEOIP_SOURCE_BASE:-https://raw.githubusercontent.com/Loyalsoldier/geoip/release/text}"
    local target_dir="${CONFIG_DIR}/geoip"
    local target="${target_dir}/${rule}.txt"
    local tmp="${target}.tmp"

    geo_rule_safe_name "$rule" || return 0
    if ! curl -fsSL --retry 2 --connect-timeout 10 "${base}/${rule}.txt" -o "$tmp"; then
        rm -f "$tmp"
        echo -e "${yellow}Warning: failed to download geoip:${rule}; route will rely on built-ins or existing files.${plain}" >&2
        return 0
    fi
    mv "$tmp" "$target"
}

download_geo_route_rules() {
    if [[ "$SKIP_GEO_RULES" == "true" ]]; then
        echo -e "${yellow}Skipping geoip/geosite route rule download.${plain}"
        return
    fi

    mkdir -p "${CONFIG_DIR}/geoip" "${CONFIG_DIR}/geosite"

    local rule
    local geosite_rules="${KELI_GEOSITE_RULES:-apple google openai telegram netflix microsoft github youtube}"
    local geoip_rules="${KELI_GEOIP_RULES:-cn private}"

    echo -e "${green}Downloading geoip/geosite text route rules...${plain}"
    for rule in $geosite_rules; do
        download_geosite_rule "$rule"
    done
    for rule in $geoip_rules; do
        download_geoip_rule "$rule"
    done
}

# Prepare the exact merged configuration privately. Keep kernel.config_dir
# pointing at its final location, including for multi-panel reinstalls.
stage_machine_config() {
    local original="$CONFIG_FILE"
    local CONFIG_FILE="$WORK_DIR/candidate.yml"
    if [[ -f "$original" ]]; then
        cp -p -- "$original" "$WORK_DIR/original.yml"
        cp -- "$original" "$CONFIG_FILE"
        chmod 600 "$CONFIG_FILE"
    fi
    if [[ "$ACTION" != upgrade ]]; then write_machine_config; fi
    [[ -s "$CONFIG_FILE" ]] || keli_install_exit 1 "$LINENO"
}

prepare_candidate() {
    local version="$1" actual
    local -a opts=()
    CANDIDATE="$INSTALL_DIR/$BINARY_NAME"
    if [[ -f "$WORK_DIR/bin/$BINARY_NAME" ]]; then
        CANDIDATE="$WORK_DIR/bin/$BINARY_NAME"
    fi
    [[ -x "$CANDIDATE" && ! -L "$CANDIDATE" && ! -L "$CONFIG_FILE" ]] || keli_install_exit 1 "$LINENO"
    actual=$("$CANDIDATE" version | awk 'NR == 1 {print $2}')
    [[ "$(normalize_version_label "$actual")" == "$(normalize_version_label "$version")" ]] || keli_install_exit 1 "$LINENO"
    keli_install_stage configuration
    stage_machine_config
    keli_install_stage geo_rules
    # Legacy packages through 0.1.392 can lack geo-prepare. Never fall
    # back to the legacy downloader after a failed route preflight.
    # Do not let an old release replace an installed binary without preflight.
    local commands=geo-prepare
    if [[ "$version" =~ ^v0\.1\.([0-9]{1,3})$ ]] && (( 10#${BASH_REMATCH[1]} <= 392 )); then
        commands=$("$CANDIDATE" help)
    fi
    if [[ "$commands" != *geo-prepare* ]]; then
        if [[ "$ACTION" == upgrade || ( -e "$INSTALL_DIR/$BINARY_NAME" && "$CANDIDATE" != "$INSTALL_DIR/$BINARY_NAME" ) ]]; then
            echo "Target release cannot verify Geo rules; leaving installed version running." >&2
            keli_install_exit 1 "$LINENO"
        fi
        LEGACY_GEO=true
        return
    fi
    if [[ "$SKIP_GEO_RULES" == true ]]; then opts+=(--skip-download); fi
    "$CANDIDATE" geo-prepare "${opts[@]}" --config "$WORK_DIR/candidate.yml" ||
        keli_install_exit 1 "$LINENO"
}

# Atomic replacement on the target filesystem, including when /tmp is separate.
install_file() (
    local staged
    staged=$(mktemp "${2%/*}/.kelinode-install.XXXXXXXX") || exit 1
    trap 'rm -f -- "$staged"' EXIT
    cp -p -- "$1" "$staged" && cmp -s -- "$1" "$staged" || exit 1
    if [[ "${3:-}" == new ]]; then
        ln -T -- "$staged" "$2"
    else
        mv -fT -- "$staged" "$2"
    fi
)

restore_previous_install() {
    local marker
    echo "Installation failed; restoring previous node." >&2
    install_file "$WORK_DIR/previous" "$INSTALL_DIR/$BINARY_NAME" || return 1
    if [[ -f "$WORK_DIR/original.yml" ]]; then
        install_file "$WORK_DIR/original.yml" "$CONFIG_FILE" || return 1
    fi
    for marker in .installed_version .kelinode-rs_version; do
        if [[ -f "$WORK_DIR/$marker" ]]; then
            install_file "$WORK_DIR/$marker" "$INSTALL_DIR/$marker" || return 1
        else
            rm -f -- "$INSTALL_DIR/$marker" || return 1
        fi
    done
    if [[ "$RESTART_ATTEMPTED" == true && "$WAS_RUNNING" == true ]]; then
        if command -v systemctl >/dev/null 2>&1; then
            systemctl restart "$SERVICE_NAME"
        else
            rc-service "$SERVICE_NAME" restart
        fi
    fi
}

activate_candidate() {
    local marker
    mkdir -p -- "$INSTALL_DIR" "$CONFIG_DIR"
    if [[ -f "$WORK_DIR/original.yml" ]]; then
        cmp -s "$WORK_DIR/original.yml" "$CONFIG_FILE" || keli_install_exit 1 "$LINENO"
    else
        [[ ! -e "$CONFIG_FILE" && ! -L "$CONFIG_FILE" ]] || keli_install_exit 1 "$LINENO"
    fi
    if [[ -n "$PANEL_FIRST_INSTALL" ]]; then
        panel_first_identity_matches && [[ ! -e "$INSTALL_DIR/$BINARY_NAME" && ! -L "$INSTALL_DIR/$BINARY_NAME" ]] ||
            keli_install_exit 1 "$LINENO"
    fi
    if [[ -f "$INSTALL_DIR/$BINARY_NAME" ]]; then
        cp -p "$INSTALL_DIR/$BINARY_NAME" "$WORK_DIR/previous"
        for marker in .installed_version .kelinode-rs_version; do
            if [[ -f "$INSTALL_DIR/$marker" ]]; then cp -p "$INSTALL_DIR/$marker" "$WORK_DIR/$marker"; fi
        done
        if command -v systemctl >/dev/null 2>&1; then
            if systemctl is-active --quiet "$SERVICE_NAME"; then WAS_RUNNING=true; fi
        elif command -v rc-service >/dev/null 2>&1 && rc-service "$SERVICE_NAME" status >/dev/null; then
            WAS_RUNNING=true
        fi
        ROLLBACK_READY=true
    fi
    keli_install_stage binary_install
    if [[ "$CANDIDATE" != "$INSTALL_DIR/$BINARY_NAME" ]]; then
        install_file "$CANDIDATE" "$INSTALL_DIR/$BINARY_NAME"
        if [[ "$ACTION" != upgrade ]]; then
            mkdir -p /usr/local/bin
            ln -sf "$INSTALL_DIR/$BINARY_NAME" /usr/local/bin/kelinode
        fi
    fi
    if [[ ! -f "$WORK_DIR/original.yml" ]]; then
        install_file "$WORK_DIR/candidate.yml" "$CONFIG_FILE" new
    elif ! cmp -s "$WORK_DIR/candidate.yml" "$CONFIG_FILE"; then
        cp -p "$CONFIG_FILE" "$CONFIG_FILE.bak.$(date +%Y%m%d%H%M%S)"
        install_file "$WORK_DIR/candidate.yml" "$CONFIG_FILE"
    fi
    if [[ "$LEGACY_GEO" == true ]]; then download_geo_route_rules; fi
}

stop_systemd_service() {
    local name="$1"
    local waited=0
    local max_wait=20

    systemctl stop "$name" >/dev/null 2>&1 || true
    while systemctl is-active --quiet "$name" >/dev/null 2>&1; do
        if [[ $waited -ge $max_wait ]]; then
            echo -e "${red}${name}.service did not stop in ${max_wait}s. Please inspect: systemctl status ${name}${plain}" >&2
            keli_install_exit 1 "$LINENO"
        fi
        sleep 1
        waited=$((waited + 1))
    done
}

stop_legacy_native_systemd_service() {
    if command -v systemctl >/dev/null 2>&1; then
        local legacy_unit="/etc/systemd/system/${LEGACY_SERVICE_NAME}.service"
        if [[ -f "$legacy_unit" ]] && grep -q "Keli Native Node" "$legacy_unit"; then
            stop_systemd_service "$LEGACY_SERVICE_NAME"
        fi
    fi
}

stop_legacy_native_openrc_service() {
    local legacy_init="/etc/init.d/${LEGACY_SERVICE_NAME}"
    if [[ -f "$legacy_init" ]] && grep -q "Keli Native Node" "$legacy_init"; then
        if command -v rc-service >/dev/null 2>&1; then
            rc-service "$LEGACY_SERVICE_NAME" stop >/dev/null 2>&1 || true
        fi
        if command -v rc-update >/dev/null 2>&1; then
            rc-update del "$LEGACY_SERVICE_NAME" default >/dev/null 2>&1 || true
        fi
        rm -f "$legacy_init"
    fi
}

disable_legacy_native_service() {
    if command -v systemctl >/dev/null 2>&1; then
        local legacy_unit="/etc/systemd/system/${LEGACY_SERVICE_NAME}.service"
        if [[ -f "$legacy_unit" ]] && grep -q "Keli Native Node" "$legacy_unit"; then
            stop_systemd_service "$LEGACY_SERVICE_NAME"
            systemctl disable "$LEGACY_SERVICE_NAME" >/dev/null 2>&1 || true
            rm -f "$legacy_unit"
            systemctl daemon-reload >/dev/null 2>&1 || true
            systemctl reset-failed "$LEGACY_SERVICE_NAME" >/dev/null 2>&1 || true
        fi
    fi

    stop_legacy_native_openrc_service
}

remove_legacy_native_command_alias() {
    local legacy_link="/usr/local/bin/v2node"
    local legacy_link_target

    [[ -L "$legacy_link" ]] || return 0
    legacy_link_target="$(readlink "$legacy_link" || true)"
    if [[ "$legacy_link_target" == "${INSTALL_DIR}/${BINARY_NAME}" ]]; then
        rm -f "$legacy_link"
    fi
}

cleanup_hy2_port_forward_rules() {
    for tool in iptables ip6tables; do
        command -v "$tool" >/dev/null 2>&1 || continue
        while IFS= read -r line; do
            [[ "$line" == *V2NODE-HY2* ]] || continue
            line="${line//\"/}"
            line="${line//\'/}"
            set -- $line
            [[ "${1:-}" == "-A" && "${2:-}" == "PREROUTING" ]] || continue
            shift 2
            "$tool" -t nat -D PREROUTING "$@" >/dev/null 2>&1 || true
        done < <("$tool" -t nat -S PREROUTING 2>/dev/null || true)
        "$tool" -t nat -F V2NODE-HY2 >/dev/null 2>&1 || true
        "$tool" -t nat -X V2NODE-HY2 >/dev/null 2>&1 || true
    done
}

uninstall_service() {
    if command -v systemctl >/dev/null 2>&1; then
        systemctl stop "$SERVICE_NAME" >/dev/null 2>&1 || true
        systemctl disable "$SERVICE_NAME" >/dev/null 2>&1 || true
        rm -f "/etc/systemd/system/${SERVICE_NAME}.service"
        systemctl daemon-reload >/dev/null 2>&1 || true
        systemctl reset-failed "$SERVICE_NAME" >/dev/null 2>&1 || true
    fi

    if command -v rc-service >/dev/null 2>&1; then
        rc-service "$SERVICE_NAME" stop >/dev/null 2>&1 || true
    fi
    if command -v rc-update >/dev/null 2>&1; then
        rc-update del "$SERVICE_NAME" default >/dev/null 2>&1 || true
    fi
    rm -f "/etc/init.d/${SERVICE_NAME}"
}

uninstall_native_node() {
    echo -e "${yellow}Uninstalling Keli native node...${plain}"
    uninstall_service
    cleanup_hy2_port_forward_rules

    if [[ -L /usr/local/bin/kelinode ]]; then
        local link_target
        link_target="$(readlink /usr/local/bin/kelinode || true)"
        if [[ "$link_target" == "${INSTALL_DIR}/${BINARY_NAME}" ]]; then
            rm -f /usr/local/bin/kelinode
        fi
    fi
    if [[ -L /usr/local/bin/v2node ]]; then
        local legacy_link_target
        legacy_link_target="$(readlink /usr/local/bin/v2node || true)"
        if [[ "$legacy_link_target" == "${INSTALL_DIR}/${BINARY_NAME}" ]]; then
            rm -f /usr/local/bin/v2node
        fi
    fi

    rm -f "${INSTALL_DIR}/${BINARY_NAME}"
    rm -f "${INSTALL_DIR}/control.token"
    rm -f "${INSTALL_DIR}/.installed_version" "${INSTALL_DIR}/.kelinode-rs_version" "${INSTALL_DIR}/.keli-core-rs_version"

    if [[ "$PURGE_CONFIG" == "true" ]]; then
        rm -rf "$CONFIG_DIR"
        rm -rf "$INSTALL_DIR"
        echo -e "${green}Keli native node uninstalled and config removed.${plain}"
    else
        rmdir "$INSTALL_DIR" >/dev/null 2>&1 || true
        echo -e "${green}Keli native node uninstalled. Config preserved at ${CONFIG_DIR}.${plain}"
        echo "To remove config too: bash install.sh uninstall --purge-config"
    fi
}

install_service() {
    if command -v systemctl >/dev/null 2>&1; then
        cat >"/etc/systemd/system/${SERVICE_NAME}.service" <<EOF
[Unit]
Description=Keli Native Node
After=network.target nss-lookup.target
Wants=network.target

[Service]
User=root
Group=root
Type=simple
LimitNOFILE=999999
Environment=MALLOC_ARENA_MAX=2
Environment=MALLOC_TRIM_THRESHOLD_=262144
WorkingDirectory=${INSTALL_DIR}
ExecStart=${INSTALL_DIR}/${BINARY_NAME} server --config ${CONFIG_FILE}
Restart=always
RestartSec=10

[Install]
WantedBy=multi-user.target
EOF
        systemctl daemon-reload
        systemctl enable "$SERVICE_NAME" >/dev/null
        systemctl restart "$SERVICE_NAME"
        echo -e "${green}${SERVICE_NAME} service started with systemd.${plain}"
    elif command -v rc-update >/dev/null 2>&1; then
        cat >"/etc/init.d/${SERVICE_NAME}" <<EOF
#!/sbin/openrc-run

name="${SERVICE_NAME}"
description="Keli Native Node"
command="${INSTALL_DIR}/${BINARY_NAME}"
command_args="server --config ${CONFIG_FILE}"
command_user="root"
pidfile="/run/${SERVICE_NAME}.pid"
command_background="yes"

depend() {
    need net
}
EOF
        chmod +x "/etc/init.d/${SERVICE_NAME}"
        rc-update add "$SERVICE_NAME" default >/dev/null
        rc-service "$SERVICE_NAME" restart
        echo -e "${green}${SERVICE_NAME} service started with OpenRC.${plain}"
    else
        echo -e "${yellow}No supported service manager found. Start manually:${plain}"
        echo "  ${INSTALL_DIR}/${BINARY_NAME} server --config ${CONFIG_FILE}"
    fi
}

install_native_node() {
    local version="$1"
    local target="$2"
    local component="kelinode-rs"
    local asset="keli-native-node-${version}-${target}"
    local manifest_url
    local archive_url
    manifest_url="$(release_manifest_url "$component" "$version" "$target")"
    archive_url="$(release_archive_url "$component" "$version" "$target")"
    local manifest="${WORK_DIR}/${asset}.manifest.json"
    local archive="${WORK_DIR}/${asset}.tar.gz"

    if is_native_node_installed_version "$version"; then
        echo -e "${green}Keli native node ${version} is already installed; skipping binary download.${plain}"
        return
    fi

    echo -e "${green}Installing Keli native node ${version} (${target})${plain}"
    keli_install_stage manifest_download
    echo "Manifest: ${manifest_url}"
    curl -fL "$manifest_url" -o "$manifest"
    local manifest_sha
    local manifest_binary
    manifest_sha="$(sed -n 's/.*"sha256"[[:space:]]*:[[:space:]]*"\([0-9a-fA-F]\{64\}\)".*/\1/p' "$manifest" | head -n 1)"
    manifest_binary="$(sed -n 's/.*"binary"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$manifest" | head -n 1)"
    if [[ -z "$manifest_sha" ]]; then
        echo -e "${red}Release manifest is missing sha256.${plain}" >&2
        keli_install_exit 1 "$LINENO"
    fi
    if [[ -n "$manifest_binary" && "$manifest_binary" != "$BINARY_NAME" ]]; then
        echo -e "${red}Release manifest binary mismatch: ${manifest_binary}.${plain}" >&2
        keli_install_exit 1 "$LINENO"
    fi

    keli_install_stage archive_download
    echo "Download: ${archive_url}"
    curl -fL "$archive_url" -o "$archive"
    keli_install_stage archive_verify
    if [[ -n "$PANEL_FIRST_INSTALL" && -n "${KELI_TASK_ARCHIVE_SHA256:-}" ]]; then
        [[ "$manifest_sha" == "$KELI_TASK_ARCHIVE_SHA256" ]] || keli_install_exit 1 "$LINENO"
    fi
    (cd "$WORK_DIR" && printf '%s  %s\n' "$manifest_sha" "${asset}.tar.gz" | sha256sum -c -)
    keli_install_stage unpack
    tar -xzf "$archive" -C "$WORK_DIR" --strip-components=1
    if [[ -n "$PANEL_FIRST_INSTALL" && -n "${KELI_TASK_BINARY_SHA256:-}" ]]; then
        (cd "$WORK_DIR" && printf '%s  bin/%s\n' "$KELI_TASK_BINARY_SHA256" "$BINARY_NAME" | sha256sum -c -)
    fi
    [[ -f "$WORK_DIR/bin/$BINARY_NAME" && ! -L "$WORK_DIR/bin/$BINARY_NAME" ]] || keli_install_exit 1 "$LINENO"
}

verify_installed_binary() {
    if "${INSTALL_DIR}/${BINARY_NAME}" version >/dev/null 2>&1; then
        return
    fi

    echo -e "${red}Installed binary cannot run on this system.${plain}" >&2
    echo -e "${yellow}If the error mentions GLIBC, install v0.1.32 or newer so the static Linux binary is used.${plain}" >&2
    "${INSTALL_DIR}/${BINARY_NAME}" version 2>&1 || true
    keli_install_exit 1 "$LINENO"
}

WORK_DIR=""
ROLLBACK_READY=false
WAS_RUNNING=false
RESTART_ATTEMPTED=false
LEGACY_GEO=false

install_egress_guard() {
    sh -eu <<'KELI_EGRESS_SETUP'
# BEGIN KELI_EGRESS_GUARD
set -eu
[ "$(uname -s)" = Linux ] || { echo "egress_guard: Linux required" >&2; exit 1; }
umask 077
guard=/usr/local/sbin/kelicloud-egress-guard.sh
mkdir -p /usr/local/sbin
tmp=$(mktemp "$guard.XXXXXXXX")
trap 'rm -f "$tmp"' EXIT
cat > "$tmp" <<'KELI_FIREWALL'
#!/bin/sh
set -eu
chain=KELICLOUD_EGRESS_GUARD
smtp=25,465,587,2525
bt=6881:6999,6969,51413
mining=3333,4444,5555,7777,9999,14433,14444,18081,18082

# Keep existing protections in force while repairing missing entries.
rule() {
    position=$((position + 1))
    "$tool" -w 5 -C "$chain" "$@" 2>/dev/null && return 0
    [ "$mode" = apply ] || return 1
    "$tool" -w 5 -I "$chain" "$position" "$@"
}

rules() {
    position=0
    rule -m conntrack --ctstate ESTABLISHED,RELATED -j RETURN || return 1
    for ports in "$smtp" "$bt" "$mining"; do
        rule -p tcp -m multiport --dports "$ports" -j REJECT --reject-with tcp-reset || return 1
        if [ "$ports" != "$smtp" ]; then
            rule -p udp -m multiport --dports "$ports" -j REJECT || return 1
        fi
    done
}

first_output() {
    output=$("$tool" -w 5 -S OUTPUT) || return 1
    printf '%s\n' "$output" | awk '$1=="-A" {print; exit}'
}

family() {
    tool=$1
    "$tool" -w 5 -S "$chain" >/dev/null 2>&1 || "$tool" -w 5 -N "$chain" || return 1
    mode=apply
    rules || return 1
    first=$(first_output) || return 1
    if [ "$first" != "-A OUTPUT -j $chain" ]; then
        "$tool" -w 5 -I OUTPUT 1 -j "$chain" || return 1
    fi
    mode=verify
    rules || return 1
    first=$(first_output) || return 1
    [ "$first" = "-A OUTPUT -j $chain" ] || return 1
    # -C alone does not detect an earlier ACCEPT or unconditional RETURN.
    actual=$("$tool" -w 5 -S "$chain") || return 1
    printf '%s\n' "$actual" | awk -v c="$chain" '
      $1=="-A" && $2==c {
        n++
        if(n==1 && /-m conntrack / && /-j RETURN$/) next
        if(n>=2 && n<=6 && /-j REJECT( |$)/) next
        if(n==7 && $0=="-A " c " -j RETURN") next
        bad=1
      }
      END {exit (bad || n<6 || n>7)}'
}

nft_guard() {
    # Only replace our own output chain, in a single netlink transaction.
    nft -f - <<'NFT' || return 1
add table inet kelicloud_egress
add chain inet kelicloud_egress output { type filter hook output priority 0; policy accept; }
flush chain inet kelicloud_egress output
add rule inet kelicloud_egress output ct state established,related accept
add rule inet kelicloud_egress output tcp dport { 25, 465, 587, 2525 } reject with tcp reset
add rule inet kelicloud_egress output tcp dport 6881-6999 reject with tcp reset
add rule inet kelicloud_egress output udp dport 6881-6999 reject
add rule inet kelicloud_egress output tcp dport 51413 reject with tcp reset
add rule inet kelicloud_egress output udp dport 51413 reject
add rule inet kelicloud_egress output tcp dport { 3333, 4444, 5555, 7777, 9999, 14433, 14444, 18081, 18082 } reject with tcp reset
add rule inet kelicloud_egress output udp dport { 3333, 4444, 5555, 7777, 9999, 14433, 14444, 18081, 18082 } reject
NFT
    actual=$(nft -nn list chain inet kelicloud_egress output) || return 1
    # An inet base chain with no family predicate covers both IPv4 and IPv6.
    printf '%s\n' "$actual" | awk '
      { gsub(/[[:space:]]/, "") }
      /^(tableinetkelicloud_egress\{|chainoutput\{|\})$/ {next}
      /^typefilterhookoutputpriority(0|filter);policyaccept;$/ {hook=1; next}
      # nft -nn can render established,related as the two conntrack state bits.
      /^ctstate(established,related|related,established|0x2,0x4|0x4,0x2)accept$/ {ct=1; next}
      /^tcpdport\{25,465,587,2525\}rejectwithtcpreset$/ {smtp=1; next}
      /^(tcp|udp)dport(6881-6999|51413|\{3333,4444,5555,7777,9999,14433,14444,18081,18082\})reject(withtcpreset|withicmpxtypeport-unreachable)?$/ {
        sub(/reject.*/, ""); seen[$0]=1; next
      }
      NF {bad=1}
      END {for(k in seen) n++; exit (bad || !hook || !ct || !smtp || n!=6)}'
}

if command -v iptables >/dev/null && command -v ip6tables >/dev/null &&
   iptables -w 5 -S OUTPUT >/dev/null 2>&1 && ip6tables -w 5 -S OUTPUT >/dev/null 2>&1; then
    for name in iptables ip6tables; do
        family "$name" || { echo "egress_guard: $name apply/readback failed" >&2; exit 1; }
    done
elif command -v nft >/dev/null; then
    nft_guard || { echo "egress_guard: nft inet apply/readback failed" >&2; exit 1; }
else
    echo "egress_guard: dual-stack firewall unavailable" >&2
    exit 1
fi
KELI_FIREWALL
chmod 0755 "$tmp"
sh -eu "$tmp"
if ! cmp -s "$tmp" "$guard"; then mv -f "$tmp" "$guard"; fi
if command -v systemctl >/dev/null; then
    unit=/etc/systemd/system/kelicloud-egress-guard.service
    cat > "$tmp" <<'UNIT'
[Unit]
Description=Keli dual-stack egress guard
After=network-online.target
Wants=network-online.target
Before=kelinode.service
[Service]
Type=oneshot
ExecStart=/usr/local/sbin/kelicloud-egress-guard.sh
RemainAfterExit=yes
[Install]
WantedBy=multi-user.target
UNIT
    if ! cmp -s "$tmp" "$unit"; then
        install -m 0644 "$tmp" "$unit"
        systemctl daemon-reload
    fi
    systemctl enable kelicloud-egress-guard.service
    systemctl is-enabled --quiet kelicloud-egress-guard.service
elif command -v rc-update >/dev/null; then
    cat > "$tmp" <<'OPENRC'
#!/sbin/openrc-run
depend() { after firewall iptables ip6tables nftables; before kelinode; }
start() { /usr/local/sbin/kelicloud-egress-guard.sh; }
OPENRC
    install -m 0755 "$tmp" /etc/init.d/kelicloud-egress-guard
    rc-update add kelicloud-egress-guard default
else
    echo "egress_guard: no supported boot service manager" >&2
    exit 1
fi
echo "egress_guard: IPv4 and IPv6 rules verified"
# END KELI_EGRESS_GUARD
KELI_EGRESS_SETUP
}

main() {
    keli_install_stage arguments
    parse_args "$@"
    validate_args
    require_root

    if [[ "$ACTION" == "uninstall" ]]; then
        uninstall_native_node
        keli_install_exit 0 "$LINENO"
    fi

    keli_install_stage lock
    WORK_DIR="$(mktemp -d)"
    acquire_lock
    prepare_panel_copy
    if [[ -n "$PANEL_FIRST_INSTALL" ]]; then
        keli_install_stage identity
        panel_first_identity_matches && [[ ! -e "$INSTALL_DIR/$BINARY_NAME" && ! -L "$INSTALL_DIR/$BINARY_NAME" ]] ||
            keli_install_exit 1 "$LINENO"
    fi
    keli_install_stage base_dependencies
    install_base_packages
    keli_install_optional_ping

    local target
    local version
    keli_install_stage version_resolution
    target="$(detect_target)"
    version="$(resolve_version)"
    if ! [[ "$version" =~ ^v[0-9] ]]; then
        echo -e "${red}Invalid version: ${version}${plain}" >&2
        keli_install_exit 1 "$LINENO"
    fi

    keli_install_stage native_install
    install_native_node "$version" "$target"
    prepare_candidate "$version"
    keli_install_stage egress_guard
    install_egress_guard || keli_install_exit 1 "$LINENO"
    activate_candidate
    keli_install_stage binary_verify
    verify_installed_binary
    write_installed_version_markers "$version"
    if [[ "$ACTION" == upgrade ]]; then
        keli_install_stage service_install
        if [[ "$WAS_RUNNING" == true ]]; then
            RESTART_ATTEMPTED=true
            if command -v systemctl >/dev/null 2>&1; then
                systemctl restart "$SERVICE_NAME"
            else
                rc-service "$SERVICE_NAME" restart
            fi
        fi
    else
        keli_install_stage legacy_cleanup
        remove_legacy_native_command_alias
        disable_legacy_native_service
        keli_install_stage service_install
        RESTART_ATTEMPTED=true
        install_service
    fi
    # A successful restart request does not guarantee that the process survived startup.
    if [[ "$WAS_RUNNING" == true && "$RESTART_ATTEMPTED" == true ]]; then
        sleep 2
        if command -v systemctl >/dev/null 2>&1; then
            systemctl is-active --quiet "$SERVICE_NAME"
        else
            rc-service "$SERVICE_NAME" status >/dev/null
        fi
    fi
    ROLLBACK_READY=false

    keli_install_stage complete
    echo "------------------------------------------"
    echo -e "${green}Keli native node installed.${plain}"
    echo "Config: ${CONFIG_FILE}"
    echo "Command: kelinode server --config ${CONFIG_FILE}"
    echo "Logs: kelinode log"
    echo "      journalctl -u ${SERVICE_NAME} -n 200 --no-pager -f"
    echo "------------------------------------------"
}

main "$@"
