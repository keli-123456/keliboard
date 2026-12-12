<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Protocols\General;
use App\Protocols\KeliCore;
use App\Services\DomainAnalyticsService;
use App\Services\Plugin\HookManager;
use App\Services\RiskEventService;
use App\Services\SiteNavigationService;
use App\Services\ServerService;
use App\Services\SubscriptionProxy\SubscriptionProxyProbeService;
use App\Services\SubscriptionProxy\WebsiteProxyEndpointService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    /**
     * Protocol prefix mapping for server names
     */
    private const PROTOCOL_PREFIXES = [
        'hysteria' => [
            1 => '[Hy]',
            2 => '[Hy2]'
        ],
        'vless' => '[vless]',
        'shadowsocks' => '[ss]',
        'vmess' => '[vmess]',
        'trojan' => '[trojan]',
        'tuic' => '[tuic]',
        'socks' => '[socks]',
        'anytls' => '[anytls]',
        'naive' => '[naive]',
        'mieru' => '[mieru]',
    ];


    public function subscribe(Request $request)
    {
        $probeService = app(SubscriptionProxyProbeService::class);
        if ($probeService->isHealthToken((string) $request->route('token'))) {
            return response($probeService->healthResponseBody(), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        HookManager::call('client.subscribe.before');
        $request->validate([
            'types' => ['nullable', 'string'],
            'filter' => ['nullable', 'string'],
            'flag' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        $engine = \App\Services\RiskCenter\SubscriptionPolicy::engine();
        $burstLimited = $engine?->enterBurst($request, $user);
        $engine?->checkSubscribeAccess([], $user, $request);
        HookManager::filter('client.subscribe.access', [], $user, $request);

        $userService = new UserService();

        if (!$userService->isAvailable($user)) {
            HookManager::call('client.subscribe.unavailable');
            return response('', 403, ['Content-Type' => 'text/plain']);
        }

        if ($burstLimited) {
            $response = response('订阅请求过于密集，请稍后重试。', 429, ['Retry-After' => '2', 'Cache-Control' => 'no-store']);
            $request->attributes->set('risk.burst.limited', $response);
            return $response;
        }
        $token = $request->input('token', $request->route('token'));
        $validSubscription = $request->isMethod('GET') && is_string($token) && $token !== '' && hash_equals((string)$user->token,$token);
        if ($validSubscription) {
            try {
                if (\App\Services\RiskCenter\Ipv4Observation::supported()) {
                    $request->attributes->set('observation.offers', \App\Services\RiskCenter\Ipv4Observation::offers($user));
                }
            } catch (\Throwable) {
                logger()->warning('observation_offers_unavailable');
            }
        }
        $response = $this->doSubscribe($request, $user);
        if ($validSubscription && $request->attributes->has('risk.baseline.learn')) {
            $request->attributes->set('risk.baseline.rendered', $response);
        }
        if ($request->attributes->has('risk.burst.finish')) $request->attributes->set('risk.burst.rendered', $response);
        return $response;
    }

    public function doSubscribe(Request $request, $user, $servers = null)
    {
        if ($servers === null) {
            $servers = ServerService::getAvailableServers($user, $request->attributes->get('observation.offers',[]));
            $servers = HookManager::filter('client.subscribe.servers', $servers, $user, $request);
        }

        $clientInfo = $this->getClientInfo($request);
        $this->recordSubscribeEvent($request, $user, $clientInfo);
        app(DomainAnalyticsService::class)->recordSubscriptionPull($request);

        $requestedTypes = $this->parseRequestedTypes($request->input('types'));
        $filterKeywords = $this->parseFilterKeywords($request->input('filter'));

        $protocolClassName = app('protocols.manager')->matchProtocolClassName($clientInfo['name'] ?: $clientInfo['flag'])
            ?? General::class;

        if ($request->attributes->get('observation.offers') && !\App\Services\RiskCenter\ObservationDelivery::supportsRenderer($protocolClassName)) {
            $servers = array_values(array_filter($servers, static fn ($s) => !isset($s['_observation_round'])));
        }

        $serversFiltered = $this->filterServers(
            servers: $servers,
            allowedTypes: $requestedTypes,
            filterKeywords: $filterKeywords
        );
        $native = $protocolClassName === KeliCore::class;
        if (!$native) {
            $serversFiltered = app('protocols.capabilities')->filterServersForClient(
                $serversFiltered,
                $clientInfo['name'] ?? null,
                $clientInfo['version'] ?? null
            );
        }

        // Freeze bounded real-node IDs before synthetic website/status entries are added.
        $ordinary = $request->attributes->get('observation.offers') ? array_filter($serversFiltered,static fn ($s) => !isset($s['_observation_round'])) : $serversFiltered;
        $entryCandidates = array_map(static fn (array $server): array => ['id' => $server['id'] ?? null], array_slice($ordinary, 0, 17));
        $websiteUrl = app(WebsiteProxyEndpointService::class)->urlForSubscription($user, $request);
        $navigationUrl = app(SiteNavigationService::class)->urlForSubscription($user, $request);
        if (!$native) {
            $this->setSubscribeInfoToServers($serversFiltered, $user, count($servers) - count($serversFiltered));
            $serversFiltered = $this->addPrefixToServerName($serversFiltered);
            $this->prependWebsiteEntriesToServers($serversFiltered, $navigationUrl, $websiteUrl);
        }

        // Instantiate the protocol class with filtered servers and client info
        $protocolInstance = app()->make($protocolClassName, [
            'user' => $user,
            'servers' => $serversFiltered,
            'clientName' => $clientInfo['name'] ?? null,
            'clientVersion' => $clientInfo['version'] ?? null,
            'subscriptionInfo' => [
                'navigation_url' => $navigationUrl,
                'website_url' => $websiteUrl,
            ],
        ]);

        try {
            if (method_exists($protocolInstance, 'observeGeneratedNodes')) {
                $protocolInstance->observeGeneratedNodes(app(\App\Services\ServerMachine\SubscriptionRenderEvidence::class)->collecting($user));
            }
        } catch (\Throwable) {}
        $response = $protocolInstance->handle();
        if ($offers = $request->attributes->get('observation.offers')) {
            \App\Services\RiskCenter\ObservationDelivery::rendered($request,$user,$protocolInstance,$response,$offers);
        }
        try {
            if (is_object($response) && method_exists($response, 'getStatusCode') && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                app(\App\Services\SubscriptionAiBehaviorService::class)->captureResponse($user, $entryCandidates);
            }
        } catch (\Throwable) {
            // Observation must never change subscription content, status or delivery latency via retries.
        }
        try {
            if (is_object($response) && method_exists($response, 'getStatusCode') && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300
                && method_exists($protocolInstance, 'generatedNodeEvidence') && ($generated = $protocolInstance->generatedNodeEvidence()) !== null) {
                app(\App\Services\ServerMachine\SubscriptionRenderEvidence::class)->capture($user, $generated, class_basename($protocolInstance));
            }
        } catch (\Throwable) {}
        $profileUrl = $navigationUrl ?? $websiteUrl;
        $supportUrl = $websiteUrl ?? $navigationUrl;
        if ($profileUrl !== null && is_object($response) && isset($response->headers)) {
            $response->headers->set('profile-web-page-url', $profileUrl);
            $response->headers->set('support-url', $supportUrl);
        }

        return $response;
    }

    private function recordSubscribeEvent(Request $request, $user, array $clientInfo): void
    {
        try {
            $network = [
                'remote_addr' => $request->server('REMOTE_ADDR'),
                'x_forwarded_for' => $request->header('X-Forwarded-For'),
                'x_real_ip' => $request->header('X-Real-IP'),
                'forwarded' => $request->header('Forwarded'),
                'cf_connecting_ip' => $request->header('CF-Connecting-IP'),
            ];
            $network = array_filter($network, fn($v) => $v !== null && $v !== '');

            RiskEventService::record('subscribe', [
                'user_id' => $user?->id ?? null,
                'token' => $user?->token ?? null,
                'ip' => $request->getClientIp(),
                'ua' => $request->userAgent(),
                'client_name' => $clientInfo['name'] ?? null,
                'client_version' => $clientInfo['version'] ?? null,
                'route' => (string) ($request->route()?->getName() ?? 'client.subscribe'),
                'status_code' => 200,
                'meta' => [
                    'types' => $request->input('types'),
                    'filter' => $request->input('filter'),
                    'flag' => $request->input('flag'),
                    'network' => $network ?: null,
                ],
            ]);
        } catch (\Throwable $e) {
            // ignore
        }
    }

    /**
     * Parses the input string for requested server types.
     */
    private function parseRequestedTypes(?string $typeInputString): array
    {
        if (blank($typeInputString) || $typeInputString === 'all') {
            return Server::VALID_TYPES;
        }

        $requested = collect(preg_split('/[|,｜]+/', $typeInputString))
            ->map(fn($type) => trim($type))
            ->filter() // Remove empty strings that might result from multiple delimiters
            ->all();

        return array_values(array_intersect($requested, Server::VALID_TYPES));
    }

    /**
     * Parses the input string for filter keywords.
     */
    private function parseFilterKeywords(?string $filterInputString): ?array
    {
        if (blank($filterInputString) || mb_strlen($filterInputString) > 20) {
            return null;
        }

        return collect(preg_split('/[|,｜]+/', $filterInputString))
            ->map(fn($keyword) => trim($keyword))
            ->filter() // Remove empty strings
            ->all();
    }

    /**
     * Filters servers based on allowed types and keywords.
     */
    private function filterServers(array $servers, array $allowedTypes, ?array $filterKeywords): array
    {
        return collect($servers)->filter(function ($server) use ($allowedTypes, $filterKeywords) {
            // Condition 1: Server type must be in the list of allowed types
            if ($allowedTypes && !in_array($server['type'], $allowedTypes)) {
                return false; // Filter out (don't keep)
            }

            // Condition 2: If filterKeywords are provided, at least one keyword must match
            if (!empty($filterKeywords)) { // Check if $filterKeywords is not empty
                $keywordMatch = collect($filterKeywords)->contains(function ($keyword) use ($server) {
                    return stripos($server['name'], $keyword) !== false
                        || in_array($keyword, $server['tags'] ?? []);
                });
                if (!$keywordMatch) {
                    return false; // Filter out if no keywords match
                }
            }
            // Keep the server if its type is allowed AND (no filter keywords OR at least one keyword matched)
            return true;
        })->values()->all();
    }

    private function getClientInfo(Request $request): array
    {
        return app(\App\Services\SubscriptionClientProfileService::class)->resolve($request);
    }

    private function setSubscribeInfoToServers(&$servers, $user, $rejectServerCount = 0)
    {
        if (!isset($servers[0]))
            return;
        if ($rejectServerCount > 0) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "过滤掉{$rejectServerCount}条线路",
            ]));
        }
        if (!(int) admin_setting('show_info_to_server_enable', 0))
            return;
        $useTraffic = $user['u'] + $user['d'];
        $totalTraffic = $user['transfer_enable'];
        $remainingTraffic = Helper::trafficConvert($totalTraffic - $useTraffic);
        $expiredDate = $user['expired_at'] ? date('Y-m-d', $user['expired_at']) : __('长期有效');
        $userService = new UserService();
        $resetDay = $userService->getResetDay($user);
        array_unshift($servers, array_merge($servers[0], [
            'name' => "套餐到期：{$expiredDate}",
        ]));
        if ($resetDay) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "距离下次重置剩余：{$resetDay} 天",
            ]));
        }
        array_unshift($servers, array_merge($servers[0], [
            'name' => "剩余流量：{$remainingTraffic}",
        ]));
    }

    private function prependWebsiteEntriesToServers(
        array &$servers,
        ?string $navigationUrl,
        ?string $websiteUrl
    ): void
    {
        if (!isset($servers[0])) {
            return;
        }

        if ($websiteUrl !== null && $websiteUrl !== $navigationUrl) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => $navigationUrl === null
                    ? "官网/续费入口：{$websiteUrl}"
                    : "备用官网/续费入口：{$websiteUrl}",
            ]));
        }
        if ($navigationUrl !== null) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "官网导航：{$navigationUrl}",
            ]));
        }
    }

    private function addPrefixToServerName(array $servers): array
    {
        if (!admin_setting('show_protocol_to_server_enable', false)) {
            return $servers;
        }
        return collect($servers)
            ->map(function (array $server): array {
                $server['name'] = $this->getPrefixedServerName($server);
                return $server;
            })
            ->all();
    }

    private function getPrefixedServerName(array $server): string
    {
        $type = $server['type'] ?? '';
        if (!isset(self::PROTOCOL_PREFIXES[$type])) {
            return $server['name'] ?? '';
        }
        $prefix = is_array(self::PROTOCOL_PREFIXES[$type])
            ? self::PROTOCOL_PREFIXES[$type][$server['protocol_settings']['version'] ?? 1] ?? ''
            : self::PROTOCOL_PREFIXES[$type];
        return $prefix . ($server['name'] ?? '');
    }
}
