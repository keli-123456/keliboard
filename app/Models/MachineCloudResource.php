<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MachineCloudResource extends Model
{
    protected $table = 'v2_machine_cloud_resource';
    protected $guarded = ['id'];
    protected $dateFormat = 'U';
    protected $hidden = ['machine_authority', 'cleanup_meta'];
    protected $casts = ['public_ips' => 'array', 'revision' => 'integer', 'auto_boot' => 'boolean', 'armed' => 'boolean',
        'manual_hold' => 'boolean', 'dns_hold' => 'boolean', 'observed_at' => 'integer', 'last_running_at' => 'integer',
        'offline_since' => 'integer', 'offline_samples' => 'integer', 'last_auto_boot_at' => 'integer',
        'account_id' => 'integer', 'machine_id' => 'integer', 'active_task_id' => 'integer', 'last_task_id' => 'integer',
        'cleanup_meta' => 'array', 'cleanup_archived_at' => 'integer'];

    public static function inventoryQuery()
    {
        return static::query()->when(\Illuminate\Support\Facades\Schema::hasColumn('v2_machine_cloud_resource', 'cleanup_archived_at'),
            fn ($query) => $query->whereNull('cleanup_archived_at'));
    }
}
