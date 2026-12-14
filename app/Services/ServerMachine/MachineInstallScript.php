<?php
namespace App\Services\ServerMachine;

use App\Models\ServerMachine;

class MachineInstallScript
{
    public const DEFAULT_NEW_MACHINE_VERSION = 'v0.1.392';

    public static function newMachineVersion(): string
    {
        return self::checkedVersion(config('machine_provision.new_machine_version', self::DEFAULT_NEW_MACHINE_VERSION));
    }

    private static function checkedVersion(mixed $version): string
    {
        if (!is_string($version) || !preg_match('/^v[0-9]/', $version)
            || app(MachineReleaseDistributionService::class)->normalizeVersion($version) !== $version)
            throw new Cloud\CloudException('release_unavailable');
        return $version;
    }

    public function render(string $baseURL, ServerMachine $machine, string $agent, ?string $firstInstallation = null, ?array $release = null): string
    {
        return $this->build($baseURL, $machine, $agent, $firstInstallation, false, $release);
    }

    public function renderPanelCopy(string $baseURL, ServerMachine $machine, string $agent): string
    {
        $origin = rtrim($baseURL, '/');
        $nativeCopy = $agent === 'kelinode-rs' && preg_match('#^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$#D', $origin);
        return $this->build($nativeCopy ? $origin : $baseURL, $machine, $agent, null, (bool) $nativeCopy);
    }

    private function build(string $baseURL, ServerMachine $machine, string $agent, ?string $firstInstallation, bool $panelCopy, ?array $release = null): string
    {
        if (!in_array($agent, ['kelinode', 'kelinode-rs'], true)) throw new \InvalidArgumentException('invalid_agent');
        if ($firstInstallation !== null && ($agent !== 'kelinode-rs' || !preg_match('/^[a-f0-9]{32}$/D', $firstInstallation)))
            throw new \InvalidArgumentException('invalid_first_installation');
        $pin = '';
        if ($panelCopy) {
            $fresh = self::newMachineVersion();
            if (version_compare(substr($fresh, 1), '0.1.392', '>')) {
                $pin = 'args+=(--panel-fresh-version ' . $this->bash($fresh) . ")\n";
            }
        }
        if ($release !== null) {
            if ($firstInstallation === null || !preg_match('/^[a-f0-9]{64}$/D', $release['sha256'] ?? '')
                || !preg_match('/^[a-f0-9]{64}$/D', $release['binary_sha256'] ?? ''))
                throw new Cloud\CloudException('release_unavailable');
            $pin = 'export KELI_TASK_ARCHIVE_SHA256=' . $release['sha256'] . ' KELI_TASK_BINARY_SHA256=' . $release['binary_sha256'] . "\n";
        }
        $root = base_path('resources/server-machine');
        $native = (string) file_get_contents($root . '/kelinode-rs-install.sh');
        if (!preg_match('/^# BEGIN KELI_EGRESS_GUARD\R(.+?)^# END KELI_EGRESS_GUARD\r?$/ms', $native, $guard)
            || !str_contains($guard[1], 'KELICLOUD_EGRESS_GUARD')
            || !str_contains($native, 'install_egress_guard || keli_install_exit')) {
            throw new Cloud\CloudException('bootstrap_templates_missing');
        }
        $distribution = app(MachineReleaseDistributionService::class);
        $panelUrl = $distribution->panelInstallScriptUrl($baseURL);
        $installer = $firstInstallation === null && !$panelCopy ? $distribution->installScriptUrl($baseURL) : $panelUrl;
        // Keep cloud-init small. Only our hash-pinned installer can perform the guard itself.
        // Third-party mirrors and the legacy agent get the full guard in the outer script.
        $egress = $agent === 'kelinode-rs' && $installer === $panelUrl
            ? '  printf "%s  %s\n" ' . hash('sha256', $native) . ' "$INSTALLER" | sha256sum -c - || die "安装器校验失败"'
            : "  as_root sh -eu <<'KELI_EGRESS_SETUP' || die \"双栈出站风控未通过\"\n"
                . rtrim(str_replace("\r\n", "\n", $guard[1])) . "\nKELI_EGRESS_SETUP";
        return strtr((string) file_get_contents($root . '/install-script.sh'), [
            '{{EGRESS_GUARD}}' => $egress,
            '{{APT_DEPENDENCY_HELPER}}' => (string) file_get_contents($root . '/apt-dependencies.sh'),
            '{{AGENT_TYPE}}' => $this->bash($agent), '{{MACHINE_URL}}' => $this->bash($baseURL),
            '{{MACHINE_ID}}' => $this->bash((string) (int) $machine->id), '{{MACHINE_TOKEN}}' => $this->bash((string) $machine->token),
            '{{MACHINE_NAME}}' => $this->bash($machine->name ?: ('machine-' . $machine->id)),
            '{{KELINODE_INSTALL_SCRIPT_URL}}' => $this->bash('https://raw.githubusercontent.com/keli-123456/kelinode/main/script/install.sh'),
            '{{KELINODE_RS_INSTALL_SCRIPT_URL}}' => $this->bash($installer),
            '{{FIRST_INSTALL_ARGUMENT}}' => $firstInstallation !== null
                ? $pin . 'args+=(--version ' . ($release === null ? self::newMachineVersion() : self::checkedVersion($release['version'] ?? null))
                    . ' --panel-first-install ' . $this->bash($firstInstallation) . ')'
                : ($panelCopy ? $pin . 'args+=(--panel-copy-install)' : ''),
            '{{KELINODE_RS_RELEASE_BASE_URL}}' => $this->bash($distribution->releaseBaseUrl($baseURL)),
        ]);
    }

    private function bash(string $value): string
    {
        return '"' . str_replace(["\\", '"', '$', '`', "\r", "\n"], ["\\\\", '\\"', '\\$', '\\`', '', ''], $value) . '"';
    }
}
