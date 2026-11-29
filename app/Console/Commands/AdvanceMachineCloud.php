<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;

class AdvanceMachineCloud extends Command
{
    protected $signature = 'machines:advance-cloud';
    protected $description = 'Legacy compatibility command; machine power tasks are retired';
    public function handle(): int { $this->line('{"tasks":0,"checks":0}'); return self::SUCCESS; }
}
