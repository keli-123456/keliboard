<?php
namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineEntryDomainChange;
use App\Services\ServerMachine\Cloud\MachineFailoverDnsInspection;
use App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry;
use App\Services\ServerMachine\Cloud\MachineFailoverDnsSimulation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;

class MachineFailoverDnsController extends Controller
{
    private function run(Request $request, array $fields, callable $work)
    {
        abort_unless($request->user()?->is_admin && !$request->user()->banned, 403);
        try {
            if (array_diff(array_keys($request->all()), $fields)) throw new CloudException('invalid_dns_simulation');
            return $this->success($work((int) $request->user()->id));
        } catch (LockTimeoutException) { return response()->json(['message' => 'busy'], 409); }
        catch (CloudException $error) { return response()->json(['message' => $error->getMessage()], 422); }
        catch (\App\Services\ServerMachine\Dns\DnsException) { return response()->json(['message' => 'dns_inventory_unconfirmed'], 422); }
    }
    public function fetch(Request $request, MachineFailoverDnsRegistry $service)
    {
        return $this->run($request, ['service_id', 'service_revision'], function ($admin) use ($request, $service) {
            $v = $request->validate(['service_id' => 'required|integer|min:1', 'service_revision' => 'required|integer|min:1']);
            return $service->overview((int) $v['service_id'], (int) $v['service_revision'], $admin);
        });
    }
    public function entryNode(Request $r, \App\Services\ServerMachine\Cloud\MachineEntryDomainNodes $nodes)
    {
        return $this->run($r,['node_id'],function () use ($r,$nodes) {
            $r->validate(['node_id'=>'required|integer|min:1']);
            return $nodes->choices($r->integer('node_id'));
        });
    }

    public function entryBind(Request $r, \App\Services\ServerMachine\Cloud\MachineEntryDomainNodes $nodes)
    {
        return $this->run($r,['node_id','expected','set_id','set_revision'],function ($admin) use ($r,$nodes) {
            $r->validate(['node_id'=>'required|integer|min:1','expected'=>'required|integer|min:0','set_id'=>'required|integer|min:0','set_revision'=>'required|integer|min:0']);
            return $nodes->bind($r->integer('node_id'),$r->integer('expected'),$r->integer('set_id'),$r->integer('set_revision'),$admin);
        });
    }

    public function addressOptions(Request $r)
    {
        return $this->run($r,['node_id','machine_id'],function () use ($r) {
            $r->validate(['node_id'=>'sometimes|integer|min:0','machine_id'=>'sometimes|integer|min:0']);
            return \App\Services\Node\NodeAddressSource::options($r->integer('node_id'),$r->integer('machine_id'));
        });
    }

    public function entryPreview(Request $r, MachineEntryDomainChange $change)
    {
        return $this->entryRequest($r,$change,true);
    }

    public function entryStart(Request $r, MachineEntryDomainChange $change)
    {
        return $this->entryRequest($r,$change,false);
    }

    private function entryRequest(Request $r, MachineEntryDomainChange $change, bool $preview)
    {
        $rules = ['service_id'=>'required|integer|min:1','service_revision'=>'required|integer|min:1','set_id'=>'required|integer|min:1',
            'set_revision'=>'required|integer|min:1','hostname'=>'required|string|max:253','zone'=>'required|string|max:253','zone_name'=>'required|string|max:253','withdraw'=>'required|boolean'];
        if (!$preview) $rules += ['confirmed'=>'required|accepted','preview_token'=>'sometimes|required|string|max:2048','selection'=>'sometimes|array|max:20'];
        return $this->run($r,array_keys($rules),function ($admin) use ($r,$change,$preview,$rules) {
            $r->validate($rules + ['selection.*'=>'required|string|max:40']);
            $args = [$admin,$r->integer('service_id'),$r->integer('service_revision'),$r->integer('set_id'),$r->integer('set_revision'),
                $r->input('hostname'),$r->boolean('withdraw'),$r->input('zone'),$r->input('zone_name')];
            if ($preview) return $change->preview(...$args);
            return $change->start(...$args,previewToken:$r->input('preview_token'),selection:$r->input('selection',[]));
        })->header('Cache-Control','private, no-store');
    }

    public function entryStatus(Request $r, \App\Services\ServerMachine\Cloud\MachineEntryDomainChange $change)
    {
        return $this->run($r,['set_id'],function ($admin) use ($r,$change) {
            $r->validate(['set_id'=>'required|integer|min:1']);
            return ['operation'=>$change->status($admin,$r->integer('set_id')),'retained'=>$change->retained($admin,$r->integer('set_id'))];
        });
    }

    public function entryStep(Request $r, \App\Services\ServerMachine\Cloud\MachineEntryDomainChange $change)
    {
        return $this->run($r,['id'],function ($admin) use ($r,$change) {
            $r->validate(['id'=>'required|uuid']);
            return $change->step($admin,$r->input('id'));
        });
    }
    public function entryRetire(Request $r, \App\Services\ServerMachine\Cloud\MachineEntryDomainChange $change)
    {
        return $this->run($r,['id','confirmed'],function ($admin) use ($r,$change) {
            $r->validate(['id'=>'required|uuid','confirmed'=>'required|accepted']);
            return $change->retire($admin,$r->input('id'));
        });
    }
    public function save(Request $request, MachineFailoverDnsRegistry $service)
    {
        return $this->run($request, ['id', 'expected_revision', 'service_id', 'service_revision', 'credential_id', 'credential_revision', 'zone', 'zone_name', 'hostname', 'ttl', 'members'],
            fn ($admin) => $service->save($request->all(), $admin));
    }
    public function ttlPolicy(Request $request, MachineFailoverDnsRegistry $service)
    {
        return $this->run($request, ['credential_id', 'credential_revision', 'zone'], function ($admin) use ($request, $service) {
            $v = $request->validate(['credential_id' => 'required|integer|min:1', 'credential_revision' => 'required|integer|min:1', 'zone' => 'required|string|max:253']);
            return $service->ttlPolicy((int) $v['credential_id'], (int) $v['credential_revision'], $v['zone'], $admin);
        })->header('Cache-Control', 'private, no-store');
    }
    public function inspect(Request $request, MachineFailoverDnsInspection $service)
    {
        return $this->run($request, ['service_id', 'service_revision', 'set_id', 'set_revision'], function ($admin) use ($request, $service) {
            $v = $request->validate(['service_id' => 'required|integer|min:1', 'service_revision' => 'required|integer|min:1',
                'set_id' => 'required|integer|min:1', 'set_revision' => 'required|integer|min:1']);
            return $service->inspect((int) $v['service_id'], (int) $v['service_revision'], (int) $v['set_id'], (int) $v['set_revision'], $admin);
        });
    }
    public function ipv6(Request $request, \App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync $sync)
    {
        return $this->run($request,['service_id','service_revision','set_id','set_revision','generation','enabled','proof'],function ($admin) use ($request,$sync) {
            $v = $request->validate(['service_id'=>'required|integer|min:1','service_revision'=>'required|integer|min:1',
                'set_id'=>'required|integer|min:1','set_revision'=>'required|integer|min:1','generation'=>'required|integer|min:0',
                'enabled'=>'required|boolean','proof'=>'sometimes|required|regex:/^[a-f0-9]{64}$/D']);
            return $sync->configure($admin,(int)$v['service_id'],(int)$v['service_revision'],(int)$v['set_id'],(int)$v['set_revision'],
                (int)$v['generation'],(bool)$v['enabled'],$v['proof'] ?? null);
        })->header('Cache-Control','private, no-store');
    }
    public function drop(Request $request, MachineFailoverDnsRegistry $service)
    {
        return $this->run($request, ['id', 'expected_revision', 'service_id', 'service_revision', 'confirmed'], function ($admin) use ($request, $service) {
            $v = $request->validate(['id' => 'required|integer|min:1', 'expected_revision' => 'required|integer|min:1',
                'service_id' => 'required|integer|min:1', 'service_revision' => 'required|integer|min:1', 'confirmed' => 'required|accepted']);
            $service->drop((int) $v['id'], (int) $v['expected_revision'], (int) $v['service_id'], (int) $v['service_revision'], $admin); return true;
        });
    }
    public function simulate(Request $request, MachineFailoverDnsSimulation $service)
    {
        return $this->run($request, ['set_id', 'set_revision', 'service_revision', 'member_id', 'scenario', 'request_id'], function ($admin) use ($request, $service) {
            $v = $request->validate(['set_id' => 'required|integer|min:1', 'set_revision' => 'required|integer|min:1', 'service_revision' => 'required|integer|min:1',
                'member_id' => 'required|integer|min:1', 'scenario' => 'required|string|max:40', 'request_id' => 'required|regex:/^[a-f0-9]{32}$/D']);
            $run = $service->start((int) $v['set_id'], (int) $v['set_revision'], (int) $v['service_revision'], (int) $v['member_id'], $v['scenario'], $v['request_id'], $admin);
            return $service->advance($run['id'], $admin);
        });
    }
    public function report(Request $request, MachineFailoverDnsSimulation $service)
    {
        return $this->run($request, ['id', 'service_id', 'request_id'], function ($admin) use ($request, $service) {
            if ($request->has('id')) {
                if ($request->has('service_id') || $request->has('request_id')) throw new CloudException('invalid_dns_simulation');
                $v = $request->validate(['id' => 'required|uuid']); return $service->report($v['id'], $admin);
            }
            $v = $request->validate(['service_id' => 'required|integer|min:1', 'request_id' => 'required|regex:/^[a-f0-9]{32}$/D']);
            return $service->resolve((int) $v['service_id'], $v['request_id'], $admin);
        });
    }
    public function stop(Request $request, MachineFailoverDnsSimulation $service)
    {
        return $this->run($request, ['id', 'confirmed'], function ($admin) use ($request, $service) {
            $v = $request->validate(['id' => 'required|uuid', 'confirmed' => 'required|accepted']); return $service->stop($v['id'], $admin);
        });
    }
    public function advance(Request $request, MachineFailoverDnsSimulation $service)
    {
        return $this->run($request, ['id'], function ($admin) use ($request, $service) {
            $v = $request->validate(['id' => 'required|uuid']); return $service->advance($v['id'], $admin);
        });
    }
    public function propagation(Request $request, MachineFailoverDnsSimulation $service)
    {
        return $this->run($request, ['id', 'scenario'], function ($admin) use ($request, $service) {
            $v = $request->validate(['id' => 'required|uuid', 'scenario' => 'required|string|max:30']);
            return $service->propagation($v['id'], $v['scenario'], $admin);
        });
    }
}
