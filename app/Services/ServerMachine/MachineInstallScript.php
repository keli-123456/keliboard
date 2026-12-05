<?php
namespace App\Services\ServerMachine;

use App\Models\ServerMachine;

class MachineInstallScript
{
    public function render(string $baseURL, ServerMachine $machine, string $agent, ?string $firstInstallation = null): string
    {
        return $this->build($baseURL, $machine, $agent, $firstInstallation, false);
    }

    public function renderPanelCopy(string $baseURL, ServerMachine $machine, string $agent): string
    {
        $origin = rtrim($baseURL, '/');
        $nativeCopy = $agent === 'kelinode-rs' && preg_match('#^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$#D', $origin);
        return $this->build($nativeCopy ? $origin : $baseURL, $machine, $agent, null, (bool) $nativeCopy);
    }

    private function build(string $baseURL, ServerMachine $machine, string $agent, ?string $firstInstallation, bool $panelCopy): string
    {
        if (!in_array($agent, ['kelinode', 'kelinode-rs'], true)) throw new \InvalidArgumentException('invalid_agent');
        if ($firstInstallation !== null && ($agent !== 'kelinode-rs' || !preg_match('/^[a-f0-9]{32}$/D', $firstInstallation)))
            throw new \InvalidArgumentException('invalid_first_installation');
        $root = base_path('resources/server-machine');
        $distribution = app(MachineReleaseDistributionService::class);
        return strtr((string) file_get_contents($root . '/install-script.sh'), [
            '{{APT_DEPENDENCY_HELPER}}' => (string) file_get_contents($root . '/apt-dependencies.sh'),
            '{{AGENT_TYPE}}' => $this->bash($agent), '{{MACHINE_URL}}' => $this->bash($baseURL),
            '{{MACHINE_ID}}' => $this->bash((string) (int) $machine->id), '{{MACHINE_TOKEN}}' => $this->bash((string) $machine->token),
            '{{MACHINE_NAME}}' => $this->bash($machine->name ?: ('machine-' . $machine->id)),
            '{{KELINODE_INSTALL_SCRIPT_URL}}' => $this->bash('https://raw.githubusercontent.com/keli-123456/kelinode/main/script/install.sh'),
            '{{KELINODE_RS_INSTALL_SCRIPT_URL}}' => $this->bash($firstInstallation === null && !$panelCopy
                ? $distribution->installScriptUrl($baseURL) : $distribution->panelInstallScriptUrl($baseURL)),
            '{{FIRST_INSTALL_ARGUMENT}}' => $firstInstallation !== null
                ? 'args+=(--version v0.1.391 --panel-first-install ' . $this->bash($firstInstallation) . ')'
                : ($panelCopy ? 'args+=(--panel-copy-install)' : ''),
            '{{KELINODE_RS_RELEASE_BASE_URL}}' => $this->bash($distribution->releaseBaseUrl($baseURL)),
        ]);
    }

    private function bash(string $value): string
    {
        return '"' . str_replace(["\\", '"', '$', '`', "\r", "\n"], ["\\\\", '\\"', '\\$', '\\`', '', ''], $value) . '"';
    }
}
