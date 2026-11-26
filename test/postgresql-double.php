<?php

declare(strict_types=1);

/** PostgreSQL metadata contract with SQLite-backed transactional test storage. */
final class PostgreSqlConnectionDouble extends PDO
{
  public array $queries = [];
  public array $prepared = [];
  public array $bookkeepingTransactions = [];
  public array $schemaLookups = [];
  public bool $failBookkeeping = false;
  public int $currentSchemaQueries = 0;
  public int $rollbacks = 0;
  private array $schemas;

  public function __construct(public ?string $currentSchema = 'public', array $schemas = ['public', 'other'])
  {
    parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->schemas = $schemas;
    foreach ($schemas as $schema) {
      parent::exec("ATTACH DATABASE ':memory:' AS ".$this->identifier($schema));
    }
  }

  public function getAttribute(int $attribute): mixed
  {
    return match ($attribute) {
      PDO::ATTR_DRIVER_NAME => 'pgsql',
      PDO::ATTR_SERVER_VERSION => '16.0',
      default => parent::getAttribute($attribute)
    };
  }

  public function prepare(string $query, array $options = []): PDOStatement|false
  {
    $this->rejectMySql($query);
    $this->prepared[] = $query;
    if (str_contains($query, 'information_schema.tables')) {
      return new PostgreSqlMetadataStatement(function (array $params): bool {
        $schema = $params[':schema'];
        $this->schemaLookups[] = $schema;
        if ( ! in_array($schema, $this->schemas, true)) {
          return false;
        }
        $sql = 'SELECT 1 FROM '.$this->identifier($schema).".sqlite_master WHERE type = 'table' AND name = 'dbmigration'";

        return (bool) parent::query($sql)->fetchColumn();
      });
    }
    if (str_contains($query, '"dbmigration"') && (str_starts_with($query, 'INSERT') || str_starts_with($query, 'DELETE'))) {
      $this->bookkeepingTransactions[] = $this->inTransaction();
      if ($this->failBookkeeping) {
        throw new PDOException('bookkeeping-fixture-failure');
      }
    }

    return parent::prepare($query, $options);
  }

  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
  {
    $this->rejectMySql($query);
    $this->queries[] = $query;
    if ('SELECT current_schema()' === $query) {
      ++$this->currentSchemaQueries;

      return parent::query('SELECT '.(null === $this->currentSchema ? 'NULL' : $this->quote($this->currentSchema)));
    }
    // This is an executable unit-test double, not a PostgreSQL server test.
    $query = str_replace('TIMESTAMP(0) WITHOUT TIME ZONE', 'TEXT', $query);

    return null === $fetchMode ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
  }

  public function rollBack(): bool
  {
    ++$this->rollbacks;

    return parent::rollBack();
  }

  private function identifier(string $name): string
  {
    return '"'.str_replace('"', '""', $name).'"';
  }

  private function rejectMySql(string $query): void
  {
    if (preg_match('/DATABASE\(\)|AUTO_INCREMENT|\bDATETIME\b|`|\[dbo\]/i', $query)) {
      throw new RuntimeException('MySQL-/SQL-Server-SQL im PostgreSQL-Pfad: '.$query);
    }
  }
}

final class PostgreSqlMetadataStatement extends PDOStatement
{
  private bool $exists = false;

  public function __construct(private Closure $lookup)
  {
  }

  public function execute(?array $params = null): bool
  {
    $this->exists = ($this->lookup)($params ?? []);

    return true;
  }

  public function fetchColumn(int $column = 0): mixed
  {
    return $this->exists ? 1 : false;
  }
}
