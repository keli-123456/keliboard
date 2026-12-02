<?php
namespace App\Services\ServerMachine\Cloud;

class CloudException extends \RuntimeException
{
    public const REPLACEMENT_CHECKS = [
        'replacement_context' => ['context_available', 'context_matches', 'installation_matches'],
        'replacement_decision' => ['evidence_current', 'threshold_reached', 'probe_failed', 'decision_matches', 'episode_present'],
        'native_source' => ['installation_matches', 'context_matches', 'evidence_current', 'threshold_reached', 'probe_failed', 'episode_matches'],
        'dispatch_reservation' => ['revision_matches', 'episode_matches'],
        'replacement_preflight' => ['isolation_confirmation_required', 'machine_missing', 'machine_inactive', 'machine_in_use',
            'node_group_empty', 'account_missing', 'account_changed', 'credentials_required', 'credential_group_empty',
            'credential_group_exhausted', 'credential_group_daily_budget', 'credential_group_changed', 'credential_health_blocked',
            'budget_history_unavailable', 'groups_migration_required', 'group_missing', 'invalid_capacity',
            'panel_origin_invalid', 'provider_creation_unsupported', 'template_unsupported', 'provider_template_mismatch',
            'provider_invalid', 'provider_forbidden', 'provider_rejected', 'provider_rate_limited', 'provider_unavailable',
            'catalog_empty', 'catalog_expired', 'catalog_incomplete', 'dns_not_configured', 'dns_credential_missing',
            'dns_credential_changed', 'owned_dns_unsupported', 'dns_record_conflict', 'existing_source_draft_only',
            'config_changed', 'native_lineage_changed', 'native_context_changed', 'pre_create_check_unknown'],
    ];
    private ?array $replacementDiagnostic = null;

    public static function replacementEvidence(string $guard, array $checks, bool $pending = false): self
    {
        $safe = [];
        foreach (self::REPLACEMENT_CHECKS[$guard] ?? [] as $name) $safe[$name] = ($checks[$name] ?? null) === true;
        $failed = array_keys(array_filter($safe, fn ($value) => !$value));
        $error = new self($pending ? 'replacement_evidence_pending' : 'replacement_evidence_changed');
        if ($safe && $failed) $error->replacementDiagnostic = ['schema' => 1, 'guard' => $guard,
            'checks' => $safe, 'failed_fields' => $failed];
        return $error;
    }

    public function replacementDiagnostic(): ?array { return $this->replacementDiagnostic; }

    public static function replacementBlockerCodes(array $codes): array
    {
        $allowed = self::REPLACEMENT_CHECKS['replacement_preflight'];
        return array_values(array_unique(array_map(
            fn ($code) => in_array($code, $allowed, true) ? $code : 'pre_create_check_unknown', $codes)));
    }

    public static function replacementGuardFailed(array $codes): self
    {
        $blocked = self::replacementBlockerCodes($codes);
        $error = new self('replacement_guard_failed');
        $error->replacementDiagnostic = self::safeReplacementDiagnostic(['schema' => 1, 'guard' => 'replacement_preflight',
            'checks' => array_fill_keys($blocked, false), 'failed_fields' => $blocked]);
        return $error;
    }

    public static function safeReplacementDiagnostic(mixed $value): ?array
    {
        if (!is_array($value) || count($value) !== 4 || ($value['schema'] ?? null) !== 1
            || !is_string($value['guard'] ?? null) || !isset(self::REPLACEMENT_CHECKS[$value['guard']])) return null;
        $names = self::REPLACEMENT_CHECKS[$value['guard']]; $checks = $value['checks'] ?? null;
        if (!is_array($checks)) return null;
        if ($value['guard'] === 'replacement_preflight') {
            $fields = array_keys($checks);
            if (!$fields || array_diff($fields, $names) || array_filter($checks, fn ($passed) => $passed !== false)) return null;
            $names = $fields;
        } elseif (count($checks) !== count($names)) return null;
        $safe = [];
        foreach ($names as $name) {
            if (!is_bool($checks[$name] ?? null)) return null;
            $safe[$name] = $checks[$name];
        }
        $failed = array_keys(array_filter($safe, fn ($value) => !$value));
        if (!$failed || ($value['failed_fields'] ?? null) !== $failed) return null;
        return ['schema' => 1, 'guard' => $value['guard'], 'checks' => $safe, 'failed_fields' => $failed];
    }
}
