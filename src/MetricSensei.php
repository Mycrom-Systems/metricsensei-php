<?php

/**
 * Both APIs on one sign-in: $ms->admin (AdminClient) and $ms->gateway (GatewayClient) share one short-lived token.
 *
 *     $ms = new MetricSensei\MetricSensei(['keyId' => 'msk_u_...', 'secret' => getenv('METRICSENSEI_SECRET'), 'client' => 'acme']);
 *     $access = $ms->admin->getMyAccess()->json();
 *     foreach ($ms->admin->iterClients() as $client) { ... }
 */

declare(strict_types=1);

namespace MetricSensei;

final class MetricSensei
{
    public readonly AdminClient $admin;
    public GatewayClient $gateway;

    /** @var array<string, mixed> */
    private array $options;

    /**
     * @param array<string, mixed> $options a client's options (see BaseClient); baseUrl is ignored here
     * @param string|null $adminUrl the Admin API's address, if not production
     * @param string|null $gatewayUrl the gateway's address, if not production
     */
    public function __construct(array $options = [], ?string $adminUrl = null, ?string $gatewayUrl = null)
    {
        $options['credentials'] = BaseClient::credentialsFrom($options);
        unset($options['keyId'], $options['secret'], $options['token'], $options['baseUrl']);
        $this->options = $options;
        $this->admin = new AdminClient($options + ($adminUrl !== null ? ['baseUrl' => $adminUrl] : []));
        $this->gateway = new GatewayClient($options + ($gatewayUrl !== null ? ['baseUrl' => $gatewayUrl] : []));
    }

    /** The same sign-in pointed at another client's data (the gateway's Metric-Sensei-Client). */
    public function forClient(string $client): self
    {
        $copy = clone $this;
        $copy->gateway = clone $this->gateway;
        $copy->gateway->client = $client;
        return $copy;
    }
}
