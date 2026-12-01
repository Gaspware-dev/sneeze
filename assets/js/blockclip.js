/**
 * Block clipboard format. Blocks are copied as plain text JSON so they survive the system
 * clipboard, other browser tabs and other pages:
 *   {"sneeze":"sneeze-blocks","v":1,"blocks":[{type_id,type_slug,slot,data,children}]}
 * Only the block type, slot and data travel; ids and parents are rebuilt on paste.
 */
export const CLIP_MARK = 'sneeze-blocks';

function plain(node) {
  return {
    type_id: node.block_type_id ?? node.block_type?.id ?? null,
    type_slug: node.block_type?.slug || '',
    slot: node.slot || 'content',
    data: JSON.parse(JSON.stringify(node.data || {})),
    children: (node.children || []).map(plain),
  };
}

/** Text for the clipboard. Accepts one block node or a list. */
export function serializeBlocks(nodes) {
  const list = Array.isArray(nodes) ? nodes : [nodes];
  return JSON.stringify({ sneeze: CLIP_MARK, v: 1, blocks: list.map(plain) });
}

/** Parsed entries, or null when the text is not a block clip. */
export function parseClip(text) {
  if (typeof text !== 'string' || !text.includes(CLIP_MARK)) return null;
  try {
    const data = JSON.parse(text);
    if (data?.sneeze !== CLIP_MARK || data.v !== 1 || !Array.isArray(data.blocks) || !data.blocks.length) return null;
    return data.blocks;
  } catch {
    return null;
  }
}

/**
 * Turn clip entries into block nodes. `resolveType(entry)` returns the block type or null
 * (null entries are skipped and counted); `nextId()` hands out temporary ids; `accept(type)`
 * can veto a type or entry (for example global sections inside a global section).
 */
export function inflateBlocks(entries, { resolveType, nextId, parentId = null, slot = null, accept = () => true }) {
  let skipped = 0;
  const build = (entry, parent, forceSlot) => {
    const type = resolveType(entry);
    if (!type || !accept(type, entry)) {
      skipped += 1;
      return null;
    }
    const node = {
      id: nextId(),
      block_type_id: type.id,
      block_type: type,
      parent_id: parent,
      slot: forceSlot || entry.slot || 'content',
      data: JSON.parse(JSON.stringify(entry.data || {})),
      children: [],
    };
    node.children = (entry.children || []).map((child) => build(child, node.id, null)).filter(Boolean);
    return node;
  };
  const nodes = entries.map((entry) => build(entry, parentId, slot)).filter(Boolean);
  return { nodes, skipped };
}
