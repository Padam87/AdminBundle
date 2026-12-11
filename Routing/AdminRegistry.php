<?php

namespace Padam87\AdminBundle\Routing;

use Doctrine\Persistence\Proxy;
use Padam87\AdminBundle\Config\AdminConfig;
use Padam87\AdminBundle\Controller\AdminController;
use Psr\Container\ContainerInterface;

/**
 * The admins by their controller class and by the class of the entity they manage.
 *
 * The controllers are created on demand (service locators), their config is the configured one (AdminController::configure).
 * When several admins manage the same entity, find them by their controller class.
 */
class AdminRegistry
{
    public function __construct(
        private ContainerInterface $byController,
        private ContainerInterface $byEntity,
    ) {
    }

    /**
     * @param object|class-string $target an entity, the class of an entity or of an admin controller
     */
    public function has(object|string $target): bool
    {
        return $this->find($target) !== null;
    }

    /**
     * @param object|class-string $target an entity, the class of an entity or of an admin controller
     */
    public function getConfig(object|string $target): AdminConfig
    {
        return $this->getController($target)->getConfig();
    }

    /**
     * @param object|class-string $target an entity, the class of an entity or of an admin controller
     */
    public function getController(object|string $target): AdminController
    {
        return $this->find($target) ?? throw new \LogicException(sprintf(
            'No admin manages "%s".',
            is_object($target) ? $target::class : $target
        ));
    }

    private function find(object|string $target): ?AdminController
    {
        if (is_string($target) && $this->byController->has($target)) {
            return $this->byController->get($target);
        }

        // the entity class, or a parent class of it (eg. a Doctrine proxy, an entity of an inheritance mapping)
        $class = is_object($target) ? ($target instanceof Proxy ? get_parent_class($target) : $target::class) : $target;

        while ($class !== false) {
            if ($this->byEntity->has($class)) {
                return $this->byEntity->get($class);
            }

            $class = get_parent_class($class);
        }

        return null;
    }
}
