<?php
declare(strict_types=1);

namespace AvivaRide\Controllers;

use AvivaRide\Config\Database;
use AvivaRide\Config\Env;
use AvivaRide\Core\AppException;
use AvivaRide\Core\AuthMiddleware;
use AvivaRide\Core\Jwt;
use AvivaRide\Core\Request;
use AvivaRide\Core\Response;
use AvivaRide\Services\PasswordResetService;

final class AuthController
{
    public static function register(Request $request): void
    {
        $nomComplet = trim((string)$request->input('nom_complet', ''));
        $telephone = trim((string)$request->input('telephone', ''));
        $email = strtolower(trim((string)$request->input('email', '')));
        $password = (string)$request->input('mot_de_passe', '');
        $adresse = trim((string)$request->input('adresse_defaut', ''));
        $idZone = $request->input('id_zone', null);
        $idZoneInt = ($idZone !== null && $idZone !== '') ? (int)$idZone : null;

        $errors = [];
        if (mb_strlen($nomComplet) < 3) {
            $errors['nom_complet'] = 'Le nom complet doit contenir au moins 3 caractères.';
        }
        if (mb_strlen($telephone) < 8) {
            $errors['telephone'] = 'Numéro de téléphone invalide.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Adresse e-mail invalide.';
        }
        if (strlen($password) < 8) {
            $errors['mot_de_passe'] = 'Le mot de passe doit contenir au moins 8 caractères.';
        }
        if ($errors !== []) {
            throw new AppException('VALIDATION_ERROR', 'Veuillez corriger les champs saisis.', 422, $errors);
        }

        $pdo = Database::getConnection();

        if ($idZoneInt !== null) {
            $stmtZ = $pdo->prepare('SELECT id_zone FROM zone_livraison WHERE id_zone = :id');
            $stmtZ->execute([':id' => $idZoneInt]);
            if (!$stmtZ->fetch()) {
                throw new AppException('ZONE_NOT_FOUND', 'Zone de livraison introuvable.', 404);
            }
        }

        $stmtCheck = $pdo->prepare('SELECT id_utilisateur FROM utilisateur WHERE email = :email');
        $stmtCheck->execute([':email' => $email]);
        if ($stmtCheck->fetch()) {
            throw new AppException('EMAIL_EXISTS', 'Un compte existe déjà avec cette adresse e-mail.', 409);
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);

        // RG1 : L'inscription en ligne crée toujours un compte CLIENT.
        $stmtIns = $pdo->prepare(
            'INSERT INTO utilisateur (nom_complet, telephone, email, mot_de_passe_hash, role_user, adresse_defaut, actif, id_zone)
             VALUES (:nom, :tel, :email, :hash, "CLIENT", :adresse, 1, :id_zone)'
        );
        $stmtIns->execute([
            ':nom'     => $nomComplet,
            ':tel'     => $telephone,
            ':email'   => $email,
            ':hash'    => $hash,
            ':adresse' => $adresse !== '' ? $adresse : null,
            ':id_zone' => $idZoneInt,
        ]);

        $userId = (int)$pdo->lastInsertId();
        $user = self::fetchPublicUser($pdo, $userId);
        $token = Jwt::encode([
            'sub'  => $userId,
            'role' => 'CLIENT',
        ]);

        Response::success([
            'token'      => $token,
            'expires_in' => Env::getInt('JWT_TTL_SECONDS', 28800),
            'user'       => $user,
        ], 201);
    }

    public static function login(Request $request): void
    {
        $email = strtolower(trim((string)$request->input('email', '')));
        $password = (string)$request->input('mot_de_passe', '');

        if ($email === '' || $password === '') {
            throw new AppException('VALIDATION_ERROR', 'Adresse e-mail et mot de passe requis.', 422);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT id_utilisateur, mot_de_passe_hash, role_user, actif
             FROM utilisateur
             WHERE email = :email'
        );
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch();

        // Sécurité 7.1 : message identique pour e-mail inconnu et mot de passe faux
        if (!$row || (int)$row['actif'] !== 1 || !password_verify($password, (string)$row['mot_de_passe_hash'])) {
            throw new AppException('INVALID_CREDENTIALS', 'Adresse e-mail ou mot de passe incorrect.', 401);
        }

        $userId = (int)$row['id_utilisateur'];
        $token = Jwt::encode([
            'sub'  => $userId,
            'role' => $row['role_user'],
        ]);

        Response::success([
            'token'      => $token,
            'expires_in' => Env::getInt('JWT_TTL_SECONDS', 28800),
            'user'       => self::fetchPublicUser($pdo, $userId),
        ]);
    }

    public static function me(Request $request): void
    {
        $user = AuthMiddleware::authenticate($request);
        $user['id_utilisateur'] = (int)$user['id_utilisateur'];
        $user['id_zone'] = $user['id_zone'] !== null ? (int)$user['id_zone'] : null;
        $user['frais_livraison'] = $user['frais_livraison'] !== null ? (float)$user['frais_livraison'] : null;
        unset($user['actif']);

        Response::success(['user' => $user]);
    }

    public static function forgotPassword(Request $request): void
    {
        $email = (string)$request->input('email', '');
        $pdo = Database::getConnection();
        $result = PasswordResetService::requestReset($pdo, $email);
        Response::success($result);
    }

    public static function resetPassword(Request $request): void
    {
        $email = (string)$request->input('email', '');
        $code = (string)$request->input('code', '');
        $newPassword = (string)$request->input('nouveau_mot_de_passe', '');

        $pdo = Database::getConnection();
        PasswordResetService::resetPassword($pdo, $email, $code, $newPassword);

        Response::success([
            'message' => 'Mot de passe réinitialisé avec succès. Vous pouvez maintenant vous connecter.',
        ]);
    }

    private static function fetchPublicUser(\PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare(
            'SELECT u.id_utilisateur, u.nom_complet, u.telephone, u.email, u.role_user, u.adresse_defaut,
                    u.id_zone, z.commune, z.frais_livraison
             FROM utilisateur u
             LEFT JOIN zone_livraison z ON z.id_zone = u.id_zone
             WHERE u.id_utilisateur = :id'
        );
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch();
        $user['id_utilisateur'] = (int)$user['id_utilisateur'];
        $user['id_zone'] = $user['id_zone'] !== null ? (int)$user['id_zone'] : null;
        $user['frais_livraison'] = $user['frais_livraison'] !== null ? (float)$user['frais_livraison'] : null;
        return $user;
    }
}
