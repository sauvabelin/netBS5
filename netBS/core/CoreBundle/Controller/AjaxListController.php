<?php

namespace NetBS\CoreBundle\Controller;

use NetBS\CoreBundle\ListModel\AjaxModel;
use NetBS\ListBundle\Model\SnapshotTable;
use NetBS\ListBundle\Service\ListEngine;
use NetBS\ListBundle\Service\ListManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

class AjaxListController extends AbstractController
{
    #[Route('/ajax-list/html/{listId}', name: 'netbs.core.ajax_list_html')]
    public function htmlAction($listId, Request $request, ListManager $listManager, ListEngine $engine): Response {

        $model = $this->requireAjaxModel($listManager, $listId);

        $query   = $request->query;
        $page    = intval($query->get('page'));
        $amount  = intval($query->get('amount') ?: 10);
        $search  = $query->get('search') ?: null;
        $tableId = $query->get('tableId') ?: 'list';
        $params  = $this->decodeParams($query->get('params'));

        foreach ($params as $key => $value) {
            $model->setParameter($key, $value);
        }
        $model->_setAjaxParams($page, $amount, $search);

        $totalItems = $model->countFilteredItems();
        $snapshot   = $engine->generateSnaphot($model);
        $rows       = $this->buildRowsWithIds($snapshot, $model);

        return $this->render('@NetBSCore/renderer/ajax.frame.twig', [
            'rows' => $rows,
            'headers' => $snapshot->getHeaders(),
            'tableId' => $tableId,
            'page' => $page,
            'amount' => $amount,
            'search' => $search ?? '',
            'totalItems' => $totalItems,
            'allIds' => $model->retrieveAllIds(),
            'listId' => $listId,
            'params' => $params,
            'hasSearch' => count($model->searchTerms()) > 0,
        ]);
    }

    private function requireAjaxModel(ListManager $listManager, string $listId): AjaxModel {
        $model = $listManager->getModelByAlias($listId);
        if (!$model instanceof AjaxModel) {
            throw new \Exception("Model $listId must extend the AjaxModel class");
        }
        $this->denyAccessUnlessGranted($model->getRequiredRole());
        return $model;
    }

    private function decodeParams(?string $json): array {
        return $json ? (json_decode($json, true) ?: []) : [];
    }

    /**
     * Pair each snapshot row with its backing element id: [['id' => ..., 'cells' => [...]], ...].
     */
    private function buildRowsWithIds(SnapshotTable $snapshot, AjaxModel $model): array {
        $elements = $model->getElements();
        $data     = $snapshot->getData();

        $rows = [];
        for ($i = 0, $n = count($data); $i < $n; $i++) {
            $rows[] = [
                'id'    => $elements[$i]->getId(),
                'cells' => $data[$i],
            ];
        }
        return $rows;
    }
}
