<?php

declare(strict_types=1);

namespace Ligas\Controller;

use Laminas\Db\Adapter\Adapter;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

class RegistroControllerFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): RegistroController
    {
        $config = $container->has('config') ? (array) $container->get('config') : [];

        return new RegistroController($container->get(Adapter::class), $config);
    }
}
