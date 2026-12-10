<?php
declare(strict_types=1);

namespace AvivaRide\Services;

use PDO;
use Throwable;
use AvivaRide\Config\Env;
use AvivaRide\Core\AppException;

final class PasswordResetService
{
    public const EXPIRATION_MINUTES = 15;
    public const MAX_ATTEMPTS = 5;

    public static function requestReset(PDO $pdo, string $email): array
    {
        $normalizedEmail = strtolower(trim($email));
        if (!filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            throw new AppException('VALIDATION_ERROR', 'Adresse e-mail invalide.', 422, [
                'email' => 'Veuillez saisir une adresse e-mail valide.',
            ]);
        }

        $stmtUser = $pdo->prepare(
            'SELECT id_utilisateur, nom_complet, telephone, email, actif
             FROM utilisateur
             WHERE email = :email'
        );
        $stmtUser->execute([':email' => $normalizedEmail]);
        $user = $stmtUser->fetch();

        $response = [
            'message' => 'Si un compte actif correspond à cette adresse e-mail, un code de réinitialisation valide 15 minutes a été envoyé.',
        ];

        if (!$user || (int)$user['actif'] !== 1) {
            return $response;
        }

        $code = OtpService::generateCode();
        $codeHash = OtpService::hashCode($code);

        $pdo->beginTransaction();
        try {
            // Invalider les anciens codes non utilisés de cet utilisateur
            $pdo->prepare(
                'UPDATE password_reset
                 SET used_at = NOW()
                 WHERE id_utilisateur = :id AND used_at IS NULL'
            )->execute([':id' => (int)$user['id_utilisateur']]);

            $stmtIns = $pdo->prepare(
                'INSERT INTO password_reset (id_utilisateur, code_hash, tentatives, expires_at)
                 VALUES (:id, :hash, 0, DATE_ADD(NOW(), INTERVAL :minutes MINUTE))'
            );
            $stmtIns->execute([
                ':id'      => (int)$user['id_utilisateur'],
                ':hash'    => $codeHash,
                ':minutes' => self::EXPIRATION_MINUTES,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $logDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $logMessage = sprintf(
            "[%s] RESET_PASSWORD -> %s (%s) | Code: %s (expire dans %d min)\n",
            date('Y-m-d H:i:s'),
            $user['email'],
            $user['telephone'],
            $code,
            self::EXPIRATION_MINUTES
        );
        @file_put_contents($logDir . DIRECTORY_SEPARATOR . 'password_reset.log', $logMessage, FILE_APPEND);

        if (Env::getBool('SMS_SIMULATION', false)) {
            $response['reset_simulation'] = [
                'canal' => 'SIMULATION_DEV',
                'email' => $user['email'],
                'code'  => $code,
            ];
        }

        return $response;
    }

    public static function resetPassword(PDO $pdo, string $email, string $code, string $newPassword): void
    {
        $normalizedEmail = strtolower(trim($email));
        $trimmedCode = trim($code);

        $errors = [];
        if (!filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Adresse e-mail invalide.';
        }
        if (!preg_match('/^\d{6}$/', $trimmedCode)) {
            $errors['code'] = 'Le code de réinitialisation doit contenir 6 chiffres.';
        }
        if (strlen($newPassword) < 8) {
            $errors['nouveau_mot_de_passe'] = 'Le nouveau mot de passe doit contenir au moins 8 caractères.';
        }
        if ($errors !== []) {
            throw new AppException('VALIDATION_ERROR', 'Veuillez vérifier les informations saisies.', 422, $errors);
        }

        $pdo->beginTransaction();
        try {
            $stmtUser = $pdo->prepare(
                'SELECT id_utilisateur, actif
                 FROM utilisateur
                 WHERE email = :email
                 FOR UPDATE'
            );
            $stmtUser->execute([':email' => $normalizedEmail]);
            $user = $stmtUser->fetch();

            if (!$user || (int)$user['actif'] !== 1) {
                throw new AppException('INVALID_RESET_CODE', 'Code de réinitialisation invalide ou expiré.', 422);
            }

            $idUser = (int)$user['id_utilisateur'];
            $stmtReset = $pdo->prepare(
                'SELECT id_reset, code_hash, tentatives, expires_at
                 FROM password_reset
                 WHERE id_utilisateur = :id
                   AND used_at IS NULL
                 ORDER BY id_reset DESC
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmtReset->execute([':id' => $idUser]);
            $resetRow = $stmtReset->fetch();

            if (!$resetRow || strtotime((string)$resetRow['expires_at']) < time()) {
                throw new AppException('INVALID_RESET_CODE', 'Code de réinitialisation invalide ou expiré.', 422);
            }

            if ((int)$resetRow['tentatives'] >= self::MAX_ATTEMPTS) {
                throw new AppException(
                    'RESET_CODE_LOCKED',
                    'Code bloqué après trop de tentatives erronées. Veuillez demander un nouveau code.',
                    423
                );
            }

            if (!OtpService::verifyCode($trimmedCode, (string)$resetRow['code_hash'])) {
                $nextAttempts = (int)$resetRow['tentatives'] + 1;
                $pdo->prepare('UPDATE password_reset SET tentatives = :t WHERE id_reset = :id')
                    ->execute([':t' => $nextAttempts, ':id' => (int)$resetRow['id_reset']]);
                $pdo->commit();

                if ($nextAttempts >= self::MAX_ATTEMPTS) {
                    throw new AppException(
                        'RESET_CODE_LOCKED',
                        'Code bloqué après 5 essais erronés. Demandez un nouveau code.',
                        423
                    );
                }

                throw new AppException(
                    'INVALID_RESET_CODE',
                    sprintf('Code incorrect. Il reste %d essai(s).', self::MAX_ATTEMPTS - $nextAttempts),
                    422
                );
            }

            $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
            $pdo->prepare('UPDATE utilisateur SET mot_de_passe_hash = :hash WHERE id_utilisateur = :id')
                ->execute([':hash' => $newHash, ':id' => $idUser]);

            $pdo->prepare('UPDATE password_reset SET used_at = NOW() WHERE id_reset = :id')
                ->execute([':id' => (int)$resetRow['id_reset']]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
