<?php

declare(strict_types=1);

/**
 * Browser bridge passed to a studio script.
 *
 * A script declared by workspace() or sideTab() is an ES module. Its default
 * export is boot(sneeze). PluginClient::reference() describes that object.
 */
class PluginClient
{
    /**
     * @return list<array{name: string, summary: string, signature: string}>
     */
    public static function reference(): array
    {
        return [
            [
                'name' => 'boot',
                'summary' => 'Default export of the module named by a workspace or side tab script.',
                'signature' => 'export default function boot(sneeze): void | Promise<void>',
            ],
            [
                'name' => 'sneeze.api',
                'summary' => 'Fetch helper used by the studio. Sends the CSRF header on requests that are not GET. JSON routes have no client timeout. They still end when PHP max_execution_time does.',
                'signature' => 'api(path: string, options?: { method?: string, body?: string | FormData, headers?: object }): Promise<any>',
            ],
            [
                'name' => 'sneeze.stream',
                'summary' => 'Read a plugin route registered with stream: true. Parses Server-Sent Events and calls onEvent for each JSON payload. The request holds one PHP worker until the generator finishes.',
                'signature' => 'stream(path: string, options?: { method?: string, body?: string, headers?: object }, onEvent?: (event: object) => void): Promise<object[]>',
            ],
            [
                'name' => 'sneeze.url',
                'summary' => 'URL of a studio route, correct under a sub-folder install and when the server has no URL rewriting. Use it for links and for fetch() calls that bypass sneeze.api, for example sneeze.url("api/plugin/my-plugin/export"). API 3.',
                'signature' => '(path: string): string',
            ],
            [
                'name' => 'sneeze.plugin',
                'summary' => 'The plugin that registered the script.',
                'signature' => '{ id: string, name: string }',
            ],
            [
                'name' => 'sneeze.studio.getState',
                'summary' => 'JSON copy of the open page, the selected block id, templates, and block types.',
                'signature' => '(): { page: object | null, selectedId: number | string | null, templates: object[], blockTypes: object[] }',
            ],
            [
                'name' => 'sneeze.studio.applyPage',
                'summary' => 'Merge a partial into the open draft, refresh the preview immediately, and mark the draft unsaved. The studio autosave writes it. Pushes an undo checkpoint unless options.checkpoint is false.',
                'signature' => '(partial: { title?: string, slug?: string, seo_title?: string, seo_description?: string, template_id?: number, custom_css?: string, custom_js?: string, header_mode?: string, footer_mode?: string, header_html?: string, footer_html?: string, og_title?: string, og_image?: string, og_image_alt?: string, canonical_url?: string, noindex?: boolean, disabled_stylesheet_ids?: number[], disabled_script_ids?: number[], blocks?: object[] }, options?: { checkpoint?: boolean }): boolean',
            ],
            [
                'name' => 'sneeze.studio.insertBlock',
                'summary' => 'Insert a block into the open draft and refresh the preview. typeId or slug picks the block type. index counts blocks in the same slot. A missing index appends.',
                'signature' => '(spec: { typeId?: number, slug?: string, parentId?: number|string|null, slot?: string, index?: number, data?: object }, options?: { checkpoint?: boolean }): number|string|null',
            ],
            [
                'name' => 'sneeze.studio.updateBlockData',
                'summary' => 'Replace one block data object in the open draft. Sibling blocks stay. Refreshes the preview.',
                'signature' => '(id: number|string, data: object, options?: { checkpoint?: boolean }): boolean',
            ],
            [
                'name' => 'sneeze.studio.patchBlockData',
                'summary' => 'Merge keys into one block data object in the open draft. Other keys and sibling blocks stay. Refreshes the preview.',
                'signature' => '(id: number|string, partial: object, options?: { checkpoint?: boolean }): boolean',
            ],
            [
                'name' => 'sneeze.studio.removeBlock',
                'summary' => 'Remove a block and its children from the open draft and refresh the preview.',
                'signature' => '(id: number|string, options?: { checkpoint?: boolean }): boolean',
            ],
            [
                'name' => 'sneeze.studio.selectBlock',
                'summary' => 'Select a block in the outline and highlight it in the preview.',
                'signature' => '(id: number|string): void',
            ],
            [
                'name' => 'sneeze.studio.openPage',
                'summary' => 'Open a page in the studio by id. Clears the undo stack. A page of a plugin kind opens in the editor its kind declares for the current mode (canvas or a plugin workspace). options.sideTab opens that side tab afterwards.',
                'signature' => '(id: number, options?: { sideTab?: string }): Promise<void>',
            ],
            [
                'name' => 'sneeze.studio.openSideTab',
                'summary' => 'Show a studio side tab: blocks, write, code, or a plugin tab id plugin-{pluginId}-{tabId}.',
                'signature' => '(name: "blocks" | "write" | "code" | string): boolean',
            ],
            [
                'name' => 'sneeze.studio.openWorkspace',
                'summary' => 'Show a studio workspace: studio, library, design, media, users, plugins, settings, or a plugin workspace id.',
                'signature' => '(name: string): boolean',
            ],
            [
                'name' => 'sneeze.studio.pushCheckpoint',
                'summary' => 'Remember the open page so undoCheckpoint can restore it. The stack holds 20 snapshots in this browser tab.',
                'signature' => '(): boolean',
            ],
            [
                'name' => 'sneeze.studio.undoCheckpoint',
                'summary' => 'Restore the previous open-page snapshot, refresh the preview, and mark the draft unsaved.',
                'signature' => '(): boolean',
            ],
            [
                'name' => 'sneeze.studio.notify',
                'summary' => 'Show a toast in the studio.',
                'signature' => '(message: string, isError?: boolean): void',
            ],
            [
                'name' => 'sneeze.studio.pickMedia',
                'summary' => 'Open the media library picker (search, folders, upload) and resolve with the chosen item, the same shape as PluginApi::media() items, or null when the person closes it. options.type limits the files shown to image, video, audio, document, or font. Plugin API 3.',
                'signature' => '(options?: { type?: "image" | "video" | "audio" | "document" | "font" }): Promise<object | null>',
            ],
            [
                'name' => 'sneeze.studio.uploadMedia',
                'summary' => 'Upload files into the media library with the studio upload queue (progress, size and type checks, duplicate detection). Resolves with the stored items; an item that matched a file already in the library has duplicate: true. options.folderId files them in a folder and options.tags adds tags. Plugin API 3.',
                'signature' => '(files: File[] | FileList, options?: { folderId?: number, tags?: string[] }): Promise<object[]>',
            ],
            [
                'name' => 'sneeze.studio.getSelection',
                'summary' => 'The Write field the person last edited and what is selected in it: {blockId, field, type, start, end, text, value}, or null when no field of the open block was touched. Selection offsets count plain text. Use it to send the selected text to an AI service.',
                'signature' => '(): { blockId: number | string, field: string, type: string, start: number, end: number, text: string, value: string } | null',
            ],
            [
                'name' => 'sneeze.studio.replaceSelection',
                'summary' => 'Replace the selected text of that field, or the whole field value when nothing is selected, and mark the draft unsaved. Works for text, textarea and rich text fields. Pushes an undo checkpoint unless options.checkpoint is false. Returns false when there is no active field.',
                'signature' => '(text: string, options?: { checkpoint?: boolean }): boolean',
            ],
            [
                'name' => 'sneeze.studio.setField',
                'summary' => 'Set one field of one block by name, for example the alt text field next to an image. Same as patchBlockData(blockId, {[key]: value}). Pushes an undo checkpoint unless options.checkpoint is false.',
                'signature' => '(blockId: number | string, key: string, value: any, options?: { checkpoint?: boolean }): boolean',
            ],
            [
                'name' => 'sneeze.studio.onFieldAction',
                'summary' => 'Register the handler for a fieldAction() button of this plugin. The handler gets {blockId, blockType, field: {name, label, type}, value, selection, page: {id, title, slug}} and may be async. Return a string to replace the selection (or the whole field when nothing is selected). The button is disabled while the handler runs, and a thrown error shows as a toast. Returns an unregister function.',
                'signature' => '(id: string, handler: (context: object) => string | void | Promise<string | void>): () => void',
            ],
            [
                'name' => 'sneeze.studio.registerCommand',
                'summary' => 'Add an entry to the command palette (Ctrl/Cmd+K). cmd is {id, label, hint?, keywords?, shortcut?, run}. run may be async and a thrown error shows as a toast. shortcut (for example "mod+shift+E") is listed in the keyboard shortcut sheet opened with "?". With bind: true the studio also runs the command on that shortcut; it needs a modifier plus one key, and a chord the studio already uses is refused with a toast. The entry is grouped under the plugin name and removed when plugins reload. Returns a function that removes it.',
                'signature' => '(cmd: { id?: string, label: string, hint?: string, keywords?: string | string[], shortcut?: string, bind?: boolean, run: () => void | Promise<void> }): () => void',
            ],
            [
                'name' => 'sneeze.studio.getPageField',
                'summary' => 'Value of a page field this plugin declared with pageField() on the open page, or undefined.',
                'signature' => '(key: string): any',
            ],
            [
                'name' => 'sneeze.studio.setPageField',
                'summary' => 'Set a page field of this plugin on the open page and mark the draft unsaved. The value is saved with the page.',
                'signature' => '(key: string, value: any): boolean',
            ],
            [
                'name' => 'sneeze.studio.on',
                'summary' => 'Subscribe to studio events. page receives the opened page, selection receives {id, block}, saved receives the page after a draft save, publish receives {page, path, url} after the person publishes the open page, mode receives "simple" or "pro" when the Studio mode changes (the current mode is also in document.body.dataset.mode), device receives "desktop", "tablet" or "phone" when the canvas preview width changes, route receives the workspace name when the person switches workspace, focus receives true or false when focus mode changes. Returns an unsubscribe function.',
                'signature' => '(event: "page" | "selection" | "saved" | "publish" | "mode" | "device" | "route" | "focus", fn: (payload: any) => void): () => void',
            ],
            [
                'name' => 'sneeze.studio.user',
                'summary' => 'The signed-in person: {id, username, role, display_name}, or null.',
                'signature' => '(): { id: number, username: string, role: "admin" | "editor", display_name: string } | null',
            ],
            [
                'name' => 'sneeze.studio.can',
                'summary' => 'Whether the signed-in person has a permission a plugin declared with permission() (admins always do). Use it to hide controls; the server check is PluginApi::can().',
                'signature' => '(permission: string): boolean',
            ],
            [
                'name' => 'sneeze.studio.setFocusMode',
                'summary' => 'Hide the studio sidebar, top bar and plugin slots so a plugin editor fills the window. Esc or the floating Exit button leaves it. A slot with the class plugin-slot--focus stays visible. Listen with on("focus").',
                'signature' => '(on: boolean): void',
            ],
            [
                'name' => 'sneeze.studio.isFocusMode',
                'summary' => 'Whether focus mode is on.',
                'signature' => '(): boolean',
            ],
            [
                'name' => 'sneeze.studio.openComments',
                'summary' => 'Open the core comments panel for a page.',
                'signature' => '(pageId?: number): void',
            ],
            [
                'name' => 'sneeze.studio.openReview',
                'summary' => 'Open the core review panel for a page.',
                'signature' => '(pageId?: number): void',
            ],
            [
                'name' => 'sneeze.studio.openHistory',
                'summary' => 'Open the core version history for a page.',
                'signature' => '(pageId?: number): void',
            ],
            [
                'name' => 'sneeze.editors.richText',
                'summary' => 'Mount the studio rich text editor (Quill) in an element. Returns {kind: "quill" | "textarea", quill, getHtml, setHtml, focus, destroy}. Falls back to a textarea when visual editors are off or Quill did not load. options: html, formats, toolbar, placeholder, onChange(html), pickImage(): Promise<{url, alt}|null>.',
                'signature' => '(el: HTMLElement, options?: { html?: string, formats?: string[], toolbar?: any, placeholder?: string, onChange?: (html: string) => void, pickImage?: () => Promise<object | null> }): object',
            ],
            [
                'name' => 'sneeze.editors.registerFormat',
                'summary' => 'Register a custom Quill blot or format for richText(). The name is lowercase letters, digits and dashes (2 to 31 characters). Returns false when Quill is not available.',
                'signature' => '(name: string, blot: any): boolean',
            ],
            [
                'name' => 'sneeze.editors.code',
                'summary' => 'Mount a CodeMirror editor in an element. Returns {kind: "codemirror" | "textarea", cm, getValue, setValue, focus, refresh, destroy}; falls back to a textarea when CodeMirror is missing.',
                'signature' => '(el: HTMLElement, options?: { mode?: string, value?: string, onChange?: (value: string) => void }): object',
            ],
            [
                'name' => 'sneeze.editors.available',
                'summary' => 'What the studio can mount: {visual: boolean (visual editors are on), quill: boolean, code: boolean (CodeMirror loaded)}.',
                'signature' => '(): { visual: boolean, quill: boolean, code: boolean }',
            ],
        ];
    }
}
