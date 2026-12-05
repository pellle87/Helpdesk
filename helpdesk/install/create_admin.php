<?php
/**
 * Skapa första administratören från kommandoraden:
 *   php install/create_admin.php admin@example.se "Förnamn Efternamn"
 */

if (PHP_SAPI !== 'cli') {
    exit('Endast från kommandoraden.');
}

require __DIR__ . '/../src/bootstrap.php';

$email = mb_strtolower(trim($argv[1] ?? ''));
$name  = trim($argv[2] ?? '');

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '') {
    echo "Användning: php install/create_admin.php <e-post> \"<namn>\"\n";
    exit(1);
}

echo 'Lösenord: ';
system('stty -echo');
$password = trim((string) fgets(STDIN));
system('stty echo');
echo "\n";

$minLen = (int) config('auth.min_password_length', 10);

if (mb_strlen($password) < $minLen) {
    echo "Lösenordet måste vara minst {$minLen} tecken.\n";
    exit(1);
}

$existing = Users::findByEmail($email);

if ($existing) {
    DB::update('users', [
        'role'          => 'admin',
        'is_active'     => 1,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ], 'id = :id', ['id' => $existing['id']]);

    echo "Befintlig användare {$email} är nu administratör.\n";
    exit(0);
}

DB::insert('users', [
    'email'         => $email,
    'name'          => $name,
    'role'          => 'admin',
    'auth_source'   => 'local',
    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
]);

echo "Administratören {$email} är skapad.\n";
