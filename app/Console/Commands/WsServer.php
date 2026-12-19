<?php

namespace App\Console\Commands;

use App\Services\NodeRealtime\NodeRealtimeAuthenticator;
use App\Services\NodeRealtime\NodeRealtimeSettings;
use App\Services\NodeRealtime\NodeRealtimeReceipt;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class WsServer extends Command
{
    private array $authFailureLogAt = [];

    protected $signature = 'ws-server {action=start : start|stop|restart|reload|status|connections} {--d : Run as daemon}';

    protected $description = 'Run the node realtime websocket server';

    public function handle(): int
    {
        if (!class_exists(\Workerman\Worker::class) || !class_exists(\Workerman\Timer::class)) {
            $this->error('workerman/workerman is not installed. Run composer install first.');
            return self::FAILURE;
        }

        $action = strtolower((string) $this->argument('action'));
        if (!in_array($action, ['start', 'stop', 'restart', 'reload', 'status', 'connections'], true)) {
            $this->error('Unsupported ws-server action');
            return self::FAILURE;
        }

        $storagePath = storage_path('app/ws-server');
        File::ensureDirectoryExists($storagePath);

        $settings = app(NodeRealtimeSettings::class);
        $host = $settings->listenHost();
        $port = $settings->listenPort();
        $snapshotPath = $storagePath . '/connections.json';
        $receiptPath = $storagePath . '/receipts.json';
        $redisConnection = $settings->redisConnection();
        $redisQueue = $settings->redisQueue();
        $pingInterval = $settings->pingInterval();
        $realtimeEnabled = $settings->enabled();
        $queueBatchSize = 20;
        $receiptState = $this->loadReceiptState($receiptPath);

        if ($action === 'status') {
            return $this->renderStatus($snapshotPath, $host, $port, $realtimeEnabled);
        }

        if ($action === 'connections') {
            return $this->renderConnections($snapshotPath, $host, $port, $realtimeEnabled);
        }

        $workerClass = \Workerman\Worker::class;
        $timerClass = \Workerman\Timer::class;

        $workerClass::$pidFile = $storagePath . '/workerman.pid';
        $workerClass::$statusFile = $storagePath . '/workerman.status';
        $workerClass::$stdoutFile = $storagePath . '/workerman.log';
        $workerClass::$logFile = $storagePath . '/workerman-error.log';

        $server = new $workerClass("websocket://{$host}:{$port}");
        $server->name = 'xboard-node-realtime';
        $server->count = 1;
        $server->reusePort = false;
        $sshBridge = app(\App\Services\ServerMachine\MachineSshBridge::class);
        $terminalBridge = app(\App\Services\ServerMachine\MachineTerminalBridge::class);
        $dnsBridge = app(\App\Services\ServerMachine\MachineDnsBridge::class);
        $connections = [];
        $terminalBridge->controls(function (int $machineId, ?string $installation, ?string $ref) use (&$connections) {
            return app(\App\Services\ServerMachine\MachineTerminalService::class)->resolveControl($connections, $machineId, $installation, $ref);
        });
        $server->onWebSocketConnect = function ($connection, $request) use ($sshBridge, $terminalBridge, $dnsBridge) {
            if ($dnsBridge->connect($connection, $request)) return;
            if ($terminalBridge->connect($connection, $request)) return;
            if ($sshBridge->connect($connection, $request)) return;
            $connection->xboard_forwarded_ip = $this->resolveHandshakeRemoteIp($connection, $request);
        };

        $authenticator = app(NodeRealtimeAuthenticator::class);

        $server->onWorkerStart = function () use (
            &$connections,
            &$receiptState,
            $pingInterval,
            $timerClass,
            $realtimeEnabled,
            $redisConnection,
            $redisQueue,
            $queueBatchSize,
            $dnsBridge,
            $snapshotPath,
            $receiptPath,
            $host,
            $port,
            $sshBridge
        ) {
            $sshBridge->start();
            $timerClass::add(1, fn () => $dnsBridge->tick());
            $this->writeSnapshot($snapshotPath, $host, $port, $realtimeEnabled, $connections);
            $this->writeReceiptSnapshot($receiptPath, $receiptState);

            $timerClass::add(0.5, function () use (&$connections, $realtimeEnabled, $redisConnection, $redisQueue, $queueBatchSize) {
                if (!$realtimeEnabled) {
                    return;
                }

                try {
                    $redis = Redis::connection($redisConnection);
                    for ($i = 0; $i < $queueBatchSize; $i++) {
                        $payload = $redis->lpop($redisQueue);
                        if ($payload === null) {
                            break;
                        }

                        $message = (string) $payload;
                        $decoded = json_decode($message, true);
                        foreach ($connections as $id => $connection) {
                            if (!(bool) ($connection->xboard_authenticated ?? false)) {
                                continue;
                            }
                            if (!$this->shouldDeliverMessage($connection, is_array($decoded) ? $decoded : null)) {
                                continue;
                            }
                            try {
                                $connection->send($message);
                            } catch (\Throwable) {
                                unset($connections[$id]);
                                try {
                                    $connection->close();
                                } catch (\Throwable) {
                                }
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('Node realtime queue drain failed', ['error' => $e->getMessage()]);
                }
            });

            $timerClass::add(15, function () use (&$connections, $snapshotPath, $host, $port, $realtimeEnabled) {
                $this->writeSnapshot($snapshotPath, $host, $port, $realtimeEnabled, $connections);
            });

            $timerClass::add($pingInterval, function () use (&$connections, $realtimeEnabled) {
                if (!$realtimeEnabled) {
                    foreach ($connections as $id => $connection) {
                        unset($connections[$id]);
                        try {
                            $connection->close();
                        } catch (\Throwable) {
                        }
                    }
                    return;
                }

                $payload = json_encode([
                    'type' => 'ping',
                    'ts' => time(),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                if ($payload === false) {
                    return;
                }

                foreach ($connections as $id => $connection) {
                    if (!(bool) ($connection->xboard_authenticated ?? false)) {
                        continue;
                    }
                    try {
                        $connection->send($payload);
                    } catch (\Throwable) {
                        unset($connections[$id]);
                        try {
                            $connection->close();
                        } catch (\Throwable) {
                        }
                    }
                }
            });
        };

        $server->onMessage = function ($connection, $message) use ($authenticator, &$connections, &$receiptState, $realtimeEnabled, $snapshotPath, $receiptPath, $host, $port, $sshBridge, $terminalBridge, $dnsBridge) {
            if ($connection->machine_dns ?? false) {
                if ($realtimeEnabled) $dnsBridge->request($connection, (string) $message, $connections);
                else $connection->close();
                return;
            }
            if ($connection->agent_terminal ?? false) { $terminalBridge->message($connection, (string) $message); return; }
            if ($connection->machine_ssh ?? false) { $sshBridge->message($connection, (string) $message); return; }
            if (!$realtimeEnabled) {
                $connection->close();
                return;
            }

            $payload = json_decode((string) $message, true);
            if (!is_array($payload)) {
                if (!(bool) ($connection->xboard_authenticated ?? false)) {
                    $connection->close();
                }
                return;
            }

            // Handle diagnostics before the health, metadata snapshot and durable receipt paths.
            if (($payload['type'] ?? null) === 'dns_top_result') {
                if (!($connection->xboard_authenticated ?? false)) $connection->close();
                elseif (strlen((string) $message) <= 16384) $dnsBridge->result($connection, $payload, $connections);
                return;
            }

            if (!(bool) ($connection->xboard_authenticated ?? false)) {
                try {
                    $auth = $authenticator->authenticate([
                        'token' => $payload['token'] ?? null,
                        'node_id' => $payload['node_id'] ?? null,
                        'node_type' => $payload['node_type'] ?? null,
                        'machine_id' => $payload['machine_id'] ?? null,
                        ...(isset($payload['instance_id']) ? ['instance_id' => $payload['instance_id']] : []),
                    ]);
                } catch (\Throwable $e) {
                    $context = [
                        'error' => $e->getMessage(),
                        'remote_ip' => $this->resolveRemoteIp($connection),
                        'node_id' => $payload['node_id'] ?? null,
                        'node_type' => $payload['node_type'] ?? null,
                        'machine_id' => $payload['machine_id'] ?? null,
                    ];
                    if ($this->shouldLogAuthFailure($context)) {
                        Log::warning('Node realtime authentication failed with exception', $context);
                    }
                    $connection->close();
                    return;
                }

                if (!$auth) {
                    $context = [
                        'remote_ip' => $this->resolveRemoteIp($connection),
                        'node_id' => $payload['node_id'] ?? null,
                        'node_type' => $payload['node_type'] ?? null,
                        'machine_id' => $payload['machine_id'] ?? null,
                    ];
                    if ($this->shouldLogAuthFailure($context)) {
                        Log::warning('Node realtime authentication failed', $context);
                    }
                    $connection->send(json_encode([
                        'type' => 'error',
                        'message' => 'authentication failed',
                        'ts' => time(),
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    $connection->close();
                    return;
                }

                $connection->xboard_authenticated = true;
                $connection->xboard_authenticated_at = time();
                $serverInfo = $auth['server'] ?? null;
                $connection->xboard_connection_key = $auth['connection_key'];
                $connection->xboard_installation_id = $auth['installation_id'] ?? null;
                $connection->xboard_terminal_ref = bin2hex(random_bytes(16));
                $connection->xboard_input_node_id = (string) $auth['input_node_id'];
                $connection->xboard_server_id = $serverInfo ? (int) $serverInfo->id : 0;
                $connection->xboard_machine_id = isset($auth['machine']) ? (int) $auth['machine']->id : null;
                $connection->xboard_dns_ref = \App\Services\Node\NodeReportSource::installation($payload['dns_top_ref'] ?? null);
                $connection->xboard_dns_machine_hash = isset($auth['machine']) ? hash('sha256', $auth['machine']->token) : null;
                $connection->xboard_terminal_protocol = ($payload['terminal_protocol'] ?? null) === 1 ? 1 : 0;
                $connection->xboard_terminal_consent = is_bool($payload['terminal_consent'] ?? null) ? $payload['terminal_consent'] : null;
                $connection->xboard_terminal_enabled = $connection->xboard_machine_id !== null
                    && $connection->xboard_terminal_protocol === 1 && ($payload['terminal_enabled'] ?? false) === true
                    && $connection->xboard_terminal_consent !== false;
                $connection->xboard_node_type = $auth['is_v2node'] ? 'v2node' : ($auth['normalized_node_type'] ?? null);
                $connection->xboard_is_v2node = (bool) $auth['is_v2node'];
                $connection->xboard_group_ids = $this->normalizeIntList((array) ($serverInfo->group_ids ?? []));
                $connections[$connection->id] = $connection;
                $terminalBridge->controlsChanged((int) $connection->xboard_machine_id);

                Log::info('Node realtime authenticated', [
                    'connection_id' => $connection->id,
                    'remote_ip' => $this->resolveRemoteIp($connection),
                    'node_id' => (string) $auth['input_node_id'],
                    'server_id' => $connection->xboard_server_id,
                    'machine_id' => $connection->xboard_machine_id,
                    'node_type' => $connection->xboard_node_type,
                    'group_ids' => $connection->xboard_group_ids,
                ]);

                $connection->send(json_encode([
                    'type' => 'hello_ack',
                    'node_id' => (string) $auth['input_node_id'],
                    'server_id' => $connection->xboard_server_id,
                    'machine_id' => $connection->xboard_machine_id,
                    'node_type' => $connection->xboard_node_type,
                    'ts' => time(),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }

            if (array_key_exists('health', $payload)) {
                $connection->xboard_health = $this->normalizeHealthPayload($payload['health']);
            }

            if ((bool) ($connection->xboard_authenticated ?? false)) {
                if ((int) ($connection->xboard_machine_id ?? 0) > 0) {
                    app(\App\Services\ServerMachine\MachineIdentityGuard::class)->observeInstallation(
                        (int) $connection->xboard_machine_id, $connection->xboard_installation_id ?? null);
                }
                $this->writeSnapshot($snapshotPath, $host, $port, $realtimeEnabled, $connections);
            }

            if (($payload['type'] ?? null) === 'ping') {
                $connection->send(json_encode([
                    'type' => 'pong',
                    'ts' => time(),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                return;
            }

            if (($payload['type'] ?? null) === 'receipt') {
                $this->recordReceipt($receiptState, $receiptPath, $connection, $payload);
            }
        };

        $server->onClose = function ($connection) use (&$connections, $snapshotPath, $host, $port, $realtimeEnabled, $sshBridge, $terminalBridge, $dnsBridge) {
            $dnsBridge->close($connection);
            if ($connection->machine_dns ?? false) return;
            if ($connection->agent_terminal ?? false) { $terminalBridge->close($connection); return; }
            $terminalBridge->controlClosed($connection);
            if ($connection->machine_ssh ?? false) { $sshBridge->close($connection); return; }
            if ((bool) ($connection->xboard_authenticated ?? false)) {
                Log::info('Node realtime disconnected', [
                    'connection_id' => $connection->id,
                    'remote_ip' => $this->resolveRemoteIp($connection),
                    'node_id' => (string) ($connection->xboard_input_node_id ?? ''),
                    'server_id' => (int) ($connection->xboard_server_id ?? 0),
                    'machine_id' => $connection->xboard_machine_id ?? null,
                    'node_type' => $connection->xboard_node_type ?? null,
                ]);
            }
            unset($connections[$connection->id]);
            $this->writeSnapshot($snapshotPath, $host, $port, $realtimeEnabled, $connections);
        };

        $server->onWorkerStop = function () use ($sshBridge, $terminalBridge) { $sshBridge->shutdown(); $terminalBridge->shutdown(); };

        global $argv;
        $argv = array_values(array_filter([
            base_path('artisan'),
            $action,
            $this->option('d') ? '-d' : null,
        ]));

        $this->line("ws-server action={$action} listen={$host}:{$port}");
        $workerClass::runAll();

        return self::SUCCESS;
    }

    private function shouldDeliverMessage(object $connection, ?array $message): bool
    {
        if (!is_array($message)) {
            return true;
        }

        $targets = $message['targets'] ?? null;
        if (!is_array($targets)) {
            return true;
        }

        $serverIds = $this->normalizeIntList((array) ($targets['server_ids'] ?? []));
        $groupIds = $this->normalizeIntList((array) ($targets['group_ids'] ?? []));
        $machineIds = $this->normalizeIntList((array) ($targets['machine_ids'] ?? []));
        if ($serverIds === [] && $groupIds === [] && $machineIds === []) {
            return true;
        }

        $serverId = (int) ($connection->xboard_server_id ?? 0);
        if ($serverIds !== [] && in_array($serverId, $serverIds, true)) {
            return true;
        }

        $machineId = (int) ($connection->xboard_machine_id ?? 0);
        if ($machineIds !== [] && in_array($machineId, $machineIds, true)) {
            return true;
        }

        $connectionGroupIds = $this->normalizeIntList((array) ($connection->xboard_group_ids ?? []));
        if ($groupIds !== [] && array_intersect($groupIds, $connectionGroupIds) !== []) {
            return true;
        }

        return false;
    }

    private function writeSnapshot(string $snapshotPath, string $host, int $port, bool $enabled, array $connections): void
    {
        $rows = [];
        foreach ($connections as $connection) {
            if (!(bool) ($connection->xboard_authenticated ?? false)) {
                continue;
            }

            $rows[] = [
                'connection_id' => (int) ($connection->id ?? 0),
                'remote_ip' => $this->resolveRemoteIp($connection),
                'node_id' => (string) ($connection->xboard_input_node_id ?? ''),
                'server_id' => (int) ($connection->xboard_server_id ?? 0),
                'machine_id' => $connection->xboard_machine_id ?? null,
                'installation_id' => $connection->xboard_installation_id ?? null,
                'terminal_protocol' => (int) ($connection->xboard_terminal_protocol ?? 0),
                'terminal_connection_ref' => $connection->xboard_terminal_ref ?? null,
                'terminal_enabled' => (bool) ($connection->xboard_terminal_enabled ?? false),
                'terminal_consent' => $connection->xboard_terminal_consent ?? null,
                'node_type' => $connection->xboard_node_type ?? null,
                'group_ids' => $this->normalizeIntList((array) ($connection->xboard_group_ids ?? [])),
                'authenticated_at' => $this->formatTimestamp((int) ($connection->xboard_authenticated_at ?? 0)),
                'health' => $this->normalizeHealthPayload($connection->xboard_health ?? null),
            ];
        }

        usort($rows, function (array $left, array $right): int {
            return [$left['server_id'], $left['node_id']] <=> [$right['server_id'], $right['node_id']];
        });

        $payload = json_encode([
            'enabled' => $enabled,
            'listen' => "{$host}:{$port}",
            'updated_at' => date(DATE_ATOM),
            'active_connections' => count($rows),
            'connections' => $rows,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if ($payload === false) {
            return;
        }

        try {
            File::put($snapshotPath, $payload);
        } catch (\Throwable $e) {
            Log::warning('Node realtime snapshot write failed', ['error' => $e->getMessage()]);
        }
    }

    private function recordReceipt(array &$receiptState, string $receiptPath, object $connection, array $payload): void
    {
        if (!(bool) ($connection->xboard_authenticated ?? false)) {
            return;
        }

        $topic = trim((string) ($payload['topic'] ?? ''));
        if (!in_array($topic, ['config', 'users'], true)) {
            return;
        }

        $serverId = (int) ($connection->xboard_server_id ?? 0);
        if ($serverId <= 0) {
            return;
        }

        $key = $this->receiptStateKey($serverId, $topic);
        $next = [
            'server_id' => $serverId,
            'node_id' => (string) ($connection->xboard_input_node_id ?? ''),
            'node_type' => $connection->xboard_node_type ?? null,
            'topic' => $topic,
            'event_id' => trim((string) ($payload['event_id'] ?? '')),
            'event_ts' => max(0, (int) ($payload['event_ts'] ?? 0)),
            'reason' => trim((string) ($payload['reason'] ?? '')),
            'status' => trim((string) ($payload['status'] ?? '')),
            'message' => trim((string) ($payload['message'] ?? '')),
            'updated_at' => date(DATE_ATOM),
        ];
        $machineId = (int) ($connection->xboard_machine_id ?? 0);
        $installation = \App\Services\Node\NodeReportSource::installation($connection->xboard_installation_id ?? null);
        $sourceKey = $machineId > 0 ? 'machine:' . $machineId . ($installation ? ':' . $installation : '') : ($installation ? 'agent:' . $installation : null);
        if ($sourceKey) {
            $scopedKey = 'node_instance_receipt:' . $serverId . ':' . $sourceKey . ':' . $topic;
            $safe = array_intersect_key($next, array_flip(['status', 'event_id', 'event_ts', 'updated_at']));
            try { \Illuminate\Support\Facades\Cache::lock($scopedKey . ':lock', 5)->block(3, function () use ($scopedKey, $safe): void {
                if (NodeRealtimeReceipt::shouldReplace(\Illuminate\Support\Facades\Cache::get($scopedKey), $safe)) {
                    \Illuminate\Support\Facades\Cache::put($scopedKey, $safe, 86400);
                }
            }); } catch (\Throwable $error) {
                Log::warning('Instance receipt cache unavailable', ['error_type' => get_class($error)]);
            }
        }
        if (!NodeRealtimeReceipt::shouldReplace($receiptState[$key] ?? null, $next)) {
            return;
        }
        $receiptState[$key] = $next;

        Log::debug('Node realtime receipt recorded', [
            'server_id' => $serverId,
            'node_id' => (string) ($connection->xboard_input_node_id ?? ''),
            'topic' => $topic,
            'status' => trim((string) ($payload['status'] ?? '')),
            'event_id' => trim((string) ($payload['event_id'] ?? '')),
        ]);

        $this->writeReceiptSnapshot($receiptPath, $receiptState);
    }

    private function receiptStateKey(int $serverId, string $topic): string
    {
        return $serverId . ':' . $topic;
    }

    private function loadReceiptState(string $receiptPath): array
    {
        $snapshot = $this->loadSnapshot($receiptPath);
        $state = [];

        foreach ((array) ($snapshot['receipts'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $serverId = (int) ($row['server_id'] ?? 0);
            $topic = trim((string) ($row['topic'] ?? ''));
            if ($serverId <= 0 || $topic === '') {
                continue;
            }

            $state[$this->receiptStateKey($serverId, $topic)] = [
                'server_id' => $serverId,
                'node_id' => (string) ($row['node_id'] ?? ''),
                'node_type' => $row['node_type'] ?? null,
                'topic' => $topic,
                'event_id' => (string) ($row['event_id'] ?? ''),
                'event_ts' => max(0, (int) ($row['event_ts'] ?? 0)),
                'reason' => (string) ($row['reason'] ?? ''),
                'status' => (string) ($row['status'] ?? ''),
                'message' => (string) ($row['message'] ?? ''),
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }

        return $state;
    }

    private function writeReceiptSnapshot(string $receiptPath, array $receiptState): void
    {
        $rows = array_values(array_map(function (array $row): array {
            return [
                'server_id' => (int) ($row['server_id'] ?? 0),
                'node_id' => (string) ($row['node_id'] ?? ''),
                'node_type' => $row['node_type'] ?? null,
                'topic' => (string) ($row['topic'] ?? ''),
                'event_id' => (string) ($row['event_id'] ?? ''),
                'event_ts' => max(0, (int) ($row['event_ts'] ?? 0)),
                'reason' => (string) ($row['reason'] ?? ''),
                'status' => (string) ($row['status'] ?? ''),
                'message' => (string) ($row['message'] ?? ''),
                'updated_at' => $row['updated_at'] ?? null,
            ];
        }, $receiptState));

        usort($rows, function (array $left, array $right): int {
            return [$left['server_id'], $left['topic']] <=> [$right['server_id'], $right['topic']];
        });

        $payload = json_encode([
            'updated_at' => date(DATE_ATOM),
            'receipts' => $rows,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if ($payload === false) {
            return;
        }

        try {
            File::put($receiptPath, $payload);
        } catch (\Throwable $e) {
            Log::warning('Node realtime receipt snapshot write failed', ['error' => $e->getMessage()]);
        }
    }

    private function renderStatus(string $snapshotPath, string $host, int $port, bool $enabled): int
    {
        $snapshot = $this->loadSnapshot($snapshotPath);
        $rows = [
            ['enabled', $enabled ? 'yes' : 'no'],
            ['listen', "{$host}:{$port}"],
            ['active_connections', (string) ($snapshot['active_connections'] ?? 0)],
            ['updated_at', (string) ($snapshot['updated_at'] ?? '-')],
        ];

        $this->table(['key', 'value'], $rows);
        return self::SUCCESS;
    }

    private function renderConnections(string $snapshotPath, string $host, int $port, bool $enabled): int
    {
        $snapshot = $this->loadSnapshot($snapshotPath);
        $rows = [];
        foreach ((array) ($snapshot['connections'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }

            $rows[] = [
                (string) ($row['connection_id'] ?? ''),
                (string) ($row['remote_ip'] ?? ''),
                (string) ($row['node_id'] ?? ''),
                (string) ($row['server_id'] ?? ''),
                (string) ($row['machine_id'] ?? ''),
                (string) ($row['node_type'] ?? ''),
                implode(',', (array) ($row['group_ids'] ?? [])),
                (string) ($row['authenticated_at'] ?? ''),
                $this->renderHealthSummary((array) ($row['health'] ?? [])),
            ];
        }

        $this->line(sprintf(
            'enabled=%s listen=%s:%d active_connections=%d updated_at=%s',
            $enabled ? 'yes' : 'no',
            $host,
            $port,
            (int) ($snapshot['active_connections'] ?? 0),
            (string) ($snapshot['updated_at'] ?? '-')
        ));

        if ($rows === []) {
            $this->line('No authenticated realtime connections.');
            return self::SUCCESS;
        }

        $this->table(
            ['connection_id', 'remote_ip', 'node_id', 'server_id', 'machine_id', 'node_type', 'group_ids', 'authenticated_at', 'health'],
            $rows
        );

        return self::SUCCESS;
    }

    private function normalizeHealthPayload(mixed $payload): ?array
    {
        if (!is_array($payload)) {
            return null;
        }

        $runtime = is_array($payload['runtime'] ?? null) ? $payload['runtime'] : [];

        return [
            'status' => ($status = trim((string) ($payload['status'] ?? ''))) !== '' ? $status : null,
            'ready' => $this->toBool($payload['ready'] ?? false),
            'version' => ($version = trim((string) ($payload['version'] ?? ''))) !== '' ? $version : null,
            'config_path' => ($configPath = trim((string) ($payload['config_path'] ?? ''))) !== '' ? $configPath : null,
            'started_at' => ($startedAt = trim((string) ($payload['started_at'] ?? ''))) !== '' ? $startedAt : null,
            'uptime_seconds' => max(0, (int) ($payload['uptime_seconds'] ?? 0)),
            'last_reload_at' => ($lastReloadAt = trim((string) ($payload['last_reload_at'] ?? ''))) !== '' ? $lastReloadAt : null,
            'node_count' => max(0, (int) ($payload['node_count'] ?? 0)),
            'realtime_enabled' => $this->toBool($payload['realtime_enabled'] ?? false),
            'health_port' => max(0, (int) ($payload['health_port'] ?? 0)),
            'goroutines' => max(0, (int) ($payload['goroutines'] ?? 0)),
            'runtime' => [
                'gomemlimit' => ($goMemLimit = trim((string) ($runtime['gomemlimit'] ?? ''))) !== '' ? $goMemLimit : null,
                'gomemlimit_bytes' => max(0, (int) ($runtime['gomemlimit_bytes'] ?? 0)),
                'gogc' => (int) ($runtime['gogc'] ?? 0),
            ],
            'updated_at' => ($updatedAt = trim((string) ($payload['updated_at'] ?? ''))) !== '' ? $updatedAt : null,
        ];
    }

    private function renderHealthSummary(array $health): string
    {
        $status = trim((string) ($health['status'] ?? ''));
        $ready = array_key_exists('ready', $health) ? ($this->toBool($health['ready']) ? 'ready' : 'not-ready') : '';
        $parts = array_values(array_filter([$status, $ready], fn ($part) => $part !== ''));

        return $parts !== [] ? implode(' / ', $parts) : '-';
    }

    private function loadSnapshot(string $snapshotPath): array
    {
        if (!File::exists($snapshotPath)) {
            return [];
        }

        try {
            $decoded = json_decode((string) File::get($snapshotPath), true);
            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function resolveRemoteIp(object $connection): ?string
    {
        $forwardedIp = $connection->xboard_forwarded_ip ?? null;
        if (is_string($forwardedIp) && filter_var($forwardedIp, FILTER_VALIDATE_IP)) {
            return $forwardedIp;
        }

        return $this->resolvePeerIp($connection);
    }

    private function resolveHandshakeRemoteIp(object $connection, mixed $request): ?string
    {
        $peerIp = $this->resolvePeerIp($connection);
        if (!in_array($peerIp, ['127.0.0.1', '::1'], true)) {
            return $peerIp;
        }

        if (!is_object($request) || !method_exists($request, 'header')) {
            return $peerIp;
        }

        foreach (['cf-connecting-ip', 'true-client-ip', 'x-real-ip'] as $header) {
            $candidate = trim((string) $request->header($header, ''));
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }

        $forwardedFor = (string) $request->header('x-forwarded-for', '');
        foreach (explode(',', $forwardedFor) as $candidate) {
            $candidate = trim($candidate);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }

        return $peerIp;
    }

    private function resolvePeerIp(object $connection): ?string
    {
        try {
            if (method_exists($connection, 'getRemoteIp')) {
                $remoteIp = $connection->getRemoteIp();
                if (is_string($remoteIp) && $remoteIp !== '') {
                    return $remoteIp;
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function shouldLogAuthFailure(array $context, int $intervalSeconds = 300): bool
    {
        $key = implode('|', [
            (string) ($context['remote_ip'] ?? ''),
            (string) ($context['node_id'] ?? ''),
            (string) ($context['node_type'] ?? ''),
            (string) ($context['machine_id'] ?? ''),
        ]);
        $now = time();
        if (($this->authFailureLogAt[$key] ?? 0) > $now - $intervalSeconds) {
            return false;
        }

        $this->authFailureLogAt[$key] = $now;
        if (count($this->authFailureLogAt) > 1000) {
            $this->authFailureLogAt = array_filter(
                $this->authFailureLogAt,
                fn (int $loggedAt): bool => $loggedAt > $now - $intervalSeconds
            );
        }

        return true;
    }

    private function formatTimestamp(int $timestamp): ?string
    {
        if ($timestamp <= 0) {
            return null;
        }

        return date(DATE_ATOM, $timestamp);
    }

    private function normalizeIntList(array $values): array
    {
        $normalized = array_map(
            fn ($value) => (int) $value,
            array_filter($values, fn ($value) => is_numeric($value))
        );

        $normalized = array_values(array_unique(array_filter($normalized, fn (int $value) => $value > 0)));
        sort($normalized);

        return $normalized;
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value !== 0;
        }

        $normalized = strtolower(trim((string) $value));
        if ($normalized === '') {
            return false;
        }

        return in_array($normalized, ['1', 'true', 'on', 'yes'], true);
    }
}
