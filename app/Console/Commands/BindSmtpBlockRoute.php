<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Node\SmtpBlockRoute;
use Illuminate\Console\Command;

final class BindSmtpBlockRoute extends Command
{
    protected $signature = 'node:bind-smtp {--apply= : 确认上次预览的 plan 指纹}';
    protected $description = '预览或绑定禁止 SMTP 端口路由到现有节点';

    public function handle(SmtpBlockRoute $route): int
    {
        $this->line(json_encode($route->bind($this->option('apply')), JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
