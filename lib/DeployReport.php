<?php

declare(strict_types=1);

/** What a target did. Deployer turns it into the deploy log and the per-target file state. */
final class DeployReport
{
    /** @var array<string, int> path => bytes sent */
    private array $uploaded = [];

    /** @var list<string> */
    private array $skipped = [];

    /** @var list<string> */
    private array $deleted = [];

    /** @var array<string, string> path => reason */
    private array $failed = [];

    /** @var list<string> */
    private array $notes = [];

    public function uploaded(string $path, int $bytes = 0): void
    {
        $this->uploaded[$path] = $bytes;
    }

    /** The target already has this exact file, so nothing was sent. */
    public function skipped(string $path): void
    {
        $this->skipped[] = $path;
    }

    public function deleted(string $path): void
    {
        $this->deleted[] = $path;
    }

    public function failed(string $path, string $reason): void
    {
        $this->failed[$path] = $reason;
    }

    public function note(string $line): void
    {
        $this->notes[] = $line;
    }

    /** @return array<string, int> */
    public function uploadedFiles(): array
    {
        return $this->uploaded;
    }

    /** @return list<string> */
    public function skippedFiles(): array
    {
        return $this->skipped;
    }

    /** @return list<string> */
    public function deletedFiles(): array
    {
        return $this->deleted;
    }

    /** @return array<string, string> */
    public function failures(): array
    {
        return $this->failed;
    }

    /** @return list<string> */
    public function notes(): array
    {
        return $this->notes;
    }
}
