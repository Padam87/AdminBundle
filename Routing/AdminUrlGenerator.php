<?php

namespace Padam87\AdminBundle\Routing;

use Padam87\AdminBundle\Config\Action\Action;
use Padam87\AdminBundle\Config\AdminConfig;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

/**
 * The url generator of the admin lists: the urls of routes, of admin links (AdminLink) and of actions.
 */
class AdminUrlGenerator implements UrlGeneratorInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private AdminRegistry $registry,
        private PropertyAccessorInterface $propertyAccessor,
    ) {
    }

    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        return $this->urlGenerator->generate($name, $parameters, $referenceType);
    }

    public function setContext(RequestContext $context): void
    {
        $this->urlGenerator->setContext($context);
    }

    public function getContext(): RequestContext
    {
        return $this->urlGenerator->getContext();
    }

    /**
     * The url of a page of an admin, null when the target is null.
     *
     * @param object|array<mixed>|null $subject the entity the link belongs to (the row of a column, the entity of an action),
     *                                          the argument of the target and parameters closures
     * @param mixed                    $default the target when the link has none (the value of a column, the entity of an action)
     */
    public function link(AdminLink $link, object|array|null $subject, mixed $default = null, int $referenceType = self::ABSOLUTE_PATH): ?string
    {
        $target = match (true) {
            $link->target instanceof \Closure => ($link->target)($subject),
            $link->target !== null => $link->target,
            default => $default,
        };

        if ($target === null) {
            return null;
        }

        if (!is_object($target) && !is_string($target)) {
            throw new \LogicException(sprintf('The target of an admin link is an entity or a class, "%s" given.', get_debug_type($target)));
        }

        $config = $this->registry->getConfig($target);
        $routeName = $config->getRouteNameForAction($link->action) ?? throw new \LogicException(sprintf(
            'The admin of "%s" has no route for the "%s" action.',
            $config->getEntityFqcn(),
            $link->action
        ));

        $parameters = $link->parameters instanceof \Closure ? ($link->parameters)($subject) : $link->parameters;

        if (is_object($target) && $this->needsId($config, $routeName)) {
            $parameters += ['id' => $this->propertyAccessor->getValue($target, 'id')];
        }

        return $this->urlGenerator->generate($routeName, $parameters, $referenceType);
    }

    /**
     * The url of an action: its admin link (no url when its target is null), or its route.
     */
    public function action(Action $action, ?object $entity = null): ?string
    {
        if (null !== $link = $action->getAdminLink()) {
            return $this->link($link, $entity, $entity);
        }

        $routeName = $action->getRouteName() ?? throw new \LogicException(sprintf('The "%s" action has no route.', $action->getName()));

        return $this->urlGenerator->generate($routeName, $action->getRouteParameters($entity));
    }

    private function needsId(AdminConfig $config, string $routeName): bool
    {
        return str_contains((string) $config->getRoutes()->get($routeName)?->getPath(), '{id}');
    }
}
