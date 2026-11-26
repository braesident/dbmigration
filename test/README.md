# Tests

## Serverfreie Prüfungen

```shell
composer test
```

Die Testprozesse verwenden nur eigene temporäre JSON-Dateien und SQLite im Speicher. `postgresql.php` prüft PostgreSQL-Schemaauswahl, gequotete Bezeichner, die gespeicherte Historie, Wiederaufnahme, relative Up-/Down-Schritte, Dialektfilter und Rollback bei fehlgeschlagenem Bookkeeping. Das Testdouble bildet PostgreSQL-Metadaten nach; es ersetzt keinen PostgreSQL-Serverlauf.

## Optionales DialectSql

Eine PostgreSQL-fähige Version von `braesident/dialectsql` als Entwicklungsabhängigkeit installieren. Alternativ `DBMIGRATION_TEST_AUTOLOAD` auf einen vorhandenen Composer-Autoloader oder `DBMIGRATION_TEST_DIALECTSQL_SRC` auf das `src`-Verzeichnis des Pakets setzen. Der Quellcode von DbMigration wird dabei aus diesem Checkout geladen.

```shell
composer test:renderer:pgsql
```

Dieser Test ist ebenfalls serverfrei, verwendet aber den tatsächlichen DialectSql-Renderer für CREATE/INSERT und direkte `Migration::execute()`-Aufrufe.

## Echter PostgreSQL-Server

Eine separate Testdatenbank mit `pdo_pgsql` sowie CREATE-/DROP-SCHEMA- und DDL-/DML-Rechten konfigurieren. Es werden keine Anwendungskonfigurationen gelesen. Verbindungen entstehen ausschließlich aus `DBMIGRATION_TEST_PGSQL_DSN`, `DBMIGRATION_TEST_PGSQL_USER` und `DBMIGRATION_TEST_PGSQL_PASSWORD`.

```shell
composer test:integration
composer test:integration:pgsql
```

Ohne DSN überspringt `test:integration` den Lauf ausdrücklich. `test:integration:pgsql` verlangt sowohl den PostgreSQL-Server als auch DialectSql und schlägt bei fehlender Konfiguration fehl. Beispiel-DSN: `pgsql:host=127.0.0.1;port=5432;dbname=dbmigration_test;connect_timeout=5`. Benutzer und Passwort gehören ausschließlich in die dafür vorgesehenen Umgebungsvariablen.

Der Test erzeugt zufällig benannte Schemas und registriert sie erst nach erfolgreicher Erstellung zur Bereinigung. Er prüft native Historienanlage, JSON-Up/Down, Wiederaufnahme, Schemawechsel, BIGINT-IDs und gequotete Spaltennamen. Ein absichtlich ausgelöster Bookkeeping-Fehler prüft den gemeinsamen Rollback von Historie und Anwendungs-DDL. Mit installiertem DialectSql werden zusätzlich Builder-JSON-Migrationen ausgeführt. Nur die eigenen Schemas werden im `finally`-Block entfernt. Nach einem abgebrochenen Prozess kann eine manuelle Bereinigung dieser Testschemas nötig sein.

Die Bereitstellung dieses Tests ist noch kein Nachweis eines erfolgreichen Serverlaufs. Ohne eingerichtete Testverbindung bleibt dieser Nachweis offen.
