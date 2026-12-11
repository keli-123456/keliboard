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

    public static function target(array $slots,array $inventory,bool $complete): void
    {
        $seen = [];
        foreach ($slots as $slot) {
            $proof = $slot['new'] ?? null;
            if (!$proof && !$complete) continue;
            if (!$proof || isset($seen[$proof['id']])) throw new CloudException('entry_domain_unverified');
            self::expect($inventory,$proof);
            $seen[$proof['id']] = true;
        }
        // A pre-existing record is not an implicit invitation to adopt it.
        if (count($seen) !== count($inventory)) throw new CloudException('dns_foreign_record');
    }
}
