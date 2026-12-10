<?php
declare(strict_types=1);

/**
 * Suite de tests fonctionnels et d'intégration end-to-end pour l'API AvivaRide.
 * Vérifie RG1..RG9, le FIFO multi-lots, la sécurité JWT/RBAC, l'OTP (blocage 5 essais) et l'annulation.
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use AvivaRide\Config\Database;

// Recharger une base propre pour garantir la répétabilité des tests
$pdo = Database::getConnection();
$schemaSql = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
$seedSql = file_get_contents(dirname(__DIR__) . '/database/seed.sql');

// Exécuter via client mysql ou PDO statement-by-statement? Utilisons mysql CLI si dispo ou executer proprement
$mysqlExe = 'C:\\xampp\\mysql\\bin\\mysql.exe';
if (is_file($mysqlExe)) {
    exec('"' . $mysqlExe . '" -u root --default-character-set=utf8mb4 < "' . dirname(__DIR__) . '\\database\\schema.sql"', $out1, $rc1);
    exec('"' . $mysqlExe . '" -u root --default-character-set=utf8mb4 < "' . dirname(__DIR__) . '\\database\\seed.sql"', $out2, $rc2);
    if ($rc1 !== 0 || $rc2 !== 0) {
        fwrite(STDERR, "Échec de réinitialisation SQL.\n");
        exit(1);
    }
}

// Démarrer un serveur PHP éphémère pour tester les vraies requêtes HTTP + routeur
$port = 18923;
$docRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public';
$router = $docRoot . DIRECTORY_SEPARATOR . 'router.php';
$phpBin = PHP_BINARY;

$cmd = sprintf('"%s" -S 127.0.0.1:%d -t "%s" "%s"', $phpBin, $port, $docRoot, $router);
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$proc = proc_open($cmd, $descriptors, $pipes);
if (!is_resource($proc)) {
    fwrite(STDERR, "Impossible de démarrer le serveur de test PHP.\n");
    exit(1);
}

register_shutdown_function(static function () use ($proc): void {
    proc_terminate($proc);
});

// Attendre que le serveur écoute
$ready = false;
for ($i = 0; $i < 30; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    fwrite(STDERR, "Le serveur PHP de test n'a pas démarré à temps.\n");
    exit(1);
}

$baseUrl = "http://127.0.0.1:$port/api";
$passed = 0;
$failed = 0;

function apiCall(string $method, string $path, ?array $body = null, ?string $token = null): array
{
    global $baseUrl;
    $ch = curl_init($baseUrl . $path);
    $headers = ['Accept: application/json'];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = json_decode((string)$raw, true);
    return [$status, $decoded, $raw];
}

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] $label\n";
    } else {
        $failed++;
        echo "[FAIL] $label\n";
    }
}

// 1. Catalogue public & RG5 (lot périmé exclu du stock vendable)
[$st, $res] = apiCall('GET', '/produits');
assertTrue($st === 200 && isset($res['data']) && count($res['data']) === 8, 'GET /produits retourne 8 produits actifs');
$pouletStd = null;
foreach ($res['data'] as $p) {
    if ($p['id_produit'] === 1) {
        $pouletStd = $p;
        break;
    }
}
// Seed Poulet Standard : lot1 périmé (4 ignorés), lot2 (8), lot3 (52) => 60
assertTrue($pouletStd !== null && $pouletStd['stock_disponible'] === 60, 'RG5 : stock_disponible exclut le lot périmé (60 au lieu de 64)');

// 2. Sécurité RBAC & Authentification (RG1)
[$st, $res] = apiCall('GET', '/admin/stats');
assertTrue($st === 401, 'GET /admin/stats sans jeton retourne 401');

$uniqueEmail = 'testclient_' . time() . '@avivaride.ci';
[$st, $res] = apiCall('POST', '/auth/register', [
    'nom_complet'  => 'Test Client RG1',
    'telephone'    => '+2250701020304',
    'email'        => $uniqueEmail,
    'mot_de_passe' => 'Secret1234!',
    'role_user'    => 'ADMIN', // Tentative d'escalade de privilège
]);
assertTrue($st === 201 && $res['data']['user']['role_user'] === 'CLIENT', 'RG1 : Inscription force toujours le rôle CLIENT');
$clientToken = $res['data']['token'];

[$st] = apiCall('GET', '/admin/stats', null, $clientToken);
assertTrue($st === 403, 'Accès ADMIN avec jeton CLIENT retourne 403');

// Message identique email inconnu vs mot de passe faux
[$st1, $r1] = apiCall('POST', '/auth/login', ['email' => 'inconnu@avivaride.ci', 'mot_de_passe' => 'abc12345']);
[$st2, $r2] = apiCall('POST', '/auth/login', ['email' => 'admin@avivaride.ci', 'mot_de_passe' => 'MauvaisPass']);
assertTrue($st1 === 401 && $st2 === 401 && $r1['error']['message'] === $r2['error']['message'], 'Sécurité : message identique email inconnu et mot de passe faux');

// Mot de passe oublié / réinitialisation client
[$st, $fpUnknown] = apiCall('POST', '/auth/forgot-password', ['email' => 'inconnu@avivaride.ci']);
assertTrue($st === 200 && !isset($fpUnknown['data']['reset_simulation']), 'Mot de passe oublié : ne divulgue pas l\'existence d\'un email inconnu');

[$st, $fpRes] = apiCall('POST', '/auth/forgot-password', ['email' => $uniqueEmail]);
$resetCode = $fpRes['data']['reset_simulation']['code'] ?? '';
assertTrue($st === 200 && preg_match('/^\d{6}$/', $resetCode) === 1, 'Mot de passe oublié : code 6 chiffres généré pour le client');

[$st] = apiCall('POST', '/auth/reset-password', [
    'email'                => $uniqueEmail,
    'code'                 => '000000',
    'nouveau_mot_de_passe' => 'NewSecret123!',
]);
assertTrue($st === 422, 'Réinitialisation : code erroné rejeté (422)');

[$st] = apiCall('POST', '/auth/reset-password', [
    'email'                => $uniqueEmail,
    'code'                 => $resetCode,
    'nouveau_mot_de_passe' => 'NewSecret123!',
]);
assertTrue($st === 200, 'Réinitialisation : mot de passe mis à jour avec le code exact');

[$st] = apiCall('POST', '/auth/login', ['email' => $uniqueEmail, 'mot_de_passe' => 'Secret1234!']);
assertTrue($st === 401, 'Réinitialisation : ancien mot de passe rejeté');

[$st, $relogin] = apiCall('POST', '/auth/login', ['email' => $uniqueEmail, 'mot_de_passe' => 'NewSecret123!']);
assertTrue($st === 200 && isset($relogin['data']['token']), 'Réinitialisation : connexion réussie avec le nouveau mot de passe');

// Connexion ADMIN & LIVREUR
[, $adminLogin] = apiCall('POST', '/auth/login', ['email' => 'admin@avivaride.ci', 'mot_de_passe' => 'Admin1234!']);
$adminToken = $adminLogin['data']['token'];
[, $livLogin] = apiCall('POST', '/auth/login', ['email' => 'livreur1@avivaride.ci', 'mot_de_passe' => 'Livreur1234!']);
$livToken = $livLogin['data']['token'];

// 3. Création commande : validation délai 2h, calcul serveur (RG6), FIFO multi-lots (RG4)
$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));

[$st] = apiCall('POST', '/commandes', [
    'id_zone'           => 1,
    'adresse_livraison' => 'Cocody Angré Test',
    'date_livraison'    => date('Y-m-d', strtotime('-1 day')),
    'creneau'           => '08h-10h',
    'mode_paiement'     => 'MOBILE_MONEY',
    'lignes'            => [['id_produit' => 1, 'quantite' => 1, 'preparation_choisie' => 'vivant']],
], $clientToken);
assertTrue($st === 422, 'Validation : créneau dans le passé / < 2h refusé (422)');

// Commande de 12 Poulets Standard (doit prélever 8 du lot2 + 4 du lot3 en FIFO!)
[$st, $orderRes] = apiCall('POST', '/commandes', [
    'id_zone'           => 1, // Cocody 1500 FCFA
    'adresse_livraison' => 'Cocody Riviera Test FIFO',
    'date_livraison'    => $tomorrow,
    'creneau'           => '10h-12h',
    'mode_paiement'     => 'MOBILE_MONEY',
    'prix_unitaire'     => 1, // Tentative falsification RG6
    'lignes'            => [['id_produit' => 1, 'quantite' => 12, 'preparation_choisie' => 'plume_vide']],
], $clientToken);
assertTrue($st === 201, 'POST /commandes crée la commande (201)');
$order = $orderRes['data'];
$orderId = $order['id_commande'];
$otpOrder1 = $order['notification_sms_simulee']['otp'] ?? null;
assertTrue(preg_match('/^\d{6}$/', (string)$otpOrder1) === 1, 'OTP à 6 chiffres généré et envoyé en SMS simulé');
assertTrue((float)$order['sous_total'] === 42000.0 && (float)$order['montant_total'] === 43500.0, 'RG6 : montants calculés par le serveur (12*3500 + 1500 = 43500)');
assertTrue($order['statut_commande'] === 'EN_ATTENTE', 'Statut initial EN_ATTENTE pour Mobile Money');

$lotsUsed = $order['lignes'][0]['lots'];
assertTrue(
    count($lotsUsed) === 2 && $lotsUsed[0]['numero_lot'] === 'LOT-PC-J2-01' && $lotsUsed[0]['quantite'] === 8
    && $lotsUsed[1]['numero_lot'] === 'LOT-PC-FRESH-02' && $lotsUsed[1]['quantite'] === 4,
    'RG4 : allocation FIFO multi-lots exacte (8 sur LOT-PC-J2-01 + 4 sur LOT-PC-FRESH-02)'
);

// Vérifier que l'OTP n'est pas stocké en clair en base (RG8)
$stmtOtp = $pdo->prepare('SELECT otp_hash FROM livraison WHERE id_commande = :id');
$stmtOtp->execute([':id' => $orderId]);
$hashInDb = (string)$stmtOtp->fetchColumn();
assertTrue(strlen($hashInDb) === 64 && $hashInDb !== $otpOrder1 && strpos($hashInDb, $otpOrder1) === false, 'RG8 : otp_hash stocké en HMAC-SHA256 et jamais en clair');

// 4. Paiement Mobile Money -> CONFIRMEE
[$st, $payRes] = apiCall('POST', "/commandes/$orderId/payer", ['operateur' => 'WAVE'], $clientToken);
assertTrue($st === 200 && $payRes['data']['statut_paiement'] === 'PAYE' && $payRes['data']['statut_commande'] === 'CONFIRMEE', 'Paiement WAVE valide la commande en CONFIRMEE');

// 5. Annulation par le client -> restitution FIFO + remboursement (RG7)
[$st, $cancelRes] = apiCall('POST', "/commandes/$orderId/annuler", [], $clientToken);
assertTrue($st === 200 && $cancelRes['data']['statut_commande'] === 'ANNULEE' && $cancelRes['data']['paiement']['statut_paiement'] === 'REMBOURSE', 'RG7 : annulation passe le paiement PAYE à REMBOURSE');

[, $afterCancelProd] = apiCall('GET', '/produits/1');
assertTrue($afterCancelProd['data']['stock_disponible'] === 60, 'RG7 : stock intégralement restitué aux lots (retour à 60)');

// 6. Flux complet jusqu'à la livraison OTP + paiement à la livraison (RG9) + blocage 5 essais
[$st, $codRes] = apiCall('POST', '/commandes', [
    'id_zone'           => 3, // Marcory 1500
    'adresse_livraison' => 'Marcory Biétry',
    'date_livraison'    => $tomorrow,
    'creneau'           => '14h-16h',
    'mode_paiement'     => 'A_LA_LIVRAISON',
    'lignes'            => [['id_produit' => 6, 'quantite' => 2, 'preparation_choisie' => 'standard']],
], $clientToken);
assertTrue($st === 201 && $codRes['data']['statut_commande'] === 'CONFIRMEE', 'Commande A_LA_LIVRAISON directement CONFIRMEE');
$codId = $codRes['data']['id_commande'];
$codLivId = $codRes['data']['livraison']['id_livraison'];
$codOtp = $codRes['data']['notification_sms_simulee']['otp'];

// Tentative d'annulation impossible une fois EN_PREPARATION (client)
[$st] = apiCall('PATCH', "/admin/commandes/$codId/statut", ['statut_commande' => 'EN_PREPARATION'], $adminToken);
assertTrue($st === 200, 'Admin passe la commande en EN_PREPARATION');

[$st] = apiCall('POST', "/commandes/$codId/annuler", [], $clientToken);
assertTrue($st === 409, 'Client ne peut plus annuler en EN_PREPARATION (409)');

// Affecter livreur1 (id=2) et tenter démarrage avant PRETE
apiCall('POST', "/admin/commandes/$codId/affecter", ['id_livreur' => 2], $adminToken);
[$st] = apiCall('POST', "/livreur/courses/$codLivId/demarrer", [], $livToken);
assertTrue($st === 409, 'Livreur ne peut pas démarrer avant PRETE (409)');

// Passer PRETE -> démarrer -> valider avec OTP exact + GPS -> encaissement RG9
[$st] = apiCall('PATCH', "/admin/commandes/$codId/statut", ['statut_commande' => 'PRETE'], $adminToken);
assertTrue($st === 200, 'Admin déclare la commande PRETE');

[$st] = apiCall('POST', "/livreur/courses/$codLivId/demarrer", [], $livToken);
assertTrue($st === 200, 'Livreur démarre la course (EN_ROUTE)');

[$st, $valRes] = apiCall('POST', "/livreur/courses/$codLivId/valider", [
    'otp'       => $codOtp,
    'latitude'  => 5.301234,
    'longitude' => -3.991234,
], $livToken);
assertTrue(
    $st === 200 && $valRes['data']['statut_commande'] === 'LIVREE' && $valRes['data']['paiement_encaisse'] === true,
    'RG8 & RG9 : validation OTP exact clôture en LIVREE et encaisse le paiement à la livraison'
);

// 7. Test blocage après 5 essais OTP faux sur la commande seedée #2 (AVR-261209-DEMO02, id_livraison = 2)
[$st] = apiCall('POST', '/livreur/courses/2/demarrer', [], $livToken);
assertTrue($st === 200, 'Livreur démarre la course démo #2');
for ($try = 1; $try <= 4; $try++) {
    [$st] = apiCall('POST', '/livreur/courses/2/valider', ['otp' => '999999'], $livToken);
    assertTrue($st === 422, "Essai OTP faux #$try/5 rejeté (422)");
}
[$st] = apiCall('POST', '/livreur/courses/2/valider', ['otp' => '999999'], $livToken);
assertTrue($st === 423, '5e essai OTP faux bloque la remise (423)');

[$st] = apiCall('POST', '/livreur/courses/2/valider', ['otp' => '123456'], $livToken);
assertTrue($st === 423, 'Même le bon OTP est refusé une fois la remise bloquée (423)');

// 8. Admin Stats, Lots, Alertes DLC J-2 et périmés
[$st, $statsRes] = apiCall('GET', '/admin/stats', null, $adminToken);
assertTrue($st === 200 && isset($statsRes['data']['ventes_7_jours']) && count($statsRes['data']['ventes_7_jours']) === 7, 'GET /admin/stats retourne les ventes sur 7 jours');

[$st, $alertRes] = apiCall('GET', '/admin/alertes?jours=2', null, $adminToken);
assertTrue(
    $st === 200 && count($alertRes['data']['lots_alerte_dlc']) >= 1 && count($alertRes['data']['lots_perimes']) >= 1,
    'GET /admin/alertes?jours=2 détecte les lots J-2 et les lots périmés'
);

// Réinitialiser la base proprement après les tests pour laisser un état de démo propre
if (is_file($mysqlExe)) {
    exec('"' . $mysqlExe . '" -u root --default-character-set=utf8mb4 < "' . dirname(__DIR__) . '\\database\\schema.sql"');
    exec('"' . $mysqlExe . '" -u root --default-character-set=utf8mb4 < "' . dirname(__DIR__) . '\\database\\seed.sql"');
}

echo "\nRésumé : $passed réussi(s), $failed échec(s).\n";
exit($failed > 0 ? 1 : 0);
