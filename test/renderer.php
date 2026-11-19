<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
  $prefix = 'Braesident\\DbMigration\\';
  if (str_starts_with($class, $prefix)) {
    require dirname(__DIR__).'/src/'.substr($class, strlen($prefix)).'.php';
  }
});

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

final class RecordingStatement extends PDOStatement
{
  public function __construct(private array $rows = [])
  {
  }

  public function execute(?array $params = null): bool
  {
    return true;
  }

  public function fetchColumn(int $column = 0): mixed
  {
    return $this->rows[0][$column] ?? false;
  }

  public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
  {
    return $this->rows;
  }
}

final class RecordingConnection extends PDO
{
  public array $statements = [];
  public bool $installed = false;
  public bool $transaction = false;
  public int $commits = 0;
  public int $rollbacks = 0;

  public function __construct()
  {
  }

  public function getAttribute(int $attribute): mixed
  {
    return PDO::ATTR_DRIVER_NAME === $attribute ? 'mysql' : '8.0.36';
  }

  public function prepare(string $query, array $options = []): PDOStatement|false
  {
    if (str_contains($query, 'information_schema.tables')) {
      return new RecordingStatement([[$this->installed ? 1 : 0]]);
    }

    return new RecordingStatement();
  }

  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
  {
    if ('SELECT DATABASE()' === $query) {
      return new RecordingStatement([['migration_test']]);
    }
    $this->statements[] = $query;
    if (str_contains($query, 'CREATE TABLE')) {
      $this->installed = true;
    }

    return new RecordingStatement();
  }

  public function beginTransaction(): bool
  {
    return $this->transaction = true;
  }

  public function inTransaction(): bool
  {
    return $this->transaction;
  }

  public function commit(): bool
  {
    ++$this->commits;
    $this->transaction = false;

    return true;
  }

  public function rollBack(): bool
  {
    ++$this->rollbacks;
    $this->transaction = false;

    return true;
  }
}

$pdo = new PDO('sqlite::memory:');
$raw = new Migration($pdo);
$raw->execute('CREATE TABLE sample (value INTEGER)');
$raw->execute(['sql' => 'INSERT INTO sample VALUES (7)']);
check(7 === (int) $pdo->query('SELECT value FROM sample')->fetchColumn(), 'Fertiges SQL muss ohne optionale Pakete funktionieren.');

$calls = 0;
$migration = new Migration($pdo, renderer: static function ($definition) use (&$calls): array {
  ++$calls;

  return ['INSERT INTO sample VALUES (8)', ['INSERT INTO sample VALUES (9)', '', null]];
});
$migration->execute(['builder' => 'sql', 'definition' => ['type' => 'application-specific']]);
check(1 === $calls, 'Renderer-Ausgabe darf nicht erneut gerendert werden.');
check([7, 8, 9] === array_map('intval', $pdo->query('SELECT value FROM sample')->fetchAll(PDO::FETCH_COLUMN)), 'Statement-Reihenfolge muss erhalten bleiben.');
$migration->setRenderer(static fn ($query) => null)->execute('IGNORED');
check(3 === (int) $pdo->query('SELECT COUNT(*) FROM sample')->fetchColumn(), 'null muss Schritte überspringen.');
$migration->setRenderer(static fn ($query) => ['sql' => 'SELECT 1']);
try {
  $migration->execute('INVALID');
  throw new RuntimeException('Ungültige Callback-Ausgabe wurde akzeptiert.');
} catch (InvalidArgumentException $exception) {
  check(str_contains($exception->getMessage(), 'SQL-Renderer'), 'Ungültige Ausgabe braucht einen verständlichen Fehler.');
}
$migration->setRenderer(null)->execute('INSERT INTO sample VALUES (10)');
check(4 === (int) $pdo->query('SELECT COUNT(*) FROM sample')->fetchColumn(), 'Renderer muss zurückgesetzt werden können.');

$path = sys_get_temp_dir().'/dbmigration-renderer-'.bin2hex(random_bytes(8));
mkdir($path);
$phpPath = $path.'/Migration20261119010101.php';
$jsonPath = $path.'/Migration20261119010102.json';
file_put_contents($phpPath, <<<'PHP'
<?php
namespace RendererFixture;
final class Migration20261119010101 extends \Braesident\DbMigration\Migration implements \Braesident\DbMigration\iMigration
{
  public function up(): void { $this->execute(['sql' => 'PHP-UP']); }
  public function down(): void { $this->execute(['sql' => 'PHP-DOWN']); }
}
PHP
);
file_put_contents($jsonPath, json_encode(['up' => [['builder' => 'sql', 'definition' => ['type' => 'raw', 'sql' => 'JSON-UP']]], 'down' => []], JSON_THROW_ON_ERROR));

try {
  $db = new RecordingConnection();
  $calls = 0;
  $manager = new MigrationManager($db, $path, 'RendererFixture', renderer: static function ($step) use (&$calls): array {
    ++$calls;

    return [$step['sql'] ?? $step['definition']['sql']];
  });
  $executed = $manager->migrate();
  check(2 === count($executed) && 2 === $calls, 'Renderer muss an geladene PHP- und JSON-Migrationen weitergereicht werden.');
  check(['PHP-UP', 'JSON-UP'] === array_slice($db->statements, -2), 'PHP-/JSON-Ausführung muss sortiert bleiben.');
  check(2 === $db->commits && ! $db->inTransaction(), 'Transaktionen müssen beim Manager bleiben.');
  $manager->setRenderer(static fn ($query) => 'SELECT 42');
  $executed[0]->execute('REPLACED');
  check('SELECT 42' === end($db->statements), 'Nachträgliche Renderer müssen bereits geladene Migrationen erreichen.');
  $manager->setRenderer(null);
  $executed[0]->execute('SELECT 43');
  check('SELECT 43' === end($db->statements), 'Zurücksetzen muss bereits geladene Migrationen erreichen.');

  $ownCalls = 0;
  $own = new Migration($pdo, renderer: static function ($query) use (&$ownCalls): ?string { ++$ownCalls; return null; });
  (new MigrationManager(new RecordingConnection(), $path))->setMigrations([$own]);
  $own->execute('OWN');
  check(1 === $ownCalls, 'Ein Manager ohne Renderer darf einen instanzeigenen Renderer nicht entfernen.');

  $db = new RecordingConnection();
  $manager = new MigrationManager($db, $path, 'RendererFixture', renderer: static function ($query): string {
    throw new RuntimeException('renderer-fixture-failure');
  });
  try {
    $manager->migrate();
    throw new RuntimeException('Renderer-Fehler wurde verschluckt.');
  } catch (Exception $exception) {
    check(str_contains($exception->getMessage(), 'renderer-fixture-failure') && 1 === $db->rollbacks, 'Renderer-Fehler müssen die laufende Migration zurückrollen.');
  }
} finally {
  unlink($phpPath);
  unlink($jsonPath);
  rmdir($path);
}

check( ! class_exists('Braesident\\DialectSql\\SqlRenderer', false), 'DbMigration darf DialectSql nicht voraussetzen.');
check( ! class_exists('Braesident\\CipherPDO\\CipherPDO', false), 'DbMigration darf CipherPDO nicht voraussetzen.');
echo "DbMigration: {$checks} Prüfungen erfolgreich.\n";
