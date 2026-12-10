<?php
declare(strict_types=1);

namespace AvivaRide\Core;

use AvivaRide\Config\Database;

final class AuthMiddleware
{
    public static function authenticate(Request $request): array
    {
        $token = $request->getBearerToken();
        if ($token === null || $token === '') {
            throw new AppException('UNAUTHORIZED', 'Authentification requise.', 401);
        }

        $claims = Jwt::decode($token);
        $userId = (int)($claims['sub'] ?? 0);
        if ($userId <= 0) {
            throw new AppException('INVALID_TOKEN', 'Jeton utilisateur invalide.', 401);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT u.id_utilisateur, u.nom_complet, u.telephone, u.email, u.role_user, u.adresse_defaut, u.actif, u.id_zone, z.commune, z.frais_livraison
             FROM utilisateur u
             LEFT JOIN zone_livraison z ON z.id_zone = u.id_zone
             WHERE u.id_utilisateur = :id'
        );
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch();

        if (!$user || (int)$user['actif'] !== 1) {
            throw new AppException('UNAUTHORIZED', 'Compte introuvable ou désactivé.', 401);
        }

        return $user;
    }

    public static function requireRole(Request $request, array $allowedRoles): array
    {
        $user = self::authenticate($request);
        if (!in_array($user['role_user'], $allowedRoles, true)) {
            throw new AppException(
                'FORBIDDEN',
                'Accès refusé : droits insuffisants pour cette ressource.',
                403
            );
        }
        return $user;
    }
}
