<?php
declare(strict_types=1);

namespace AvivaRide\Controllers;

use DateTimeImmutable;
use AvivaRide\Config\Database;
use AvivaRide\Config\Env;
use AvivaRide\Core\AppException;
use AvivaRide\Core\AuthMiddleware;
use AvivaRide\Core\Request;
use AvivaRide\Core\Response;
use AvivaRide\Services\CommandeService;

final class AdminController
{
    public static function stats(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $pdo = Database::getConnection();

        $stmtToday = $pdo->query(
            'SELECT COUNT(*) AS commandes_jour,
                    COALESCE(SUM(CASE WHEN statut_commande != "ANNULEE" THEN montant_total ELSE 0 END), 0) AS ca_jour
             FROM commande
             WHERE DATE(date_commande) = CURDATE() AND statut_commande != "ANNULEE"'
        );
        $today = $stmtToday->fetch();

        // Ventes sur 7 jours glissants
        $stmt7d = $pdo->query(
            'SELECT DATE(date_commande) AS jour,
                    COUNT(*) AS nb_commandes,
                    COALESCE(SUM(montant_total), 0) AS chiffre_affaires
             FROM commande
             WHERE statut_commande != "ANNULEE"
               AND DATE(date_commande) >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
             GROUP BY DATE(date_commande)
             ORDER BY jour ASC'
        );
        $raw7d = [];
        foreach ($stmt7d->fetchAll() as $row) {
            $raw7d[$row['jour']] = [
                'jour'             => $row['jour'],
                'nb_commandes'     => (int)$row['nb_commandes'],
                'chiffre_affaires' => (float)$row['chiffre_affaires'],
            ];
        }
        $ventes7Jours = [];
        $todayObj = new DateTimeImmutable('today');
        for ($i = 6; $i >= 0; $i--) {
            $d = $todayObj->modify("-{$i} days")->format('Y-m-d');
            $ventes7Jours[] = $raw7d[$d] ?? [
                'jour'             => $d,
                'nb_commandes'     => 0,
                'chiffre_affaires' => 0.0,
            ];
        }

        // Top produits vendus
        $stmtTop = $pdo->query(
            'SELECT p.id_produit, p.designation, p.unite_vente,
                    SUM(lc.quantite) AS quantite_vendue,
                    SUM(lc.quantite * lc.prix_applique) AS ca_produit
             FROM ligne_commande lc
             INNER JOIN commande c ON c.id_commande = lc.id_commande
             INNER JOIN produit p ON p.id_produit = lc.id_produit
             WHERE c.statut_commande != "ANNULEE"
             GROUP BY p.id_produit
             ORDER BY quantite_vendue DESC
             LIMIT 5'
        );
        $topProduits = $stmtTop->fetchAll();
        foreach ($topProduits as &$tp) {
            $tp['id_produit'] = (int)$tp['id_produit'];
            $tp['quantite_vendue'] = (int)$tp['quantite_vendue'];
            $tp['ca_produit'] = (float)$tp['ca_produit'];
        }
        unset($tp);

        // Commandes par statut
        $stmtStat = $pdo->query(
            'SELECT statut_commande, COUNT(*) AS total
             FROM commande
             GROUP BY statut_commande'
        );
        $parStatut = [
            'EN_ATTENTE'     => 0,
            'CONFIRMEE'      => 0,
            'EN_PREPARATION' => 0,
            'PRETE'          => 0,
            'EN_ROUTE'       => 0,
            'LIVREE'         => 0,
            'ANNULEE'        => 0,
        ];
        foreach ($stmtStat->fetchAll() as $st) {
            $parStatut[$st['statut_commande']] = (int)$st['total'];
        }

        // Résumé des alertes fraîcheur
        $seuil = Env::getInt('DLC_ALERT_DAYS', 2);
        $stmtAlert = $pdo->prepare(
            'SELECT
                SUM(CASE WHEN date_limite_cons >= CURDATE() AND date_limite_cons <= DATE_ADD(CURDATE(), INTERVAL :seuil DAY) THEN 1 ELSE 0 END) AS nb_lots_alerte,
                SUM(CASE WHEN date_limite_cons < CURDATE() THEN 1 ELSE 0 END) AS nb_lots_perimes
             FROM lot_stock
             WHERE quantite_restante > 0'
        );
        $stmtAlert->execute([':seuil' => $seuil]);
        $alertes = $stmtAlert->fetch();

        Response::success([
            'commandes_jour'       => (int)($today['commandes_jour'] ?? 0),
            'ca_jour'              => (float)($today['ca_jour'] ?? 0),
            'ventes_7_jours'       => $ventes7Jours,
            'top_produits'         => $topProduits,
            'commandes_par_statut' => $parStatut,
            'alertes_fraicheur'    => [
                'seuil_jours'     => $seuil,
                'nb_lots_alerte'  => (int)($alertes['nb_lots_alerte'] ?? 0),
                'nb_lots_perimes' => (int)($alertes['nb_lots_perimes'] ?? 0),
            ],
        ]);
    }

    public static function listCommandes(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $pdo = Database::getConnection();

        $statut = strtoupper(trim((string)$request->getQuery('statut', '')));
        $q = trim((string)$request->getQuery('q', ''));

        $sql = 'SELECT c.id_commande, c.reference, c.statut_commande, c.sous_total, c.frais_livraison,
                       c.montant_total, c.adresse_livraison, c.creneau_debut, c.creneau_fin,
                       c.mode_paiement, c.date_commande,
                       z.commune,
                       u.nom_complet AS client_nom, u.telephone AS client_telephone,
                       p.statut_paiement,
                       l.statut_livraison, l.id_livreur,
                       dlv.nom_complet AS livreur_nom
                FROM commande c
                INNER JOIN zone_livraison z ON z.id_zone = c.id_zone
                INNER JOIN utilisateur u ON u.id_utilisateur = c.id_client
                LEFT JOIN paiement p ON p.id_commande = c.id_commande
                LEFT JOIN livraison l ON l.id_commande = c.id_commande
                LEFT JOIN utilisateur dlv ON dlv.id_utilisateur = l.id_livreur
                WHERE 1=1';

        $params = [];
        if ($statut !== '') {
            $sql .= ' AND c.statut_commande = :statut';
            $params[':statut'] = $statut;
        }
        if ($q !== '') {
            $sql .= ' AND (c.reference LIKE :q1 OR u.nom_complet LIKE :q2 OR z.commune LIKE :q3)';
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
        }
        $sql .= ' ORDER BY c.date_commande DESC, c.id_commande DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['id_commande'] = (int)$row['id_commande'];
            $row['sous_total'] = (float)$row['sous_total'];
            $row['frais_livraison'] = (float)$row['frais_livraison'];
            $row['montant_total'] = (float)$row['montant_total'];
            $row['id_livreur'] = $row['id_livreur'] !== null ? (int)$row['id_livreur'] : null;
        }
        unset($row);

        Response::success($rows);
    }

    public static function showCommande(Request $request, array $params): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            throw new AppException('INVALID_ID', 'Identifiant commande invalide.', 400);
        }

        $pdo = Database::getConnection();
        Response::success(CommandeService::getOrderDetails($pdo, $id));
    }

    public static function updateStatut(Request $request, array $params): void
    {
        $admin = AuthMiddleware::requireRole($request, ['ADMIN']);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            throw new AppException('INVALID_ID', 'Identifiant commande invalide.', 400);
        }

        $statut = (string)$request->input('statut_commande', '');
        if ($statut === '') {
            throw new AppException('VALIDATION_ERROR', 'Le nouveau statut est requis.', 422);
        }

        $pdo = Database::getConnection();
        $order = CommandeService::advanceAdminStatus($pdo, $id, $statut, $admin);
        Response::success($order);
    }

    public static function affecterLivreur(Request $request, array $params): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $id = (int)($params['id'] ?? 0);
        $idLivreur = (int)$request->input('id_livreur', 0);

        if ($id <= 0 || $idLivreur <= 0) {
            throw new AppException('VALIDATION_ERROR', 'Commande et livreur valides requis.', 422);
        }

        $pdo = Database::getConnection();
        $order = CommandeService::assignDriver($pdo, $id, $idLivreur);
        Response::success($order);
    }

    public static function listLots(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $pdo = Database::getConnection();
        $seuil = Env::getInt('DLC_ALERT_DAYS', 2);

        $stmt = $pdo->prepare(
            'SELECT ls.id_lot, ls.numero_lot, ls.quantite_initiale, ls.quantite_restante,
                    ls.date_production, ls.date_limite_cons, ls.id_produit,
                    p.designation AS produit_designation, p.unite_vente,
                    DATEDIFF(ls.date_limite_cons, CURDATE()) AS jours_restants,
                    CASE
                        WHEN ls.quantite_restante = 0 THEN "EPUISE"
                        WHEN ls.date_limite_cons < CURDATE() THEN "PERIME"
                        WHEN ls.date_limite_cons <= DATE_ADD(CURDATE(), INTERVAL :seuil DAY) THEN "ALERTE_DLC"
                        ELSE "OK"
                    END AS etat_fraicheur
             FROM lot_stock ls
             INNER JOIN produit p ON p.id_produit = ls.id_produit
             ORDER BY ls.date_limite_cons ASC, ls.id_lot DESC'
        );
        $stmt->execute([':seuil' => $seuil]);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['id_lot'] = (int)$row['id_lot'];
            $row['id_produit'] = (int)$row['id_produit'];
            $row['quantite_initiale'] = (int)$row['quantite_initiale'];
            $row['quantite_restante'] = (int)$row['quantite_restante'];
            $row['jours_restants'] = (int)$row['jours_restants'];
        }
        unset($row);

        Response::success($rows);
    }

    public static function createLot(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $idProduit = (int)$request->input('id_produit', 0);
        $numeroLot = strtoupper(trim((string)$request->input('numero_lot', '')));
        $quantite = (int)$request->input('quantite_initiale', 0);
        $dateProd = trim((string)$request->input('date_production', ''));
        $dateDlc = trim((string)$request->input('date_limite_cons', ''));

        $errors = [];
        if ($idProduit <= 0) {
            $errors['id_produit'] = 'Produit requis.';
        }
        if ($numeroLot === '' || strlen($numeroLot) > 40) {
            $errors['numero_lot'] = 'Numéro de lot invalide (1 à 40 caractères).';
        }
        if ($quantite <= 0) {
            $errors['quantite_initiale'] = 'La quantité initiale doit être positive.';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateProd)) {
            $errors['date_production'] = 'Date de production invalide (YYYY-MM-DD).';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateDlc)) {
            $errors['date_limite_cons'] = 'Date limite de consommation invalide (YYYY-MM-DD).';
        }
        if ($errors === [] && $dateDlc < $dateProd) {
            $errors['date_limite_cons'] = 'La DLC doit être supérieure ou égale à la date de production.';
        }
        if ($errors !== []) {
            throw new AppException('VALIDATION_ERROR', 'Données du lot invalides.', 422, $errors);
        }

        $pdo = Database::getConnection();
        $stmtProd = $pdo->prepare('SELECT id_produit FROM produit WHERE id_produit = :id');
        $stmtProd->execute([':id' => $idProduit]);
        if (!$stmtProd->fetch()) {
            throw new AppException('PRODUCT_NOT_FOUND', 'Produit introuvable.', 404);
        }

        $stmtCheck = $pdo->prepare('SELECT id_lot FROM lot_stock WHERE numero_lot = :num');
        $stmtCheck->execute([':num' => $numeroLot]);
        if ($stmtCheck->fetch()) {
            throw new AppException('LOT_EXISTS', 'Ce numéro de lot existe déjà.', 409);
        }

        $stmtIns = $pdo->prepare(
            'INSERT INTO lot_stock (numero_lot, quantite_initiale, quantite_restante, date_production, date_limite_cons, id_produit)
             VALUES (:num, :qinit, :qrest, :dprod, :ddlc, :id_produit)'
        );
        $stmtIns->execute([
            ':num'        => $numeroLot,
            ':qinit'      => $quantite,
            ':qrest'      => $quantite,
            ':dprod'      => $dateProd,
            ':ddlc'       => $dateDlc,
            ':id_produit' => $idProduit,
        ]);

        $idLot = (int)$pdo->lastInsertId();
        $stmtGet = $pdo->prepare(
            'SELECT ls.*, p.designation AS produit_designation
             FROM lot_stock ls
             INNER JOIN produit p ON p.id_produit = ls.id_produit
             WHERE ls.id_lot = :id'
        );
        $stmtGet->execute([':id' => $idLot]);
        $lot = $stmtGet->fetch();
        $lot['id_lot'] = (int)$lot['id_lot'];
        $lot['id_produit'] = (int)$lot['id_produit'];
        $lot['quantite_initiale'] = (int)$lot['quantite_initiale'];
        $lot['quantite_restante'] = (int)$lot['quantite_restante'];

        Response::success($lot, 201);
    }

    public static function listAlertes(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $joursParam = $request->getQuery('jours', null);
        $jours = ($joursParam !== null && is_numeric($joursParam) && (int)$joursParam >= 0)
            ? (int)$joursParam
            : Env::getInt('DLC_ALERT_DAYS', 2);

        $pdo = Database::getConnection();

        $stmtProches = $pdo->prepare(
            'SELECT ls.id_lot, ls.numero_lot, ls.quantite_initiale, ls.quantite_restante,
                    ls.date_production, ls.date_limite_cons, ls.id_produit,
                    p.designation AS produit_designation, p.unite_vente,
                    DATEDIFF(ls.date_limite_cons, CURDATE()) AS jours_restants
             FROM lot_stock ls
             INNER JOIN produit p ON p.id_produit = ls.id_produit
             WHERE ls.quantite_restante > 0
               AND ls.date_limite_cons >= CURDATE()
               AND ls.date_limite_cons <= DATE_ADD(CURDATE(), INTERVAL :jours DAY)
             ORDER BY ls.date_limite_cons ASC'
        );
        $stmtProches->execute([':jours' => $jours]);
        $proches = $stmtProches->fetchAll();

        $stmtPerimes = $pdo->query(
            'SELECT ls.id_lot, ls.numero_lot, ls.quantite_initiale, ls.quantite_restante,
                    ls.date_production, ls.date_limite_cons, ls.id_produit,
                    p.designation AS produit_designation, p.unite_vente,
                    DATEDIFF(ls.date_limite_cons, CURDATE()) AS jours_restants
             FROM lot_stock ls
             INNER JOIN produit p ON p.id_produit = ls.id_produit
             WHERE ls.quantite_restante > 0
               AND ls.date_limite_cons < CURDATE()
             ORDER BY ls.date_limite_cons ASC'
        );
        $perimes = $stmtPerimes->fetchAll();

        foreach ([$proches, $perimes] as &$list) {
            foreach ($list as &$item) {
                $item['id_lot'] = (int)$item['id_lot'];
                $item['id_produit'] = (int)$item['id_produit'];
                $item['quantite_initiale'] = (int)$item['quantite_initiale'];
                $item['quantite_restante'] = (int)$item['quantite_restante'];
                $item['jours_restants'] = (int)$item['jours_restants'];
            }
            unset($item);
        }
        unset($list);

        Response::success([
            'seuil_jours'     => $jours,
            'lots_alerte_dlc' => $proches,
            'lots_perimes'    => $perimes,
        ]);
    }

    public static function listProduits(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $pdo = Database::getConnection();

        $stmt = $pdo->query(
            'SELECT p.id_produit, p.designation, p.description, p.unite_vente, p.calibre,
                    p.prix_unitaire, p.options_preparation, p.actif, p.id_categorie,
                    c.libelle_categorie,
                    COALESCE(SUM(CASE WHEN ls.quantite_restante > 0 AND ls.date_limite_cons >= DATE_ADD(CURDATE(), INTERVAL 1 DAY) THEN ls.quantite_restante ELSE 0 END), 0) AS stock_vendable,
                    COALESCE(SUM(ls.quantite_restante), 0) AS stock_total
             FROM produit p
             INNER JOIN categorie c ON c.id_categorie = p.id_categorie
             LEFT JOIN lot_stock ls ON ls.id_produit = p.id_produit
             GROUP BY p.id_produit
             ORDER BY p.id_produit ASC'
        );
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $row['id_produit'] = (int)$row['id_produit'];
            $row['id_categorie'] = (int)$row['id_categorie'];
            $row['prix_unitaire'] = (float)$row['prix_unitaire'];
            $row['actif'] = (int)$row['actif'] === 1;
            $row['stock_vendable'] = (int)$row['stock_vendable'];
            $row['stock_total'] = (int)$row['stock_total'];
            $row['options_preparation'] = json_decode((string)$row['options_preparation'], true) ?: [];
        }
        unset($row);

        Response::success($rows);
    }

    public static function createProduit(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $data = self::validateProductPayload($request->getBody());

        $pdo = Database::getConnection();
        self::assertCategoryExists($pdo, $data['id_categorie']);

        $stmt = $pdo->prepare(
            'INSERT INTO produit (designation, description, unite_vente, calibre, prix_unitaire, options_preparation, actif, id_categorie)
             VALUES (:designation, :description, :unite, :calibre, :prix, :options, :actif, :id_cat)'
        );
        $stmt->execute([
            ':designation' => $data['designation'],
            ':description' => $data['description'],
            ':unite'       => $data['unite_vente'],
            ':calibre'     => $data['calibre'],
            ':prix'        => $data['prix_unitaire'],
            ':options'     => json_encode($data['options_preparation'], JSON_UNESCAPED_UNICODE),
            ':actif'       => $data['actif'] ? 1 : 0,
            ':id_cat'      => $data['id_categorie'],
        ]);

        $id = (int)$pdo->lastInsertId();
        Response::success(['id_produit' => $id] + $data, 201);
    }

    public static function updateProduit(Request $request, array $params): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            throw new AppException('INVALID_ID', 'Identifiant produit invalide.', 400);
        }

        $pdo = Database::getConnection();
        $stmtCheck = $pdo->prepare('SELECT id_produit FROM produit WHERE id_produit = :id');
        $stmtCheck->execute([':id' => $id]);
        if (!$stmtCheck->fetch()) {
            throw new AppException('PRODUCT_NOT_FOUND', 'Produit introuvable.', 404);
        }

        $data = self::validateProductPayload($request->getBody());
        self::assertCategoryExists($pdo, $data['id_categorie']);

        $stmtUpd = $pdo->prepare(
            'UPDATE produit
             SET designation = :designation,
                 description = :description,
                 unite_vente = :unite,
                 calibre = :calibre,
                 prix_unitaire = :prix,
                 options_preparation = :options,
                 actif = :actif,
                 id_categorie = :id_cat
             WHERE id_produit = :id'
        );
        $stmtUpd->execute([
            ':designation' => $data['designation'],
            ':description' => $data['description'],
            ':unite'       => $data['unite_vente'],
            ':calibre'     => $data['calibre'],
            ':prix'        => $data['prix_unitaire'],
            ':options'     => json_encode($data['options_preparation'], JSON_UNESCAPED_UNICODE),
            ':actif'       => $data['actif'] ? 1 : 0,
            ':id_cat'      => $data['id_categorie'],
            ':id'          => $id,
        ]);

        Response::success(['id_produit' => $id] + $data);
    }

    public static function listLivreurs(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['ADMIN']);
        $pdo = Database::getConnection();

        $stmt = $pdo->query(
            'SELECT u.id_utilisateur, u.nom_complet, u.telephone, u.email, u.id_zone, z.commune,
                    SUM(CASE WHEN l.statut_livraison IN ("AFFECTEE", "EN_ROUTE") THEN 1 ELSE 0 END) AS courses_en_cours
             FROM utilisateur u
             LEFT JOIN zone_livraison z ON z.id_zone = u.id_zone
             LEFT JOIN livraison l ON l.id_livreur = u.id_utilisateur
             WHERE u.role_user = "LIVREUR" AND u.actif = 1
             GROUP BY u.id_utilisateur
             ORDER BY u.nom_complet ASC'
        );
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['id_utilisateur'] = (int)$row['id_utilisateur'];
            $row['id_zone'] = $row['id_zone'] !== null ? (int)$row['id_zone'] : null;
            $row['courses_en_cours'] = (int)$row['courses_en_cours'];
        }
        unset($row);

        Response::success($rows);
    }

    private static function validateProductPayload(array $body): array
    {
        $designation = trim((string)($body['designation'] ?? ''));
        $description = trim((string)($body['description'] ?? ''));
        $unite = trim((string)($body['unite_vente'] ?? ''));
        $calibre = trim((string)($body['calibre'] ?? ''));
        $prix = (float)($body['prix_unitaire'] ?? 0);
        $options = $body['options_preparation'] ?? [];
        $idCategorie = (int)($body['id_categorie'] ?? 0);
        $actif = isset($body['actif']) ? (bool)$body['actif'] : true;

        $errors = [];
        if (mb_strlen($designation) < 2) {
            $errors['designation'] = 'Désignation requise (min. 2 caractères).';
        }
        if ($unite === '') {
            $errors['unite_vente'] = 'Unité de vente requise.';
        }
        if ($prix <= 0) {
            $errors['prix_unitaire'] = 'Le prix unitaire doit être supérieur à 0.';
        }
        if (!is_array($options) || count($options) === 0) {
            $errors['options_preparation'] = 'Au moins une option de préparation est requise.';
        } else {
            $allowedKeys = array_keys(CommandeService::PREPARATIONS);
            foreach ($options as $opt) {
                if (!in_array((string)$opt, $allowedKeys, true)) {
                    $errors['options_preparation'] = 'Option de préparation non reconnue : ' . (string)$opt;
                    break;
                }
            }
        }
        if ($idCategorie <= 0) {
            $errors['id_categorie'] = 'Catégorie requise.';
        }

        if ($errors !== []) {
            throw new AppException('VALIDATION_ERROR', 'Données produit invalides.', 422, $errors);
        }

        return [
            'designation'         => $designation,
            'description'         => $description !== '' ? $description : null,
            'unite_vente'         => $unite,
            'calibre'             => $calibre !== '' ? $calibre : null,
            'prix_unitaire'       => round($prix, 2),
            'options_preparation' => array_values(array_unique(array_map('strval', $options))),
            'actif'               => $actif,
            'id_categorie'        => $idCategorie,
        ];
    }

    private static function assertCategoryExists(\PDO $pdo, int $idCategorie): void
    {
        $stmt = $pdo->prepare('SELECT id_categorie FROM categorie WHERE id_categorie = :id');
        $stmt->execute([':id' => $idCategorie]);
        if (!$stmt->fetch()) {
            throw new AppException('CATEGORY_NOT_FOUND', 'Catégorie introuvable.', 404);
        }
    }
}
