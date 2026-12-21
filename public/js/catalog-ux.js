(() => {
    const panel = document.querySelector('#nb-facet-panel');
    if (panel) {
        const narrow = matchMedia('(max-width: 1279px)');
        function layout() {
            panel.close();
            if (!narrow.matches) panel.open = true;
        }
        narrow.addEventListener('change', layout);
        layout();
        document.querySelector('.nb-open-filter').onclick = () => panel.showModal();
        panel.querySelector('.nb-close-filter').onclick = () => panel.close();
        panel.addEventListener('cancel', e => { if (!narrow.matches) e.preventDefault(); });
        panel.querySelector('form').addEventListener('formdata', e => {
            for (const [name, value] of [...e.formData]) if (!value) e.formData.delete(name);
        });
    }

    for (const input of document.querySelectorAll('.nb-tree-search')) {
        const root = input.closest('.nb-aside,.nb-drawer__panel');
        const items = [...root.querySelectorAll('.nb-tree li')].reverse();
        const previous = new Map();
        input.addEventListener('input', () => {
            const term = input.value.trim().toLocaleLowerCase('ru');
            let found = false;
            for (const item of items) {
                const branch = item.querySelector(':scope > .nb-tree__branch');
                const row = item.querySelector(':scope > .nb-tree__row');
                const toggle = row.querySelector('button');
                const child = branch?.querySelector(':scope > ul > li:not([hidden])');
                const match = row.textContent.toLocaleLowerCase('ru').includes(term);
                item.hidden = !!term && !match && !child;
                found ||= match;
                if (!branch) continue;
                if (term && !previous.has(branch)) previous.set(branch, branch.hidden);
                branch.hidden = term ? !child : previous.get(branch) ?? branch.hidden;
                toggle.setAttribute('aria-expanded', String(!branch.hidden));
            }
            if (!term) previous.clear();
            root.querySelector('.nb-tree-none').hidden = found || !term;
            root.scrollTop = 0;
        });
        function reveal() {
            const active = root.querySelector('.nb-tree__row.is-active');
            if (active) root.scrollTop += active.getBoundingClientRect().top - root.getBoundingClientRect().top - 120;
        }
        if (root.closest('dialog')) root.closest('dialog').addEventListener('toggle', reveal);
        else reveal();
    }
    document.querySelector('a[href="#nb-find"]')?.addEventListener('click', e => {
        e.preventDefault();
        document.querySelector('#nb-find').focus();
    });
    const zoom = document.querySelector('.nb-lightbox');
    if (zoom) {
        const main = document.querySelector('#nb-main-photo');
        main.onclick = document.querySelector('.nb-zoom').onclick = () => {
            zoom.querySelector('img').src = main.src;
            zoom.showModal();
        };
        zoom.onclick = () => zoom.close();
    }
})();
