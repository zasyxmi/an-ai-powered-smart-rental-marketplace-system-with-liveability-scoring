// Deliberately small Markdown subset: content becomes text nodes, never HTML or executable links.
export function renderMarketplaceAnswer(parent, value, doc = document) {
    if (typeof value !== 'string') return;
    const inline = (container, source) => {
        const tokens = source.split(/(\*\*[^*\n]+\*\*|`[^`\n]+`|\*[^*\n]+\*)/g);
        for (const token of tokens) {
            const bold = token.startsWith('**') && token.endsWith('**') && token.length > 4;
            const code = token.startsWith('`') && token.endsWith('`') && token.length > 2;
            const emphasis = !bold && token.startsWith('*') && token.endsWith('*') && token.length > 2;
            const node = doc.createElement(bold ? 'strong' : emphasis ? 'em' : 'span');
            // Inline code is readable text; never offer executable or model-generated URLs.
            node.textContent = bold ? token.slice(2, -2) : code || emphasis ? token.slice(1, -1) : token;
            container.append(node);
        }
    };
    const normalized = value.replace(/\r\n?/g, '\n').replace(/\s+-\s+(?=\*\*|\*[A-ZÀ-ž])/g, '\n- ');
    let paragraph = null, list = null;
    for (const line of normalized.split('\n')) {
        const trimmed = line.trim();
        if (!trimmed) { paragraph = null; list = null; continue; }
        const bullet = trimmed.match(/^(?:[-*•]|\d+[.)])\s+(.+)$/);
        const heading = trimmed.match(/^#{1,6}\s+(.+)$/);
        if (bullet) {
            paragraph = null;
            if (!list) { list = doc.createElement('ul'); parent.append(list); }
            const item = doc.createElement('li'); inline(item, bullet[1]); list.append(item);
        } else if (heading) {
            paragraph = null; list = null;
            const title = doc.createElement('h4'); title.className = 'h6'; inline(title, heading[1]); parent.append(title);
        } else {
            list = null;
            if (!paragraph) { paragraph = doc.createElement('p'); parent.append(paragraph); }
            else paragraph.append(doc.createElement('br'));
            inline(paragraph, trimmed);
        }
    }
}
