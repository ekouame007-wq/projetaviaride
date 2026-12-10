<?php
declare(strict_types=1);

namespace AvivaRide\Services;

use DateTimeImmutable;
use PDO;
use Throwable;
use AvivaRide\Config\Env;
use AvivaRide\Core\AppException;

final class CommandeService
{
    public const SLOTS = [
        '08h-10h' => ['08:00:00', '10:00:00'],
        '10h-12h' => ['10:00:00', '12:00:00'],
        '14h-16h' => ['14:00:00', '16:00:00'],
        '16h-18h' => ['16:00:00', '18:00:00'],
    ];

    public const PREPARATIONS = [
        'vivant'     => 'Vivant',
        'plume_vide' => 'Plumé et vidé',
        'decoupe'    => 'Découpé',
        'standard'   => 'Conditionnement standard',
    ];

    public static function createOrder(PDO $pdo, array $client, array $payload): array
    {
        $idZone = (int)($payload['id_zone'] ?? 0);
        $adresse = trim((string)($payload['adresse_livraison'] ?? ''));
        $dateLivraison = trim((string)($payload['date_livraison'] ?? ''));
        $creneau = trim((string)($payload['creneau'] ?? ''));
        $modePaiement = strtoupper(trim((string)($payload['mode_paiement'] ?? '')));
        $lignesInput = $payload['lignes'] ?? null;

        $errors = [];
        if ($idZone <= 0) {
            $errors['id_zone'] = 'Commune de livraison requise.';
        }
        if (mb_strlen($adresse) < 5) {
            $errors['adresse_livraison'] = 'Adresse de livraison trop courte (min. 5 caractères).';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateLivraison)) {
            $errors['date_livraison'] = 'Date de livraison invalide (format YYYY-MM-DD attendu).';
        }
        if (!isset(self::SLOTS[$creneau])) {
            $errors['creneau'] = 'Plage horaire invalide (08h-10h, 10h-12h, 14h-16h ou 16h-18h).';
        }
        if (!in_array($modePaiement, PaiementService::MODES, true)) {
            $errors['mode_paiement'] = 'Mode de paiement invalide.';
        }
        if (!is_array($lignesInput) || count($lignesInput) === 0) {
            $errors['lignes'] = 'La commande doit contenir au moins un produit.';
        }

        if ($errors !== []) {
            throw new AppException('VALIDATION_ERROR', 'Données de commande invalides.', 422, $errors);
        }

        [$startHms, $endHms] = self::SLOTS[$creneau];
        $creneauDebut = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateLivraison . ' ' . $startHms);
        $creneauFin = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateLivraison . ' ' . $endHms);

        if (!$creneauDebut || !$creneauFin || $creneauDebut->format('Y-m-d') !== $dateLivraison) {
            throw new AppException('VALIDATION_ERROR', 'Date de livraison invalide.', 422);
        }

        $minDelayHours = Env::getInt('DELIVERY_MIN_DELAY_HOURS', 2);
        $minStart = (new DateTimeImmutable())->modify('+' . $minDelayHours . ' hours');
        if ($creneauDebut < $minStart) {
            throw new AppException(
                'INVALID_DELIVERY_SLOT',
                sprintf('Le créneau choisi doit respecter un délai minimal de %d heures.', $minDelayHours),
                422,
                ['minimum_autorise' => $minStart->format('Y-m-d H:i')]
            );
        }

        // Normaliser / fusionner les doublons (même produit + même préparation)
        $normalizedLines = [];
        foreach ($lignesInput as $idx => $line) {
            if (!is_array($line)) {
                throw new AppException('VALIDATION_ERROR', 'Ligne de commande invalide.', 422);
            }
            $idProduit = (int)($line['id_produit'] ?? 0);
            $quantite = (int)($line['quantite'] ?? 0);
            $prep = trim((string)($line['preparation_choisie'] ?? ''));

            if ($idProduit <= 0 || $quantite <= 0 || $prep === '') {
                throw new AppException(
                    'VALIDATION_ERROR',
                    sprintf('Ligne #%d invalide : produit, quantité (>0) et préparation requis.', $idx + 1),
                    422
                );
            }

            $key = $idProduit . '|' . $prep;
            if (isset($normalizedLines[$key])) {
                $normalizedLines[$key]['quantite'] += $quantite;
            } else {
                $normalizedLines[$key] = [
                    'id_produit'          => $idProduit,
                    'quantite'            => $quantite,
                    'preparation_choisie' => $prep,
                ];
            }
        }

        $otpCode = OtpService::generateCode();
        $otpHash = OtpService::hashCode($otpCode);

        $pdo->beginTransaction();
        try {
            $stmtZone = $pdo->prepare('SELECT id_zone, commune, frais_livraison FROM zone_livraison WHERE id_zone = :id_zone');
            $stmtZone->execute([':id_zone' => $idZone]);
            $zone = $stmtZone->fetch();
            if (!$zone) {
                throw new AppException('ZONE_NOT_FOUND', 'Commune de livraison introuvable.', 404);
            }

            $fraisLivraison = round((float)$zone['frais_livraison'], 2);
            $sousTotal = 0.0;
            $preparedLines = [];

            $stmtProd = $pdo->prepare(
                'SELECT id_produit, designation, prix_unitaire, options_preparation, actif
                 FROM produit
                 WHERE id_produit = :id_produit'
            );

            foreach ($normalizedLines as $line) {
                $stmtProd->execute([':id_produit' => $line['id_produit']]);
                $prod = $stmtProd->fetch();
                if (!$prod || (int)$prod['actif'] !== 1) {
                    throw new AppException(
                        'PRODUCT_UNAVAILABLE',
                        'Produit introuvable ou inactif.',
                        404,
                        ['id_produit' => $line['id_produit']]
                    );
                }

                $allowedPreps = json_decode((string)$prod['options_preparation'], true);
                if (!is_array($allowedPreps) || !in_array($line['preparation_choisie'], $allowedPreps, true)) {
                    throw new AppException(
                        'INVALID_PREPARATION',
                        sprintf('Préparation non disponible pour %s.', $prod['designation']),
                        422,
                        ['options_disponibles' => $allowedPreps ?: []]
                    );
                }

                $prixApplique = round((float)$prod['prix_unitaire'], 2);
                $sousTotal += $prixApplique * $line['quantite'];

                $preparedLines[] = [
                    'id_produit'          => (int)$prod['id_produit'],
                    'quantite'            => $line['quantite'],
                    'preparation_choisie' => $line['preparation_choisie'],
                    'prix_applique'       => $prixApplique,
                ];
            }

            $sousTotal = round($sousTotal, 2);
            $montantTotal = round($sousTotal + $fraisLivraison, 2);
            $statutInitial = ($modePaiement === 'A_LA_LIVRAISON') ? 'CONFIRMEE' : 'EN_ATTENTE';
            $reference = sprintf('AVR-%s-%s', date('ymd'), strtoupper(bin2hex(random_bytes(3))));

            $stmtCmd = $pdo->prepare(
                'INSERT INTO commande (
                    reference, statut_commande, sous_total, frais_livraison, montant_total,
                    adresse_livraison, creneau_debut, creneau_fin, mode_paiement, id_client, id_zone
                ) VALUES (
                    :reference, :statut, :sous_total, :frais, :total,
                    :adresse, :debut, :fin, :mode_paiement, :id_client, :id_zone
                )'
            );
            $stmtCmd->execute([
                ':reference'     => $reference,
                ':statut'        => $statutInitial,
                ':sous_total'    => $sousTotal,
                ':frais'         => $fraisLivraison,
                ':total'         => $montantTotal,
                ':adresse'       => $adresse,
                ':debut'         => $creneauDebut->format('Y-m-d H:i:s'),
                ':fin'           => $creneauFin->format('Y-m-d H:i:s'),
                ':mode_paiement' => $modePaiement,
                ':id_client'     => (int)$client['id_utilisateur'],
                ':id_zone'       => $idZone,
            ]);
            $idCommande = (int)$pdo->lastInsertId();

            $stmtLine = $pdo->prepare(
                'INSERT INTO ligne_commande (quantite, preparation_choisie, prix_applique, id_commande, id_produit)
                 VALUES (:quantite, :prep, :prix, :id_commande, :id_produit)'
            );

            foreach ($preparedLines as $line) {
                $stmtLine->execute([
                    ':quantite'    => $line['quantite'],
                    ':prep'        => $line['preparation_choisie'],
                    ':prix'        => $line['prix_applique'],
                    ':id_commande' => $idCommande,
                    ':id_produit'  => $line['id_produit'],
                ]);
                $idLigne = (int)$pdo->lastInsertId();
                FifoStockService::allocateForLine($pdo, $line['id_produit'], $line['quantite'], $idLigne);
            }

            $stmtPay = $pdo->prepare(
                'INSERT INTO paiement (mode_paiement, montant_paye, statut_paiement, id_commande)
                 VALUES (:mode, :montant, "EN_ATTENTE", :id_commande)'
            );
            $stmtPay->execute([
                ':mode'        => $modePaiement,
                ':montant'     => $montantTotal,
                ':id_commande' => $idCommande,
            ]);

            $stmtLiv = $pdo->prepare(
                'INSERT INTO livraison (otp_hash, otp_tentatives, statut_livraison, id_commande)
                 VALUES (:otp_hash, 0, "EN_ATTENTE", :id_commande)'
            );
            $stmtLiv->execute([
                ':otp_hash'    => $otpHash,
                ':id_commande' => $idCommande,
            ]);

            $stmtHist = $pdo->prepare(
                'INSERT INTO commande_historique (ancien_statut, nouveau_statut, id_commande, id_acteur)
                 VALUES (NULL, :nouveau, :id_commande, :id_acteur)'
            );
            $stmtHist->execute([
                ':nouveau'     => $statutInitial,
                ':id_commande' => $idCommande,
                ':id_acteur'   => (int)$client['id_utilisateur'],
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $smsSimule = OtpService::sendSimulatedSms((string)$client['telephone'], $reference, $otpCode);
        $orderDetails = self::getOrderDetails($pdo, $idCommande, (int)$client['id_utilisateur']);
        if ($smsSimule !== null) {
            $orderDetails['notification_sms_simulee'] = $smsSimule;
        }

        return $orderDetails;
    }

    public static function cancelOrder(PDO $pdo, int $idCommande, array $actor): array
    {
        $pdo->beginTransaction();
        try {
            $stmtCmd = $pdo->prepare(
                'SELECT c.id_commande, c.statut_commande, c.id_client, p.id_paiement, p.statut_paiement
                 FROM commande c
                 INNER JOIN paiement p ON p.id_commande = c.id_commande
                 WHERE c.id_commande = :id_commande
                 FOR UPDATE'
            );
            $stmtCmd->execute([':id_commande' => $idCommande]);
            $cmd = $stmtCmd->fetch();

            if (!$cmd) {
                throw new AppException('ORDER_NOT_FOUND', 'Commande introuvable.', 404);
            }

            $role = $actor['role_user'];
            $current = $cmd['statut_commande'];

            if ($role === 'CLIENT') {
                if ((int)$cmd['id_client'] !== (int)$actor['id_utilisateur']) {
                    throw new AppException('FORBIDDEN', 'Accès refusé à cette commande.', 403);
                }
                if (!in_array($current, ['EN_ATTENTE', 'CONFIRMEE'], true)) {
                    throw new AppException(
                        'CANCEL_NOT_ALLOWED',
                        'Annulation impossible : la préparation a déjà commencé.',
                        409
                    );
                }
            } elseif ($role === 'ADMIN') {
                if (!in_array($current, ['EN_ATTENTE', 'CONFIRMEE', 'EN_PREPARATION', 'PRETE'], true)) {
                    throw new AppException(
                        'CANCEL_NOT_ALLOWED',
                        'Annulation impossible à ce stade de livraison.',
                        409
                    );
                }
            } else {
                throw new AppException('FORBIDDEN', 'Rôle non autorisé à annuler une commande.', 403);
            }

            // RG7 : restitution des lots FIFO
            FifoStockService::restoreOrderStock($pdo, $idCommande);

            if ($cmd['statut_paiement'] === 'PAYE') {
                $stmtRem = $pdo->prepare(
                    'UPDATE paiement SET statut_paiement = "REMBOURSE" WHERE id_paiement = :id_paiement'
                );
                $stmtRem->execute([':id_paiement' => (int)$cmd['id_paiement']]);
            }

            $pdo->prepare('UPDATE commande SET statut_commande = "ANNULEE" WHERE id_commande = :id')
                ->execute([':id' => $idCommande]);
            $pdo->prepare('UPDATE livraison SET statut_livraison = "ANNULEE" WHERE id_commande = :id')
                ->execute([':id' => $idCommande]);
            $pdo->prepare(
                'INSERT INTO commande_historique (ancien_statut, nouveau_statut, id_commande, id_acteur)
                 VALUES (:ancien, "ANNULEE", :id_commande, :id_acteur)'
            )->execute([
                ':ancien'      => $current,
                ':id_commande' => $idCommande,
                ':id_acteur'   => (int)$actor['id_utilisateur'],
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::getOrderDetails($pdo, $idCommande);
    }

    public static function advanceAdminStatus(PDO $pdo, int $idCommande, string $targetStatus, array $admin): array
    {
        $targetStatus = strtoupper(trim($targetStatus));
        if ($targetStatus === 'ANNULEE') {
            return self::cancelOrder($pdo, $idCommande, $admin);
        }

        $allowedTransitions = [
            'CONFIRMEE'      => 'EN_PREPARATION',
            'EN_PREPARATION' => 'PRETE',
        ];

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id_commande, statut_commande FROM commande WHERE id_commande = :id FOR UPDATE');
            $stmt->execute([':id' => $idCommande]);
            $cmd = $stmt->fetch();

            if (!$cmd) {
                throw new AppException('ORDER_NOT_FOUND', 'Commande introuvable.', 404);
            }

            $current = $cmd['statut_commande'];
            if (!isset($allowedTransitions[$current]) || $allowedTransitions[$current] !== $targetStatus) {
                throw new AppException(
                    'INVALID_STATUS_TRANSITION',
                    sprintf('Transition non autorisée de %s vers %s.', $current, $targetStatus),
                    409
                );
            }

            $pdo->prepare('UPDATE commande SET statut_commande = :statut WHERE id_commande = :id')
                ->execute([':statut' => $targetStatus, ':id' => $idCommande]);

            $pdo->prepare(
                'INSERT INTO commande_historique (ancien_statut, nouveau_statut, id_commande, id_acteur)
                 VALUES (:ancien, :nouveau, :id_commande, :id_acteur)'
            )->execute([
                ':ancien'      => $current,
                ':nouveau'     => $targetStatus,
                ':id_commande' => $idCommande,
                ':id_acteur'   => (int)$admin['id_utilisateur'],
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::getOrderDetails($pdo, $idCommande);
    }

    public static function assignDriver(PDO $pdo, int $idCommande, int $idLivreur): array
    {
        $stmtDriver = $pdo->prepare(
            'SELECT id_utilisateur, nom_complet, telephone, role_user, actif
             FROM utilisateur
             WHERE id_utilisateur = :id'
        );
        $stmtDriver->execute([':id' => $idLivreur]);
        $driver = $stmtDriver->fetch();

        if (!$driver || $driver['role_user'] !== 'LIVREUR' || (int)$driver['actif'] !== 1) {
            throw new AppException('DRIVER_NOT_FOUND', 'Livreur introuvable ou inactif.', 404);
        }

        $stmtCmd = $pdo->prepare('SELECT id_commande, statut_commande FROM commande WHERE id_commande = :id');
        $stmtCmd->execute([':id' => $idCommande]);
        $cmd = $stmtCmd->fetch();
        if (!$cmd) {
            throw new AppException('ORDER_NOT_FOUND', 'Commande introuvable.', 404);
        }
        if (in_array($cmd['statut_commande'], ['EN_ROUTE', 'LIVREE', 'ANNULEE'], true)) {
            throw new AppException(
                'ASSIGNMENT_NOT_ALLOWED',
                'Impossible de modifier le livreur à ce stade.',
                409
            );
        }

        $pdo->prepare(
            'UPDATE livraison
             SET id_livreur = :id_livreur,
                 date_affectation = NOW(),
                 statut_livraison = CASE WHEN statut_livraison = "EN_ATTENTE" THEN "AFFECTEE" ELSE statut_livraison END
             WHERE id_commande = :id_commande'
        )->execute([
            ':id_livreur'  => $idLivreur,
            ':id_commande' => $idCommande,
        ]);

        return self::getOrderDetails($pdo, $idCommande);
    }

    public static function getOrderDetails(PDO $pdo, int $idCommande, ?int $onlyClientId = null): array
    {
        $stmt = $pdo->prepare(
            'SELECT c.id_commande, c.reference, c.statut_commande, c.sous_total, c.frais_livraison,
                    c.montant_total, c.adresse_livraison, c.creneau_debut, c.creneau_fin,
                    c.mode_paiement, c.date_commande, c.id_client, c.id_zone,
                    z.commune,
                    u.nom_complet AS client_nom, u.telephone AS client_telephone, u.email AS client_email,
                    p.id_paiement, p.operateur AS paiement_operateur, p.reference_operateur,
                    p.montant_paye, p.statut_paiement, p.date_paiement,
                    l.id_livraison, l.otp_tentatives, l.statut_livraison, l.date_affectation,
                    l.date_remise_reelle, l.latitude, l.longitude, l.id_livreur,
                    dlv.nom_complet AS livreur_nom, dlv.telephone AS livreur_telephone
             FROM commande c
             INNER JOIN zone_livraison z ON z.id_zone = c.id_zone
             INNER JOIN utilisateur u ON u.id_utilisateur = c.id_client
             LEFT JOIN paiement p ON p.id_commande = c.id_commande
             LEFT JOIN livraison l ON l.id_commande = c.id_commande
             LEFT JOIN utilisateur dlv ON dlv.id_utilisateur = l.id_livreur
             WHERE c.id_commande = :id'
        );
        $stmt->execute([':id' => $idCommande]);
        $row = $stmt->fetch();

        if (!$row) {
            throw new AppException('ORDER_NOT_FOUND', 'Commande introuvable.', 404);
        }
        if ($onlyClientId !== null && (int)$row['id_client'] !== $onlyClientId) {
            throw new AppException('FORBIDDEN', 'Accès refusé à cette commande.', 403);
        }

        // Lignes de commande
        $stmtLines = $pdo->prepare(
            'SELECT lc.id_ligne, lc.quantite, lc.preparation_choisie, lc.prix_applique, lc.id_produit,
                    pr.designation, pr.unite_vente, pr.calibre
             FROM ligne_commande lc
             INNER JOIN produit pr ON pr.id_produit = lc.id_produit
             WHERE lc.id_commande = :id
             ORDER BY lc.id_ligne ASC'
        );
        $stmtLines->execute([':id' => $idCommande]);
        $lines = $stmtLines->fetchAll();

        // Lots alloués par ligne
        $stmtAlloc = $pdo->prepare(
            'SELECT a.id_ligne, a.id_lot, a.quantite, ls.numero_lot, ls.date_production, ls.date_limite_cons
             FROM allocation_lot a
             INNER JOIN ligne_commande lc ON lc.id_ligne = a.id_ligne
             INNER JOIN lot_stock ls ON ls.id_lot = a.id_lot
             WHERE lc.id_commande = :id
             ORDER BY ls.date_limite_cons ASC'
        );
        $stmtAlloc->execute([':id' => $idCommande]);
        $allocsByLine = [];
        foreach ($stmtAlloc->fetchAll() as $alloc) {
            $lid = (int)$alloc['id_ligne'];
            $allocsByLine[$lid][] = [
                'id_lot'           => (int)$alloc['id_lot'],
                'numero_lot'       => $alloc['numero_lot'],
                'quantite'         => (int)$alloc['quantite'],
                'date_production'  => $alloc['date_production'],
                'date_limite_cons' => $alloc['date_limite_cons'],
            ];
        }

        foreach ($lines as &$line) {
            $lid = (int)$line['id_ligne'];
            $line['id_ligne'] = $lid;
            $line['id_produit'] = (int)$line['id_produit'];
            $line['quantite'] = (int)$line['quantite'];
            $line['prix_applique'] = (float)$line['prix_applique'];
            $line['sous_total_ligne'] = round($line['prix_applique'] * $line['quantite'], 2);
            $line['lots'] = $allocsByLine[$lid] ?? [];
        }
        unset($line);

        // Historique des statuts
        $stmtHist = $pdo->prepare(
            'SELECT h.id_historique, h.ancien_statut, h.nouveau_statut, h.date_changement,
                    u.nom_complet AS acteur_nom, u.role_user AS acteur_role
             FROM commande_historique h
             INNER JOIN utilisateur u ON u.id_utilisateur = h.id_acteur
             WHERE h.id_commande = :id
             ORDER BY h.date_changement ASC, h.id_historique ASC'
        );
        $stmtHist->execute([':id' => $idCommande]);

        return [
            'id_commande'       => (int)$row['id_commande'],
            'reference'         => $row['reference'],
            'statut_commande'   => $row['statut_commande'],
            'sous_total'        => (float)$row['sous_total'],
            'frais_livraison'   => (float)$row['frais_livraison'],
            'montant_total'     => (float)$row['montant_total'],
            'adresse_livraison' => $row['adresse_livraison'],
            'creneau_debut'     => $row['creneau_debut'],
            'creneau_fin'       => $row['creneau_fin'],
            'mode_paiement'     => $row['mode_paiement'],
            'date_commande'     => $row['date_commande'],
            'zone'              => [
                'id_zone' => (int)$row['id_zone'],
                'commune' => $row['commune'],
            ],
            'client'            => [
                'id_utilisateur' => (int)$row['id_client'],
                'nom_complet'    => $row['client_nom'],
                'telephone'      => $row['client_telephone'],
                'email'          => $row['client_email'],
            ],
            'paiement'          => [
                'id_paiement'         => $row['id_paiement'] ? (int)$row['id_paiement'] : null,
                'mode_paiement'       => $row['mode_paiement'],
                'operateur'           => $row['paiement_operateur'],
                'reference_operateur' => $row['reference_operateur'],
                'montant_paye'        => $row['montant_paye'] !== null ? (float)$row['montant_paye'] : null,
                'statut_paiement'     => $row['statut_paiement'],
                'date_paiement'       => $row['date_paiement'],
            ],
            'livraison'         => [
                'id_livraison'      => $row['id_livraison'] ? (int)$row['id_livraison'] : null,
                'statut_livraison'  => $row['statut_livraison'],
                'otp_tentatives'    => (int)$row['otp_tentatives'],
                'date_affectation'  => $row['date_affectation'],
                'date_remise_reelle'=> $row['date_remise_reelle'],
                'latitude'          => $row['latitude'] !== null ? (float)$row['latitude'] : null,
                'longitude'         => $row['longitude'] !== null ? (float)$row['longitude'] : null,
                'livreur'           => $row['id_livreur'] ? [
                    'id_utilisateur' => (int)$row['id_livreur'],
                    'nom_complet'    => $row['livreur_nom'],
                    'telephone'      => $row['livreur_telephone'],
                ] : null,
            ],
            'lignes'            => $lines,
            'historique'        => $stmtHist->fetchAll(),
        ];
    }
}
