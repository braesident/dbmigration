<?php

declare(strict_types=1);

require __DIR__.'/optional-dialectsql.php';
require __DIR__.'/postgresql-double.php';
require __DIR__.'/postgresql-fixtures.php';

use Braesident\DbMigration\Migration;
use Braesident\DbMigration\MigrationManager;
use Braesident\DialectSql\SqlRenderer;

if ( ! class_exists(SqlRenderer::class)) {
  if (in_array('--require-renderer', $argv, true)) {
    throw new RuntimeException('Eine PostgreSQL-fähige DialectSql-Version installieren oder DBMIGRATION_TEST_DIALECTSQL_SRC setzen.');
  }
  echo "SKIP PostgreSQL-Renderer: optionales DialectSql fehlt.\n";
  exit(0);
}

$db = new PostgreSqlConnectionDouble();
$renderer = new SqlRenderer($db);
$path = createPostgreSqlFixtures('public', true);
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
  $calls = 0;
  $render = static function ($step) use ($renderer, &$calls): array {
    ++$calls;

    return $renderer->renderAll($step);
  };
  $manager = new MigrationManager($db, $path, renderer: $render);
  check(2 === count($manager->migrate()), 'PostgreSQL-Builder-JSON muss mit dem echten DialectSql-Renderer laufen.');
  check(3 === $calls, 'Nur die drei fachlichen Schritte dürfen durch den Renderer laufen.');
  check('Übertrag' === $db->query('SELECT "label" FROM "public"."items"')->fetchColumn(), 'Der INSERT-Builder muss Daten schreiben.');
  check(20261126101314 === $manager->getCurrentId(), 'Interne Historie muss unabhängig vom Renderer gelesen werden.');
  $restarted = new MigrationManager($db, $path, renderer: [$renderer, 'renderAll']);
  check([] === $restarted->migrate(), 'Renderer-Integration muss bestehende Historie erkennen.');
  check(2 === count($restarted->migrate(0)), 'Down muss mit dem optionalen Renderer funktionieren.');

  $direct = new Migration($db, renderer: [$renderer, 'renderAll']);
  $direct->execute(['builder' => 'sql', 'definition' => [
    'type' => 'create_table', 'table' => 'direct', 'schema' => 'public',
    'columns' => [['name' => 'id', 'type' => 'int', 'nullable' => false]]
  ]]);
  check(0 === (int) $db->query('SELECT COUNT(*) FROM "public"."direct"')->fetchColumn(), 'Direkte Migration-Ausführung muss ohne Manager funktionieren.');
} finally {
  removePostgreSqlFixtures($path);
}
echo "PostgreSQL/DialectSql: {$checks} Prüfungen erfolgreich (Testdouble, kein PostgreSQL-Server).\n";
