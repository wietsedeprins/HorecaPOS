<?php
// Lokale e2e-seed: SQL voor de eerste organisatie. Alleen voor de lokale testdatabase,
// het wachtwoord komt uit E2E_PASSWORD (geen standaardwachtwoord in de code).
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$password = getenv('E2E_PASSWORD') ?: exit("Zet E2E_PASSWORD.\n");
echo App\Modules\Organization\OrganizationBootstrapSql::build('Café De Hoek', 'De Hoek', 'Wietse', 'eigenaar@example.test', (new App\Services\Security\PasswordHasher())->hash($password));
