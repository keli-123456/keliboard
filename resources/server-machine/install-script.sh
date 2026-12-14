#!/usr/bin/env bash
set -Eeuo pipefail
trap 'exit 143' TERM

# ===== 每台机器只改这里 =====
AGENT_TYPE={{AGENT_TYPE}} # kelinode / kelinode-rs
MACHINE_URL={{MACHINE_URL}}
MACHINE_ID={{MACHINE_ID}}
MACHINE_TOKEN={{MACHINE_TOKEN}}
MACHINE_NAME={{MACHINE_NAME}}

KELINODE_INSTALL_SCRIPT_URL={{KELINODE_INSTALL_SCRIPT_URL}}
KELINODE_RS_INSTALL_SCRIPT_URL={{KELINODE_RS_INSTALL_SCRIPT_URL}}
KELINODE_RS_RELEASE_BASE_URL={{KELINODE_RS_RELEASE_BASE_URL}}

INSTALL_DEPS="1"
ENABLE_BBR="1"
ENABLE_SYS_TUNING="1"
# ==========================

log() { printf '\033[1;32m[INFO]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[WARN]\033[0m %s\n' "$*"; }
die() { printf '\033[1;31m[ERROR]\033[0m %s\n' "$*" >&2; keli_install_exit 1 "$LINENO"; }

keli_install_stage() {
  if declare -F keli_provision_stage >/dev/null; then keli_provision_stage "$1" || true; fi
}
keli_install_exit() {
  if declare -F keli_provision_exit >/dev/null; then keli_provision_exit "$1" "$2" || true; fi
  exit "$1"
}

have() { command -v "$1" >/dev/null 2>&1; }

as_root() {
  if [ "$(id -u)" -eq 0 ]; then
    "$@"
  elif have sudo; then
    sudo "$@"
  else
    die "需要 root 权限，但当前用户不是 root，且系统没有 sudo"
  fi
}

detect_pm() {
  if have apt-get; then echo apt
  elif have dnf; then echo dnf
  elif have yum; then echo yum
  elif have apk; then echo apk
  elif have pacman; then echo pacman
  elif have zypper; then echo zypper
  else echo unknown
  fi
}

{{APT_DEPENDENCY_HELPER}}

install_packages() {
  [ "$INSTALL_DEPS" = "1" ] || return 0

  local pm
  pm="$(detect_pm)"
  [ "$pm" != "unknown" ] || {
    warn "无法识别包管理器，跳过依赖自动安装"
    return 0
  }

  log "安装/补齐依赖"

  case "$pm" in
    apt)
      keli_apt_install curl wget tar ca-certificates iproute2 iptables nftables kmod procps
      ;;
    dnf)
      as_root dnf install -y curl wget ca-certificates iproute iptables nftables kmod procps-ng
      ;;
    yum)
      as_root yum install -y curl wget ca-certificates iproute iptables nftables kmod procps-ng
      ;;
    apk)
      as_root apk add --no-cache curl wget ca-certificates iproute2 iptables nftables kmod procps
      ;;
    pacman)
      as_root pacman -Sy --noconfirm curl wget ca-certificates iproute2 iptables nftables kmod procps-ng
      ;;
    zypper)
      as_root zypper --non-interactive install curl wget ca-certificates iproute2 iptables nftables kmod procps
      ;;
  esac
}

ensure_downloader() {
  have curl || have wget || die "curl/wget 都不可用，无法下载安装脚本"
}

download_file() {
  local url="$1"
  local output="$2"

  if have curl; then
    curl -fsSL "$url" -o "$output"
  elif have wget; then
    wget -qO "$output" "$url"
  else
    die "curl/wget 都不可用"
  fi
}

enable_bbr() {
  [ "$ENABLE_BBR" = "1" ] || return 0

  log "尝试开启 BBR"

  if [ "$(uname -s)" != "Linux" ]; then
    warn "当前不是 Linux，跳过 BBR"
    return 0
  fi

  have modprobe && as_root modprobe tcp_bbr 2>/dev/null || true

  local available=""
  available="$(sysctl -n net.ipv4.tcp_available_congestion_control 2>/dev/null || true)"

  if ! printf '%s' "$available" | grep -qw bbr; then
    warn "当前内核不支持 BBR，跳过。available=${available:-unknown}"
    return 0
  fi

  as_root mkdir -p /etc/sysctl.d
  as_root sh -c "cat > /etc/sysctl.d/99-kelicloud-bbr.conf" <<'EOF'
net.core.default_qdisc = fq
net.ipv4.tcp_congestion_control = bbr
EOF

  as_root sysctl --system >/dev/null 2>&1 || {
    warn "sysctl --system 执行失败，尝试直接设置 BBR"
    as_root sysctl -w net.core.default_qdisc=fq >/dev/null 2>&1 || true
    as_root sysctl -w net.ipv4.tcp_congestion_control=bbr >/dev/null 2>&1 || true
  }

  local current=""
  current="$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null || true)"

  if [ "$current" = "bbr" ]; then
    log "BBR 已开启"
  else
    warn "BBR 未成功开启，当前拥塞控制: ${current:-unknown}"
  fi
}

get_conntrack_max() {
  local mem_kb="0"
  mem_kb="$(awk '/MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null || echo 0)"

  if [ "$mem_kb" -ge 8000000 ]; then
    echo "1048576"
  elif [ "$mem_kb" -ge 4000000 ]; then
    echo "524288"
  else
    echo "262144"
  fi
}

tune_system_for_traffic() {
  [ "$ENABLE_SYS_TUNING" = "1" ] || return 0

  log "优化系统参数：面向高流量/高带宽/转发场景"

  if [ "$(uname -s)" != "Linux" ]; then
    warn "当前不是 Linux，跳过系统参数优化"
    return 0
  fi

  have modprobe && as_root modprobe nf_conntrack 2>/dev/null || true

  local conntrack_max
  conntrack_max="$(get_conntrack_max)"
  log "自适应 conntrack_max: $conntrack_max"

  as_root mkdir -p /etc/sysctl.d

  as_root sh -c "cat > /etc/sysctl.d/98-kelicloud-traffic-tuning.conf" <<EOF
net.core.somaxconn = 65535
net.core.netdev_max_backlog = 250000
net.ipv4.tcp_max_syn_backlog = 65535
net.ipv4.ip_local_port_range = 10000 65535
net.ipv4.tcp_keepalive_time = 600
net.ipv4.tcp_keepalive_intvl = 30
net.ipv4.tcp_keepalive_probes = 5
net.ipv4.tcp_fin_timeout = 15
net.ipv4.tcp_tw_reuse = 1
net.ipv4.tcp_mtu_probing = 1
net.ipv4.tcp_slow_start_after_idle = 0
net.ipv4.tcp_fastopen = 3
net.ipv4.ip_forward = 1
net.ipv6.conf.all.forwarding = 1
net.core.rmem_max = 67108864
net.core.wmem_max = 67108864
net.core.rmem_default = 1048576
net.core.wmem_default = 1048576
net.ipv4.tcp_rmem = 4096 87380 67108864
net.ipv4.tcp_wmem = 4096 65536 67108864
vm.swappiness = 10
fs.file-max = 2097152
net.netfilter.nf_conntrack_max = ${conntrack_max}
EOF

  as_root sysctl --system >/dev/null 2>&1 || {
    warn "sysctl --system 有部分参数不支持，尝试逐项应用"
    while IFS= read -r line; do
      case "$line" in ""|\#*) continue ;; esac
      as_root sysctl -w "$line" >/dev/null 2>&1 || true
    done < /etc/sysctl.d/98-kelicloud-traffic-tuning.conf
  }

  ulimit -n 1048576 2>/dev/null || true

  log "系统参数优化完成"
}

apply_egress_guard() {
  log "核验 IPv4 / IPv6 出站风控：SMTP、BT、常见矿池端口"
{{EGRESS_GUARD}}
}

select_agent() {
  case "$AGENT_TYPE" in
    kelinode)
      INSTALL_SCRIPT_URL="$KELINODE_INSTALL_SCRIPT_URL"
      RELEASE_BASE_URL=""
      INSTALLER="/tmp/v2node-install.sh"
      ;;
    kelinode-rs)
      INSTALL_SCRIPT_URL="$KELINODE_RS_INSTALL_SCRIPT_URL"
      RELEASE_BASE_URL="$KELINODE_RS_RELEASE_BASE_URL"
      INSTALLER="/tmp/keli-native-node-install.sh"
      ;;
    *)
      die "AGENT_TYPE 只能是 kelinode 或 kelinode-rs"
      ;;
  esac
}

run_installer() {
  if [ "$AGENT_TYPE" = "kelinode-rs" ]; then
    # The native installer also checks optional iputils ping; failure is nonfatal.
    local args=()
    {{FIRST_INSTALL_ARGUMENT}}
    if [ -n "$RELEASE_BASE_URL" ]; then
      args+=(--release-base-url "$RELEASE_BASE_URL")
    fi
    as_root bash "$INSTALLER" \
      "${args[@]}" \
      --machine-url "$MACHINE_URL" \
      --machine-id "$MACHINE_ID" \
      --machine-token "$MACHINE_TOKEN" \
      --machine-name "$MACHINE_NAME"
    return 0
  fi

  as_root bash "$INSTALLER" \
    --machine-url "$MACHINE_URL" \
    --machine-id "$MACHINE_ID" \
    --machine-token "$MACHINE_TOKEN" \
    --machine-name "$MACHINE_NAME"
}

main() {
  keli_install_stage arguments
  [ -n "$MACHINE_URL" ] || die "MACHINE_URL 不能为空"
  [ -n "$MACHINE_ID" ] || die "MACHINE_ID 不能为空"
  [ -n "$MACHINE_TOKEN" ] || die "MACHINE_TOKEN 不能为空"
  [ -n "$MACHINE_NAME" ] || die "MACHINE_NAME 不能为空"

  select_agent

  log "开始准备系统环境"
  keli_install_stage dependencies
  install_packages
  ensure_downloader

  keli_install_stage bbr
  enable_bbr
  keli_install_stage system_tuning
  tune_system_for_traffic
  log "下载安装脚本: $INSTALL_SCRIPT_URL"
  keli_install_stage installer_download
  download_file "$INSTALL_SCRIPT_URL" "$INSTALLER"
  keli_install_stage egress_guard
  apply_egress_guard
  keli_install_stage installer_permissions
  chmod +x "$INSTALLER"

  log "开始安装 $AGENT_TYPE: $MACHINE_NAME"
  keli_install_stage native_install
  run_installer

  keli_install_stage complete
  log "安装完成"
}

main "$@"
