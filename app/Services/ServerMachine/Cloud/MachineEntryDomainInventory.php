<?php

declare(strict_types=1);
namespace App\Services\ServerMachine\Cloud;

/** Match by provider ID, never by IP alone (including when withdrawing the old hostname). */
final class MachineEntryDomainInventory
{
    public static function hostname(string $input,string $zone,string $old): string
    {
        $name = strtolower(rtrim(trim($input),'.'));
        if ($name !== '' && !str_contains($name,'.')) $name .= '.'.$zone;
        if ($name === $old || ($name !== $zone && !str_ends_with($name,'.'.$zone)) || !filter_var($name,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))
            throw new CloudException('entry_domain_invalid');
        return $name;
    }

    public static function expect(array $inventory,array $proof): void
    {
        $matches = array_values(array_filter($inventory,fn ($r) => $r['id'] === $proof['id']));
        if (count($matches) !== 1 || !MachineIntentJson::same($matches[0],$proof) || $proof['locked'] || $proof['proxied'])
            throw new CloudException('dns_ownership_changed');
    }

    // The provider may reorder pages. Bind all records to the preview without exposing TXT values or remarks.
    public static function fingerprint(array $inventory): string
    {
        usort($inventory,fn ($a,$b) => strcmp($a['id'],$b['id']));
        return MachineFailoverHandoverEvidence::hash($inventory);
    }

    public static function reason(array $record): ?string
    {
        if (!in_array($record['type'],['A','AAAA'],true)) return 'type';
        if ($record['locked']) return 'locked';
        if ($record['proxied']) return 'proxied';
        if ($record['marker'] !== '') return 'marked';
        return null;
    }

    public static function select(array &$slots,array $inventory,array $selection): string
    {
        if (count($selection) !== count($slots)) throw new CloudException('entry_selection_invalid');
        $byId = array_column($inventory,null,'id');
        $used = [];
        foreach ($slots as $key=>$slot) {
            $id = $selection[$key] ?? null;
            $record = is_string($id) ? ($byId[$id] ?? null) : null;
            $old = $slot['old'];
            if (!$record || $id !== $record['id'] || isset($used[$id]) || self::reason($record)
                || $record['type'] !== $old['type'] || $record['line'] !== $old['line'])
                throw new CloudException('entry_selection_invalid');
            foreach ($inventory as $other) {
                if ($other['id'] !== $id && $other['type'] === $old['type'] && $other['line'] === $old['line']
                    && $other['content'] === $old['content']) throw new CloudException('entry_address_conflict');
            }
            $slots[$key]['selected'] = $record;
            $used[$id] = true;
        }
        return self::fingerprint(array_values(array_diff_key($byId,$used)));
    }

    public static function target(array $slots,array $inventory,bool $complete,?string $untouched=null): void
    {
        $seen = [];
        foreach ($slots as $slot) {
            $proof = $slot['new'] ?? ($complete ? null : ($slot['selected'] ?? null));
            if (!$proof && !$complete) continue;
            if (!$proof || isset($seen[$proof['id']])) throw new CloudException('entry_domain_unverified');
            self::expect($inventory,$proof);
            $seen[$proof['id']] = true;
        }
        if ($untouched !== null) {
            $rest = array_values(array_filter($inventory,fn ($row) => !isset($seen[$row['id']])));
            if (!hash_equals($untouched,self::fingerprint($rest))) throw new CloudException('entry_inventory_changed');
            return;
        }
        // A pre-existing record is not an implicit invitation to adopt it.
        if (count($seen) !== count($inventory)) throw new CloudException('dns_foreign_record');
    }
}
