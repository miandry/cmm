<?php

namespace Drupal\mz_clinic\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Statistiques : services vendus, produits vendus, fréquentation.
 */
class StatistiquesController extends ControllerBase
{

    /**
     * Rôles autorisés à consulter les statistiques.
     */
    const ALLOWED_ROLES = ['gerant', 'webmaster', 'administrator', 'admin'];

    /**
     * GET /api/clinic/statistiques/{type}?from=YYYY-MM-DD&to=YYYY-MM-DD
     */
    public function get(Request $request, string $type)
    {
        $token = $request->cookies->get('auth_token');
        $user = $token ? \Drupal::service('api.crud')->validateBearerToken($token) : NULL;
        if (!$user) {
            return new JsonResponse([
                'status' => 'error',
                'message' => 'Non authentifié. Veuillez vous connecter.',
            ], 401);
        }
        if (!array_intersect(self::ALLOWED_ROLES, $user->getRoles())) {
            return new JsonResponse([
                'status' => 'error',
                'message' => 'Accès refusé.',
            ], 403);
        }

        [$from, $to] = $this->getPeriod($request);

        switch ($type) {
            case 'services':
                $data = $this->ventesParElement('service', $from, $to);
                break;

            case 'produits':
                $data = $this->ventesParElement('article', $from, $to);
                break;

            default:
                $data = $this->frequentation($from, $to);
        }

        return new JsonResponse([
            'status' => TRUE,
            'type' => $type,
            'from' => $from,
            'to' => $to,
        ] + $data, 200);
    }

    /**
     * Période demandée, par défaut le mois en cours.
     */
    protected function getPeriod(Request $request): array
    {
        $valid = function ($value) {
            return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
        };
        $from = $request->query->get('from');
        $to = $request->query->get('to');
        if (!$valid($from)) {
            $from = date('Y-m-01');
        }
        if (!$valid($to)) {
            $to = date('Y-m-d');
        }
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        return [$from, $to];
    }

    /**
     * Quantités et montants vendus par service ou par produit.
     *
     * Une vente = une ligne (paragraphe) d'une commande payée dont la date
     * (field_date) est dans la période.
     */
    protected function ventesParElement(string $bundle, string $from, string $to): array
    {
        $db = \Drupal::database();
        $query = $db->select('node_field_data', 'c');
        $query->join('node__field_date', 'd', 'd.entity_id = c.nid AND d.deleted = 0');
        $query->join('node__field_status', 's', 's.entity_id = c.nid AND s.deleted = 0');
        $query->join('node__field_articles', 'l', 'l.entity_id = c.nid AND l.deleted = 0');
        $query->join('paragraph__field_article', 'pa', 'pa.entity_id = l.field_articles_target_id AND pa.deleted = 0');
        $query->join('node_field_data', 'e', 'e.nid = pa.field_article_target_id');
        $query->leftJoin('paragraph__field_quantite', 'pq', 'pq.entity_id = l.field_articles_target_id AND pq.deleted = 0');
        $query->leftJoin('paragraph__field_prix_unitaire', 'pp', 'pp.entity_id = l.field_articles_target_id AND pp.deleted = 0');
        $query->condition('c.type', 'commande')
            ->condition('s.field_status_value', 'payed')
            ->condition('d.field_date_value', [$from, $to], 'BETWEEN')
            ->condition('e.type', $bundle);
        $query->addField('e', 'nid', 'id');
        $query->addField('e', 'title', 'nom');
        $query->addExpression('SUM(COALESCE(pq.field_quantite_value, 1))', 'quantite');
        $query->addExpression('SUM(COALESCE(pq.field_quantite_value, 1) * COALESCE(pp.field_prix_unitaire_value, 0))', 'montant');
        $query->addExpression('COUNT(DISTINCT c.nid)', 'commandes');
        $query->groupBy('e.nid')->groupBy('e.title');
        $query->orderBy('montant', 'DESC');

        $rows = [];
        $total_quantite = 0;
        $total_montant = 0;
        foreach ($query->execute() as $row) {
            $rows[] = [
                'id' => (int) $row->id,
                'nom' => $row->nom,
                'quantite' => (float) $row->quantite,
                'montant' => (float) $row->montant,
                'commandes' => (int) $row->commandes,
            ];
            $total_quantite += (float) $row->quantite;
            $total_montant += (float) $row->montant;
        }

        return [
            'rows' => $rows,
            'totaux' => [
                'elements' => count($rows),
                'quantite' => $total_quantite,
                'montant' => $total_montant,
            ],
        ];
    }

    /**
     * Fréquentation par jour : passages en file d'attente, ventes payées
     * et clients distincts.
     */
    protected function frequentation(string $from, string $to): array
    {
        $db = \Drupal::database();
        $start = strtotime($from . ' 00:00:00');
        $end = strtotime($to . ' 23:59:59');

        // Passages en file d'attente (date de création, fuseau du site).
        $created = $db->select('node_field_data', 'f')
            ->fields('f', ['created'])
            ->condition('f.type', 'fil_d_attentes')
            ->condition('f.created', [$start, $end], 'BETWEEN')
            ->execute()
            ->fetchCol();
        $passages = [];
        foreach ($created as $timestamp) {
            $jour = date('Y-m-d', (int) $timestamp);
            $passages[$jour] = ($passages[$jour] ?? 0) + 1;
        }

        // Ventes payées et clients distincts (date de la commande).
        $query = $db->select('node_field_data', 'c');
        $query->join('node__field_date', 'd', 'd.entity_id = c.nid AND d.deleted = 0');
        $query->join('node__field_status', 's', 's.entity_id = c.nid AND s.deleted = 0');
        $query->leftJoin('node__field_client', 'cl', 'cl.entity_id = c.nid AND cl.deleted = 0');
        $query->condition('c.type', 'commande')
            ->condition('s.field_status_value', 'payed')
            ->condition('d.field_date_value', [$from, $to], 'BETWEEN');
        $query->addField('d', 'field_date_value', 'jour');
        $query->addExpression('COUNT(DISTINCT c.nid)', 'ventes');
        $query->addExpression('COUNT(DISTINCT cl.field_client_target_id)', 'clients');
        $query->groupBy('d.field_date_value');
        $ventes = $query->execute()->fetchAllAssoc('jour');

        // Clients distincts sur toute la période (pas la somme des jours).
        $query = $db->select('node_field_data', 'c');
        $query->join('node__field_date', 'd', 'd.entity_id = c.nid AND d.deleted = 0');
        $query->join('node__field_status', 's', 's.entity_id = c.nid AND s.deleted = 0');
        $query->join('node__field_client', 'cl', 'cl.entity_id = c.nid AND cl.deleted = 0');
        $query->condition('c.type', 'commande')
            ->condition('s.field_status_value', 'payed')
            ->condition('d.field_date_value', [$from, $to], 'BETWEEN');
        $query->addExpression('COUNT(DISTINCT cl.field_client_target_id)', 'nb');
        $clients_periode = (int) $query->execute()->fetchField();

        $rows = [];
        $totaux = ['passages' => 0, 'ventes' => 0, 'clients' => $clients_periode, 'jours' => 0];
        for ($day = $start; $day <= $end; $day = strtotime('+1 day', $day)) {
            $jour = date('Y-m-d', $day);
            $row = [
                'jour' => $jour,
                'passages' => (int) ($passages[$jour] ?? 0),
                'ventes' => (int) ($ventes[$jour]->ventes ?? 0),
                'clients' => (int) ($ventes[$jour]->clients ?? 0),
            ];
            $rows[] = $row;
            $totaux['passages'] += $row['passages'];
            $totaux['ventes'] += $row['ventes'];
            $totaux['jours']++;
        }

        return ['rows' => $rows, 'totaux' => $totaux];
    }

}
