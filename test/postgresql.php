<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
  $prefix = 'Braesident\\DbMigration\\';
  if (str_starts_with($class, $prefix)) {
    require dirname(__DIR__).'/src/'.substr($class, strlen($prefix)).'.php';
  }
});
require __DIR__.'/postgresql-double.php';
require __DIR__.'/postgresql-fixtures.php';

use Braesident\DbMigration\Migration;
use Braesident\DbMigration\MigrationManager;

$checks = 0;
function check(bool $condition, string $message): void
{
  global $checks;
  if ( ! $condition) {
    throw new RuntimeException($message);
  }
  ++$checks;
}

$path = createPostgreSqlFixtures('public');
try {
  $db = new PostgreSqlConnectionDouble();
  $manager = new MigrationManager($db, $path);
  check(0 === $manager->getCurrentId(), 'Leere PostgreSQL-Historie muss automatisch angelegt werden.');
  check($manager->isDbMigrationsInstalled(), 'Die angelegte Tabelle muss erkannt werden.');
  check(1 === $db->currentSchemaQueries, 'current_schema() muss einmal pro Manager aufgelöst werden.');
  check(2 === count($manager->migrate()), 'Beide PostgreSQL-JSON-Migrationen müssen ausgeführt werden.');
  check(20261126101314 === $manager->getCurrentId(), 'Die letzte ID muss gelesen werden.');
  check([20261126101213, 20261126101314] === $manager->getExecutedMigrations(), 'BIGINT-IDs und gequotete Historienfelder müssen erhalten bleiben.');
  check('Übertrag' === $db->query('SELECT "label" FROM "public"."items"')->fetchColumn(), 'Fachliche SQL-Schritte müssen ausgeführt werden.');

  $restarted = new MigrationManager($db, $path);
  check([] === $restarted->migrate(), 'Ein neuer Manager darf vorhandene Migrationen nicht wiederholen.');
  check(1 === count($restarted->migrate('-1')), 'Relatives Down muss die letzte Migration zurücknehmen.');
  check(20261126101213 === $restarted->getCurrentId(), 'Down muss den Historieneintrag entfernen.');
  check(0 === (int) $db->query('SELECT COUNT(*) FROM "public"."items"')->fetchColumn(), 'Down muss fachliche Daten zurücknehmen.');
  check(1 === count($restarted->migrate('+1')), 'Relatives Up muss die fehlende Migration erneut anwenden.');
  check(2 === count($restarted->migrate(0)), 'Vollständiges Down muss die ganze Kette zurücknehmen.');
  check([] === $restarted->getExecutedMigrations(), 'Die Historie muss danach leer sein.');
  check( ! in_array(false, $db->bookkeepingTransactions, true), 'Historie muss innerhalb der Migrationstransaktion geschrieben werden.');

  $db->failBookkeeping = true;
  try {
    $restarted->migrate('+1');
    throw new RuntimeException('Bookkeeping-Fehler wurde verschluckt.');
  } catch (Exception $exception) {
    check(str_contains($exception->getMessage(), 'bookkeeping-fixture-failure'), 'Bookkeeping-Fehler muss weitergegeben werden.');
  }
  check(1 === $db->rollbacks && ! $db->inTransaction(), 'Bookkeeping-Fehler muss die Transaktion zurückrollen.');
  check(0 === (int) $db->query("SELECT COUNT(*) FROM public.sqlite_master WHERE name = 'items'")->fetchColumn(), 'Auch transaktionales DDL muss zurückgerollt werden.');
  $sql = implode("\n", $db->prepared);
  check(str_contains($sql, 'SELECT "kMigration"') && str_contains($sql, 'ORDER BY "kMigration" ASC'), 'Historienabfragen müssen PostgreSQL-Bezeichner quoten.');
  check(str_contains($sql, '("kMigration", "dExecuted")') && str_contains($sql, 'WHERE "kMigration" = :kMigration'), 'Insert/Delete müssen dieselben Spaltennamen verwenden.');

  $schema = 'Tenant."Ops';
  $scoped = new PostgreSqlConnectionDouble('public', ['public', $schema]);
  $scopedManager = new MigrationManager($scoped, $path, schema: $schema);
  check(0 === $scopedManager->getCurrentId(), 'Ein ausdrücklich angegebenes Schema muss funktionieren.');
  check(0 === $scoped->currentSchemaQueries && [$schema, $schema] === $scoped->schemaLookups, 'Ein explizites Schema darf nicht durch current_schema ersetzt werden.');
  check(str_contains(implode("\n", $scoped->queries), '"Tenant.""Ops"."dbmigration"'), 'Punkte und Anführungszeichen müssen Teil eines gequoteten Schemanamens bleiben.');

  $pinned = new PostgreSqlConnectionDouble();
  $pinnedManager = new MigrationManager($pinned, $path, renderer: static function ($step) use ($pinned): ?string {
    $pinned->currentSchema = 'other';

    return null;
  });
  $pinnedManager->migrate();
  check([20261126101213, 20261126101314] === $pinnedManager->getExecutedMigrations(), 'Ein geänderter search_path darf die Historie nicht in ein anderes Schema verlagern.');
  check(['public'] === array_values(array_unique($pinned->schemaLookups)), 'Tabellenprüfungen müssen im aufgelösten Schema bleiben.');

  $empty = new PostgreSqlConnectionDouble(null);
  try {
    (new MigrationManager($empty, $path))->getCurrentId();
    throw new RuntimeException('Fehlendes Schema wurde akzeptiert.');
  } catch (InvalidArgumentException $exception) {
    check(str_contains($exception->getMessage(), 'PostgreSQL-Schema'), 'Ein leerer search_path braucht einen verständlichen Fehler.');
  }

  $native = new PostgreSqlConnectionDouble();
  $migration = new Migration($native);
  foreach (['pgsql', 'postgres', 'postgresql'] as $alias) {
    $migration->execute(['only' => [$alias], $alias => 'SELECT 11', 'mysql' => 'FAIL']);
  }
  check(3 === count($native->queries), 'PostgreSQL-Aliase müssen ohne Renderer ausgewählt werden.');
  $migration->execute(['exclude' => ['postgres'], 'sql' => 'FAIL']);
  $migration->execute(['only' => ['mysql'], 'sql' => 'FAIL']);
  check(3 === count($native->queries), 'only/exclude müssen PostgreSQL korrekt berücksichtigen.');
  $migration->execute(['sql' => 'SELECT 12']);
  $migration->execute(['default' => 'SELECT 13']);
  check(['SELECT 12', 'SELECT 13'] === array_slice($native->queries, -2), 'Generische SQL-Fallbacks müssen erhalten bleiben.');
  try {
    $migration->execute(['builder' => 'sql', 'definition' => ['type' => 'create_table']]);
    throw new RuntimeException('PostgreSQL wurde an den alten MySQL-Builder weitergereicht.');
  } catch (InvalidArgumentException $exception) {
    check(str_contains($exception->getMessage(), 'externen SQL-Renderer'), 'PostgreSQL-Builder brauchen einen eindeutigen Renderer-Hinweis.');
  }
  check( ! class_exists('Braesident\\DialectSql\\SqlRenderer', false), 'Native PostgreSQL-Verwaltung muss ohne DialectSql nutzbar sein.');
} finally {
  removePostgreSqlFixtures($path);
}

echo "PostgreSQL-Verwaltung: {$checks} Prüfungen erfolgreich (SQLite-gestütztes Testdouble, kein PostgreSQL-Server).\n";
