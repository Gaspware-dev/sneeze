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
                'summary' => 'Show a studio workspace: studio, library, design, media, users, plugins, settings, or a workspace of this plugin by the id it registered (plugin-<plugin id>-<id> also works). options.params (an object of strings and numbers, API 7) is handed to the workspace: its script hears sneeze.studio.on("route") with {name, workspace, plugin_id, params}, sneeze.studio.params() returns it while the workspace is open, and the address bar becomes /plugin/<plugin id>/<workspace id>?key=value, which opens the same workspace again on reload. Returns false when there is no such workspace (or the person may not see it).',
                'signature' => '(name: string, options?: { params?: Record<string, string | number | boolean> }): boolean',
            ],
            [
                'name' => 'sneeze.studio.params',
                'summary' => 'API 7. The params of the open plugin workspace, as a fresh object: what openWorkspace(id, {params}) was given, or the query of the studio link that opened it (values are strings). {} when the workspace was opened without params or a core panel is open. Read it when the workspace script boots and listen to sneeze.studio.on("route") for later changes.',
                'signature' => '(): Record<string, string | number | boolean>',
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
                'name' => 'sneeze.studio.toast',
                'summary' => 'API 7. Show a toast in the studio. options.error: true draws it as an error. notify(message, isError) does the same. Returns nothing; the toast closes itself.',
                'signature' => '(message: string, options?: { error?: boolean }): void',
            ],
            [
                'name' => 'sneeze.studio.confirm',
                'summary' => 'API 7. Ask the person to confirm with the studio dialog (a modal; Escape closes it). message is shown as text. options: title (default "Please confirm"), confirmLabel (default "OK"), cancelLabel (default "Cancel"), danger (true draws the confirm button in the danger style, for deletes). Resolves true when the person presses the confirm button and false on Cancel, Escape or closing the dialog. It never rejects.',
                'signature' => '(message: string, options?: { title?: string, confirmLabel?: string, cancelLabel?: string, danger?: boolean }): Promise<boolean>',
            ],
            [
                'name' => 'sneeze.studio.prompt',
                'summary' => 'API 7. Ask the person for one text value with the studio dialog. message is the label of the field. options: title (default "Enter a value"), value (the default text in the field), placeholder, multiline (a textarea instead of a one-line input; Enter submits only the one-line input), confirmLabel (default "OK"), cancelLabel (default "Cancel"). Resolves the entered string (possibly empty) when the person confirms or presses Enter, and null on Cancel, Escape or closing the dialog, so check for null, not for a falsy value. It never rejects.',
                'signature' => '(message: string, options?: { title?: string, value?: string, placeholder?: string, multiline?: boolean, confirmLabel?: string, cancelLabel?: string }): Promise<string | null>',
            ],
            [
                'name' => 'sneeze.studio.proposeChange',
                'summary' => 'API 7. Show the person a review of changes a plugin wants to make to the open page and apply them only when accepted. proposal: summary (one line, shown above the list and in the undo bar), source (who proposes, shown as "Proposed by ..."), title (dialog title, default "Review proposed changes") and changes (at most 50; extra entries are ignored): {type: "page", partial} (the keys of applyPage), {type: "block.update", id, data} (patchBlockData), {type: "block.insert", spec} (insertBlock) or {type: "block.remove", id}, each with an optional label and before and after (text shown as the diff). An empty changes list resolves {accepted: false} without a dialog. When accepted, all changes are applied as one undoable step and the person sees an Undo bar for 15 seconds; resolves {accepted: true, undo}, where undo() restores the page before the proposal and resolves true (false when already undone). Resolves {accepted: false} when the person rejects or closes the dialog. If applying a change throws, everything is rolled back and the promise rejects with that error.',
                'signature' => '(proposal: { summary?: string, source?: string, title?: string, changes: object[] }): Promise<{ accepted: boolean, undo?: () => Promise<boolean> }>',
            ],
            [
                'name' => 'sneeze.studio.notify',
                'summary' => 'Show a toast in the studio.',
                'signature' => '(message: string, isError?: boolean): void',
            ],
            [
                'name' => 'sneeze.studio.pickMedia',
                'summary' => 'Open the media library picker (search, folders, upload) and resolve with the chosen item, the same shape as PluginApi::media() items, or null when the person closes it. options.type limits the files shown to image, video, audio, document, or font. Plugin API 3. API 9 adds options.multiple: true, which lets the person choose several items (click toggles, Shift-click chooses the range from the last one clicked, Enter or Space on a focused item toggles it; files uploaded from the picker are added to the choice) and shows the count on the confirm button. With multiple it resolves an array of items in the order they were chosen (never empty), or null when the dialog is closed without confirming. options.max (a positive whole number) stops the choice at that many and shows a message when the person tries to add more. Without multiple nothing changes: one click chooses one item and the promise resolves with that item.',
                'signature' => '(options?: { type?: "image" | "video" | "audio" | "document" | "font", multiple?: boolean, max?: number }): Promise<object | object[] | null>',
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
                'summary' => 'Subscribe to studio events. page receives the opened page, selection receives {id, block}, saved receives the page after a draft save, publish receives {page, path, url} after the person publishes the open page, mode receives "simple" or "pro" when the Studio mode changes (the current mode is also in document.body.dataset.mode), device receives "desktop", "tablet" or "phone" when the canvas preview width changes, route receives {name, workspace, plugin_id, params} when a plugin workspace is opened with openWorkspace(id, {params}) or by a studio link (API 7), and {workspace, fragment, page_id, page_kind} when a page of a plugin kind opens in its workspace editor, focus receives true or false when focus mode changes. Returns an unsubscribe function.',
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
                'summary' => 'Mount the studio rich text editor in an element: the provider chosen in Settings (Quill, or one added with registerProvider), falling back to Quill, then to a plain HTML textarea when visual editors are off or nothing could mount. Returns the editor adapter: {kind, getHtml(), setHtml(html), getText(), getSelection(): {start, end} | null (offsets into getText()), replaceText(start, end, text), onSelection(fn): unsubscribe, focus(), destroy(), native}; quill is also set when kind is "quill". options: html, formats, toolbar (a Quill toolbar array; other providers may ignore it), placeholder, rows (textarea fallback), provider (an id, default is the setting), onChange(html), pickImage(callback): the callback gets the chosen url.',
                'signature' => '(el: HTMLElement, options?: { html?: string, formats?: string[], toolbar?: any, placeholder?: string, rows?: number, provider?: string, onChange?: (html: string) => void, pickImage?: (done: (url: string) => void) => void }): object',
            ],
            [
                'name' => 'sneeze.editors.registerFormat',
                'summary' => 'Register a custom format for rich text editors, for example a callout or a footnote. definition is what the provider needs: a Quill blot class for Quill (the default provider, whose blotName is used when name is empty), or whatever a provider\'s registerFormat() takes (a Tiptap extension). The name is lowercase letters, digits and dashes (2 to 31 characters). A format for a provider that is not registered yet is kept and handed over when it arrives. Returns false when refused or when the provider (Quill) is not loaded.',
                'signature' => '(name: string, definition: any, providerId?: string): boolean',
            ],
            [
                'name' => 'sneeze.editors.registerProvider',
                'summary' => 'API 7. Add a rich text editor. provider: {id (lowercase letters, digits and dashes, 2 to 31 characters; "quill" is taken), label (shown in Settings), mount(el, ctx), registerFormat?(name, definition), available?()}. mount() builds the editor in el and returns the adapter described under richText(); ctx is {html, placeholder, toolbar, formats (names incl. registered ones), definitions, onChange(html), pickImage(done), rows}. Once a second provider exists, Settings shows a "Rich text editor" choice (config rich_editor) and every rich text field in the studio (inspector Write fields, plugin richText() editors) mounts it, falling back to Quill when mount() throws. Providers are cleared when the studio re-reads its plugins, so call it from your plugin script every time. Returns false when refused. Editors only run in the studio: the stored and published HTML is the same whichever editor wrote it, and visitors never load them.',
                'signature' => '(provider: { id: string, label: string, mount: (el: HTMLElement, ctx: object) => object, registerFormat?: (name: string, definition: any) => boolean | void, available?: () => boolean }): boolean',
            ],
            [
                'name' => 'sneeze.editors.providers',
                'summary' => 'API 7. The rich text editors that can mount now, Quill first.',
                'signature' => '(): { id: string, label: string }[]',
            ],
            [
                'name' => 'sneeze.editors.active',
                'summary' => 'API 7. The id of the rich text editor chosen in Settings (it may not be loaded; richText() falls back to Quill then).',
                'signature' => '(): string',
            ],
            [
                'name' => 'sneeze.editors.code',
                'summary' => 'Mount a CodeMirror editor in an element. Returns {kind: "codemirror" | "textarea", cm, getValue, setValue, focus, refresh, destroy}; falls back to a textarea when CodeMirror is missing.',
                'signature' => '(el: HTMLElement, options?: { mode?: string, value?: string, onChange?: (value: string) => void }): object',
            ],
            [
                'name' => 'sneeze.editors.available',
                'summary' => 'What the studio can mount: {visual: boolean (visual editors are on), quill: boolean, code: boolean (CodeMirror loaded), rich: string (API 7, the chosen rich text editor id), providers: string[] (API 7, ids that can mount)}.',
                'signature' => '(): { visual: boolean, quill: boolean, code: boolean, rich: string, providers: string[] }',
            ],
        ];
    }
}
