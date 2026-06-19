<?php

namespace BanditConsult\DbSync\Services;

class ConflictResolver
{
    public const LAST_WRITE_WINS = 'last-write-wins';
    public const PRODUCTION_WINS = 'production-wins';
    public const LOCAL_WINS = 'local-wins';
    public const SOURCE_WINS = 'source-wins';
    public const TARGET_WINS = 'target-wins';

    protected string $strategy;

    public function __construct(string $strategy = null)
    {
        $this->strategy = $strategy ?? config('db-sync.conflict_strategy', self::LAST_WRITE_WINS);
    }

    /**
     * Set the conflict resolution strategy.
     */
    public function setStrategy(string $strategy): self
    {
        $this->strategy = $strategy;
        return $this;
    }

    /**
     * Get the current strategy.
     */
    public function getStrategy(): string
    {
        return $this->strategy;
    }

    /**
     * Resolve a conflict between source and target records.
     *
     * @param array $sourceRecord The record from the source database
     * @param array $targetRecord The record from the target database
     * @param string $sourceConnection The name of the source connection (e.g., 'production')
     * @param string $targetConnection The name of the target connection (e.g., 'local')
     * @return array The winning record
     */
    public function resolve(
        array $sourceRecord,
        array $targetRecord,
        string $sourceConnection = 'production',
        string $targetConnection = 'local'
    ): array {
        return match ($this->strategy) {
            self::LAST_WRITE_WINS => $this->resolveByTimestamp($sourceRecord, $targetRecord),
            self::PRODUCTION_WINS => $this->resolveByConnection($sourceRecord, $targetRecord, $sourceConnection, 'production'),
            self::LOCAL_WINS => $this->resolveByConnection($sourceRecord, $targetRecord, $sourceConnection, 'local'),
            self::SOURCE_WINS => $sourceRecord,
            self::TARGET_WINS => $targetRecord,
            default => $this->resolveByTimestamp($sourceRecord, $targetRecord),
        };
    }

    /**
     * Resolve conflict by comparing updated_at timestamps.
     */
    protected function resolveByTimestamp(array $sourceRecord, array $targetRecord): array
    {
        $sourceTime = $this->getTimestamp($sourceRecord);
        $targetTime = $this->getTimestamp($targetRecord);

        // If neither has a timestamp, source wins
        if (!$sourceTime && !$targetTime) {
            return $sourceRecord;
        }

        // If only one has a timestamp, that one wins
        if (!$sourceTime) {
            return $targetRecord;
        }
        if (!$targetTime) {
            return $sourceRecord;
        }

        // Compare timestamps - newer wins
        return $sourceTime >= $targetTime ? $sourceRecord : $targetRecord;
    }

    /**
     * Resolve conflict by favoring a specific connection.
     */
    protected function resolveByConnection(
        array $sourceRecord,
        array $targetRecord,
        string $sourceConnection,
        string $favoredConnection
    ): array {
        // If source connection matches the favored one, source wins
        if ($sourceConnection === $favoredConnection) {
            return $sourceRecord;
        }

        return $targetRecord;
    }

    /**
     * Get timestamp from a record.
     */
    protected function getTimestamp(array $record): ?int
    {
        $timestamp = $record['updated_at'] ?? $record['created_at'] ?? null;

        if (!$timestamp) {
            return null;
        }

        if ($timestamp instanceof \DateTimeInterface) {
            return $timestamp->getTimestamp();
        }

        if (is_numeric($timestamp)) {
            return (int) $timestamp;
        }

        return strtotime($timestamp) ?: null;
    }

    /**
     * Check if two records are in conflict (both modified).
     */
    public function hasConflict(array $sourceRecord, array $targetRecord): bool
    {
        // If primary keys don't match, no conflict
        $sourceId = $sourceRecord['id'] ?? null;
        $targetId = $targetRecord['id'] ?? null;

        if ($sourceId !== $targetId) {
            return false;
        }

        // Compare all fields (excluding timestamps for conflict detection)
        $sourceData = $this->getNormalizedData($sourceRecord);
        $targetData = $this->getNormalizedData($targetRecord);

        return $sourceData !== $targetData;
    }

    /**
     * Get normalized data for comparison (excluding volatile fields).
     */
    protected function getNormalizedData(array $record): array
    {
        $exclude = ['updated_at', 'created_at', 'deleted_at'];

        return array_filter(
            $record,
            fn($key) => !in_array($key, $exclude),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Get available strategies.
     */
    public static function getStrategies(): array
    {
        return [
            self::LAST_WRITE_WINS => 'Last Write Wins (compare timestamps)',
            self::PRODUCTION_WINS => 'Production Wins (production data takes precedence)',
            self::LOCAL_WINS => 'Local Wins (local data takes precedence)',
            self::SOURCE_WINS => 'Source Wins (source always wins)',
            self::TARGET_WINS => 'Target Wins (target always wins)',
        ];
    }
}
