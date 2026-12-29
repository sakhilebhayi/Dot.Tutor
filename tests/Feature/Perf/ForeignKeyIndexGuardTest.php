<?php

namespace Tests\Feature\Perf;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * EA audit P-06 / EA-9 N-04: every foreign key has an index that starts with its columns (SQLite and PostgreSQL add
 * none on their own). A migration that adds a foreign key without one fails here.
 */
class ForeignKeyIndexGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_foreign_key_has_a_leading_index(): void
    {
        $missing = [];
        foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
            $indexes = array_map(fn (array $index) => $index['columns'], Schema::getIndexes($table['name']));
            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                $columns = $foreignKey['columns'];
                $covered = collect($indexes)->contains(fn (array $index) => array_slice($index, 0, count($columns)) === $columns);
                if (! $covered) {
                    $missing[] = $table['name'].'('.implode(', ', $columns).')';
                }
            }
        }

        $this->assertSame([], $missing, 'Add an index for these foreign keys in their migration.');
    }
}
