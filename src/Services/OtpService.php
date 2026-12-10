<?php
declare(strict_types=1);

namespace AvivaRide\Services;

use AvivaRide\Config\Env;
use AvivaRide\Core\AppException;

final class OtpService
{
    public const MAX_ATTEMPTS = 5;

    private static function getSecret(): string
    {
        $secret = Env::get('OTP_SECRET', '');
        if ($secret === null || strlen($secret) < 16) {
            throw new AppException('SERVER_CONFIG_ERROR', 'Clé OTP non configurée.', 500);
        }
        return $secret;
    }

    public static function generateCode(): string
    {
        return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    public static function hashCode(string $otp): string
    {
        return hash_hmac('sha256', trim($otp), self::getSecret());
    }

    public static function verifyCode(string $otp, string $storedHash): bool
    {
        $trimmed = trim($otp);
        if (!preg_match('/^\d{6}$/', $trimmed)) {
            return false;
        }
        return hash_equals($storedHash, self::hashCode($trimmed));
    }

    /**
     * Simule l'envoi du code OTP par SMS en développement (RG8 : jamais stocké en clair en base).
     */
    public static function sendSimulatedSms(string $telephone, string $referenceCommande, string $otp): ?array
    {
        $logDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        $message = sprintf(
            'AvivaRide : Votre code de confirmation OTP pour la commande %s est %s. Communiquez-le uniquement au livreur lors de la remise.',
            $referenceCommande,
            $otp
        );

        $logLine = sprintf(
            "[%s] SMS -> %s | %s\n",
            date('Y-m-d H:i:s'),
            $telephone,
            $message
        );
        @file_put_contents($logDir . DIRECTORY_SEPARATOR . 'sms_otp.log', $logLine, FILE_APPEND);

        if (Env::getBool('SMS_SIMULATION', false)) {
            return [
                'canal'     => 'SMS_SIMULE',
                'telephone' => $telephone,
                'otp'       => $otp,
                'message'   => $message,
            ];
        }

        return null;
    }
}
