<?php

namespace Perfbase\CakePHP\Model\Table;

use Cake\ORM\Table;

/**
 * Traces that wait to be sent, in `sending.mode` `database`. The table and the
 * connection come from the `sending.database` settings.
 *
 * @see \Perfbase\CakePHP\Buffer\DatabaseBuffer
 */
class PerfbaseTracesTable extends Table
{
    /**
     * @param array<string, mixed> $config
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setPrimaryKey('id');
    }
}
