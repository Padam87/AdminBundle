<?php

namespace Padam87\AdminBundle\Twig;

use Padam87\AdminBundle\Config\Action\Action;
use Padam87\AdminBundle\Config\IconClass;
use Padam87\AdminBundle\Config\Table\Column\RouteColumn;
use Padam87\AdminBundle\Controller\AdminController;
use Padam87\AdminBundle\Routing\AdminUrlGenerator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class AdminExtension extends AbstractExtension
{
    /**
     * @var AdminController[]
     */
    private array $controllers = [];

    public function __construct(iterable $controllers, private IconClass $iconClass, private AdminUrlGenerator $urlGenerator)
    {
        foreach ($controllers as $controller) {
            $this->controllers[$controller::class] = $controller;
        }
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('admin', function (string $fqcn) {
                return $this->controllers[$fqcn];
            }),
            // the class of an icon by its name (see IconClass)
            new TwigFunction('admin_icon_class', $this->iconClass),
            // the url of an action (null: an admin link without target), of a route column (null: no link)
            new TwigFunction('admin_action_url', fn (Action $action, ?object $entity = null) => $this->urlGenerator->action($action, $entity)),
            new TwigFunction('admin_column_url', fn (RouteColumn $column, object|array $entity) => $column->getUrl($entity, $this->urlGenerator)),
        ];
    }
}
