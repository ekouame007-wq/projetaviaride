<?php
declare(strict_types=1);

namespace AvivaRide\Controllers;

use AvivaRide\Config\Database;
use AvivaRide\Core\AppException;
use AvivaRide\Core\AuthMiddleware;
use AvivaRide\Core\Request;
use AvivaRide\Core\Response;
use AvivaRide\Services\CommandeService;
use AvivaRide\Services\PaiementService;

final class CommandeController
{
    public static function create(Request $request): void
    {
        $client = AuthMiddleware::requireRole($request, ['CLIENT']);
        $pdo = Database::getConnection();
        $order = CommandeService::createOrder($pdo, $client, $request->getBody());
        Response::success($order, 201);
    }

    public static function list(Request $request): void
    {
        $client = AuthMiddleware::requireRole($request, ['CLIENT']);
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT c.id_commande, c.reference, c.statut_commande, c.sous_total, c.frais_livraison,
                    c.montant_total, c.adresse_livraison, c.creneau_debut, c.creneau_fin,
                    c.mode_paiement, c.date_commande,
                    z.commune,
                    p.statut_paiement, p.operateur, p.reference_operateur,
                    l.statut_livraison, l.date_remise_reelle,
                    (SELECT COUNT(*) FROM ligne_commande lc WHERE lc.id_commande = c.id_commande) AS nb_lignes
             FROM commande c
             INNER JOIN zone_livraison z ON z.id_zone = c.id_zone
             LEFT JOIN paiement p ON p.id_commande = c.id_commande
             LEFT JOIN livraison l ON l.id_commande = c.id_commande
             WHERE c.id_client = :id_client
             ORDER BY c.date_commande DESC, c.id_commande DESC'
        );
        $stmt->execute([':id_client' => (int)$client['id_utilisateur']]);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['id_commande'] = (int)$row['id_commande'];
            $row['sous_total'] = (float)$row['sous_total'];
            $row['frais_livraison'] = (float)$row['frais_livraison'];
            $row['montant_total'] = (float)$row['montant_total'];
            $row['nb_lignes'] = (int)$row['nb_lignes'];
        }
        unset($row);

        Response::success($rows);
    }

    public static function show(Request $request, array $params): void
    {
        $client = AuthMiddleware::requireRole($request, ['CLIENT']);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            throw new AppException('INVALID_ID', 'Identifiant de commande invalide.', 400);
        }

        $pdo = Database::getConnection();
        $details = CommandeService::getOrderDetails($pdo, $id, (int)$client['id_utilisateur']);
        Response::success($details);
    }

    public static function payer(Request $request, array $params): void
    {
        $client = AuthMiddleware::requireRole($request, ['CLIENT']);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            throw new AppException('INVALID_ID', 'Identifiant de commande invalide.', 400);
        }

        $operateur = (string)$request->input('operateur', '');
        $pdo = Database::getConnection();
        $result = PaiementService::processPayment($pdo, $id, (int)$client['id_utilisateur'], $operateur);
        Response::success($result);
    }

    public static function annuler(Request $request, array $params): void
    {
        $client = AuthMiddleware::requireRole($request, ['CLIENT']);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            throw new AppException('INVALID_ID', 'Identifiant de commande invalide.', 400);
        }

        $pdo = Database::getConnection();
        $order = CommandeService::cancelOrder($pdo, $id, $client);
        Response::success($order);
    }
}
