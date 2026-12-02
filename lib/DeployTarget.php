<?php

declare(strict_types=1);

/**
 * A place the published site can be pushed to. Built-in targets are FTP, SFTP, S3-compatible
 * storage, Netlify and GitHub. A plugin adds one with PluginApi::deployTarget() (capability `deploy`).
 *
 * The studio draws the settings form from describe()['fields'], stores non-secret values as
 * JSON and secret values encrypted, and passes both to the constructor as one array keyed by
 * field key. A target keeps no state of its own between runs: Deployer remembers which files
 * each target already has and hands deploy() only what changed.
 */
interface DeployTarget
{
    /**
     * @return array{
     *   type: string,
     *   label: string,
     *   summary: string,
     *   incremental: bool,
     *   fields: list<array{key: string, label: string, type: string, required?: bool, secret?: bool, default?: mixed, help?: string, options?: list<string|array{value: string, label: string}>}>
     * }
     *   type is a lowercase id (letters, digits, - and _). field type is text, number, secret, textarea, checkbox or select.
     *   A secret field is write-only: the studio never sends its value back.
     */
    public static function describe(): array;

    /** @param array<string, mixed> $config field values, secrets included */
    public function __construct(array $config);

    /**
     * Check the settings without changing anything on the remote side.
     *
     * @return string short success message, for example "Connected to bucket my-site"
     * @throws DeployException when the check fails
     */
    public function test(): string;

    /**
     * Push the plan. Report every file with $report->uploaded(), ->skipped() or ->deleted(),
     * and every failure with ->failed(). Throw DeployException only when nothing more can be
     * done (bad credentials, host unreachable). Files already reported stay recorded.
     *
     * @throws DeployException
     */
    public function deploy(DeployPlan $plan, DeployReport $report): void;
}
