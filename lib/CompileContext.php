<?php

declare(strict_types=1);

/**
 * State shared by the compile stages for the page a Compiler instance is compiling. One context per Compiler;
 * the stages read and write it instead of keeping hidden state of their own.
 */
final class CompileContext
{
    /** When set, a preview compile leaves out the studio's editing chrome (shared preview links). */
    public static bool $viewOnly = false;

    /** @var list<string> Preset header/footer CSS used by the page being compiled. */
    public array $chromeCss = [];

    /** @var list<string> Preset header/footer JS used by the page being compiled. */
    public array $chromeJs = [];

    /** @var array<int|string, array<string, mixed>> One-page options per top-level section block id (alt, anim, share, title). */
    public array $sectionExtras = [];

    /** @var list<array{a: string, l: string}> Same-page menu sections of the page being compiled (dot navigation). */
    public array $onePageSections = [];

    public bool $curPreview = false;

    /** @var array<string, mixed> Page being compiled, passed to the block.data hook. */
    public array $currentPage = [];

    /** What every page gets from the design alone: the part "Shared files" can move to a file of its own. */
    public string $sharedCssPrefix = '';
    public string $sharedJsPrefix = '';

    /** @return array<string, mixed> */
    public function extrasFor(int|string $blockId): array
    {
        return ($this->sectionExtras[$blockId] ?? []) + ['preview' => $this->curPreview];
    }
}
