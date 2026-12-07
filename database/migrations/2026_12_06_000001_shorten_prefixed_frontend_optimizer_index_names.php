<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Under a table prefix these derived index and foreign-key names ran past 63 characters: MySQL and MariaDB refuse
 * them over 64, PostgreSQL keeps the first 63 and SQLite keeps them whole. The create migrations now name them with
 * TableName::index(); this gives an install that already holds the old name the same short name a fresh install gets.
 */
return new class extends Migration
{
    /** @var list<array{string|null, string, list<string>, string}> table config key (null when fixed), base table, columns, index type */
    private const array NAMES = [
        [null, 'frontend_critical_css_artifacts', ['next_generation_attempt_at'], 'index'],
        [null, 'frontend_render_profiles', ['critical_css_artifact_id'], 'foreign'],
    ];

    public function up(): void
    {
        foreach (self::NAMES as [, $default, $columns, $type]) {
            $this->shorten($default, $columns, $type);
        }
    }

    /**
     * @migration-forward-only The old names break the identifier limit, so a rollback keeps the short names.
     */
    public function down(): void {}

    /** @param list<string> $columns */
    private function shorten(string $base, array $columns, string $type): void
    {
        $table = TableName::resolve($base);
        if (! Schema::hasTable($table)) {
            return;
        }

        $connection = Schema::getConnection();
        $prefix = $connection->getConfig('prefix_indexes') ? $connection->getTablePrefix() : '';
        $legacy = str_replace(['-', '.'], '_', strtolower($prefix . $table . '_' . implode('_', $columns) . '_' . $type));
        $short = TableName::index($base, $columns, $type);
        if ($legacy === $short) {
            return;
        }

        // PostgreSQL silently truncates an identifier to its first 63 characters.
        $candidates = [$legacy, substr($legacy, 0, TableName::MAX_IDENTIFIER_LENGTH)];
        if ($type === 'foreign') {
            $this->shortenForeignKey($table, $candidates, $short);

            return;
        }

        $names = array_column(Schema::getIndexes($table), 'name');
        $current = array_values(array_intersect($candidates, $names))[0] ?? null;
        if ($current === null || in_array($short, $names, true)) {
            return;
        }

        // capell-security-scan: dynamic-table renames indexes on the tables listed in NAMES
        Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->renameIndex($current, $short));
    }

    /**
     * The schema builder cannot rename a foreign key, so the short-named key is added before the old one is dropped: a
     * failure leaves the old key in place. MySQL and MariaDB keep an index under the old key's name, which is renamed
     * last; PostgreSQL keeps none. SQLite reports no foreign-key names, so it has nothing to rename.
     *
     * @param  list<string>  $candidates
     */
    private function shortenForeignKey(string $table, array $candidates, string $short): void
    {
        $keys = Schema::getForeignKeys($table);
        $current = array_values(array_intersect($candidates, array_column($keys, 'name')))[0] ?? null;
        if ($current !== null) {
            if (! in_array($short, array_column($keys, 'name'), true)) {
                $foreignKey = array_values(array_filter($keys, static fn (array $key): bool => $key['name'] === $current))[0];
                // The schema builder reports the referenced table with the connection's prefix, which on() adds again.
                $tablePrefix = Schema::getConnection()->getTablePrefix();
                $foreignTable = $tablePrefix !== '' && str_starts_with($foreignKey['foreign_table'], $tablePrefix)
                    ? substr($foreignKey['foreign_table'], strlen($tablePrefix))
                    : $foreignKey['foreign_table'];
                // capell-security-scan: dynamic-table renames indexes on the tables listed in NAMES
                Schema::table($table, static function (Blueprint $blueprint) use ($foreignKey, $foreignTable, $short): void {
                    $blueprint->foreign($foreignKey['columns'], $short)
                        ->references($foreignKey['foreign_columns'])
                        ->on($foreignTable)
                        ->onUpdate($foreignKey['on_update'])
                        ->onDelete($foreignKey['on_delete']);
                });
            }

            // capell-security-scan: dynamic-table renames indexes on the tables listed in NAMES
            Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->dropForeign($current));
        }

        $indexes = array_column(Schema::getIndexes($table), 'name');
        $index = array_values(array_intersect($candidates, $indexes))[0] ?? null;
        if ($index === null) {
            return;
        }

        // capell-security-scan: dynamic-table renames indexes on the tables listed in NAMES
        Schema::table($table, static fn (Blueprint $blueprint) => in_array($short, $indexes, true)
            ? $blueprint->dropIndex($index)
            : $blueprint->renameIndex($index, $short));
    }
};
