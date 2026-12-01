<?php

declare(strict_types=1);

/** Per-plugin usage counters (for example AI tokens or requests), summed per day. */
final class PluginUsage
{
    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS plugin_usage (
    plugin_id TEXT NOT NULL,
    day TEXT NOT NULL,
    metric TEXT NOT NULL,
    amount REAL NOT NULL DEFAULT 0,
    PRIMARY KEY (plugin_id, day, metric)
)
SQL);
    }

    public static function record(string $pluginId, string $metric, float $amount): void
    {
        if (!preg_match('/^[a-z][a-z0-9_.-]{0,40}$/', $metric)) {
            throw new PluginException('Usage metric is invalid');
        }
        if (!is_finite($amount) || $amount < 0) {
            throw new PluginException('Usage amount must be zero or more');
        }
        Database::pdo()->prepare(
            'INSERT INTO plugin_usage (plugin_id, day, metric, amount) VALUES (?, ?, ?, ?)
             ON CONFLICT(plugin_id, day, metric) DO UPDATE SET amount = amount + excluded.amount'
        )->execute([$pluginId, gmdate('Y-m-d'), $metric, $amount]);
    }

    /**
     * @param string $period day (today, UTC), month (this calendar month, UTC) or all
     * @return array<string, int|float> metric => total
     */
    public static function totals(string $pluginId, string $period = 'month'): array
    {
        $from = match ($period) {
            'day' => gmdate('Y-m-d'),
            'month' => gmdate('Y-m-01'),
            'all' => '0000-00-00',
            default => throw new PluginException('Usage period must be day, month or all'),
        };
        $stmt = Database::pdo()->prepare(
            'SELECT metric, SUM(amount) AS total FROM plugin_usage WHERE plugin_id = ? AND day >= ? GROUP BY metric ORDER BY metric'
        );
        $stmt->execute([$pluginId, $from]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $total = (float) $row['total'];
            $out[(string) $row['metric']] = $total == floor($total) ? (int) $total : $total;
        }
        return $out;
    }
}
