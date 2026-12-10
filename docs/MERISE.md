# Conception MERISE — AvivaRide

Ce document formalise la modélisation du système d'information **AvivaRide** selon la méthode MERISE (MCD, MLD, MPD, MCT/MOT), conformément au cahier des charges.

---

## 1. Modèle Conceptuel des Données (MCD)

L'entité `LOT_STOCK` est au cœur de la traçabilité et du déstockage FIFO. La table d'association `ALLOCATION_LOT` relie chaque ligne de commande aux lots prélevés (cardinalité `1,n` — `0,n`).

```mermaid
erDiagram
    ZONE_LIVRAISON ||--o{ UTILISATEUR : "reside_dans"
    ZONE_LIVRAISON ||--o{ COMMANDE : "desservie_par"
    UTILISATEUR ||--o{ COMMANDE : "passe (CLIENT)"
    UTILISATEUR ||--o{ LIVRAISON : "effectue (LIVREUR)"
    UTILISATEUR ||--o{ COMMANDE_HISTORIQUE : "declenche"
    CATEGORIE ||--o{ PRODUIT : "regroupe"
    PRODUIT ||--o{ LOT_STOCK : "se_decline_en"
    PRODUIT ||--o{ LIGNE_COMMANDE : "figure_dans"
    COMMANDE ||--|{ LIGNE_COMMANDE : "contient"
    COMMANDE ||--|| PAIEMENT : "donne_lieu_a"
    COMMANDE ||--|| LIVRAISON : "fait_objet_de"
    COMMANDE ||--o{ COMMANDE_HISTORIQUE : "trace"
    LIGNE_COMMANDE ||--|{ ALLOCATION_LOT : "puise_dans"
    LOT_STOCK ||--o{ ALLOCATION_LOT : "alloue_a"
```

---

## 2. Modèle Logique des Données (MLD)

- `ZONE_LIVRAISON` (**id_zone**, commune, frais_livraison)
- `UTILISATEUR` (**id_utilisateur**, nom_complet, telephone, email, mot_de_passe_hash, role_user, adresse_defaut, actif, #id_zone)
- `CATEGORIE` (**id_categorie**, libelle_categorie, description)
- `PRODUIT` (**id_produit**, designation, description, unite_vente, calibre, prix_unitaire, options_preparation, actif, #id_categorie)
- `LOT_STOCK` (**id_lot**, numero_lot, quantite_initiale, quantite_restante, date_production, date_limite_cons, #id_produit)
- `COMMANDE` (**id_commande**, reference, statut_commande, sous_total, frais_livraison, montant_total, adresse_livraison, creneau_debut, creneau_fin, mode_paiement, date_commande, #id_client, #id_zone)
- `LIGNE_COMMANDE` (**id_ligne**, quantite, preparation_choisie, prix_applique, #id_commande, #id_produit)
- `ALLOCATION_LOT` (**#id_ligne**, **#id_lot**, quantite)
- `PAIEMENT` (**id_paiement**, mode_paiement, operateur, reference_operateur, montant_paye, statut_paiement, date_paiement, #id_commande)
- `LIVRAISON` (**id_livraison**, otp_hash, otp_tentatives, statut_livraison, date_affectation, date_remise_reelle, latitude, longitude, #id_commande, #id_livreur)
- `COMMANDE_HISTORIQUE` (**id_historique**, ancien_statut, nouveau_statut, date_changement, #id_commande, #id_acteur)

Le MPD correspondant est implémenté dans [schema.sql](file:///c:/Users/ekoua/Desktop/AvivaRide_2/database/schema.sql).

---

## 3. Modèle Conceptuel des Traitements (MCT) & Cycle de vie

```mermaid
stateDiagram-v2
    [*] --> EN_ATTENTE : "Validation panier (Mobile Money / Carte)"
    [*] --> CONFIRMEE : "Validation panier (Paiement à la livraison)"
    EN_ATTENTE --> CONFIRMEE : "Paiement confirmé"
    CONFIRMEE --> EN_PREPARATION : "Éleveur lance la préparation"
    EN_PREPARATION --> PRETE : "Éleveur déclare la commande prête"
    PRETE --> EN_ROUTE : "Livreur démarre la course"
    EN_ROUTE --> LIVREE : "Livreur saisit l'OTP exact (et encaisse si cash)"

    EN_ATTENTE --> ANNULEE : "Client / Admin annule"
    CONFIRMEE --> ANNULEE : "Client / Admin annule"
    EN_PREPARATION --> ANNULEE : "Admin annule"
    PRETE --> ANNULEE : "Admin annule"
```

---

## 4. Modèle Organisationnel des Traitements (MOT)

| Processus | Poste de travail | Déclencheur | Règles appliquées |
|---|---|---|---|
| **1. Prise de commande** | Client (`CLIENT`) | Validation du panier en 3 étapes | RG3, RG4 (FIFO verrouillé), RG5 (DLC ≥ J+1), RG6 (calcul serveur), RG8 (OTP HMAC-SHA256) |
| **1 bis. Paiement en ligne** | Client (`CLIENT`) | Choix Mobile Money ou Carte | Conservation de la seule référence opérateur (aucun n° carte/tél. enregistré) |
| **2. Préparation & fraîcheur** | Éleveur (`ADMIN`) | Commande `CONFIRMEE` / Alerte DLC J-2 | Bon de préparation imprimable avec lots FIFO, affectation livreur |
| **3. Expédition & clôture** | Livreur (`LIVREUR`) | Commande `PRETE` et course affectée | Démarrage obligatoire avant OTP, blocage à 5 essais faux (RG8), encaissement cash à la remise (RG9) |
