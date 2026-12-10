<?php
declare(strict_types=1);

namespace AvivaRide\Controllers;

use Throwable;
use AvivaRide\Config\Database;
use AvivaRide\Core\AppException;
use AvivaRide\Core\AuthMiddleware;
use AvivaRide\Core\Request;
use AvivaRide\Core\Response;
use AvivaRide\Services\OtpService;

final class LivreurController
{
    public static function listCourses(Request $request): void
    {
        $livreur = AuthMiddleware::requireRole($request, ['LIVREUR']);
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT l.id_livraison, l.statut_livraison, l.otp_tentatives, l.date_affectation,
                    l.date_remise_reelle, l.latitude, l.longitude,
                    c.id_commande, c.reference, c.statut_commande, c.montant_total,
                    c.adresse_livraison, c.creneau_debut, c.creneau_fin, c.mode_paiement,
                    z.commune,
                    u.nom_complet AS client_nom, u.telephone AS client_telephone,
                    p.statut_paiement
             FROM livraison l
             INNER JOIN commande c ON c.id_commande = l.id_commande
             INNER JOIN zone_livraison z ON z.id_zone = c.id_zone
             INNER JOIN utilisateur u ON u.id_utilisateur = c.id_client
             INNER JOIN paiement p ON p.id_commande = c.id_commande
             WHERE l.id_livreur = :id_livreur
               AND c.statut_commande != "ANNULEE"
             ORDER BY z.commune ASC, c.creneau_debut ASC, l.id_livraison ASC'
        );
        $stmt->execute([':id_livreur' => (int)$livreur['id_utilisateur']]);
        $courses = $stmt->fetchAll();

        $stmtLines = $pdo->prepare(
            'SELECT lc.quantite, lc.preparation_choisie, pr.designation, pr.unite_vente
             FROM ligne_commande lc
             INNER JOIN produit pr ON pr.id_produit = lc.id_produit
             WHERE lc.id_commande = :id_commande'
        );

        foreach ($courses as &$course) {
            $course['id_livraison'] = (int)$course['id_livraison'];
            $course['id_commande'] = (int)$course['id_commande'];
            $course['otp_tentatives'] = (int)$course['otp_tentatives'];
            $course['montant_total'] = (float)$course['montant_total'];
            $course['montant_a_encaisser'] = ($course['mode_paiement'] === 'A_LA_LIVRAISON' && $course['statut_paiement'] === 'EN_ATTENTE')
                ? $course['montant_total']
                : 0.0;

            $stmtLines->execute([':id_commande' => $course['id_commande']]);
            $course['lignes'] = $stmtLines->fetchAll();
        }
        unset($course);

        Response::success($courses);
    }

    public static function demarrer(Request $request, array $params): void
    {
        $livreur = AuthMiddleware::requireRole($request, ['LIVREUR']);
        $idLivraison = (int)($params['id'] ?? 0);
        if ($idLivraison <= 0) {
            throw new AppException('INVALID_ID', 'Identifiant de course invalide.', 400);
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT l.id_livraison, l.id_livreur, l.statut_livraison, l.id_commande,
                        c.statut_commande, c.reference
                 FROM livraison l
                 INNER JOIN commande c ON c.id_commande = l.id_commande
                 WHERE l.id_livraison = :id
                 FOR UPDATE'
            );
            $stmt->execute([':id' => $idLivraison]);
            $row = $stmt->fetch();

            if (!$row) {
                throw new AppException('DELIVERY_NOT_FOUND', 'Course introuvable.', 404);
            }
            if ((int)$row['id_livreur'] !== (int)$livreur['id_utilisateur']) {
                throw new AppException('FORBIDDEN', 'Cette course ne vous est pas affectée.', 403);
            }
            // Règle 2.3 : Une course ne démarre que si la commande est prête.
            if ($row['statut_commande'] !== 'PRETE') {
                throw new AppException(
                    'ORDER_NOT_READY',
                    'La course ne peut démarrer que lorsque la commande est au statut PRETE.',
                    409,
                    ['statut_actuel' => $row['statut_commande']]
                );
            }

            $pdo->prepare('UPDATE commande SET statut_commande = "EN_ROUTE" WHERE id_commande = :id')
                ->execute([':id' => (int)$row['id_commande']]);
            $pdo->prepare('UPDATE livraison SET statut_livraison = "EN_ROUTE" WHERE id_livraison = :id')
                ->execute([':id' => $idLivraison]);
            $pdo->prepare(
                'INSERT INTO commande_historique (ancien_statut, nouveau_statut, id_commande, id_acteur)
                 VALUES ("PRETE", "EN_ROUTE", :id_commande, :id_acteur)'
            )->execute([
                ':id_commande' => (int)$row['id_commande'],
                ':id_acteur'   => (int)$livreur['id_utilisateur'],
            ]);

            $pdo->commit();

            Response::success([
                'id_livraison'     => $idLivraison,
                'id_commande'      => (int)$row['id_commande'],
                'reference'        => $row['reference'],
                'statut_commande'  => 'EN_ROUTE',
                'statut_livraison' => 'EN_ROUTE',
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function valider(Request $request, array $params): void
    {
        $livreur = AuthMiddleware::requireRole($request, ['LIVREUR']);
        $idLivraison = (int)($params['id'] ?? 0);
        if ($idLivraison <= 0) {
            throw new AppException('INVALID_ID', 'Identifiant de course invalide.', 400);
        }

        $otp = trim((string)$request->input('otp', ''));
        $lat = $request->input('latitude', null);
        $lng = $request->input('longitude', null);
        $latitude = ($lat !== null && $lat !== '' && is_numeric($lat)) ? (float)$lat : null;
        $longitude = ($lng !== null && $lng !== '' && is_numeric($lng)) ? (float)$lng : null;

        if (!preg_match('/^\d{6}$/', $otp)) {
            throw new AppException('VALIDATION_ERROR', 'Le code OTP doit contenir exactement 6 chiffres.', 422);
        }

        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT l.id_livraison, l.id_livreur, l.otp_hash, l.otp_tentatives, l.statut_livraison,
                        l.id_commande,
                        c.statut_commande, c.reference, c.mode_paiement, c.montant_total,
                        p.id_paiement, p.statut_paiement
                 FROM livraison l
                 INNER JOIN commande c ON c.id_commande = l.id_commande
                 INNER JOIN paiement p ON p.id_commande = c.id_commande
                 WHERE l.id_livraison = :id
                 FOR UPDATE'
            );
            $stmt->execute([':id' => $idLivraison]);
            $row = $stmt->fetch();

            if (!$row) {
                throw new AppException('DELIVERY_NOT_FOUND', 'Course introuvable.', 404);
            }
            if ((int)$row['id_livreur'] !== (int)$livreur['id_utilisateur']) {
                throw new AppException('FORBIDDEN', 'Cette course ne vous est pas affectée.', 403);
            }
            if ($row['statut_livraison'] === 'BLOQUEE' || (int)$row['otp_tentatives'] >= OtpService::MAX_ATTEMPTS) {
                throw new AppException(
                    'OTP_LOCKED',
                    'Remise bloquée après 5 essais OTP erronés. Contactez l\'administrateur.',
                    423
                );
            }
            if ($row['statut_commande'] !== 'EN_ROUTE') {
                throw new AppException(
                    'DELIVERY_NOT_STARTED',
                    'La course doit être démarrée (EN_ROUTE) avant la saisie de l\'OTP.',
                    409,
                    ['statut_actuel' => $row['statut_commande']]
                );
            }

            if (!OtpService::verifyCode($otp, (string)$row['otp_hash'])) {
                $newAttempts = (int)$row['otp_tentatives'] + 1;
                $isLocked = $newAttempts >= OtpService::MAX_ATTEMPTS;
                $newStatutLiv = $isLocked ? 'BLOQUEE' : $row['statut_livraison'];

                $pdo->prepare(
                    'UPDATE livraison
                     SET otp_tentatives = :tentatives, statut_livraison = :statut
                     WHERE id_livraison = :id'
                )->execute([
                    ':tentatives' => $newAttempts,
                    ':statut'     => $newStatutLiv,
                    ':id'         => $idLivraison,
                ]);
                $pdo->commit();

                if ($isLocked) {
                    throw new AppException(
                        'OTP_LOCKED',
                        'Code OTP invalide. 5 essais atteints : remise bloquée.',
                        423,
                        ['tentatives' => $newAttempts, 'restantes' => 0]
                    );
                }

                throw new AppException(
                    'INVALID_OTP',
                    sprintf('Code OTP incorrect. Il reste %d essai(s).', OtpService::MAX_ATTEMPTS - $newAttempts),
                    422,
                    ['tentatives' => $newAttempts, 'restantes' => OtpService::MAX_ATTEMPTS - $newAttempts]
                );
            }

            // OTP exact : clôture de la livraison (RG8)
            $pdo->prepare(
                'UPDATE livraison
                 SET statut_livraison = "LIVREE",
                     date_remise_reelle = NOW(),
                     latitude = :lat,
                     longitude = :lng
                 WHERE id_livraison = :id'
            )->execute([
                ':lat' => $latitude,
                ':lng' => $longitude,
                ':id'  => $idLivraison,
            ]);

            $pdo->prepare('UPDATE commande SET statut_commande = "LIVREE" WHERE id_commande = :id')
                ->execute([':id' => (int)$row['id_commande']]);

            $pdo->prepare(
                'INSERT INTO commande_historique (ancien_statut, nouveau_statut, id_commande, id_acteur)
                 VALUES ("EN_ROUTE", "LIVREE", :id_commande, :id_acteur)'
            )->execute([
                ':id_commande' => (int)$row['id_commande'],
                ':id_acteur'   => (int)$livreur['id_utilisateur'],
            ]);

            // RG9 : encaissement du paiement à la livraison au moment de la validation OTP
            $paiementEncaisse = false;
            if ($row['mode_paiement'] === 'A_LA_LIVRAISON' && $row['statut_paiement'] === 'EN_ATTENTE') {
                $pdo->prepare(
                    'UPDATE paiement
                     SET operateur = "CASH",
                         reference_operateur = :ref,
                         statut_paiement = "PAYE",
                         date_paiement = NOW()
                     WHERE id_paiement = :id_paiement'
                )->execute([
                    ':ref'         => 'CASH-' . $row['reference'],
                    ':id_paiement' => (int)$row['id_paiement'],
                ]);
                $paiementEncaisse = true;
            }

            $pdo->commit();

            Response::success([
                'id_livraison'      => $idLivraison,
                'id_commande'       => (int)$row['id_commande'],
                'reference'         => $row['reference'],
                'statut_commande'   => 'LIVREE',
                'statut_livraison'  => 'LIVREE',
                'paiement_encaisse' => $paiementEncaisse,
                'montant_encaisse'  => $paiementEncaisse ? (float)$row['montant_total'] : 0.0,
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
