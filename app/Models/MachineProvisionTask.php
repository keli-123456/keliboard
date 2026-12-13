<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MachineProvisionTask extends Model
{
    public const EXISTING_SOURCE_ADOPTED = 'existing_source_adopted';
    public const TERMINAL = ['awaiting_acceptance', 'accepted', 'failed', 'cancelled', 'needs_review'];
    protected $table = 'v2_machine_provision_task';
    protected $guarded = [];
    protected $keyType = 'string';
    public $incrementing = false;
    protected $dateFormat = 'U';
    protected $hidden = ['payload', 'request_key', 'callback_hash', 'machine_authority', 'plan_hash', 'admin_id', 'installation_id'];
    protected $casts = ['payload' => 'encrypted:array', 'evidence' => 'array', 'public_ips' => 'array',
        'admin_id' => 'integer', 'account_id' => 'integer', 'account_revision' => 'integer', 'machine_id' => 'integer', 'replacement_id' => 'integer',
        'bootstrap_at' => 'integer', 'dispatched_at' => 'integer', 'next_check_at' => 'integer', 'deadline_at' => 'integer',
        'finished_at' => 'integer', 'created_at' => 'timestamp', 'updated_at' => 'timestamp'];

    public function scopeCreationAttempts($query)
    {
        return $query->where(fn ($q) => $q->whereNull('reason')->orWhere('reason', '!=', self::EXISTING_SOURCE_ADOPTED)
            ->orWhere('status', '!=', 'accepted')->orWhereNotNull('dispatched_at'))
            // Preflight reads do not consume creation quota or start a shared cooldown.
            // Keep incomplete evidence and every dispatched request in the history.
            ->whereNot(fn ($q) => $q->where('status', 'failed')->whereNotNull('reason')
                ->whereNull('dispatched_at')->whereNull('external_id')->whereNull('provider_created_at')
                ->whereNull('bootstrap_at')->whereNull('bootstrap_state')->whereNull('public_ips')
                ->whereNull('evidence->first_resource_id')
                ->whereNotNull('evidence->credential_failure_operation')->where('evidence->credential_failure_operation','preflight')
                ->whereNotNull('evidence->credential_failure->provider')
                ->whereNotNull('evidence->credential_failure->outcome')->where('evidence->credential_failure->outcome','rejected')
                ->whereNotNull('evidence->credential_failure->kind')
                ->whereNotNull('evidence->credential_failure->http_status')
                ->where(fn ($failure) => $failure->where(fn ($token) => $token->where('reason','provider_forbidden')
                        ->whereIn('evidence->credential_failure->kind',['auth_invalid','permission_denied']))
                    ->orWhere(fn ($ambiguous) => $ambiguous->where('reason','provider_rejected')
                        ->where('evidence->credential_failure->kind','request_rejected')
                        ->where('evidence->credential_failure->http_status',422))));
    }
}
