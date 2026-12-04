<?php
declare(strict_types=1);

/**
 * Génère le mot de passe de l'administration EDAME (/admin/).
 *
 * Usage : php scripts/make-admin-auth.php <fichier-auth.php> <fichier-mot-de-passe.txt>
 *   - <fichier-auth.php>        : reçoit UNIQUEMENT le hash (à copier sur le serveur dans api/data/admin-auth.php)
 *   - <fichier-mot-de-passe.txt> : reçoit le mot de passe en clair (chmod 600) — à ne jamais commiter ni envoyer par chat.
 * Le mot de passe n'est jamais affiché.
 */
if (PHP_SAPI !== 'cli' || $argc < 3) {
    fwrite(STDERR, "Usage : php scripts/make-admin-auth.php <fichier-auth.php> <fichier-mot-de-passe.txt>\n");
    exit(1);
}
// 16 caractères sans ambiguïté (pas de 0/O, 1/l/I), groupés par 4 : ~79 bits.
$alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
$groups = [];
for ($g = 0; $g < 4; $g++) {
    $part = '';
    for ($i = 0; $i < 4; $i++) {
        $part .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    $groups[] = $part;
}
$password = implode('-', $groups);
$hash = password_hash($password, PASSWORD_DEFAULT);

$authPhp = "<?php\n// Hash du mot de passe de l'administration — généré par scripts/make-admin-auth.php. Pas de secret en clair ici.\nreturn " . var_export(['admin_password_hash' => $hash], true) . ";\n";
file_put_contents($argv[1], $authPhp);
chmod($argv[1], 0644);
file_put_contents($argv[2], $password . "\n");
chmod($argv[2], 0600);
echo "OK : hash écrit dans {$argv[1]}, mot de passe écrit dans {$argv[2]}.\n";
