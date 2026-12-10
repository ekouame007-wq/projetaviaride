-- ============================================================================
-- AvivaRide - Jeu de données initial (Abidjan)
-- ============================================================================
USE avivaride;

SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE commande_historique;
TRUNCATE TABLE livraison;
TRUNCATE TABLE paiement;
TRUNCATE TABLE allocation_lot;
TRUNCATE TABLE ligne_commande;
TRUNCATE TABLE commande;
TRUNCATE TABLE lot_stock;
TRUNCATE TABLE produit;
TRUNCATE TABLE categorie;
TRUNCATE TABLE utilisateur;
TRUNCATE TABLE zone_livraison;
SET FOREIGN_KEY_CHECKS = 1;

-- 1. Zones de livraison d'Abidjan
INSERT INTO zone_livraison (id_zone, commune, frais_livraison) VALUES
(1, 'Cocody', 1500.00),
(2, 'Plateau', 1500.00),
(3, 'Marcory', 1500.00),
(4, 'Treichville', 1500.00),
(5, 'Koumassi', 1500.00),
(6, 'Adjamé', 1500.00),
(7, 'Yopougon', 2000.00),
(8, 'Abobo', 2000.00),
(9, 'Port-Bouët', 2000.00),
(10, 'Bingerville', 2500.00);

-- 2. Utilisateurs de démonstration
-- Mots de passe :
--   admin@avivaride.ci    -> Admin1234!
--   livreur1@avivaride.ci -> Livreur1234!
--   livreur2@avivaride.ci -> Livreur1234!
--   client@avivaride.ci   -> Client1234!
--   resto@avivaride.ci    -> Client1234!
INSERT INTO utilisateur (id_utilisateur, nom_complet, telephone, email, mot_de_passe_hash, role_user, adresse_defaut, actif, id_zone) VALUES
(1, 'Éleveur Admin AvivaRide', '+225 07 00 00 00 01', 'admin@avivaride.ci', '$2y$10$cK45PYroUt.VQxm/vI2Lx.1oRpN8K319YhtuZB4sjU8R7RJLVSlQi', 'ADMIN', 'Ferme Avicole Principale, Bingerville Route Akandjé', 1, 10),
(2, 'Kouassi Yao (Livreur)', '+225 05 44 11 22 33', 'livreur1@avivaride.ci', '$2y$10$HQM3s.nmo25Rnb7qdtv25emB85UEoBedq.N6pltDiUL6mtIPj3fqm', 'LIVREUR', 'Base Logistique Cocody Angré', 1, 1),
(3, 'Koné Bakary (Livreur)', '+225 01 55 66 77 88', 'livreur2@avivaride.ci', '$2y$10$HQM3s.nmo25Rnb7qdtv25emB85UEoBedq.N6pltDiUL6mtIPj3fqm', 'LIVREUR', 'Base Logistique Marcory Zone 4', 1, 3),
(4, 'Adjoua Marie-Claire', '+225 07 88 99 10 20', 'client@avivaride.ci', '$2y$10$t6l7xPz4KH2IpdEo0PvK4u4kzxR0OYTpj8a00McvMo4CsQ.pkjVyW', 'CLIENT', 'Cocody Riviera Palmeraie, Rue des Jardins Lot 14', 1, 1),
(5, 'Maquis Le Palmier (Pro)', '+225 07 12 34 56 78', 'resto@avivaride.ci', '$2y$10$t6l7xPz4KH2IpdEo0PvK4u4kzxR0OYTpj8a00McvMo4CsQ.pkjVyW', 'CLIENT', 'Marcory Zone 4C, Rue Pierre et Marie Curie', 1, 3);

-- 3. Catégories
INSERT INTO categorie (id_categorie, libelle_categorie, description) VALUES
(1, 'Poulets de chair', 'Poulets fermiers nourris au maïs et soja local, chair tendre et savoureuse.'),
(2, 'Pintades', 'Pintades fermières élevées en plein air, idéales pour grillades et braisés.'),
(3, 'Dindes', 'Dindes fermières de gros calibre pour réceptions, hôtels et restaurants.'),
(4, 'Pondeuses de réforme', 'Poules pondeuses fermières à chair ferme pour sauces traditionnelles.'),
(5, 'Œufs en plateau', 'Plateaux de 30 œufs extra-frais ramassés quotidiennement.'),
(6, 'Œufs en carton', 'Cartons professionnels de 12 plateaux (360 œufs) pour restaurants et pâtisseries.');

-- 4. Produits
INSERT INTO produit (id_produit, designation, description, unite_vente, calibre, prix_unitaire, options_preparation, actif, id_categorie) VALUES
(1, 'Poulet de chair Standard', 'Poulet de chair élevé 45 jours en ferme à Bingerville, abattage à la demande ou livraison vivant.', 'Pièce', '1,4 - 1,6 kg', 3500.00, '["vivant", "plume_vide", "decoupe"]', 1, 1),
(2, 'Poulet de chair Géant', 'Gros poulet de chair charnu, idéal pour les familles et les restaurateurs.', 'Pièce', '1,9 - 2,2 kg', 4500.00, '["vivant", "plume_vide", "decoupe"]', 1, 1),
(3, 'Pintade Fermière d''Abidjan', 'Pintade à la chair fine et goûteuse, parfaite pour les maquis et événements.', 'Pièce', '1,2 - 1,4 kg', 5000.00, '["vivant", "plume_vide", "decoupe"]', 1, 2),
(4, 'Dinde Fermière Entière', 'Dinde de ferme élevée sans hormones, traçabilité par lot garantie.', 'Pièce', '4,5 - 5,5 kg', 18000.00, '["vivant", "plume_vide", "decoupe"]', 1, 3),
(5, 'Poule Pondeuse de Réforme', 'Poule pondeuse de 18 mois à chair ferme, appréciée pour le kedjenou.', 'Pièce', '1,6 - 1,8 kg', 3000.00, '["vivant", "plume_vide", "decoupe"]', 1, 4),
(6, 'Plateau de 30 Œufs Frais (Calibre Moyen)', 'Œufs frais de poules élevées au sol, triés et datés du jour de ponte.', 'Plateau (30 œufs)', 'Moyen (53-63 g)', 2400.00, '["standard"]', 1, 5),
(7, 'Plateau de 30 Œufs Frais (Gros Calibre)', 'Gros œufs à coquille brune foncée, jaune bien coloré.', 'Plateau (30 œufs)', 'Gros (63-73 g)', 2800.00, '["standard"]', 1, 5),
(8, 'Carton Pro 360 Œufs Frais', 'Conditionnement grossiste de 12 plateaux de 30 œufs pour professionnels.', 'Carton (360 œufs)', 'Moyen (53-63 g)', 26500.00, '["standard"]', 1, 6);

-- 5. Lots de stock (dates relatives à CURDATE() pour tests FIFO & alertes DLC)
INSERT INTO lot_stock (id_lot, numero_lot, quantite_initiale, quantite_restante, date_production, date_limite_cons, id_produit) VALUES
-- Poulet de chair Standard : un lot en alerte J+2, un lot frais J+6, et un lot périmé en stock (non vendable RG5)
(1, 'LOT-PC-PERIME-01', 10, 4, DATE_SUB(CURDATE(), INTERVAL 6 DAY), DATE_SUB(CURDATE(), INTERVAL 1 DAY), 1),
(2, 'LOT-PC-J2-01', 25, 8, DATE_SUB(CURDATE(), INTERVAL 3 DAY), DATE_ADD(CURDATE(), INTERVAL 2 DAY), 1),
(3, 'LOT-PC-FRESH-02', 60, 52, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 6 DAY), 1),

-- Poulet de chair Géant
(4, 'LOT-PG-J2-01', 20, 6, DATE_SUB(CURDATE(), INTERVAL 2 DAY), DATE_ADD(CURDATE(), INTERVAL 2 DAY), 2),
(5, 'LOT-PG-FRESH-02', 45, 45, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 7 DAY), 2),

-- Pintade Fermière
(6, 'LOT-PIN-01', 30, 28, DATE_SUB(CURDATE(), INTERVAL 1 DAY), DATE_ADD(CURDATE(), INTERVAL 5 DAY), 3),
(7, 'LOT-PIN-02', 25, 25, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 8 DAY), 3),

-- Dinde Fermière
(8, 'LOT-DIN-01', 12, 10, DATE_SUB(CURDATE(), INTERVAL 1 DAY), DATE_ADD(CURDATE(), INTERVAL 6 DAY), 4),

-- Poule Pondeuse de Réforme
(9, 'LOT-PON-01', 40, 35, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 5 DAY), 5),

-- Plateau 30 Œufs Moyen : lot J+2 (alerte fraîcheur) + lot frais J+14
(10, 'LOT-OEUF-M-01', 30, 12, DATE_SUB(CURDATE(), INTERVAL 12 DAY), DATE_ADD(CURDATE(), INTERVAL 2 DAY), 6),
(11, 'LOT-OEUF-M-02', 80, 75, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 6),

-- Plateau 30 Œufs Gros
(12, 'LOT-OEUF-G-01', 50, 48, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 7),

-- Carton Pro 360 Œufs
(13, 'LOT-CART-01', 20, 18, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 8);

-- 6. Commandes de démonstration
-- Commande 1 : LIVREE (historique 7 jours)
INSERT INTO commande (id_commande, reference, statut_commande, sous_total, frais_livraison, montant_total, adresse_livraison, creneau_debut, creneau_fin, mode_paiement, date_commande, id_client, id_zone) VALUES
(1, 'AVR-261207-DEMO01', 'LIVREE', 26500.00, 1500.00, 28000.00, 'Cocody Riviera Palmeraie, Rue des Jardins Lot 14', CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 10:00:00'), CONCAT(DATE_SUB(CURDATE(), INTERVAL 2 DAY), ' 12:00:00'), 'MOBILE_MONEY', DATE_SUB(NOW(), INTERVAL 2 DAY), 4, 1),
-- Commande 2 : PRETE & affectée au livreur1 (OTP démo = 123456)
(2, 'AVR-261209-DEMO02', 'PRETE', 11800.00, 1500.00, 13300.00, 'Marcory Zone 4C, Rue Pierre et Marie Curie', CONCAT(DATE_ADD(CURDATE(), INTERVAL 1 DAY), ' 10:00:00'), CONCAT(DATE_ADD(CURDATE(), INTERVAL 1 DAY), ' 12:00:00'), 'A_LA_LIVRAISON', DATE_SUB(NOW(), INTERVAL 3 HOUR), 5, 3),
-- Commande 3 : CONFIRMEE (à préparer par l'éleveur)
(3, 'AVR-261209-DEMO03', 'CONFIRMEE', 14000.00, 1500.00, 15500.00, 'Cocody Riviera Palmeraie, Rue des Jardins Lot 14', CONCAT(DATE_ADD(CURDATE(), INTERVAL 1 DAY), ' 14:00:00'), CONCAT(DATE_ADD(CURDATE(), INTERVAL 1 DAY), ' 16:00:00'), 'MOBILE_MONEY', DATE_SUB(NOW(), INTERVAL 1 HOUR), 4, 1);

-- Lignes de commande
INSERT INTO ligne_commande (id_ligne, quantite, preparation_choisie, prix_applique, id_commande, id_produit) VALUES
(1, 5, 'plume_vide', 3500.00, 1, 1),
(2, 2, 'plume_vide', 4500.00, 1, 2),
(3, 2, 'decoupe', 3500.00, 2, 1),
(4, 2, 'standard', 2400.00, 2, 6),
(5, 4, 'plume_vide', 3500.00, 3, 1);

-- Allocations FIFO
INSERT INTO allocation_lot (id_ligne, id_lot, quantite) VALUES
(1, 3, 5),
(2, 4, 2),
(3, 2, 2),
(4, 10, 2),
(5, 2, 4);

-- Paiements
INSERT INTO paiement (id_paiement, mode_paiement, operateur, reference_operateur, montant_paye, statut_paiement, date_paiement, id_commande) VALUES
(1, 'MOBILE_MONEY', 'WAVE', 'WV-DEMO-901245', 28000.00, 'PAYE', DATE_SUB(NOW(), INTERVAL 2 DAY), 1),
(2, 'A_LA_LIVRAISON', NULL, NULL, 13300.00, 'EN_ATTENTE', NULL, 2),
(3, 'MOBILE_MONEY', 'ORANGE_MONEY', 'OM-DEMO-448120', 15500.00, 'PAYE', DATE_SUB(NOW(), INTERVAL 1 HOUR), 3);

-- Livraisons (OTP démo pour les 3 commandes = 123456)
INSERT INTO livraison (id_livraison, otp_hash, otp_tentatives, statut_livraison, date_affectation, date_remise_reelle, latitude, longitude, id_commande, id_livreur) VALUES
(1, '00dc3bf7f0e39074e4c83bda33c60a2a828375328f7a0558e0272155e24a043b', 0, 'LIVREE', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY), 5.3599517, -3.9673412, 1, 2),
(2, '00dc3bf7f0e39074e4c83bda33c60a2a828375328f7a0558e0272155e24a043b', 0, 'AFFECTEE', DATE_SUB(NOW(), INTERVAL 1 HOUR), NULL, NULL, NULL, 2, 2),
(3, '00dc3bf7f0e39074e4c83bda33c60a2a828375328f7a0558e0272155e24a043b', 0, 'EN_ATTENTE', NULL, NULL, NULL, NULL, 3, NULL);

-- Historique statuts
INSERT INTO commande_historique (ancien_statut, nouveau_statut, date_changement, id_commande, id_acteur) VALUES
(NULL, 'EN_ATTENTE', DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 4),
('EN_ATTENTE', 'CONFIRMEE', DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 4),
('CONFIRMEE', 'EN_PREPARATION', DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 1),
('EN_PREPARATION', 'PRETE', DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 1),
('PRETE', 'EN_ROUTE', DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 2),
('EN_ROUTE', 'LIVREE', DATE_SUB(NOW(), INTERVAL 2 DAY), 1, 2),

(NULL, 'CONFIRMEE', DATE_SUB(NOW(), INTERVAL 3 HOUR), 2, 5),
('CONFIRMEE', 'EN_PREPARATION', DATE_SUB(NOW(), INTERVAL 2 HOUR), 2, 1),
('EN_PREPARATION', 'PRETE', DATE_SUB(NOW(), INTERVAL 1 HOUR), 2, 1),

(NULL, 'EN_ATTENTE', DATE_SUB(NOW(), INTERVAL 1 HOUR), 3, 4),
('EN_ATTENTE', 'CONFIRMEE', DATE_SUB(NOW(), INTERVAL 1 HOUR), 3, 4);
