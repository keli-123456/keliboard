<?php

namespace App\Services\ServerMachine;

use App\Services\Node\NodeReportSource;

class MachineDnsBridge
{
    private array $pending = [];

    public function __construct(private MachineDnsTicket $tickets) {}

    public function connect(object $browser, object $request): bool
    {
        if ($request->get('channel') !== 'admin-dns-top') return false;
        $browser->machine_dns = true;
        $origin = (string) $request->header('origin', '');
        if (!str_starts_with($origin, 'https://') || strlen($origin) > 512 || count($this->pending) >= 32) {
            $browser->close();
            return true;
        }
        $browser->maxPackageSize = 1024;
        $this->pending[$browser->id] = ['browser' => $browser, 'origin' => $origin, 'deadline' => microtime(true) + 5];
        return true;
    }

    private function finish(int $id, string $code, ?array $snapshot = null): void
    {
        $state = $this->pending[$id] ?? null;
        if (!$state) return;
        unset($this->pending[$id]);
        $browser = $state['browser'];
        try {
            $data = $snapshot === null ? ['type' => 'error', 'code' => $code] : [
                'type' => 'dns_top_result', 'machine_id' => $state['record']['machine_id'],
                'installation_id' => $state['record']['installation'], 'at' => time(), 'snapshot' => $snapshot,
            ];
            $browser->send(json_encode($data, JSON_THROW_ON_ERROR));
            $browser->close();
        } catch (\Throwable) {
            // The requester may have disconnected. Never log the payload or retry.
        }
    }

    private function select(array $connections, array $record): object|string
    {
        $controls = [];
        $process = null;
        foreach ($connections as $control) {
            if (!($control->xboard_authenticated ?? false)
                || ($control->xboard_machine_id ?? null) !== $record['machine_id']
                || ($control->xboard_installation_id ?? null) !== $record['installation']) continue;
            $ref = NodeReportSource::installation($control->xboard_dns_ref ?? null);
            if (!$ref) return 'unsupported';
            if (($control->xboard_dns_machine_hash ?? null) !== $record['machine_hash']) return 'changed';
            // Multiple nodes on the same Agent share a single Core. A cloned identity is ambiguous.
            $node = $control->xboard_server_id;
            if (($process !== null && $process !== $ref) || isset($controls[$node])) return 'ambiguous';
            $process = $ref;
            $controls[$node] = $control;
        }
        if (!$controls) return 'offline';
        ksort($controls);
        return reset($controls);
    }

    public function request(object $browser, string $message, array $connections): void
    {
        $id = $browser->id;
        $state = $this->pending[$id] ?? null;
        if (!$state) return;
        try {
            $frame = json_decode($message, true, 4, JSON_THROW_ON_ERROR);
            if (isset($state['record']) || microtime(true) >= $state['deadline']
                || !is_string($frame['ticket'] ?? null) || count($frame) !== 1) {
                $this->finish($id, 'expired');
                return;
            }
            $record = $this->tickets->consume($frame['ticket'], $state['origin']);
            if (!$record) {
                $this->finish($id, 'expired');
                return;
            }
            $control = $this->select($connections, $record);
            if (is_string($control)) {
                $this->finish($id, $control);
                return;
            }
            foreach ($this->pending as $other) {
                if (($other['control'] ?? null) === $control) {
                    $this->finish($id, 'busy');
                    return;
                }
            }
            $event = bin2hex(random_bytes(16));
            $this->pending[$id] = compact('browser', 'record', 'control', 'event') + ['deadline' => microtime(true) + 6];
            if ($control->send(json_encode([
                'type' => 'dns_top', 'machine_id' => $record['machine_id'],
                'instance_id' => $record['installation'], 'event_id' => $event,
            ], JSON_THROW_ON_ERROR)) === false) $this->finish($id, 'offline');
        } catch (\Throwable) {
            $this->finish($id, 'unavailable');
        }
    }

    public function result(object $control, array $payload, array $connections): void
    {
        foreach ($this->pending as $id => $state) {
            if (($state['control'] ?? null) !== $control || $state['event'] !== ($payload['event_id'] ?? null)) continue;
            $record = $state['record'];
            try {
                if (microtime(true) >= $state['deadline'] || !$this->tickets->valid($record)) {
                    $this->finish($id, 'expired');
                } elseif ($this->select($connections, $record) !== $control
                    || ($payload['machine_id'] ?? null) !== $record['machine_id']
                    || ($payload['instance_id'] ?? null) !== $record['installation']) {
                    $this->finish($id, 'changed');
                } elseif (($payload['status'] ?? null) !== 'ok') {
                    $this->finish($id, ($payload['status'] ?? null) === 'busy' ? 'busy' : 'unavailable');
                } else {
                    $this->finish($id, 'invalid', MachineDnsSnapshot::parse($payload['snapshot'] ?? null));
                }
            } catch (\Throwable) {
                $this->finish($id, 'unavailable');
            }
            return;
        }
    }

    public function tick(): void
    {
        foreach ($this->pending as $id => $state) {
            if (microtime(true) >= $state['deadline']) $this->finish($id, 'timeout');
        }
    }

    public function close(object $connection): void
    {
        foreach ($this->pending as $id => $state) {
            if ($state['browser'] === $connection) unset($this->pending[$id]);
            elseif (($state['control'] ?? null) === $connection) $this->finish($id, 'offline');
        }
    }
}
