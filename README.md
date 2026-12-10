# AvivaRide — Plateforme e-commerce avicole (Abidjan)

Plateforme web de vente directe et de livraison de volailles et d'œufs frais à Abidjan, développée sans framework avec **HTML5 / CSS3 / JavaScript (ES2020) / Bootstrap 5** en frontend et **PHP 8 (API REST JSON, PDO)** / **MySQL 8 / MariaDB 10.4+** en backend.

---

## Fonctionnalités principales

### 1. Module Client / Acheteur (`index.html`, `commande.html`, `suivi.html`)
- Catalogue avec recherche, filtre par catégorie, stock disponible (hors lots < J+1), date de production et prochaine DLC.
- Choix de préparation par ligne (`vivant`, `plume_vide`, `decoupe`, `standard`).
- Panier persistant dans le navigateur (`localStorage`) et panier latéral.
- Parcours de commande en **3 étapes** : panier, choix de la commune d'Abidjan + adresse + créneau (`08h-10h`, `10h-12h`, `14h-16h`, `16h-18h`, délai min. 2 h), paiement (`MOBILE_MONEY`, `CARTE`, `A_LA_LIVRAISON`).
- Suivi en temps réel, historique daté, traçabilité des lots FIFO d'origine, annulation avant préparation.

### 2. Module Éleveur / Administrateur (`admin.html`)
- Tableau de bord : commandes et chiffre d'affaires du jour, ventes sur 7 jours, top produits, commandes par statut.
- Gestion des commandes : filtres, passage en préparation puis prête, annulation avec restitution FIFO et remboursement, **bon de préparation imprimable** avec lots à prélever, affectation du livreur.
- Stocks par lots et **alertes fraîcheur** (seuil J-2 configurable + lots périmés).
- Gestion du catalogue (création, modification, activation).

### 3. Module Logistique / Livreur (`livreur.html`)
- Liste des courses affectées triées par commune et créneau, avec montant à encaisser et lien d'itinéraire Google Maps.
- Démarrage autorisé uniquement si la commande est `PRETE`.
- Remise sécurisée par **code OTP à 6 chiffres** (stocké uniquement en HMAC-SHA256), géolocalisation optionnelle, blocage automatique après 5 tentatives erronées, encaissement automatique des paiements à la livraison (RG9).

---

## Installation et lancement rapide

### 1. Base de données MySQL / MariaDB
Importer le schéma et le jeu de données initial :
```bash
mysql -u root < database/schema.sql
mysql -u root < database/seed.sql
```

### 2. Configuration `.env`
Copier `.env.example` vers `.env` et adapter les accès MySQL et secrets (`JWT_SECRET`, `OTP_SECRET`) :
```bash
cp .env.example .env
```

### 3. Lancer avec le serveur intégré PHP
```bash
php -S 127.0.0.1:8000 -t public public/router.php
```
Puis ouvrir `http://127.0.0.1:8000/` dans votre navigateur.

*(Sous Apache XAMPP/WAMP, pointer un VirtualHost ou accéder via `public/`, le fichier `public/.htaccess` redirige `/api/*` vers `public/api/index.php`.)*

---

## Comptes de démonstration

| Rôle | E-mail | Mot de passe |
|---|---|---|
| **CLIENT** | `client@avivaride.ci` | `Client1234!` |
| **CLIENT (Pro)** | `resto@avivaride.ci` | `Client1234!` |
| **ADMIN (Éleveur)** | `admin@avivaride.ci` | `Admin1234!` |
| **LIVREUR 1** | `livreur1@avivaride.ci` | `Livreur1234!` |
| **LIVREUR 2** | `livreur2@avivaride.ci` | `Livreur1234!` |

> Note : Pour la commande de démonstration pré-affectée `AVR-261209-DEMO02`, le code OTP de test est `123456`. Lors de la création de nouvelles commandes en mode `SMS_SIMULATION=true`, le SMS OTP simulé est journalisé dans `storage/logs/sms_otp.log` et affiché dans le récapitulatif client.

---

## Exécution des tests automatisés

```bash
php tests/api_test.php
```
