<?php

// Appele par INSTALLER.bat : cree app\.env a partir du modele et ecrit les mots de passe generes
// dans les fichiers de connexion du client MariaDB.
// Usage : php preparer-env.php <modele> <.env cible> <dossier data>

[$script, $modele, $cible, $data] = $argv + [null, null, null, null];

if (! $modele || ! $cible || ! $data) {
    fwrite(STDERR, "Usage : php preparer-env.php <modele> <.env cible> <dossier data>\n");
    exit(1);
}

$motDePasseRoot = bin2hex(random_bytes(16));
$motDePasseApp = bin2hex(random_bytes(16));

file_put_contents($cible, str_replace('__DB_PASSWORD__', $motDePasseApp, file_get_contents($modele)));

// Fichiers lus par mariadb.exe / mariadb-admin.exe via --defaults-file : evite de taper les mots de passe.
$client = fn (string $user, string $mdp) => "[client]\nuser={$user}\npassword={$mdp}\nhost=127.0.0.1\nport=3307\n";
file_put_contents($data.DIRECTORY_SEPARATOR.'root.ini', $client('root', $motDePasseRoot));
file_put_contents($data.DIRECTORY_SEPARATOR.'laravel.ini', $client('laravel', $motDePasseApp));

// Script SQL execute une seule fois par l'installeur (fichier supprime ensuite).
file_put_contents($data.DIRECTORY_SEPARATOR.'init.sql', implode("\n", [
    'CREATE DATABASE IF NOT EXISTS gestion_stock CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
    "CREATE USER IF NOT EXISTS 'laravel'@'localhost' IDENTIFIED BY '{$motDePasseApp}';",
    "CREATE USER IF NOT EXISTS 'laravel'@'127.0.0.1' IDENTIFIED BY '{$motDePasseApp}';",
    "GRANT ALL PRIVILEGES ON gestion_stock.* TO 'laravel'@'localhost';",
    "GRANT ALL PRIVILEGES ON gestion_stock.* TO 'laravel'@'127.0.0.1';",
    'FLUSH PRIVILEGES;',
    '',
]));

// Le mot de passe root passe a mariadb-install-db en argument : on le renvoie sur la sortie standard.
echo $motDePasseRoot;
