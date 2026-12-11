<?php

namespace Padam87\AdminBundle\Routing;

use Padam87\AdminBundle\Config\Action\Action;

/**
 * A link to a page of an admin (eg. the edit page of a related entity), see RouteColumn::linkTo and Action::linkTo.
 */
final readonly class AdminLink
{
    /**
     * @param string                     $action     the action of the admin (eg. Action::EDIT, Action::CREATE, Action::INDEX)
     * @param string|\Closure|null       $target     an entity class or admin controller class, or a closure of the subject returning
     *                                               an entity, an entity class or admin controller class; no link when it returns null.
     *                                               Null: the value of the column, the entity of an action.
     * @param array<string, mixed>|\Closure $parameters route parameters (eg. the filters of an index), a closure of the subject returning them;
     *                                               the id of an entity target is added when the route needs it
     */
    public function __construct(
        public string $action = Action::EDIT,
        public string|\Closure|null $target = null,
        public array|\Closure $parameters = [],
    ) {
    }
}
