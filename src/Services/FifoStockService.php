<?php
declare(strict_types=1);

namespace AvivaRide\Services;

use PDO;
use AvivaRide\Core\AppException;

final class FifoStockService
{
    /**
     * Alloue le stock d'un produit en FIFO (DLC la plus proche en premier).
     * RG4 : une ligne peut puiser dans plusieurs lots.
     * RG5 : un lot dont la DLC restante est inférieure à 1 jour n'est pas vendable.
     */
    public static function allocateForLine(PDO $pdo, int $idProduit, int $quantiteRequise, int $idLigne): array
    {
        if ($quantiteRequise <= 0) {
            throw new AppException('INVALID_QUANTITY', 'La quantité doit être supérieure à zéro.', 422);
        }

        $stmtLots = $pdo->prepare(
            'SELECT id_lot, numero_lot, quantite_restante, date_production, date_limite_cons
             FROM lot_stock
             WHERE id_produit = :id_produit
               AND quantite_restante > 0
               AND date_limite_cons >= DATE_ADD(CURDATE(), INTERVAL 1 DAY)
             ORDER BY date_limite_cons ASC, id_lot ASC
             FOR UPDATE'
        );
        $stmtLots->execute([':id_produit' => $idProduit]);
        $lots = $stmtLots->fetchAll();

        $totalDisponible = 0;
        foreach ($lots as $lot) {
            $totalDisponible += (int)$lot['quantite_restante'];
        }

        if ($totalDisponible < $quantiteRequise) {
            throw new AppException(
                'INSUFFICIENT_STOCK',
                'Stock vendable insuffisant pour ce produit (lots non périmés uniquement).',
                409,
                [
                    'id_produit' => $idProduit,
                    'disponible' => $totalDisponible,
                    'demande'    => $quantiteRequise,
                ]
            );
        }

        $stmtUpdateLot = $pdo->prepare(
            'UPDATE lot_stock
             SET quantite_restante = quantite_restante - :qty
             WHERE id_lot = :id_lot AND quantite_restante >= :qty_check'
        );
        $stmtInsertAlloc = $pdo->prepare(
            'INSERT INTO allocation_lot (id_ligne, id_lot, quantite)
             VALUES (:id_ligne, :id_lot, :quantite)'
        );

        $reste = $quantiteRequise;
        $allocations = [];

        foreach ($lots as $lot) {
            if ($reste <= 0) {
                break;
            }
            $dispoLot = (int)$lot['quantite_restante'];
            $aPrelever = min($reste, $dispoLot);

            $stmtUpdateLot->execute([
                ':qty'       => $aPrelever,
                ':id_lot'    => (int)$lot['id_lot'],
                ':qty_check' => $aPrelever,
            ]);
            if ($stmtUpdateLot->rowCount() !== 1) {
                throw new AppException('STOCK_CONFLICT', 'Conflit concurrentiel sur le stock.', 409);
            }

            $stmtInsertAlloc->execute([
                ':id_ligne' => $idLigne,
                ':id_lot'   => (int)$lot['id_lot'],
                ':quantite' => $aPrelever,
            ]);

            $allocations[] = [
                'id_lot'           => (int)$lot['id_lot'],
                'numero_lot'       => $lot['numero_lot'],
                'quantite'         => $aPrelever,
                'date_production'  => $lot['date_production'],
                'date_limite_cons' => $lot['date_limite_cons'],
            ];

            $reste -= $aPrelever;
        }

        return $allocations;
    }

    /**
     * Restitue le stock des lots prélevés lors d'une annulation (RG7).
     */
    public static function restoreOrderStock(PDO $pdo, int $idCommande): void
    {
        $stmtAlloc = $pdo->prepare(
            'SELECT a.id_lot, SUM(a.quantite) AS total_quantite
             FROM allocation_lot a
             INNER JOIN ligne_commande lc ON lc.id_ligne = a.id_ligne
             WHERE lc.id_commande = :id_commande
             GROUP BY a.id_lot'
        );
        $stmtAlloc->execute([':id_commande' => $idCommande]);
        $rows = $stmtAlloc->fetchAll();

        $stmtLockLot = $pdo->prepare('SELECT id_lot, quantite_initiale, quantite_restante FROM lot_stock WHERE id_lot = :id_lot FOR UPDATE');
        $stmtRestore = $pdo->prepare(
            'UPDATE lot_stock
             SET quantite_restante = LEAST(quantite_initiale, quantite_restante + :qty)
             WHERE id_lot = :id_lot'
        );

        foreach ($rows as $row) {
            $idLot = (int)$row['id_lot'];
            $qty = (int)$row['total_quantite'];

            $stmtLockLot->execute([':id_lot' => $idLot]);
            $stmtRestore->execute([
                ':qty'    => $qty,
                ':id_lot' => $idLot,
            ]);
        }
    }
}
