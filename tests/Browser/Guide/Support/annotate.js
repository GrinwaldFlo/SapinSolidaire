/*
 * Prepares the page for a screenshot of the guide: local-only elements hidden, test texts replaced,
 * numbered frames drawn around the marked elements. window.__guideRestore() undoes everything.
 * Returns the marks whose element was not found.
 */
([marks, replacements, hide, only]) => {
    const undo = [];
    window.__guideRestore = () => undo.splice(0).reverse().forEach((restore) => restore());

    const setStyle = (element, property, value) => {
        const previous = element.style.getPropertyValue(property);
        const priority = element.style.getPropertyPriority(property);
        element.style.setProperty(property, value, 'important');
        undo.push(() => element.style.setProperty(property, previous, priority));
    };

    // Not on the real site: "local" banner, development pages
    const localOnly = '[data-environment-banner], a[href$="/dev-tools"], a[href$="/css-showcase"]';
    document.querySelectorAll(hide ? `${localOnly}, ${hide}` : localOnly).forEach((element) => setStyle(element, 'display', 'none'));

    const replaceAll = (text) => Object.entries(replacements).reduce((result, [from, to]) => result.replaceAll(from, to), text);

    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const node = walker.currentNode;
        const previous = node.nodeValue;
        const next = replaceAll(previous);
        if (next !== previous) {
            node.nodeValue = next;
            undo.push(() => { node.nodeValue = previous; });
        }
    }
    document.querySelectorAll('input:not([type=file]):not([type=checkbox]):not([type=radio]), textarea').forEach((field) => {
        const previous = field.value;
        const next = replaceAll(previous);
        if (next !== previous) {
            field.value = next;
            undo.push(() => { field.value = previous; });
        }
    });

    const normalize = (text) => text.replace(/\s+/g, ' ').trim();
    const visible = (element) => element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden';
    const root = (only && document.querySelector(only)) || document.body;

    const find = (target) => {
        if (! target.startsWith('text=')) {
            const field = Array.from(root.querySelectorAll(target)).find(visible);
            // A box alone is too small to be framed: with its label
            return field && field.matches('[type=checkbox], [type=radio]') ? field.closest('label') || field : field;
        }

        const text = replaceAll(target.slice(5));
        // Same text in nested elements: the innermost (last in the document) first
        const smallest = Array.from(root.querySelectorAll('*'))
            .filter((element) => ! element.closest('[data-flux-sidebar]') && visible(element) && normalize(element.innerText || '').includes(text))
            .reverse()
            .sort((a, b) => a.innerText.length - b.innerText.length)[0];

        return smallest && (smallest.closest('button, a, label, li, tr') || smallest);
    };

    const missing = [];
    marks.forEach((target, index) => {
        const element = find(target);
        if (! element) {
            missing.push(target);
            return;
        }

        const margin = 4;
        const rect = element.getBoundingClientRect();
        const left = Math.max(2, rect.left + window.scrollX - margin);
        const top = Math.max(2, rect.top + window.scrollY - margin);

        const frame = document.createElement('div');
        Object.assign(frame.style, {
            position: 'absolute', zIndex: 99998, pointerEvents: 'none', boxSizing: 'border-box',
            left: `${left}px`, top: `${top}px`, width: `${rect.width + 2 * margin}px`, height: `${rect.height + 2 * margin}px`,
            border: '3px solid #e11d48', borderRadius: '10px',
        });

        // Number left of the frame, where it hides neither the label above nor the content
        const number = document.createElement('div');
        number.textContent = String(index + 1);
        Object.assign(number.style, {
            position: 'absolute', zIndex: 99999, pointerEvents: 'none',
            left: `${Math.max(2, left - 22)}px`, top: `${top + Math.min(rect.height + 2 * margin, 48) / 2 - 14}px`, width: '28px', height: '28px',
            borderRadius: '50%', background: '#e11d48', color: '#ffffff', textAlign: 'center',
            font: '700 16px/28px system-ui, sans-serif', boxShadow: '0 0 0 2px #ffffff',
        });

        document.body.append(frame, number);
        undo.push(() => { frame.remove(); number.remove(); });
    });

    return missing;
}
