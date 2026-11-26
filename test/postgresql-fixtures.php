<?php

declare(strict_types=1);

/** Creates only temporary, synthetic migration files owned by this test run. */
function createPostgreSqlFixtures(string $schema, bool $builder = false): string
{
  $path = sys_get_temp_dir().'/dbmigration-pgsql-'.bin2hex(random_bytes(8));
  if ( ! mkdir($path)) {
    throw new RuntimeException('Temporäres Migrationsverzeichnis konnte nicht angelegt werden.');
  }
  $table = '"'.str_replace('"', '""', $schema).'"."items"';
  $create = $builder ? [
    'builder' => 'sql',
    'definition' => [
      'type' => 'create_table', 'table' => 'items', 'schema' => $schema,
      'columns' => [
        ['name' => 'id', 'type' => 'bigint', 'nullable' => false],
        ['name' => 'label', 'type' => 'string', 'length' => 80, 'nullable' => false]
      ],
      'primaryKey' => ['id']
    ]
  ] : ['only' => ['postgresql'], 'postgres' => 'CREATE TABLE '.$table.' ("id" BIGINT PRIMARY KEY, "label" TEXT NOT NULL)'];
  $insert = $builder ? [
    'builder' => 'sql',
    'definition' => ['type' => 'insert', 'table' => 'items', 'schema' => $schema, 'values' => [['id' => 1, 'label' => 'Übertrag']]]
  ] : ['exclude' => ['mysql'], 'pgsql' => "INSERT INTO ".$table." VALUES (1, 'Übertrag')"];
  $files = [
    'Migration20261126101213.json' => ['up' => [$create], 'down' => [['postgresql' => 'DROP TABLE '.$table]]],
    'Migration20261126101314.json' => [
      'up' => [
        ['only' => ['mysql'], 'mysql' => 'THIS MUST NEVER EXECUTE'],
        $insert
      ],
      'down' => [['pgsql' => 'DELETE FROM '.$table.' WHERE "id" = 1']]
    ]
  ];
  foreach ($files as $name => $payload) {
    file_put_contents($path.'/'.$name, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
  }

  return $path;
}

function removePostgreSqlFixtures(string $path): void
{
  foreach (['Migration20261126101213.json', 'Migration20261126101314.json'] as $name) {
    unlink($path.'/'.$name);
  }
  rmdir($path);
}
