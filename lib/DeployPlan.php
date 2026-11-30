<?php

declare(strict_types=1);

/** What one deploy run has to do for one target. */
final class DeployPlan
{
    /**
     * @param array<string, array{file: string, sha1: string, size: int}> $files every published file, keyed by path relative to the site root
     * @param list<string> $upload paths that are new or changed since this target's last successful run
     * @param list<string> $delete paths this target has but the site no longer publishes
     */
    public function __construct(
        public readonly array $files,
        public readonly array $upload,
        public readonly array $delete,
        public readonly bool $full = false
    ) {
    }
}
