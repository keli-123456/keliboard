<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class MachineFailoverManagedRecord extends Model
{
    public const TABLE = 'v2_machine_failover_managed_record';
    protected $table = self::TABLE;
    protected $guarded = [];
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;
    protected $hidden = ['payload', 'proof_hash', 'context_hash'];
    protected $casts = ['service_id' => 'integer', 'active_service_id' => 'integer', 'service_revision' => 'integer', 'admin_id' => 'integer',
        'enrolled_at' => 'integer', 'superseded_at' => 'integer', 'payload' => 'encrypted:array'];
}
