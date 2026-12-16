/* Dokumentasi API TransSurvey: salin kode, tab contoh, highlight JSON, daftar isi aktif. */
(() => {
    'use strict';

    // Salin teks: data-copy="#id-elemen" atau data-copy-text="teks".
    document.querySelectorAll('[data-copy], [data-copy-text]').forEach((button) => {
        button.addEventListener('click', async () => {
            let text = button.dataset.copyText || '';
            if (!text && button.dataset.copy) {
                const block = button.closest('.ad-code');
                const target = block
                    ? block.querySelector('[role="tabpanel"]:not([hidden]) pre, pre')
                    : document.querySelector(button.dataset.copy);
                text = target ? target.innerText : '';
            }
            try {
                await navigator.clipboard.writeText(text.trim());
            } catch (e) {
                const area = document.createElement('textarea');
                area.value = text.trim();
                document.body.append(area);
                area.select();
                document.execCommand('copy');
                area.remove();
            }
            const label = button.querySelector('span') || button;
            const original = label.textContent;
            button.classList.add('is-done');
            label.textContent = 'Tersalin';
            setTimeout(() => { button.classList.remove('is-done'); label.textContent = original; }, 1600);
        });
    });

    // Tab contoh kode (cURL / JSON / dst).
    document.querySelectorAll('.ad-code').forEach((block) => {
        const tabs = [...block.querySelectorAll('.ad-tab')];
        tabs.forEach((tab) => tab.addEventListener('click', () => {
            tabs.forEach((other) => {
                const selected = other === tab;
                other.setAttribute('aria-selected', String(selected));
                other.tabIndex = selected ? 0 : -1;
                const panel = block.querySelector('#' + other.getAttribute('aria-controls'));
                if (panel) panel.hidden = !selected;
            });
        }));
        block.addEventListener('keydown', (event) => {
            const index = tabs.indexOf(document.activeElement);
            if (index < 0 || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
            const next = tabs[(index + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
            next.focus();
            next.click();
        });
    });

    // Highlight sederhana untuk blok JSON (tanpa library). Teks di-escape dulu.
    const escape = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    document.querySelectorAll('pre[data-lang="json"], pre[data-lang="sh"]').forEach((pre) => {
        const lang = pre.dataset.lang;
        let html = escape(pre.textContent);
        if (lang === 'json') {
            html = html.replace(/("(?:\\.|[^"\\])*")(\s*:)?|\b(true|false|null)\b|(-?\b\d+(?:\.\d+)?\b)/g, (m, str, colon, lit, num) => {
                if (str) return colon ? `<span class="tok-key">${str}</span>${colon}` : `<span class="tok-str">${str}</span>`;
                if (lit) return `<span class="tok-lit">${lit}</span>`;
                return `<span class="tok-num">${num}</span>`;
            });
        } else {
            html = html.replace(/^(\s*#.*)$/gm, '<span class="tok-com">$1</span>')
                .replace(/(&#39;|')(?:(?!\1)[\s\S])*?\1/g, (m) => `<span class="tok-str">${m}</span>`);
        }
        pre.innerHTML = html;
    });

    // Daftar isi: tandai bagian yang sedang dibaca.
    const links = [...document.querySelectorAll('.ad-toc a[href^="#"]')];
    const sections = links.map((a) => document.querySelector(a.getAttribute('href'))).filter(Boolean);
    if ('IntersectionObserver' in window && sections.length) {
        const visible = new Map();
        const observer = new IntersectionObserver((entries) => {
            entries.forEach((entry) => visible.set(entry.target.id, entry.isIntersecting ? entry.boundingClientRect.top : null));
            const current = sections.find((s) => visible.get(s.id) !== null && visible.get(s.id) !== undefined);
            if (current) links.forEach((a) => a.classList.toggle('is-active', a.getAttribute('href') === '#' + current.id));
        }, { rootMargin: '-80px 0px -60% 0px' });
        sections.forEach((s) => observer.observe(s));
    }

    // Daftar isi di layar kecil.
    const toc = document.querySelector('.ad-toc');
    const toggle = document.querySelector('.ad-toc-toggle');
    if (toc && toggle) {
        const setOpen = (open) => { toc.classList.toggle('is-open', open); toggle.setAttribute('aria-expanded', String(open)); };
        toggle.addEventListener('click', () => setOpen(!toc.classList.contains('is-open')));
        links.forEach((a) => a.addEventListener('click', () => setOpen(false)));
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape') setOpen(false); });
    }
})();
