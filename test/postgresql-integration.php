<?php

declare(strict_types=1);

require __DIR__.'/optional-dialectsql.php';
require __DIR__.'/postgresql-fixtures.php';

use Braesident\DbMigration\MigrationManager;
use Braesident\DialectSql\SqlRenderer;

$dsn = getenv('DBMIGRATION_TEST_PGSQL_DSN');
if (false === $dsn || '' === $dsn) {
  if (in_array('--require-server', $argv, true)) {
    throw new RuntimeException('DBMIGRATION_TEST_PGSQL_DSN fehlt. Eine separate Testdatenbank konfigurieren.');
  }
  echo "SKIP PostgreSQL-Server: DBMIGRATION_TEST_PGSQL_DSN fehlt.\n";
  exit(0);
}
if ( ! str_starts_with($dsn, 'pgsql:') || ! in_array('pgsql', PDO::getAvailableDrivers(), true)) {
  throw new RuntimeException('Der Test benötigt einen pgsql-DSN und den PDO-Treiber pdo_pgsql.');
}
if (in_array('--require-renderer', $argv, true) && ! class_exists(SqlRenderer::class)) {
  throw new RuntimeException('Der verpflichtende Test benötigt eine PostgreSQL-fähige DialectSql-Version.');
}

// Only explicitly configured test credentials are read; no application config is used.
$db = new PDO($dsn, getenv('DBMIGRATION_TEST_PGSQL_USER') ?: null, getenv('DBMIGRATION_TEST_PGSQL_PASSWORD') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
$identifier = static fn (string $name): string => '"'.str_replace('"', '""', $name).'"';
$schemas = [];
$paths = [];
$checks = 0;
function check(bool $condition, string $message): void
{
  global $checks;
  if ( ! $condition) {
    throw new RuntimeException($message);
  }
  ++$checks;
}

try {
  $schema = 'dbmigration_test_'.bin2hex(random_bytes(8));
  $db->exec('CREATE SCHEMA '.$identifier($schema));
  $schemas[] = $schema;
  $db->exec('SET search_path TO '.$identifier($schema));
  $path = createPostgreSqlFixtures($schema);
  $paths[] = $path;

  $manager = new MigrationManager($db, $path);
  check(0 === $manager->getCurrentId(), 'Die Migrationstabelle muss auf einem echten PostgreSQL-Server angelegt werden.');
  check(2 === count($manager->migrate()), 'Native PostgreSQL-JSON-Schritte müssen ausgeführt werden.');
  check('Übertrag' === $db->query('SELECT "label" FROM '.$identifier($schema).'."items"')->fetchColumn(), 'Unicode-Daten müssen unverändert gespeichert werden.');
  check([20261126101213, 20261126101314] === $manager->getExecutedMigrations(), 'BIGINT-IDs und Timestamp-Spalten müssen lesbar sein.');
  $resumed = new MigrationManager($db, $path);
  check([] === $resumed->migrate(), 'Neue Manager müssen bereits ausgeführte Migrationen erkennen.');
  check(1 === count($resumed->migrate('-1')), 'Relatives Down muss funktionieren.');
  check(1 === count($resumed->migrate('+1')), 'Relatives Up muss funktionieren.');

  $otherSchema = 'DbMigration."'.bin2hex(random_bytes(8));
  $db->exec('CREATE SCHEMA '.$identifier($otherSchema));
  $schemas[] = $otherSchema;
  $db->exec('SET search_path TO '.$identifier($otherSchema));
  check(20261126101314 === $resumed->getCurrentId(), 'Ein search_path-Wechsel darf bestehende Historie nicht verschieben.');
  check(2 === count($resumed->migrate(0)), 'Vollständiges Down muss dieselbe gequotete Historie verwenden.');
  $scoped = new MigrationManager($db, $path, schema: $otherSchema);
  check(0 === $scoped->getCurrentId(), 'Ein Schema mit Punkt und Anführungszeichen muss ausdrücklich auswählbar sein.');

  // Force a bookkeeping failure after transactional application DDL.
  $firstFile = $path.'/Migration20261126101213.json';
  $payload = json_decode(file_get_contents($firstFile), true, 512, JSON_THROW_ON_ERROR);
  $payload['up'][] = ['pgsql' => 'DROP TABLE '.$identifier($schema).'."dbmigration"'];
  file_put_contents($firstFile, json_encode($payload, JSON_THROW_ON_ERROR));
  try {
    $resumed->migrate('+1');
    throw new RuntimeException('Erwarteter Historienfehler wurde nicht ausgelöst.');
  } catch (Exception $exception) {
    check(str_contains($exception->getMessage(), 'dbmigration'), 'Fehlgeschlagenes Bookkeeping muss gemeldet werden.');
  }
  check( ! $db->inTransaction() && 0 === $resumed->getCurrentId(), 'Rollback muss die gelöschte Historientabelle wiederherstellen.');
  $exists = $db->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = :schema AND table_name = 'items'");
  $exists->execute(['schema' => $schema]);
  check(false === $exists->fetchColumn(), 'Anwendungs-DDL darf nach fehlgeschlagenem Bookkeeping nicht bestehen bleiben.');

  if (class_exists(SqlRenderer::class)) {
    $path = createPostgreSqlFixtures($schema, true);
    $paths[] = $path;
    $renderer = new SqlRenderer($db);
    $manager = new MigrationManager($db, $path, schema: $schema, renderer: [$renderer, 'renderAll']);
    check(2 === count($manager->migrate()), 'DialectSql-Builder müssen auf PostgreSQL mit nativer Verwaltung funktionieren.');
    check('Übertrag' === $db->query('SELECT "label" FROM '.$identifier($schema).'."items"')->fetchColumn(), 'Der optionale Renderer muss fachliche Daten schreiben.');
    check(2 === count($manager->migrate(0)), 'Builder-Migrationen müssen vollständig zurücknehmbar sein.');
  } else {
    echo "SKIP PostgreSQL-Builder: optionales DialectSql fehlt.\n";
  }
} finally {
  if ($db->inTransaction()) {
    $db->rollBack();
  }
  foreach (array_reverse($schemas) as $ownedSchema) {
    // Only schemas successfully created by this run are registered for deletion.
    $db->exec('DROP SCHEMA '.$identifier($ownedSchema).' CASCADE');
  }
  foreach ($paths as $ownedPath) {
    removePostgreSqlFixtures($ownedPath);
  }
}
echo "PostgreSQL-Server: {$checks} Prüfungen erfolgreich.\n";
