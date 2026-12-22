<?php

namespace Padam87\AdminBundle\Controller;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Knp\Bundle\PaginatorBundle\Pagination\SlidingPaginationInterface;
use Knp\Component\Pager\Pagination\PaginationInterface;
use Knp\Component\Pager\PaginatorInterface;
use Padam87\AdminBundle\Config\Action\Action;
use Padam87\AdminBundle\Config\AdminConfig;
use Padam87\AdminBundle\Config\Table\FilterSet;
use Padam87\AdminBundle\Config\Table\Table;
use Padam87\AdminBundle\Config\Table\TableFactory;
use Padam87\AdminBundle\Listing\ListBuilder;
use Padam87\FormFilterBundle\Service\Filters;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

abstract class AdminController extends AbstractController
{
    private AdminConfig $config;

    public static function getSubscribedServices(): array
    {
        return array_merge(
            [
                'knp_paginator' => PaginatorInterface::class,
                'translator' => TranslatorInterface::class,
                'event_dispatcher' => EventDispatcherInterface::class,
                'doctrine' => ManagerRegistry::class,
                TableFactory::class => TableFactory::class,
                Filters::class => Filters::class,
                ListBuilder::class => '?' . ListBuilder::class,
            ],
            parent::getSubscribedServices()
        );
    }

    protected function getEntityFqcn()
    {
        return $this->config->getEntityFqcn();
    }

    protected function configure(AdminConfig $config): void
    {
    }

    public function getConfig(): AdminConfig
    {
        return $this->config;
    }

    public function setConfig(AdminConfig $config): void
    {
        $this->configure($config);
        $this->config = $config;
    }

    /*********************************/
    /*         LIST Methods          */
    /*********************************/

    public function __index(): Response
    {
        $table = $this->createTable();
        $request = $this->container->get('request_stack')->getCurrentRequest();
        $filters = $this->createFilterForm($table);

        if ($this->isListDataRequest($request)) {
            return $this->listData($table, $filters);
        }

        return $this->render(
            $this->config->getTemplates()[Action::INDEX],
            [
                'config' => $this->config,
                'table' => $table,
                'pagination' => $this->paginate($table, $filters),
                'filters' => $filters->createView(),
                'set' => $request->query->get('set'),
                ...$this->config->getViewVariablesForAction(Action::INDEX),
            ]
        );
    }

    /**
     * JS rendered lists load their data (sorting, filtering, paging) from the index url, see ListBuilder.
     */
    protected function isListDataRequest(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            && in_array('application/json', $request->getAcceptableContentTypes(), true)
            && $this->container->has(ListBuilder::class)
            && $this->container->get(ListBuilder::class)->supports($this->config);
    }

    protected function listData(Table $table, ?FormInterface $filters): JsonResponse
    {
        $pagination = $this->paginate($table, $filters);

        if (!$pagination instanceof SlidingPaginationInterface) {
            throw new \LogicException('Serialized lists need the sliding pagination of KnpPaginatorBundle.');
        }

        $response = new JsonResponse($this->container->get(ListBuilder::class)->build(
            $this->config,
            $table,
            $pagination,
            $filters?->createView(),
        ));

        // the same url serves the html page, the browser must not reuse one for the other
        $response->setVary('X-Requested-With', false);

        return $response;
    }

    public function createTable(): Table
    {
        $tableFactory = $this->container->get(TableFactory::class);

        $table = $tableFactory->create($this->config);
        $table->setFilters($this->container->get('form.factory')->createNamedBuilder(
            false,
            $this->getConfig()->getFilterFormFqcn(),
            null,
            $this->getConfig()->getFilterFormOptions()
        ));

        $this->table($table);

        return $table;
    }

    protected function table(Table $table): void
    {
    }

    public function editFilterData(?array $data): array
    {
        return $data;
    }

    protected function createFilterForm(Table $table): ?FormInterface
    {
        if ($table->getFilters() === null) {
            return null;
        }

        $request = $this->container->get('request_stack')->getCurrentRequest();

        $filters = $table->getFilters()->getForm();

        // @deprecated `set`: Leave intact for BC
        if ($request->query->has('sets') || $request->query->has('set')) {
            $filters->setData(array_merge(...array_map(
                fn (FilterSet $set) => $set->getData(),
                $this->getAppliedFilterSets($table)
            )));
        } else {
            $filters->submit($this->editFilterData($request->query->all()));
        }

        return $filters;
    }

    /**
     * @return FilterSet[]
     */
    protected function getAppliedFilterSets(Table $table): array
    {
        $request = $this->container->get('request_stack')->getCurrentRequest();

        if ($request->query->has('sets')) {
            $sets = [];

            foreach ($request->query->all('sets') as $group => $key) {
                // stale bookmarks and saved views can point to sets that no longer exist
                $sets[] = is_string($key) ? $table->getFilterSet($key, (string) $group) : null;
            }

            return array_values(array_filter($sets));
        }

        if ($request->query->has('set')) {
            // @deprecated Leave intact for BC
            return array_values(array_filter([$table->getFilterSet($request->query->get('set'))]));
        }

        return [];
    }

    /**
     * Sort of the applied filter sets, directions by field.
     *
     * @return array<string, string>
     */
    protected function getFilterSetSort(Table $table): array
    {
        $sort = [];

        foreach ($this->getAppliedFilterSets($table) as $set) {
            $sort = $set->getSort() ?: $sort;
        }

        return $sort;
    }

    protected function paginate(Table $table, ?FormInterface $filters = null, array $options = []): PaginationInterface
    {
        $request = $this->container->get('request_stack')->getCurrentRequest();

        $qb = $this->createQueryBuilder($table);

        if ($filters !== null) {
            $this->container->get(Filters::class)->apply($qb, $filters);
        }

        $options = array_merge($options, $table->getPaginatorOptions());
        $sort = $this->getFilterSetSort($table);
        $fieldParameter = $options[PaginatorInterface::SORT_FIELD_PARAMETER_NAME] ?? 'sort';
        $directionParameter = $options[PaginatorInterface::SORT_DIRECTION_PARAMETER_NAME] ?? 'direction';

        // the paginator has one direction for all fields, the sort of the sets is added to the query instead
        if ($request->query->has($fieldParameter)) {
            $table->setSort(array_fill_keys(
                explode('+', $request->query->getString($fieldParameter)),
                strtolower($request->query->getString($directionParameter)) === 'asc' ? 'asc' : 'desc'
            ));
        } elseif ($sort !== []) {
            $table->setSort($sort);

            unset($options[PaginatorInterface::DEFAULT_SORT_FIELD_NAME], $options[PaginatorInterface::DEFAULT_SORT_DIRECTION]);

            $qb->resetDQLPart('orderBy');

            foreach ($sort as $field => $direction) {
                $qb->addOrderBy($field, $direction);
            }
        } elseif (isset($options[PaginatorInterface::DEFAULT_SORT_FIELD_NAME])) {
            $fields = $options[PaginatorInterface::DEFAULT_SORT_FIELD_NAME];

            $table->setSort(array_fill_keys(
                is_array($fields) ? $fields : explode('+', $fields),
                $options[PaginatorInterface::DEFAULT_SORT_DIRECTION] ?? 'asc'
            ));
        }

        return $this->container->get('knp_paginator')->paginate(
            $qb,
            $request->query->get('page', 1),
            $request->query->get('items', $table->getItemsPerPage()),
            $options
        );
    }

    protected function createQueryBuilder(Table $table): QueryBuilder
    {
        return $this->container->get('doctrine')->getManager()->getRepository($this->getEntityFqcn())
            ->createQueryBuilder($table->getQueryAlias());
    }

    /*********************************/
    /*     CREATE / EDIT Methods     */
    /*********************************/

    public function __create(): Response
    {
        $entity = $this->createEntity();

        if (true === $data = $this->upsert($entity)) {
            return $this->after(Action::CREATE, $entity);
        }

        return $this->render(
            $this->config->getTemplates()[Action::CREATE],
            [
                ...$data,
                'config' => $this->config,
                ...$this->config->getViewVariablesForAction(Action::CREATE),
            ]
        );
    }

    public function __edit(Request $request): Response
    {
        $id = $request->attributes->get('id');
        $em = $this->container->get('doctrine')->getManager();

        if (null === $entity = $em->find($this->getEntityFqcn(), $id)) {
            throw $this->createNotFoundException();
        }

        if (!$this->config->getAction(Action::EDIT)->isEnabledFor($entity)) {
            throw $this->createNotFoundException();
        }

        if (true === $data = $this->upsert($entity)) {
            return $this->after(Action::EDIT, $entity);
        }

        return $this->render(
            $this->config->getTemplates()[Action::EDIT],
            [
                ...$data,
                'config' => $this->config,
                ...$this->config->getViewVariablesForAction(Action::EDIT),
            ]
        );
    }

    protected function upsert($entity): array|bool
    {
        $request = $this->container->get('request_stack')->getCurrentRequest();

        $form = $this->createDataForm($entity);

        if ($request->isMethod(Request::METHOD_POST)) {
            $form->handleRequest($request);

            if ($form->isSubmitted() && $form->isValid()) {
                $this->save($entity, $form);

                return true;
            } else {
                $this->saveFailed($entity);
            }
        }

        return [
            'entity' => $entity,
            'form' => $form->createView(),
        ];
    }

    protected function createEntity(): object
    {
        $fqcn = $this->getEntityFqcn();

        return new $fqcn();
    }

    protected function save(object $entity, FormInterface $form): void
    {
        $em = $this->container->get('doctrine')->getManager();
        $em->persist($entity);
        $em->flush();
    }

    protected function saveFailed(object $entity): void
    {
        $this->addFlash('danger', $this->container->get('translator')->trans('flash.save.failure', [], 'padam87_admin'));
    }

    protected function createDataForm($entity): FormInterface
    {
        if ($this->getConfig()->getDataFormFqcn() === null) {
            throw new \LogicException('No data form specified');
        }

        return $this->createForm($this->getConfig()->getDataFormFqcn(), $entity, $this->getConfig()->getDataFormOptions());
    }

    /*********************************/
    /*         DELETE Method         */
    /*********************************/

    public function __delete(Request $request): Response
    {
        $id = $request->attributes->get('id');
        $em = $this->container->get('doctrine')->getManager();

        if (null === $entity = $em->find($this->getEntityFqcn(), $id)) {
            throw $this->createNotFoundException();
        }

        $success = $this->deleteEntity($id);

        return $this->after(Action::DELETE, $success ? null : $entity);
    }

    public function __batchDelete(Request $request): Response
    {
        $selected = $request->request->all('selected');

        foreach ($selected as $id) {
            try {
                $this->deleteEntity($id);
            } catch (NotFoundHttpException) {
                continue;
            }
        }

        return $this->after(Action::BATCH_DELETE);
    }

    protected function deleteEntity($id): bool
    {
        $em = $this->container->get('doctrine')->getManager();

        if (null === $entity = $em->find($this->getEntityFqcn(), $id)) {
            throw $this->createNotFoundException();
        }

        if (!$this->config->getAction(Action::DELETE)->isEnabledFor($entity)) {
            throw $this->createNotFoundException();
        }

        if (!$this->before(Action::DELETE, $entity)) {
            return false;
        }

        try {
            $em->remove($entity);
            $em->flush();
        } catch (ForeignKeyConstraintViolationException) {
            $this->addFlash(
                'danger',
                $this->container->get('translator')->trans(
                    'flash.delete.failure',
                    [
                        '%id%' => $id,
                        '%entity%' => $entity instanceof \Stringable ? (string) $entity : '',
                    ],
                    'padam87_admin'
                )
            );

            // the failed flush closed the entity manager, the next deletes (batch delete) need a new one
            $this->container->get('doctrine')->resetManager();

            return false;
        }

        return true;
    }

    protected function redirectToReferer(): RedirectResponse
    {
        $request = $this->container->get('request_stack')->getCurrentRequest();

        return $this->redirect($request->headers->get('referer'));
    }

    protected function before(string $action, $entity = null): bool
    {
        return true;
    }

    protected function after(string $action, $entity = null): Response
    {
        return $this->redirectToRoute($this->config->getRouteNameForAction(Action::INDEX));
    }
}
