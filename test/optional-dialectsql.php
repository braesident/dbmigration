<?php

declare(strict_types=1);

$autoload = getenv('DBMIGRATION_TEST_AUTOLOAD') ?: dirname(__DIR__).'/vendor/autoload.php';
if (is_file($autoload)) {
  require_once $autoload;
}
spl_autoload_register(static function (string $class): void {
  $sources = ['Braesident\\DbMigration\\' => dirname(__DIR__).'/src/'];
  $dialectSqlSource = getenv('DBMIGRATION_TEST_DIALECTSQL_SRC');
  if (false !== $dialectSqlSource && '' !== $dialectSqlSource) {
    $sources['Braesident\\DialectSql\\'] = rtrim($dialectSqlSource, '/\\').'/';
  }
  foreach ($sources as $prefix => $source) {
    if (str_starts_with($class, $prefix)) {
      $path = $source.substr($class, strlen($prefix)).'.php';
      if (is_file($path)) {
        require $path;
      }

      return;
    }
  }
}, true, true);
