<?php

namespace Drupal\mz_clinic\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Drupal\Core\Database\Database;

/**
 * Class ClinicController.
 */
class ClinicController extends ControllerBase
{
    /**
     * Save complete consultation with all related entities.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function saveConsultation(Request $request)
    {
        $method = $request->getMethod();

        if ($method == "POST") {
            // Récupérer le token depuis le cookie HTTP-Only
            $token = $request->cookies->get('auth_token');

            if (!$token) {
                return new JsonResponse([
                    'message' => 'Non authentifié. Veuillez vous connecter.',
                    'status' => 'error'
                ], 401);
            }

            $content = $request->getContent();

            if (!empty($content)) {
                $data = json_decode($content, TRUE);
                $crudService = \Drupal::service('api.crud');

                // Valider le token
                $user = $crudService->validateBearerToken($token);

                if ($user) {
                    try {
                        $results = [];

                        // 1. Créer/Mettre à jour la consultation
                        $consultationData = $data['consultation'] ?? [];
                        if (!empty($consultationData)) {
                            // Définir l'auteur automatiquement pour les nodes
                            if (!isset($consultationData['uid'])) {
                                $consultationData['uid'] = $user->id();
                            }

                            $entity_type = $consultationData["entity_type"] ?? 'node';
                            $bundle = $consultationData["bundle"] ?? 'consultations';

                            unset($consultationData["entity_type"]);
                            unset($consultationData["bundle"]);

                            $consultation = \Drupal::service('crud')->save($entity_type, $bundle, $consultationData);

                            if (is_object($consultation)) {
                                $consultationId = $consultation->id();
                                $results['consultation'] = [
                                    'id' => $consultationId,
                                    'status' => true
                                ];
                            } else {
                                throw new \Exception("Erreur lors de la sauvegarde de la consultation");
                            }
                        }

                        // 2. Mettre à jour le rendez-vous si fourni
                        if (!empty($data['appointment']) && !empty($consultationId)) {
                            $appointmentData = $data['appointment'];
                            $appointmentData['field_app_consultation'] = $consultationId;

                            $entity_type = $appointmentData["entity_type"] ?? 'node';
                            $bundle = $appointmentData["bundle"] ?? 'rendez_vous_medical';

                            unset($appointmentData["entity_type"]);
                            unset($appointmentData["bundle"]);

                            $appointment = \Drupal::service('crud')->save($entity_type, $bundle, $appointmentData);

                            if (is_object($appointment)) {
                                $results['appointment'] = [
                                    'id' => $appointment->id(),
                                    'status' => true
                                ];
                            }
                        }

                        // 3. Mettre à jour le patient si fourni
                        if (!empty($data['patient']) && !empty($consultationId)) {
                            $patientData = $data['patient'];
                            $patientData['field_consultation'] = $consultationId;

                            $entity_type = $patientData["entity_type"] ?? 'node';
                            $bundle = $patientData["bundle"] ?? 'client';

                            unset($patientData["entity_type"]);
                            unset($patientData["bundle"]);

                            $patient = \Drupal::service('crud')->save($entity_type, $bundle, $patientData);

                            if (is_object($patient)) {
                                $results['patient'] = [
                                    'id' => $patient->id(),
                                    'status' => true
                                ];
                            }
                        }

                        // 4. Créer la commande si fournie
                        if (!empty($data['order']) && !empty($consultationId)) {
                            $orderData = $data['order'];
                            $orderData['field_consultation_nid'] = $consultationId;

                            $entity_type = $orderData["entity_type"] ?? 'node';
                            $bundle = $orderData["bundle"] ?? 'commande';

                            unset($orderData["entity_type"]);
                            unset($orderData["bundle"]);

                            $order = \Drupal::service('crud')->save($entity_type, $bundle, $orderData);

                            if (is_object($order)) {
                                $orderId = $order->id();
                                $results['order'] = [
                                    'id' => $orderId,
                                    'status' => true
                                ];

                                // 4.5. Mettre à jour la consultation avec la référence à la commande
                                $consultationUpdateData = [
                                    'nid' => $consultationId,
                                    'field_commande_cons' => $orderId,
                                ];

                                \Drupal::service('crud')->save('node', 'consultations', $consultationUpdateData);

                                $results['consultation_update'] = [
                                    'id' => $consultationId,
                                    'field_commande_cons' => $orderId,
                                    'status' => true
                                ];

                                // 5. Créer la facture si fournie
                                if (!empty($data['invoice'])) {
                                    $invoiceData = $data['invoice'];
                                    $invoiceData['field_commande'] = $orderId;

                                    $entity_type = $invoiceData["entity_type"] ?? 'node';
                                    $bundle = $invoiceData["bundle"] ?? 'facture';

                                    unset($invoiceData["entity_type"]);
                                    unset($invoiceData["bundle"]);

                                    $invoice = \Drupal::service('crud')->save($entity_type, $bundle, $invoiceData);

                                    if (is_object($invoice)) {
                                        $invoiceId = $invoice->id();
                                        $results['invoice'] = [
                                            'id' => $invoiceId,
                                            'status' => true
                                        ];

                                        // 6. Mettre à jour la commande avec la facture
                                        $orderUpdateData = [
                                            'nid' => $orderId,
                                            'field_facture' => $invoiceId,
                                        ];

                                        \Drupal::service('crud')->save('node', 'commande', $orderUpdateData);

                                        $results['order_update'] = [
                                            'id' => $orderId,
                                            'status' => true
                                        ];
                                    }
                                }
                            }
                        }

                        // 7. Nettoyage des anciennes données en mode édition
                        if (!empty($data['cleanup']) && !empty($consultationId)) {
                            $cleanupData = $data['cleanup'];

                            // Supprimer ancienne commande si existe
                            if (!empty($cleanupData['old_order_id'])) {
                                \Drupal::service('crud')->delete('node', 'commande', $cleanupData['old_order_id']);
                                $results['cleanup']['old_order_deleted'] = true;
                            }

                            // Supprimer ancienne consultation si en mode édition
                            if (!empty($cleanupData['old_consultation_id']) && $cleanupData['old_consultation_id'] != $consultationId) {
                                \Drupal::service('crud')->delete('node', 'consultations', $cleanupData['old_consultation_id']);
                                $results['cleanup']['old_consultation_deleted'] = true;
                            }
                        }

                        return new JsonResponse([
                            'status' => true,
                            'message' => 'Consultation et entités associées sauvegardées avec succès',
                            'results' => $results,
                            'consultation_id' => $consultationId ?? null
                        ], 200);
                    } catch (\Exception $e) {
                        return new JsonResponse([
                            'status' => false,
                            'message' => 'Erreur lors de la sauvegarde: ' . $e->getMessage()
                        ], 500);
                    }
                } else {
                    // Token invalide, supprimer le cookie
                    $message = "Session expirée. Veuillez vous reconnecter.";
                    $response = new JsonResponse([
                        'message' => $message,
                        'status' => 'error'
                    ], 401);

                    $response->headers->clearCookie('auth_token', '/');
                    return $response;
                }
            } else {
                return new JsonResponse([
                    'message' => "Données non trouvées",
                    'status' => 'error'
                ], 400);
            }
        } else {
            return new JsonResponse([
                'message' => "Méthode non autorisée.",
                'status' => 'error'
            ], 405);
        }
    }

    /**
     * Cancel consultation with its related order.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function cancelConsultation(Request $request)
    {
        $method = $request->getMethod();

        if ($method == "POST") {
            // Récupérer le token depuis le cookie HTTP-Only
            $token = $request->cookies->get('auth_token');

            if (!$token) {
                return new JsonResponse([
                    'message' => 'Non authentifié. Veuillez vous connecter.',
                    'status' => 'error'
                ], 401);
            }

            $content = $request->getContent();

            if (!empty($content)) {
                $data = json_decode($content, TRUE);
                $crudService = \Drupal::service('api.crud');

                // Valider le token
                $user = $crudService->validateBearerToken($token);

                if ($user) {
                    try {
                        $results = [];

                        // 1. Annuler la consultation
                        $consultationId = $data['consultation_id'] ?? null;
                        if (!empty($consultationId)) {
                            $consultationData = [
                                'nid' => $consultationId,
                                'field_consultation_status' => 'cancelled'
                            ];

                            \Drupal::service('crud')->save('node', 'consultations', $consultationData);

                            $results['consultation'] = [
                                'id' => $consultationId,
                                'status' => 'cancelled',
                                'success' => true
                            ];
                        }

                        // 2. Annuler la commande associée si elle existe
                        if (!empty($data['order_id'])) {
                            $orderId = $data['order_id'];
                            $orderData = [
                                'nid' => $orderId,
                                'field_status' => 'cancel'
                            ];

                            \Drupal::service('crud')->save('node', 'commande', $orderData);

                            $results['order'] = [
                                'id' => $orderId,
                                'status' => 'cancel',
                                'success' => true
                            ];
                        }

                        return new JsonResponse([
                            'status' => true,
                            'message' => 'Consultation et commande annulées avec succès',
                            'results' => $results
                        ], 200);
                    } catch (\Exception $e) {
                        return new JsonResponse([
                            'status' => false,
                            'message' => 'Erreur lors de l\'annulation: ' . $e->getMessage()
                        ], 500);
                    }
                } else {
                    // Token invalide, supprimer le cookie
                    $message = "Session expirée. Veuillez vous reconnecter.";
                    $response = new JsonResponse([
                        'message' => $message,
                        'status' => 'error'
                    ], 401);

                    $response->headers->clearCookie('auth_token', '/');
                    return $response;
                }
            } else {
                return new JsonResponse([
                    'message' => "Données non trouvées",
                    'status' => 'error'
                ], 400);
            }
        } else {
            return new JsonResponse([
                'message' => "Méthode non autorisée.",
                'status' => 'error'
            ], 405);
        }
    }

    /**
     * Create order and invoice together in a single request.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function createOrderWithInvoice(Request $request)
    {
        $method = $request->getMethod();

        if ($method == "POST") {
            // Récupérer le token depuis le cookie HTTP-Only
            $token = $request->cookies->get('auth_token');

            if (!$token) {
                return new JsonResponse([
                    'message' => 'Non authentifié. Veuillez vous connecter.',
                    'status' => 'error'
                ], 401);
            }

            $content = $request->getContent();

            if (!empty($content)) {
                $data = json_decode($content, TRUE);
                $crudService = \Drupal::service('api.crud');

                // Valider le token
                $user = $crudService->validateBearerToken($token);

                if ($user) {
                    try {
                        $results = [];
                        // Démarrer une transaction DB pour éviter les créations partielles
                        $connection = Database::getConnection();
                        $transaction = $connection->startTransaction();

                        // 1. Créer la commande
                        $orderData = $data['order'] ?? [];
                        $order = null;
                        $orderId = null;

                        if (!empty($orderData)) {
                            $entity_type = $orderData["entity_type"] ?? 'node';
                            $bundle = $orderData["bundle"] ?? 'commande';

                            unset($orderData["entity_type"]);
                            unset($orderData["bundle"]);

                            $order = \Drupal::service('crud')->save($entity_type, $bundle, $orderData);

                            if (is_object($order)) {
                                $orderId = $order->id();
                                $results['order'] = [
                                    'id' => $orderId,
                                    'status' => true
                                ];
                            } else {
                                throw new \Exception("Erreur lors de la sauvegarde de la commande");
                            }
                        }

                        // 2. Créer un seul ticket de file d'attente pour une commande de services
                        if (!empty($order) && is_object($order) && (int) ($orderData['field_is_service'] ?? 0) === 1) {
                            $serviceItems = $orderData['field_articles'] ?? [];
                            $firstService = reset($serviceItems);
                            $serviceId = is_array($firstService['field_article'] ?? NULL)
                                ? ($firstService['field_article']['target_id'] ?? NULL)
                                : ($firstService['field_article'] ?? NULL);
                            if (empty($serviceId)) {
                                throw new \Exception("La commande de services ne contient aucun service");
                            }

                            $timezone = $user->getTimeZone()
                                ?: \Drupal::config('system.date')->get('timezone.default')
                                ?: date_default_timezone_get();
                            $ticketDate = new \DateTimeImmutable('now', new \DateTimeZone($timezone));
                            $ticketDateValue = $ticketDate
                                ->setTimezone(new \DateTimeZone('UTC'))
                                ->format('Y-m-d\\TH:i:s');

                            $ticket = \Drupal::service('crud')->save('node', 'fil_d_attentes', [
                                'title' => 'caisse-fil_d_attente-en-cours-' . $ticketDate->format('Y-m-d'),
                                'field_client' => $orderData['field_client'] ?? NULL,
                                'field_service' => $serviceId,
                                'field_commande_nid' => $orderId,
                                'field_date_ticket' => $ticketDateValue,
                                'field_status_fil' => 'pending',
                            ]);

                            if (!is_object($ticket)) {
                                throw new \Exception("Erreur lors de la création du ticket de file d'attente");
                            }

                            $ticketId = $ticket->id();
                            $ticket->setTitle('caisse-' . $ticketId . '-' . $ticketDate->format('Y-m-d'));
                            $ticket->save();

                            $results['ticket'] = [
                                'id' => $ticketId,
                                'service_id' => $serviceId,
                                'status' => 'pending',
                            ];
                        }

                        // 3. Créer les rapports de stock pour chaque article de la commande
                        if ((int) ($orderData['field_is_service'] ?? 0) === 0) {
                            try {
                                if (!empty($order) && is_object($order)) {
                                    $commande_parsed = \Drupal::service('entity_parser.manager')->node_parser($order);
                                    $articles = $commande_parsed['field_articles'] ?? [];
                                    if (!empty($articles)) {
                                        foreach ($articles as $article_ref) {
                                            // Récupérer le paragraphe détaillé
                                            $para = \Drupal::service('entity_parser.manager')->paragraph_parser($article_ref['id']);
                                            $article_entity = $para['field_article']['#object'] ?? NULL;
                                            $quantity = $para['field_quantite'] ?? 0;
                                            if ($article_entity && is_object($article_entity)) {
                                                $reportData = [
                                                    'entity_type' => 'node',
                                                    'bundle' => 'rapport_article_stock',
                                                    'title' => 'rapport-' . $orderId . '-' . $article_entity->id() . '-' . time(),
                                                    'field_article' => $article_entity->id(),
                                                    'field_date' => date('Y-m-d'),
                                                    'field_nombre_vendu' => $quantity,
                                                    'status' => $order->field_status->value == "payed" ? 1 : 0,
                                                    'field_commande_nid' => $orderId,
                                                ];

                                                $report = \Drupal::service('crud')->save('node', 'rapport_article_stock', $reportData);
                                                if (is_object($report)) {
                                                    $results['report'][] = [
                                                        'id' => $report->id(),
                                                        'status' => true,
                                                    ];
                                                }
                                            }
                                        }
                                    }
                                }
                            } catch (\Exception $e) {
                                // Propager l'exception pour rollback via la transaction
                                throw $e;
                            }
                        }


                        // 4. Créer la facture avec référence à la commande
                        $invoiceData = $data['invoice'] ?? [];
                        $invoice = null;
                        $invoiceId = null;

                        if (!empty($invoiceData) && !empty($orderId)) {
                            $invoiceData['field_commande'] = $orderId;

                            $entity_type = $invoiceData["entity_type"] ?? 'node';
                            $bundle = $invoiceData["bundle"] ?? 'facture';

                            unset($invoiceData["entity_type"]);
                            unset($invoiceData["bundle"]);

                            $invoice = \Drupal::service('crud')->save($entity_type, $bundle, $invoiceData);

                            if (is_object($invoice)) {
                                $invoiceId = $invoice->id();
                                $results['invoice'] = [
                                    'id' => $invoiceId,
                                    'status' => true
                                ];
                            } else {
                                throw new \Exception("Erreur lors de la sauvegarde de la facture");
                            }
                        }

                        // 5. Mettre à jour la commande avec la référence à la facture
                        if (!empty($orderId) && !empty($invoiceId)) {
                            $orderUpdateData = [
                                'nid' => $orderId,
                                'field_facture' => $invoiceId,
                            ];

                            \Drupal::service('crud')->save('node', 'commande', $orderUpdateData);

                            $results['order_update'] = [
                                'id' => $orderId,
                                'field_facture' => $invoiceId,
                                'status' => true
                            ];
                        }

                        return new JsonResponse([
                            'status' => true,
                            'message' => 'Commande et facture créées avec succès',
                            'results' => $results,
                            'order_id' => $orderId,
                            'invoice_id' => $invoiceId
                        ], 200);
                    } catch (\Exception $e) {
                        return new JsonResponse([
                            'status' => false,
                            'message' => 'Erreur lors de la création: ' . $e->getMessage()
                        ], 500);
                    }
                } else {
                    // Token invalide, supprimer le cookie
                    $response = new JsonResponse([
                        'message' => 'Session expirée. Veuillez vous reconnecter.',
                        'status' => 'error'
                    ], 401);

                    $response->headers->clearCookie('auth_token', '/');
                    return $response;
                }
            } else {
                return new JsonResponse([
                    'message' => "Données non trouvées",
                    'status' => 'error'
                ], 400);
            }
        } else {
            return new JsonResponse([
                'message' => "Méthode non autorisée.",
                'status' => 'error'
            ], 405);
        }
    }

    /**
     * Returns invoice header settings for printed invoices.
     */
    public function getInvoiceHeader(Request $request)
    {
        $user = $this->authenticateApiUser($request);
        if (!$user) {
            return $this->unauthorizedResponse();
        }

        return new JsonResponse([
            'status' => TRUE,
            'data' => $this->getInvoiceHeaderData(),
        ], 200);
    }

    /**
     * Saves invoice header settings (Gérant / admin only).
     */
    public function saveInvoiceHeader(Request $request)
    {
        if ($request->getMethod() !== 'POST') {
            return new JsonResponse([
                'message' => 'Méthode non autorisée.',
                'status' => 'error',
            ], 405);
        }

        $user = $this->authenticateApiUser($request);
        if (!$user) {
            return $this->unauthorizedResponse();
        }

        if (!$this->canManageInvoiceHeader($user)) {
            return new JsonResponse([
                'message' => 'Accès refusé. Rôle Gérant ou administrateur requis.',
                'status' => 'error',
            ], 403);
        }

        $content = $request->getContent();
        if (empty($content)) {
            return new JsonResponse([
                'message' => 'Données non trouvées',
                'status' => 'error',
            ], 400);
        }

        $data = json_decode($content, TRUE);
        if (!is_array($data)) {
            return new JsonResponse([
                'message' => 'Format JSON invalide',
                'status' => 'error',
            ], 400);
        }

        $editable = ['ville', 'nom', 'titre', 'centre', 'adresse', 'contact', 'immat'];
        $config = \Drupal::configFactory()->getEditable('mz_clinic.invoice_header');

        foreach ($editable as $key) {
            if (array_key_exists($key, $data)) {
                $config->set($key, trim((string) $data[$key]));
            }
        }

        $config->save();

        return new JsonResponse([
            'status' => TRUE,
            'message' => 'En-tête de facture enregistré.',
            'data' => $this->getInvoiceHeaderData(),
        ], 200);
    }

    /**
     * Returns stock pricing margins (% added to the purchase price).
     */
    public function getStockPricing(Request $request)
    {
        $user = $this->authenticateApiUser($request);
        if (!$user) {
            return $this->unauthorizedResponse();
        }

        return new JsonResponse([
            'status' => TRUE,
            'data' => $this->getStockPricingData(),
        ], 200);
    }

    /**
     * Saves stock pricing margins (Gérant / admin only).
     */
    public function saveStockPricing(Request $request)
    {
        $user = $this->authenticateApiUser($request);
        if (!$user) {
            return $this->unauthorizedResponse();
        }

        if (!$this->canManageInvoiceHeader($user)) {
            return new JsonResponse([
                'message' => 'Accès refusé. Rôle Gérant ou administrateur requis.',
                'status' => 'error',
            ], 403);
        }

        $data = json_decode((string) $request->getContent(), TRUE);
        if (!is_array($data)) {
            return new JsonResponse([
                'message' => 'Format JSON invalide',
                'status' => 'error',
            ], 400);
        }

        $config = \Drupal::configFactory()->getEditable('mz_clinic.stock_pricing');
        foreach (['marge_interne', 'marge_externe'] as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            if (!is_numeric($data[$key]) || (float) $data[$key] < 0) {
                return new JsonResponse([
                    'message' => 'Les pourcentages doivent être des nombres positifs.',
                    'status' => 'error',
                ], 400);
            }
            $config->set($key, (float) $data[$key]);
        }
        $config->save();

        return new JsonResponse([
            'status' => TRUE,
            'message' => 'Pourcentages de prix enregistrés.',
            'data' => $this->getStockPricingData(),
        ], 200);
    }

    /**
     * Stock pricing margins merged with defaults (interne 50%, externe 35%).
     */
    protected function getStockPricingData(): array
    {
        $defaults = ['marge_interne' => 50, 'marge_externe' => 35];
        $config = $this->config('mz_clinic.stock_pricing');
        $data = [];
        foreach ($defaults as $key => $default) {
            $value = $config->get($key);
            $data[$key] = is_numeric($value) ? (float) $value : $default;
        }
        return $data;
    }

    /**
     * Returns menu visibility settings.
     */
    public function getMenuSettings(Request $request)
    {
        $user = $this->authenticateApiUser($request);
        if (!$user) {
            return $this->unauthorizedResponse();
        }

        return new JsonResponse([
            'status' => TRUE,
            'items' => $this->getMenuSettingsItems(),
            'disabled' => $this->getDisabledMenuKeys(),
        ], 200);
    }

    /**
     * Saves menu visibility settings (Gérant / admin only).
     */
    public function saveMenuSettings(Request $request)
    {
        if ($request->getMethod() !== 'POST') {
            return new JsonResponse([
                'message' => 'Méthode non autorisée.',
                'status' => 'error',
            ], 405);
        }

        $user = $this->authenticateApiUser($request);
        if (!$user) {
            return $this->unauthorizedResponse();
        }

        if (!$this->canManageInvoiceHeader($user)) {
            return new JsonResponse([
                'message' => 'Accès refusé. Rôle Gérant ou administrateur requis.',
                'status' => 'error',
            ], 403);
        }

        $content = $request->getContent();
        if (empty($content)) {
            return new JsonResponse([
                'message' => 'Données non trouvées',
                'status' => 'error',
            ], 400);
        }

        $data = json_decode($content, TRUE);
        if (!is_array($data) || !isset($data['disabled']) || !is_array($data['disabled'])) {
            return new JsonResponse([
                'message' => 'Format JSON invalide. Attendu: { disabled: [] }',
                'status' => 'error',
            ], 400);
        }

        $registry = array_keys($this->getMenuRegistry());
        $disabled = array_values(array_unique(array_filter(array_map('strval', $data['disabled']), function ($key) use ($registry) {
            return in_array($key, $registry, TRUE);
        })));

        \Drupal::configFactory()->getEditable('mz_clinic.menu_settings')
            ->set('disabled', $disabled)
            ->save();

        return new JsonResponse([
            'status' => TRUE,
            'message' => 'Configuration du menu enregistrée.',
            'items' => $this->getMenuSettingsItems(),
            'disabled' => $disabled,
        ], 200);
    }

    /**
     * Menu registry with labels for the settings UI.
     */
    protected function getMenuRegistry(): array
    {
        return [
            'acceuil' => 'Accueil',
            'caisses' => 'Caisses',
            'ventes_commandes' => 'Ventes > Commandes',
            'ventes_factures' => 'Ventes > Factures',
            'medecine_rendez_vous' => 'Médecine > Rendez-vous',
            'medecine_consultations' => 'Médecine > Consultations',
            'patients' => 'Patients',
            'stocks' => 'Stocks',
            'articles' => 'Produits',
            'statistiques' => 'Statistiques',
            'statistiques_services' => 'Statistiques > Par service vendu',
            'statistiques_produits' => 'Statistiques > Par produit vendu',
            'statistiques_frequentation' => 'Statistiques > Fréquentation',
        ];
    }

    /**
     * Returns disabled menu keys from config.
     */
    protected function getDisabledMenuKeys(): array
    {
        $disabled = $this->config('mz_clinic.menu_settings')->get('disabled') ?? [];
        return is_array($disabled) ? array_values($disabled) : [];
    }

    /**
     * Returns menu items with enabled state for the settings UI.
     */
    protected function getMenuSettingsItems(): array
    {
        $disabled = $this->getDisabledMenuKeys();
        $items = [];

        foreach ($this->getMenuRegistry() as $key => $label) {
            $items[] = [
                'key' => $key,
                'label' => $label,
                'enabled' => !in_array($key, $disabled, TRUE),
            ];
        }

        return $items;
    }

    /**
     * Returns dashboard widget visibility settings.
     */
    public function getDashboardSettings(Request $request)
    {
        $user = $this->authenticateApiUser($request);
        if (!$user) {
            return $this->unauthorizedResponse();
        }

        return new JsonResponse([
            'status' => TRUE,
            'items' => $this->getDashboardSettingsItems(),
            'disabled' => $this->getDisabledDashboardKeys(),
        ], 200);
    }

    /**
     * Saves dashboard widget visibility settings (Gérant / admin only).
     */
    public function saveDashboardSettings(Request $request)
    {
        if ($request->getMethod() !== 'POST') {
            return new JsonResponse([
                'message' => 'Méthode non autorisée.',
                'status' => 'error',
            ], 405);
        }

        $user = $this->authenticateApiUser($request);
        if (!$user) {
            return $this->unauthorizedResponse();
        }

        if (!$this->canManageInvoiceHeader($user)) {
            return new JsonResponse([
                'message' => 'Accès refusé. Rôle Gérant ou administrateur requis.',
                'status' => 'error',
            ], 403);
        }

        $content = $request->getContent();
        if (empty($content)) {
            return new JsonResponse([
                'message' => 'Données non trouvées',
                'status' => 'error',
            ], 400);
        }

        $data = json_decode($content, TRUE);
        if (!is_array($data) || !isset($data['disabled']) || !is_array($data['disabled'])) {
            return new JsonResponse([
                'message' => 'Format JSON invalide. Attendu: { disabled: [] }',
                'status' => 'error',
            ], 400);
        }

        $registry = array_keys($this->getDashboardRegistry());
        $disabled = array_values(array_unique(array_filter(array_map('strval', $data['disabled']), function ($key) use ($registry) {
            return in_array($key, $registry, TRUE);
        })));

        \Drupal::configFactory()->getEditable('mz_clinic.dashboard_settings')
            ->set('disabled', $disabled)
            ->save();

        return new JsonResponse([
            'status' => TRUE,
            'message' => 'Configuration du tableau de bord enregistrée.',
            'items' => $this->getDashboardSettingsItems(),
            'disabled' => $disabled,
        ], 200);
    }

    /**
     * Dashboard widget registry with labels for the settings UI.
     */
    protected function getDashboardRegistry(): array
    {
        return [
            'stat_consultations' => 'Carte Consultations',
            'stat_sales' => 'Carte Ventes',
            'stat_patients' => 'Carte Patients',
            'stat_low_stock' => 'Carte Stock bas',
            'chart_sales' => 'Graphique Évolution des ventes',
            'chart_consultations' => 'Graphique Consultations récentes',
            'table_low_stock' => 'Tableau Stocks critiques',
            'table_recent_consultations' => 'Tableau Consultations récentes',
        ];
    }

    /**
     * Returns disabled dashboard widget keys from config.
     */
    protected function getDisabledDashboardKeys(): array
    {
        $disabled = $this->config('mz_clinic.dashboard_settings')->get('disabled') ?? [];
        return is_array($disabled) ? array_values($disabled) : [];
    }

    /**
     * Returns dashboard widgets with enabled state for the settings UI.
     */
    protected function getDashboardSettingsItems(): array
    {
        $disabled = $this->getDisabledDashboardKeys();
        $items = [];

        foreach ($this->getDashboardRegistry() as $key => $label) {
            $items[] = [
                'key' => $key,
                'label' => $label,
                'enabled' => !in_array($key, $disabled, TRUE),
            ];
        }

        return $items;
    }

    /**
     * Authenticates the current API request via auth_token cookie.
     */
    protected function authenticateApiUser(Request $request)
    {
        $token = $request->cookies->get('auth_token');
        if (!$token) {
            return NULL;
        }

        return \Drupal::service('api.crud')->validateBearerToken($token);
    }

    /**
     * Checks if user can edit invoice header settings.
     */
    protected function canManageInvoiceHeader($user): bool
    {
        $allowed_roles = ['gerant', 'administrator', 'admin'];
        return (bool) array_intersect($allowed_roles, $user->getRoles());
    }

    /**
     * Default invoice header values.
     */
    protected function getDefaultInvoiceHeader(): array
    {
        return [
            'ville' => 'Antananarivo',
            'nom' => 'Pharmacie / Centre Médical Test Santé',
            'titre' => 'Facturation et Paiements',
            'centre' => 'VENTE PHARMACEUTIQUE',
            'adresse' => "45 Avenue de l'Indépendance",
            'contact' => '032 12 345 67 – 034 98 765 43',
            'immat' => 'NIF: 12345 678 90 / STAT: 98765 43 2024 0 00001',
        ];
    }

    /**
     * Merges stored config with defaults.
     */
    protected function getInvoiceHeaderData(): array
    {
        $defaults = $this->getDefaultInvoiceHeader();
        $config = $this->config('mz_clinic.invoice_header');
        $data = [];

        foreach ($defaults as $key => $default) {
            $value = $config->get($key);
            $data[$key] = ($value !== NULL && $value !== '') ? $value : $default;
        }

        return $data;
    }

    /**
     * Builds a 401 JSON response and clears invalid cookie.
     */
    protected function unauthorizedResponse(): JsonResponse
    {
        $response = new JsonResponse([
            'message' => 'Non authentifié. Veuillez vous connecter.',
            'status' => 'error',
        ], 401);

        $response->headers->clearCookie('auth_token', '/');
        return $response;
    }
}
