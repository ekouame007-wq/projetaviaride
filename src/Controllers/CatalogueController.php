<?php
declare(strict_types=1);

namespace AvivaRide\Controllers;

use AvivaRide\Config\Database;
use AvivaRide\Config\Env;
use AvivaRide\Core\AppException;
use AvivaRide\Core\Request;
use AvivaRide\Core\Response;
use AvivaRide\Services\CommandeService;
use AvivaRide\Services\PaiementService;

final class CatalogueController
{
    public static function listProduits(Request $request): void
    {
        $pdo = Database::getConnection();
        $q = trim((string)$request->getQuery('q', ''));
        $idCategorie = $request->getQuery('id_categorie', '');
        $onlyAvailable = $request->getQuery('disponible', '0') === '1';

        $sql = 'SELECT p.id_produit, p.designation, p.description, p.unite_vente, p.calibre,
                       p.prix_unitaire, p.options_preparation, p.actif, p.id_categorie,
                       c.libelle_categorie,
                       COALESCE(SUM(CASE WHEN ls.quantite_restante > 0 AND ls.date_limite_cons >= DATE_ADD(CURDATE(), INTERVAL 1 DAY) THEN ls.quantite_restante ELSE 0 END), 0) AS stock_disponible,
                       MIN(CASE WHEN ls.quantite_restante > 0 AND ls.date_limite_cons >= DATE_ADD(CURDATE(), INTERVAL 1 DAY) THEN ls.date_limite_cons ELSE NULL END) AS prochaine_dlc,
                       SUBSTRING_INDEX(
                           GROUP_CONCAT(
                               CASE WHEN ls.quantite_restante > 0 AND ls.date_limite_cons >= DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                                    THEN ls.date_production ELSE NULL END
                               ORDER BY ls.date_limite_cons ASC, ls.id_lot ASC SEPARATOR ","
                           ), ",", 1
                       ) AS date_production_prochaine
                FROM produit p
                INNER JOIN categorie c ON c.id_categorie = p.id_categorie
                LEFT JOIN lot_stock ls ON ls.id_produit = p.id_produit
                WHERE p.actif = 1';

        $params = [];
        if ($q !== '') {
            $sql .= ' AND (p.designation LIKE :q1 OR p.description LIKE :q2 OR c.libelle_categorie LIKE :q3)';
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
        }
        if ($idCategorie !== '' && is_numeric($idCategorie)) {
            $sql .= ' AND p.id_categorie = :cat';
            $params[':cat'] = (int)$idCategorie;
        }

        $sql .= ' GROUP BY p.id_produit';
        if ($onlyAvailable) {
            $sql .= ' HAVING stock_disponible > 0';
        }
        $sql .= ' ORDER BY p.id_categorie ASC, p.id_produit ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['id_produit'] = (int)$row['id_produit'];
            $row['id_categorie'] = (int)$row['id_categorie'];
            $row['prix_unitaire'] = (float)$row['prix_unitaire'];
            $row['stock_disponible'] = (int)$row['stock_disponible'];
            $row['options_preparation'] = json_decode((string)$row['options_preparation'], true) ?: [];
            $row['date_production_prochaine'] = $row['date_production_prochaine'] ?: null;
            unset($row['actif']);
        }
        unset($row);

        Response::success($rows);
    }

    public static function getProduit(Request $request, array $params): void
    {
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            throw new AppException('INVALID_ID', 'Identifiant produit invalide.', 400);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT p.id_produit, p.designation, p.description, p.unite_vente, p.calibre,
                    p.prix_unitaire, p.options_preparation, p.actif, p.id_categorie,
                    c.libelle_categorie
             FROM produit p
             INNER JOIN categorie c ON c.id_categorie = p.id_categorie
             WHERE p.id_produit = :id AND p.actif = 1'
        );
        $stmt->execute([':id' => $id]);
        $prod = $stmt->fetch();

        if (!$prod) {
            throw new AppException('PRODUCT_NOT_FOUND', 'Produit introuvable.', 404);
        }

        $stmtLots = $pdo->prepare(
            'SELECT id_lot, numero_lot, quantite_restante, date_production, date_limite_cons
             FROM lot_stock
             WHERE id_produit = :id
               AND quantite_restante > 0
               AND date_limite_cons >= DATE_ADD(CURDATE(), INTERVAL 1 DAY)
             ORDER BY date_limite_cons ASC, id_lot ASC'
        );
        $stmtLots->execute([':id' => $id]);
        $lots = $stmtLots->fetchAll();

        $stock = 0;
        foreach ($lots as &$lot) {
            $lot['id_lot'] = (int)$lot['id_lot'];
            $lot['quantite_restante'] = (int)$lot['quantite_restante'];
            $stock += $lot['quantite_restante'];
        }
        unset($lot);

        $prod['id_produit'] = (int)$prod['id_produit'];
        $prod['id_categorie'] = (int)$prod['id_categorie'];
        $prod['prix_unitaire'] = (float)$prod['prix_unitaire'];
        $prod['options_preparation'] = json_decode((string)$prod['options_preparation'], true) ?: [];
        $prod['stock_disponible'] = $stock;
        $prod['date_production_prochaine'] = $lots[0]['date_production'] ?? null;
        $prod['prochaine_dlc'] = $lots[0]['date_limite_cons'] ?? null;
        $prod['lots_vendables'] = $lots;
        unset($prod['actif']);

        Response::success($prod);
    }

    public static function listCategories(): void
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query(
            'SELECT c.id_categorie, c.libelle_categorie, c.description,
                    COUNT(p.id_produit) AS nb_produits
             FROM categorie c
             LEFT JOIN produit p ON p.id_categorie = c.id_categorie AND p.actif = 1
             GROUP BY c.id_categorie
             ORDER BY c.id_categorie ASC'
        );
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['id_categorie'] = (int)$row['id_categorie'];
            $row['nb_produits'] = (int)$row['nb_produits'];
        }
        unset($row);

        Response::success($rows);
    }

    public static function listZones(): void
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query('SELECT id_zone, commune, frais_livraison FROM zone_livraison ORDER BY commune ASC');
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['id_zone'] = (int)$row['id_zone'];
            $row['frais_livraison'] = (float)$row['frais_livraison'];
        }
        unset($row);

        Response::success($rows);
    }

    public static function getConfig(): void
    {
        Response::success([
            'devise'                 => 'FCFA',
            'creneaux_livraison'     => array_keys(CommandeService::SLOTS),
            'delai_min_heures'       => Env::getInt('DELIVERY_MIN_DELAY_HOURS', 2),
            'seuil_alerte_dlc_jours' => Env::getInt('DLC_ALERT_DAYS', 2),
            'preparations'           => CommandeService::PREPARATIONS,
            'modes_paiement'         => PaiementService::MODES,
            'operateurs_mobile'      => PaiementService::MOBILE_OPERATORS,
            'operateurs_carte'       => PaiementService::CARD_OPERATORS,
            'sms_simulation'         => Env::getBool('SMS_SIMULATION', false),
        ]);
    }
}
