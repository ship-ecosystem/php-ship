<?php

declare(strict_types=1);

namespace Ship\Services;

use Ship\Contracts\ServiceDefinition;

final class ServiceRegistry
{
    /** @var array<string, ServiceDefinition> */
    private array $services = [];

    /**
     * @param list<ServiceDefinition> $builtIns
     */
    public function __construct(array $builtIns = [])
    {
        foreach ($builtIns as $service) {
            $this->register($service);
        }
    }

    public function register(ServiceDefinition $service): void
    {
        $this->services[$service->key()] = $service;
    }

    public function get(string $key): ServiceDefinition
    {
        return $this->services[$key]
            ?? throw new \OutOfBoundsException("No registered service with key \"{$key}\".");
    }

    public function has(string $key): bool
    {
        return isset($this->services[$key]);
    }

    public static function supportsNamedInstances(ServiceDefinition $service): bool
    {
        return in_array(SupportsNamedInstances::class, class_uses($service), true);
    }

    /**
     * @return list<ServiceDefinition>
     */
    public function all(): array
    {
        return array_values($this->services);
    }

    /**
     * @return list<ServiceDefinition>
     */
    public function inGroup(string $group): array
    {
        return array_values(array_filter(
            $this->services,
            static fn (ServiceDefinition $s): bool => $s->group() === $group,
        ));
    }

    /**
     * Services available to every project. Framework adapters contribute their own services.
     *
     * @return list<ServiceDefinition>
     */
    public static function defaults(): array
    {
        return [
            new PostgresService(),
            new MySqlService(),
            new MariaDbService(),
            new MongoDbService(),
            new SqlServerService(),
            new ClickHouseService(),
            new RedisService(),
            new ValkeyService(),
            new MemcachedService(),
            new SeaweedFsService(),
            new GarageService(),
            new RustFsService(),
            new SiloService(),
            ...HttpRuntimeService::standalone(),
            new MeilisearchService(),
            new ElasticsearchService(),
            new TypesenseService(),
            new MailpitService(),
            new SeleniumService(),
            new PlaywrightService(),
            new CypressService(),
            new NodeService(),
            new CentrifugoService(),
            new MercureService(),
            new RabbitMqService(),
        ];
    }
}
