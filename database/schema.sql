-- ============================================================================
-- AvivaRide - Modèle Physique de Données (MPD)
-- Compatible MySQL 8.0+ et MariaDB 10.4+ (InnoDB, utf8mb4)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS avivaride
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE avivaride;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS password_reset;
DROP TABLE IF EXISTS commande_historique;
DROP TABLE IF EXISTS livraison;
DROP TABLE IF EXISTS paiement;
DROP TABLE IF EXISTS allocation_lot;
DROP TABLE IF EXISTS ligne_commande;
DROP TABLE IF EXISTS commande;
DROP TABLE IF EXISTS lot_stock;
DROP TABLE IF EXISTS produit;
DROP TABLE IF EXISTS categorie;
DROP TABLE IF EXISTS utilisateur;
DROP TABLE IF EXISTS zone_livraison;
SET FOREIGN_KEY_CHECKS = 1;

-- 1. ZONE_LIVRAISON
CREATE TABLE zone_livraison (
    id_zone INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    commune VARCHAR(100) NOT NULL,
    frais_livraison DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    CONSTRAINT uq_zone_commune UNIQUE (commune),
    CONSTRAINT chk_zone_frais CHECK (frais_livraison >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. UTILISATEUR
CREATE TABLE utilisateur (
    id_utilisateur INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nom_complet VARCHAR(150) NOT NULL,
    telephone VARCHAR(30) NOT NULL,
    email VARCHAR(150) NOT NULL,
    mot_de_passe_hash VARCHAR(255) NOT NULL,
    role_user ENUM('CLIENT', 'ADMIN', 'LIVREUR') NOT NULL DEFAULT 'CLIENT',
    adresse_defaut VARCHAR(255) NULL,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    id_zone INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_utilisateur_email UNIQUE (email),
    CONSTRAINT fk_utilisateur_zone FOREIGN KEY (id_zone)
        REFERENCES zone_livraison(id_zone)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_utilisateur_role ON utilisateur(role_user, actif);

-- 3. CATEGORIE
CREATE TABLE categorie (
    id_categorie INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    libelle_categorie VARCHAR(100) NOT NULL,
    description TEXT NULL,
    CONSTRAINT uq_categorie_libelle UNIQUE (libelle_categorie)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. PRODUIT
CREATE TABLE produit (
    id_produit INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    designation VARCHAR(150) NOT NULL,
    description TEXT NULL,
    unite_vente VARCHAR(60) NOT NULL,
    calibre VARCHAR(60) NULL,
    prix_unitaire DECIMAL(10,2) NOT NULL,
    options_preparation JSON NOT NULL,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    id_categorie INT UNSIGNED NOT NULL,
    CONSTRAINT chk_produit_prix CHECK (prix_unitaire > 0),
    CONSTRAINT fk_produit_categorie FOREIGN KEY (id_categorie)
        REFERENCES categorie(id_categorie)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_produit_categorie_actif ON produit(id_categorie, actif);

-- 5. LOT_STOCK (au cœur de la traçabilité et du FIFO)
CREATE TABLE lot_stock (
    id_lot INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    numero_lot VARCHAR(40) NOT NULL,
    quantite_initiale INT UNSIGNED NOT NULL,
    quantite_restante INT UNSIGNED NOT NULL,
    date_production DATE NOT NULL,
    date_limite_cons DATE NOT NULL,
    id_produit INT UNSIGNED NOT NULL,
    CONSTRAINT uq_lot_numero UNIQUE (numero_lot),
    CONSTRAINT chk_lot_quantite CHECK (quantite_restante <= quantite_initiale),
    CONSTRAINT chk_lot_dates CHECK (date_limite_cons >= date_production),
    CONSTRAINT fk_lot_produit FOREIGN KEY (id_produit)
        REFERENCES produit(id_produit)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Index critique pour la recherche FIFO (produit, DLC)
CREATE INDEX idx_lot_fifo ON lot_stock(id_produit, date_limite_cons);

-- 6. COMMANDE
CREATE TABLE commande (
    id_commande INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reference VARCHAR(24) NOT NULL,
    statut_commande ENUM(
        'EN_ATTENTE',
        'CONFIRMEE',
        'EN_PREPARATION',
        'PRETE',
        'EN_ROUTE',
        'LIVREE',
        'ANNULEE'
    ) NOT NULL DEFAULT 'EN_ATTENTE',
    sous_total DECIMAL(10,2) NOT NULL,
    frais_livraison DECIMAL(10,2) NOT NULL,
    montant_total DECIMAL(10,2) NOT NULL,
    adresse_livraison VARCHAR(255) NOT NULL,
    creneau_debut DATETIME NOT NULL,
    creneau_fin DATETIME NOT NULL,
    mode_paiement ENUM('MOBILE_MONEY', 'CARTE', 'A_LA_LIVRAISON') NOT NULL,
    date_commande DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    id_client INT UNSIGNED NOT NULL,
    id_zone INT UNSIGNED NOT NULL,
    CONSTRAINT uq_commande_reference UNIQUE (reference),
    CONSTRAINT chk_commande_creneau CHECK (creneau_fin > creneau_debut),
    CONSTRAINT fk_commande_client FOREIGN KEY (id_client)
        REFERENCES utilisateur(id_utilisateur)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_commande_zone FOREIGN KEY (id_zone)
        REFERENCES zone_livraison(id_zone)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Index de suivi (client, statut) et tableaux de bord
CREATE INDEX idx_commande_client_statut ON commande(id_client, statut_commande);
CREATE INDEX idx_commande_statut_date ON commande(statut_commande, date_commande);

-- 7. LIGNE_COMMANDE
CREATE TABLE ligne_commande (
    id_ligne INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    quantite INT UNSIGNED NOT NULL,
    preparation_choisie VARCHAR(50) NOT NULL,
    prix_applique DECIMAL(10,2) NOT NULL,
    id_commande INT UNSIGNED NOT NULL,
    id_produit INT UNSIGNED NOT NULL,
    CONSTRAINT chk_ligne_quantite CHECK (quantite > 0),
    CONSTRAINT fk_ligne_commande FOREIGN KEY (id_commande)
        REFERENCES commande(id_commande)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_ligne_produit FOREIGN KEY (id_produit)
        REFERENCES produit(id_produit)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. ALLOCATION_LOT (relation N:M entre ligne_commande et lot_stock)
CREATE TABLE allocation_lot (
    id_ligne INT UNSIGNED NOT NULL,
    id_lot INT UNSIGNED NOT NULL,
    quantite INT UNSIGNED NOT NULL,
    PRIMARY KEY (id_ligne, id_lot),
    CONSTRAINT chk_allocation_quantite CHECK (quantite > 0),
    CONSTRAINT fk_allocation_ligne FOREIGN KEY (id_ligne)
        REFERENCES ligne_commande(id_ligne)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_allocation_lot FOREIGN KEY (id_lot)
        REFERENCES lot_stock(id_lot)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. PAIEMENT
CREATE TABLE paiement (
    id_paiement INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mode_paiement ENUM('MOBILE_MONEY', 'CARTE', 'A_LA_LIVRAISON') NOT NULL,
    operateur VARCHAR(50) NULL,
    reference_operateur VARCHAR(100) NULL,
    montant_paye DECIMAL(10,2) NOT NULL,
    statut_paiement ENUM('EN_ATTENTE', 'PAYE', 'ECHEC', 'REMBOURSE') NOT NULL DEFAULT 'EN_ATTENTE',
    date_paiement DATETIME NULL,
    id_commande INT UNSIGNED NOT NULL,
    CONSTRAINT uq_paiement_commande UNIQUE (id_commande),
    CONSTRAINT fk_paiement_commande FOREIGN KEY (id_commande)
        REFERENCES commande(id_commande)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. LIVRAISON
CREATE TABLE livraison (
    id_livraison INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    otp_hash CHAR(64) NOT NULL,
    otp_tentatives TINYINT UNSIGNED NOT NULL DEFAULT 0,
    statut_livraison ENUM('EN_ATTENTE', 'AFFECTEE', 'EN_ROUTE', 'LIVREE', 'BLOQUEE', 'ANNULEE') NOT NULL DEFAULT 'EN_ATTENTE',
    date_affectation DATETIME NULL,
    date_remise_reelle DATETIME NULL,
    latitude DECIMAL(10,7) NULL,
    longitude DECIMAL(10,7) NULL,
    id_commande INT UNSIGNED NOT NULL,
    id_livreur INT UNSIGNED NULL,
    CONSTRAINT uq_livraison_commande UNIQUE (id_commande),
    CONSTRAINT fk_livraison_commande FOREIGN KEY (id_commande)
        REFERENCES commande(id_commande)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_livraison_livreur FOREIGN KEY (id_livreur)
        REFERENCES utilisateur(id_utilisateur)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_livraison_livreur_statut ON livraison(id_livreur, statut_livraison);

-- 11. COMMANDE_HISTORIQUE
CREATE TABLE commande_historique (
    id_historique INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ancien_statut VARCHAR(30) NULL,
    nouveau_statut VARCHAR(30) NOT NULL,
    date_changement DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    id_commande INT UNSIGNED NOT NULL,
    id_acteur INT UNSIGNED NOT NULL,
    CONSTRAINT fk_historique_commande FOREIGN KEY (id_commande)
        REFERENCES commande(id_commande)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_historique_acteur FOREIGN KEY (id_acteur)
        REFERENCES utilisateur(id_utilisateur)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_historique_commande ON commande_historique(id_commande, date_changement);

-- 12. PASSWORD_RESET (réinitialisation sécurisée du mot de passe)
CREATE TABLE password_reset (
    id_reset INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_utilisateur INT UNSIGNED NOT NULL,
    code_hash CHAR(64) NOT NULL,
    tentatives TINYINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reset_utilisateur FOREIGN KEY (id_utilisateur)
        REFERENCES utilisateur(id_utilisateur)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_reset_user_expires ON password_reset(id_utilisateur, expires_at);
