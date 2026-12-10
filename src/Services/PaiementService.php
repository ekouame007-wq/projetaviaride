<?php
declare(strict_types=1);

namespace AvivaRide\Services;

use PDO;
use AvivaRide\Core\AppException;

final class PaiementService
{
    public const MODES = ['MOBILE_MONEY', 'CARTE', 'A_LA_LIVRAISON'];
    public const MOBILE_OPERATORS = ['WAVE', 'ORANGE_MONEY', 'MTN_MONEY', 'MOOV_MONEY'];
    public const CARD_OPERATORS = ['VISA', 'MASTERCARD'];

    /**
     * Traite un paiement en ligne simulé (Mobile Money ou Carte bancaire).
     * Sécurité : aucun numéro de carte ni de téléphone n'est stocké en base.
     */
    public static function processPayment(PDO $pdo, int $idCommande, int $idClient, string $operateur): array
    {
        $operateur = strtoupper(trim($operateur));

        $pdo->beginTransaction();
        try {
            $stmtCmd = $pdo->prepare(
                'SELECT c.id_commande, c.reference, c.statut_commande, c.montant_total, c.mode_paiement, c.id_client,
                        p.id_paiement, p.statut_paiement
                 FROM commande c
                 INNER JOIN paiement p ON p.id_commande = c.id_commande
                 WHERE c.id_commande = :id_commande
                 FOR UPDATE'
            );
            $stmtCmd->execute([':id_commande' => $idCommande]);
            $row = $stmtCmd->fetch();

            if (!$row) {
                throw new AppException('ORDER_NOT_FOUND', 'Commande introuvable.', 404);
            }
            if ((int)$row['id_client'] !== $idClient) {
                throw new AppException('FORBIDDEN', 'Vous ne pouvez pas payer cette commande.', 403);
            }
            if ($row['mode_paiement'] === 'A_LA_LIVRAISON') {
                throw new AppException(
                    'PAYMENT_ON_DELIVERY',
                    'Cette commande est prévue en paiement à la livraison (RG9).',
                    409
                );
            }
            if ($row['statut_commande'] === 'ANNULEE') {
                throw new AppException('ORDER_CANCELLED', 'Impossible de payer une commande annulée.', 409);
            }
            if ($row['statut_paiement'] === 'PAYE') {
                throw new AppException('ALREADY_PAID', 'Cette commande est déjà réglée.', 409);
            }

            if ($row['mode_paiement'] === 'MOBILE_MONEY') {
                if (!in_array($operateur, self::MOBILE_OPERATORS, true)) {
                    throw new AppException(
                        'INVALID_OPERATOR',
                        'Opérateur Mobile Money invalide.',
                        422,
                        ['operateurs_autorises' => self::MOBILE_OPERATORS]
                    );
                }
                $prefix = substr($operateur, 0, 2);
            } else {
                if ($operateur === '') {
                    $operateur = 'VISA';
                }
                if (!in_array($operateur, self::CARD_OPERATORS, true)) {
                    throw new AppException(
                        'INVALID_OPERATOR',
                        'Réseau de carte invalide (VISA ou MASTERCARD).',
                        422
                    );
                }
                $prefix = 'CB';
            }

            $referenceOperateur = sprintf('%s-%s-%s', $prefix, date('ymd'), strtoupper(bin2hex(random_bytes(3))));

            $stmtPay = $pdo->prepare(
                'UPDATE paiement
                 SET operateur = :operateur,
                     reference_operateur = :ref_op,
                     statut_paiement = "PAYE",
                     date_paiement = NOW()
                 WHERE id_paiement = :id_paiement'
            );
            $stmtPay->execute([
                ':operateur'   => $operateur,
                ':ref_op'      => $referenceOperateur,
                ':id_paiement' => (int)$row['id_paiement'],
            ]);

            if ($row['statut_commande'] === 'EN_ATTENTE') {
                $stmtUpdCmd = $pdo->prepare(
                    'UPDATE commande SET statut_commande = "CONFIRMEE" WHERE id_commande = :id_commande'
                );
                $stmtUpdCmd->execute([':id_commande' => $idCommande]);

                $stmtHist = $pdo->prepare(
                    'INSERT INTO commande_historique (ancien_statut, nouveau_statut, id_commande, id_acteur)
                     VALUES (:ancien, :nouveau, :id_commande, :id_acteur)'
                );
                $stmtHist->execute([
                    ':ancien'      => 'EN_ATTENTE',
                    ':nouveau'     => 'CONFIRMEE',
                    ':id_commande' => $idCommande,
                    ':id_acteur'   => $idClient,
                ]);
            }

            $pdo->commit();

            return [
                'id_commande'         => $idCommande,
                'reference_commande'  => $row['reference'],
                'statut_commande'     => 'CONFIRMEE',
                'statut_paiement'     => 'PAYE',
                'operateur'           => $operateur,
                'reference_operateur' => $referenceOperateur,
                'montant_paye'        => (float)$row['montant_total'],
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
