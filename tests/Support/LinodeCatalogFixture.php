<?php

namespace Tests\Support;

final class LinodeCatalogFixture
{
    public static function rows(string $path): ?array
    {
        return match ($path) {
            '/v4/regions' => [['id'=>'sg-sin-2','capabilities'=>['Linodes','Metadata'],'status'=>'ok','site_type'=>'core']],
            '/v4/images' => [['id'=>'linode/debian12','capabilities'=>['cloud-init'],'is_public'=>true,'status'=>'available','deprecated'=>false]],
            '/v4/linode/types' => [['id'=>'g6-standard-4','class'=>'standard','disk'=>163840,'vcpus'=>4,'memory'=>8192]],
            '/v4/regions/availability' => [],
            default => null,
        };
    }
}
