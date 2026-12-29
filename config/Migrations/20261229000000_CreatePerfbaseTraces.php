<?php

use Perfbase\CakePHP\Support\PerfbaseConfig;

// cakephp/migrations 5 has only BaseMigration, version 3 only AbstractMigration.
if (!class_exists('PerfbaseMigrationBase', false)) {
    class_alias(
        class_exists('Migrations\AbstractMigration') ? 'Migrations\AbstractMigration' : 'Migrations\BaseMigration',
        'PerfbaseMigrationBase'
    );
}

/**
 * The table for `sending.mode` `database`.
 */
class CreatePerfbaseTraces extends PerfbaseMigrationBase
{
    public function change(): void
    {
        $table = PerfbaseConfig::get()['sending']['database']['table'] ?? null;

        // SQLite numbers only an INTEGER primary key by itself.
        $id = $this->getAdapter()->getAdapterType() === 'sqlite' ? 'integer' : 'biginteger';

        $this->table(is_string($table) && $table !== '' ? $table : 'perfbase_traces', [
            'id' => false,
            'primary_key' => ['id'],
        ])
            ->addColumn('id', $id, ['identity' => true, 'null' => false])
            ->addColumn('uuid', 'string', ['limit' => 36, 'null' => false])
            // The limit of a MySQL LONGTEXT; a plain TEXT holds only 64 kB there.
            ->addColumn('payload', 'text', ['limit' => 4294967295, 'null' => false])
            ->addColumn('extension_version', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('wire_version', 'integer', ['null' => false])
            ->addColumn('created_at', 'string', ['limit' => 20, 'null' => false])
            ->addColumn('size', 'integer', ['null' => false])
            ->addColumn('claim', 'string', ['limit' => 32, 'null' => true, 'default' => null])
            ->addColumn('claimed_until', 'biginteger', ['null' => true, 'default' => null])
            ->addIndex(['claim'])
            // The order of sending.
            ->addIndex(['created_at', 'id'])
            ->create();
    }
}
