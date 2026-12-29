<?php

namespace Perfbase\CakePHP\Buffer;

use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Perfbase\CakePHP\Model\Table\PerfbaseTracesTable;

/**
 * One row per trace. Every step is a single statement: no transaction and no
 * lock is held while a trace is sent.
 */
class DatabaseBuffer extends TraceBuffer
{
    /** How much payload is fetched at once: MySQL holds a whole result in memory. */
    private const FETCH_BYTES = 2097152;

    private ?PerfbaseTracesTable $table = null;

    protected function identity(): string
    {
        return $this->table()->getConnection()->configName() . '.' . $this->table()->getTable();
    }

    protected function isolated(\Closure $store): void
    {
        $connection = $this->connection();

        if (!$connection->inTransaction()) {
            $store();

            return;
        }

        // A savepoint of our own: on PostgreSQL a failed statement would otherwise spoil
        // the app's transaction. Connection::begin() only makes one when the app asked for it.
        $driver = $connection->getDriver();
        $connection->execute($driver->savePointSQL('_perfbase'));

        try {
            $store();
        } catch (\Throwable $exception) {
            $connection->execute($driver->rollbackSavePointSQL('_perfbase'));

            throw $exception;
        }

        // SQL Server has nothing to release.
        $release = $driver->releaseSavePointSQL('_perfbase');
        if ($release !== '') {
            $connection->execute($release);
        }
    }

    protected function write(array $header, string $payload): void
    {
        $this->connection()->insert($this->table()->getTable(), [
            'uuid' => $header['id'],
            // Text, because a MySQL BLOB holds only 64 kB and PostgreSQL returns streams.
            'payload' => base64_encode($payload),
            'extension_version' => $header['v'],
            'wire_version' => $header['w'],
            'created_at' => $header['t'],
            'size' => strlen($payload),
        ]);
    }

    public function count(): int
    {
        return $this->table()->find()->count();
    }

    public function bytes(): int
    {
        $query = $this->table()->find();
        $row = $query->select(['total' => $query->func()->sum('size')])->disableHydration()->first();

        return (int)($row['total'] ?? 0);
    }

    public function newest(): ?string
    {
        // The id first: MySQL cannot sort rows that carry large payloads.
        $query = $this->table()->find()->select(['id'])->disableHydration();
        $query->{$this->orderMethod()}(['created_at' => 'DESC', 'id' => 'DESC']);
        $last = $query->limit(1)->first();
        if ($last === null) {
            return null;
        }

        $row = $this->table()->find()->select(['payload'])->where(['id' => $last['id']])->disableHydration()->first();
        $payload = $row === null ? false : base64_decode((string)$row['payload'], true);

        return $payload === false ? null : $payload;
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $candidates = $this->oldest(['id', 'size'], $this->free($now), self::BATCH_TRACES);

        if ($candidates === []) {
            return null;
        }

        $ids = [];
        $bytes = self::BODY_BYTES;
        $groups = [];
        $group = 0;
        $groupBytes = 0;
        foreach ($candidates as $row) {
            $size = (int)$row['size'];
            $bytes += self::bytesInRequest($size);
            if ($ids !== [] && $bytes > self::BATCH_BYTES) {
                break;
            }

            if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
                $group++;
                $groupBytes = 0;
            }
            $groupBytes += $size;
            $groups[$group][] = $row['id'];
            $ids[] = $row['id'];
        }

        // The condition is checked again on each row, so another run cannot claim it too.
        $this->table()->updateAll(
            ['claim' => $token, 'claimed_until' => $now + self::CLAIM_SECONDS],
            ['id IN' => $ids] + $this->free($now)
        );

        $traces = [];
        $damaged = [];
        foreach ($groups as $group) {
            $rows = $this->oldest(
                ['id', 'uuid', 'payload', 'extension_version', 'wire_version', 'created_at', 'size'],
                ['id IN' => $group, 'claim' => $token]
            );

            // Each row is dropped once decoded, so no payload is held as text and bytes.
            while (($row = array_shift($rows)) !== null) {
                $payload = base64_decode((string)$row['payload'], true);

                $trace = [
                    'key' => $row['id'],
                    'id' => (string)$row['uuid'],
                    'w' => (int)$row['wire_version'],
                    'v' => (string)$row['extension_version'],
                    't' => (string)$row['created_at'],
                    'payload' => $payload,
                ];

                if (
                    $payload === false
                    || $payload === ''
                    || strlen($payload) !== (int)$row['size']
                    || $trace['id'] === ''
                    || $trace['v'] === ''
                    || $trace['w'] <= 0
                    || self::header($trace) === null
                ) {
                    $damaged[] = $row['id'];
                    continue;
                }

                $traces[] = $trace;
            }
        }

        $this->delete($damaged);

        return ['traces' => $traces, 'damaged' => count($damaged)];
    }

    public function release(string $token): void
    {
        $this->table()->updateAll(['claim' => null, 'claimed_until' => null], ['claim' => $token]);
    }

    public function delete(array $keys): void
    {
        if ($keys !== []) {
            $this->table()->deleteAll(['id IN' => $keys]);
        }
    }

    public function expire(int $before): int
    {
        return $this->table()->deleteAll(
            $this->free(time()) + ['created_at <' => gmdate('Y-m-d\TH:i:s\Z', $before)]
        );
    }

    public function clear(): int
    {
        return $this->table()->deleteAll(['id >' => 0]);
    }

    /**
     * The condition for a row that no run holds.
     *
     * @return array<string, mixed>
     */
    private function free(int $now): array
    {
        return ['OR' => [['claim IS' => null], ['claimed_until <=' => $now]]];
    }

    /**
     * @param array<int, string> $fields
     * @param array<string, mixed> $conditions
     * @return array<int, array<string, mixed>>
     */
    private function oldest(array $fields, array $conditions, ?int $limit = null): array
    {
        $query = $this->table()->find()->select($fields)->where($conditions)->disableHydration();
        $order = ['created_at' => 'ASC', 'id' => 'ASC'];
        $query->{$this->orderMethod()}($order);

        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->toArray();
    }

    /**
     * order() is deprecated in CakePHP 5, orderBy() is missing in CakePHP 4.
     * A plain string, so that static analysis passes on both.
     */
    private function orderMethod(): string
    {
        return version_compare(Configure::version(), '5.0.0', '>=') ? 'orderBy' : 'order';
    }

    private function table(): PerfbaseTracesTable
    {
        if ($this->table === null) {
            $connection = self::setting('database.connection');
            $table = self::setting('database.table');

            $this->table = new PerfbaseTracesTable([
                'table' => is_string($table) && $table !== '' ? $table : 'perfbase_traces',
                'connection' => ConnectionManager::get(
                    is_string($connection) && $connection !== '' ? $connection : 'default'
                ),
            ]);
        }

        return $this->table;
    }

    private function connection(): Connection
    {
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->table()->getConnection();

        return $connection;
    }
}
