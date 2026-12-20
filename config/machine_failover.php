<?php

return [
    // Pinned to new executions only; historical executions retain their protocol contract.
    'workflow' => 'agent_readiness_v1',
    // Background cache-only forecasts write audit records, never native execution intents.
    'preview_enabled' => filter_var(env('MACHINE_FAILOVER_PREVIEW_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // Observation writes local evidence only; it cannot enable provisioning or DNS.
    'observe_enabled' => filter_var(env('MACHINE_FAILOVER_OBSERVE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // Only admin-confirmed, handover-bound tasks; never enables automatic admission.
    'operator_enabled' => filter_var(env('MACHINE_FAILOVER_OPERATOR_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'operator_private_state' => filter_var(env('MACHINE_FAILOVER_OPERATOR_PRIVATE_STATE', false), FILTER_VALIDATE_BOOLEAN),
    'operator_failure_directory' => env('MACHINE_FAILOVER_OPERATOR_FAILURE_DIRECTORY'),
    // Exact administrator, service revision, member, release and RecordId for manual-only DNS enrollment.
    'manual_record_enrollment_scopes' => [],
    // Separate from the original single-RecordId grant. Each key is a service ID.
    // Recovers existing native intents only; the separate hard gate still rejects all execution.
    'runner_enabled' => false,
    // Internal, revision-pinned admission only; the execution gate still rejects it.
    'admission_enabled' => false,
    'admission_authorizations' => [],
    // Revision-pinned initial provisioning only; never authorizes DNS or replaces a source.
    'initial_sources' => [],
    // Separate authorization is required; collecting a plan never enables creation.
    'allow_replacement' => false,
    'allowed_replacement_policy_ids' => [],
    // A first create authorization never implicitly permits another credential attempt.
    'allow_rotation' => false,
    'allowed_rotation_policy_ids' => [],
    // Candidate cleanup/retry is distinct from credential rotation; existing runs gain no permission.
    'allow_candidate_retry' => false,
    'allowed_candidate_retry_policy_ids' => [],
    'sample_history_limit' => 500,
    'plan_history_limit' => 100,
    'history_days' => 7,
];
