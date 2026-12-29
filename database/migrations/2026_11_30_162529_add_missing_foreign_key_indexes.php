<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA audit P-06: 122 of 288 foreign keys had no index leading with their column. SQLite and PostgreSQL do not add
 * one, so every join, cascade and "where user_id = ?" on those columns scanned the table. This adds an index to each
 * foreign key whose columns no existing index starts with, read from the live schema so it is exact on both engines
 * and safe to run on a database that already has some of them. The indexes it adds are named "fkx_*" so down()
 * removes exactly those.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->missing() as $table => $columnSets) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $columnSets): void {
                foreach ($columnSets as $columns) {
                    $blueprint->index($columns, $this->name($table, $columns));
                }
            });
        }
    }

    public function down(): void
    {
        foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
            $name = $table['name'];
            foreach (Schema::getIndexes($name) as $index) {
                if (str_starts_with($index['name'], 'fkx_')) {
                    Schema::table($name, fn (Blueprint $blueprint) => $blueprint->dropIndex($index['name']));
                }
            }
        }
    }

    /** @return array<string, list<list<string>>> table => foreign-key column lists without a leading index */
    private function missing(): array
    {
        $missing = [];
        foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
            $name = $table['name'];
            if (str_starts_with($name, 'sqlite_')) {
                continue;
            }
            $indexes = array_map(fn (array $index) => $index['columns'], Schema::getIndexes($name));
            foreach (Schema::getForeignKeys($name) as $foreignKey) {
                $columns = $foreignKey['columns'];
                $covered = collect($indexes)->contains(fn (array $indexColumns) => array_slice($indexColumns, 0, count($columns)) === $columns);
                if (! $covered && ! in_array($columns, $missing[$name] ?? [], true)) {
                    $missing[$name][] = $columns;
                    $indexes[] = $columns;
                }
            }
        }

        return $missing;
    }

    /** @param  list<string>  $columns */
    private function name(string $table, array $columns): string
    {
        $name = 'fkx_'.$table.'_'.implode('_', $columns);

        // PostgreSQL identifiers stop at 63 bytes.
        return strlen($name) <= 63 ? $name : substr($name, 0, 54).'_'.substr(sha1($name), 0, 8);
    }
};
