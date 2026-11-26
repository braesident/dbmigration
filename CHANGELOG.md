# Changelog

## ```1.2.0``` - 26.11.2026

- PostgreSQL in der internen Migrationsverwaltung unterstützen: Schema-Erkennung, Tabellenanlage und gequotete Historienabfragen funktionieren ohne MySQL-SQL und ohne externen Renderer.
- PostgreSQL-Dialekt-Maps und Filter über `pgsql`, `postgres` und `postgresql` in nativen SQL-Schritten und im JSON-Schema unterstützen.
- Builder-Definitionen auf PostgreSQL ausdrücklich an einen optionalen DialectSql-Renderer binden; die veralteten eingebetteten Builder bleiben auf MySQL/SQL Server begrenzt.
- Historieneinträge vor dem Commit schreiben, damit unterstützte Datenbanken fachliche Änderungen und Bookkeeping gemeinsam zurückrollen können.
- Serverfreie Regressionstests und explizit konfigurierbare PostgreSQL-/DialectSql-Integrationstests ergänzen.

## ```1.1.0``` - 19.11.2026

- Optionalen Renderer für MigrationManager, Migration und JsonMigration ergänzen.
- Callback-Ausgaben genau einmal rendern und in ursprünglicher Reihenfolge ausführen.
- Eingebettete Builder/Renderer zugunsten von DialectSql als deprecated markieren; Entfernung in 2.0.0.
- Bestehende Builder, JSON-Schritte und Schema-Pfade in 1.x erhalten.
