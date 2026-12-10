<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use AvivaRide\Core\Request;
use AvivaRide\Core\Router;
use AvivaRide\Controllers\AuthController;
use AvivaRide\Controllers\CatalogueController;
use AvivaRide\Controllers\CommandeController;
use AvivaRide\Controllers\AdminController;
use AvivaRide\Controllers\LivreurController;

$router = new Router();

// Authentification
$router->add('POST', '/auth/register', [AuthController::class, 'register']);
$router->add('POST', '/auth/login', [AuthController::class, 'login']);
$router->add('GET', '/auth/me', [AuthController::class, 'me']);
$router->add('POST', '/auth/forgot-password', [AuthController::class, 'forgotPassword']);
$router->add('POST', '/auth/reset-password', [AuthController::class, 'resetPassword']);

// Catalogue et configuration publique
$router->add('GET', '/produits', [CatalogueController::class, 'listProduits']);
$router->add('GET', '/produits/{id}', [CatalogueController::class, 'getProduit']);
$router->add('GET', '/categories', [CatalogueController::class, 'listCategories']);
$router->add('GET', '/zones', [CatalogueController::class, 'listZones']);
$router->add('GET', '/config', [CatalogueController::class, 'getConfig']);

// Module Client / Commandes
$router->add('POST', '/commandes', [CommandeController::class, 'create']);
$router->add('GET', '/commandes', [CommandeController::class, 'list']);
$router->add('GET', '/commandes/{id}', [CommandeController::class, 'show']);
$router->add('POST', '/commandes/{id}/payer', [CommandeController::class, 'payer']);
$router->add('POST', '/commandes/{id}/annuler', [CommandeController::class, 'annuler']);

// Module Éleveur / Admin
$router->add('GET', '/admin/stats', [AdminController::class, 'stats']);
$router->add('GET', '/admin/commandes', [AdminController::class, 'listCommandes']);
$router->add('GET', '/admin/commandes/{id}', [AdminController::class, 'showCommande']);
$router->add('PATCH', '/admin/commandes/{id}/statut', [AdminController::class, 'updateStatut']);
$router->add('POST', '/admin/commandes/{id}/affecter', [AdminController::class, 'affecterLivreur']);
$router->add('GET', '/admin/lots', [AdminController::class, 'listLots']);
$router->add('POST', '/admin/lots', [AdminController::class, 'createLot']);
$router->add('GET', '/admin/alertes', [AdminController::class, 'listAlertes']);
$router->add('GET', '/admin/produits', [AdminController::class, 'listProduits']);
$router->add('POST', '/admin/produits', [AdminController::class, 'createProduit']);
$router->add('PUT', '/admin/produits/{id}', [AdminController::class, 'updateProduit']);
$router->add('GET', '/admin/livreurs', [AdminController::class, 'listLivreurs']);

// Module Logistique / Livreur
$router->add('GET', '/livreur/courses', [LivreurController::class, 'listCourses']);
$router->add('POST', '/livreur/courses/{id}/demarrer', [LivreurController::class, 'demarrer']);
$router->add('POST', '/livreur/courses/{id}/valider', [LivreurController::class, 'valider']);

$router->dispatch(Request::fromGlobals());
