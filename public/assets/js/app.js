/*
 * Release Note Manager — interactions de l'interface (vanilla JS, sans dépendance).
 * Amélioration progressive : toutes les actions restent possibles sans JavaScript.
 */
(function () {
    'use strict';

    const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));

    /* ---------- Menu mobile ---------- */
    function initSidebar() {
        const toggle = document.querySelector('[data-toggle-sidebar]');
        const sidebar = document.getElementById('sidebar');
        if (!toggle || !sidebar) return;
        toggle.addEventListener('click', () => {
            const open = sidebar.classList.toggle('open');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        document.addEventListener('click', (e) => {
            if (sidebar.classList.contains('open') && !sidebar.contains(e.target) && !toggle.contains(e.target)) {
                sidebar.classList.remove('open');
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    /* ---------- Alertes refermables ---------- */
    function initDismiss() {
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-dismiss]');
            if (btn) btn.closest('.alert')?.remove();
        });
    }

    /* ---------- Confirmations et soumissions ---------- */
    function initForms() {
        document.addEventListener('submit', (e) => {
            const form = e.target;
            const message = form.dataset.confirm;
            if (message && !window.confirm(message)) {
                e.preventDefault();
                return;
            }
            if (form.dataset.busy) {
                $$('button[type=submit], button:not([type])', form).forEach((b) => {
                    b.classList.add('is-busy');
                    b.textContent = form.dataset.busy;
                });
            }
        });
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-confirm-click]');
            if (btn && !window.confirm(btn.dataset.confirmClick)) e.preventDefault();
        });
        document.addEventListener('change', (e) => {
            const el = e.target;
            if (el.matches('select[data-autosubmit]')) el.form?.requestSubmit ? el.form.requestSubmit() : el.form?.submit();
        });
    }

    /* ---------- Onglets génériques (data-tabs / data-tab-panel) ---------- */
    function initTabs() {
        $$('[data-tabs]').forEach((tabs) => {
            const container = tabs.parentElement;
            tabs.addEventListener('click', (e) => {
                const tab = e.target.closest('[data-tab]');
                if (!tab) return;
                $$('[data-tab]', tabs).forEach((t) => t.classList.toggle('active', t === tab));
                $$('[data-tab-panel]', container).forEach((p) => { p.hidden = p.dataset.tabPanel !== tab.dataset.tab; });
            });
            // Ouvre l'onglet contenant une erreur de validation.
            const panelWithError = $$('[data-tab-panel]', container).find((p) => p.querySelector('.has-error'));
            if (panelWithError) tabs.querySelector(`[data-tab="${panelWithError.dataset.tabPanel}"]`)?.click();
        });
    }

    /* ---------- Onglets de format de l'éditeur (liste des tickets / fonctionnel) ---------- */
    function initFormatTabs() {
        const tabs = document.querySelector('[data-format-tabs]');
        if (!tabs) return;
        const apply = (format) => {
            $$('[data-format]', tabs).forEach((t) => {
                const active = t.dataset.format === format;
                t.classList.toggle('active', active);
                t.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            $$('[data-format-only]').forEach((el) => { el.hidden = el.dataset.formatOnly !== format; });
            try { sessionStorage.setItem('rnm.format', format); } catch (err) { /* stockage indisponible */ }
        };
        tabs.addEventListener('click', (e) => {
            const tab = e.target.closest('[data-format]');
            if (tab) apply(tab.dataset.format);
        });
        let saved = null;
        try { saved = sessionStorage.getItem('rnm.format'); } catch (err) { /* ignoré */ }
        if (saved && tabs.querySelector(`[data-format="${saved}"]`)) apply(saved);
    }

    /* ---------- Champ Epic Link visible uniquement pour Jira ---------- */
    function initProviderFields() {
        const block = document.querySelector('[data-show-for-provider]');
        if (!block) return;
        const radios = $$('input[name$="[provider]"]');
        const update = () => {
            const checked = radios.find((r) => r.checked);
            block.hidden = !!checked && checked.value !== block.dataset.showForProvider;
        };
        radios.forEach((r) => r.addEventListener('change', update));
        update();
    }

    /* ---------- Réordonnancement des sections par glisser-déposer ---------- */
    function initSortable() {
        const list = document.querySelector('[data-sortable]');
        if (!list) return;
        let dragged = null;
        $$('.section-card', list).forEach((card) => {
            const handle = card.querySelector('.drag-handle');
            if (!handle) return;
            handle.addEventListener('mousedown', () => { card.draggable = true; });
            handle.addEventListener('touchstart', () => { card.draggable = true; }, { passive: true });
            card.addEventListener('dragstart', (e) => {
                dragged = card;
                card.classList.add('is-dragging');
                e.dataTransfer.effectAllowed = 'move';
            });
            card.addEventListener('dragend', () => {
                card.classList.remove('is-dragging');
                card.draggable = false;
                $$('.drag-over', list).forEach((c) => c.classList.remove('drag-over'));
                save();
            });
            card.addEventListener('dragover', (e) => {
                if (!dragged || dragged === card) return;
                e.preventDefault();
                card.classList.add('drag-over');
                const rect = card.getBoundingClientRect();
                const after = e.clientY > rect.top + rect.height / 2;
                list.insertBefore(dragged, after ? card.nextSibling : card);
            });
            card.addEventListener('dragleave', () => card.classList.remove('drag-over'));
        });

        let lastOrder = order();
        function order() { return $$('.section-card', list).map((c) => c.dataset.id).join(','); }
        function save() {
            const current = order();
            if (current === lastOrder) return;
            const body = new FormData();
            body.append('_token', list.dataset.reorderToken);
            $$('.section-card', list).forEach((c) => body.append('order[]', c.dataset.id));
            fetch(list.dataset.reorderUrl, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                .then((r) => {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    lastOrder = current;
                })
                .catch(() => {
                    window.alert('Le nouvel ordre n\'a pas pu être enregistré. La page va être rechargée.');
                    window.location.reload();
                });
        }
    }

    /* ---------- Aperçu immédiat du wording (même syntaxe que le serveur) ---------- */
    const escapeHtml = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&apos;');
    const URL_RE = /(https?:\/\/[^\s<>"'`]+[^\s<>"'`.,;:!?)\]])/g;

    function inline(text) {
        return text.split(/(`[^`]+`)/g).map((part) => {
            if (part.length > 2 && part.startsWith('`') && part.endsWith('`')) return '<code>' + escapeHtml(part.slice(1, -1)) + '</code>';
            return part.split(URL_RE).map((piece) => {
                if (/^https?:\/\//.test(piece)) { const u = escapeHtml(piece); return `<a href="${u}">${u}</a>`; }
                return escapeHtml(piece).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
            }).join('');
        }).join('');
    }

    function formatText(text) {
        if (!text || !text.trim()) return '';
        const blocks = text.replace(/\r\n?/g, '\n').trim().split(/\n\s*\n/);
        return blocks.map((block) => {
            let html = '', paragraph = [], listType = null, items = [];
            const flushP = () => { if (paragraph.length) { html += '<p>' + paragraph.map(inline).join('<br />') + '</p>'; paragraph = []; } };
            const flushL = () => { if (listType && items.length) { html += `<${listType}>` + items.map((i) => '<li>' + inline(i) + '</li>').join('') + `</${listType}>`; } listType = null; items = []; };
            block.split('\n').forEach((line) => {
                let m;
                if ((m = line.match(/^\s*[-*•]\s+(.*)$/))) { flushP(); if (listType !== 'ul') { flushL(); listType = 'ul'; } items.push(m[1]); }
                else if ((m = line.match(/^\s*\d+[.)]\s+(.*)$/))) { flushP(); if (listType !== 'ol') { flushL(); listType = 'ol'; } items.push(m[1]); }
                else if (listType && /^\s{2,}\S/.test(line)) { items[items.length - 1] += ' ' + line.trim(); }
                else { flushL(); if (line.trim()) paragraph.push(line.trim()); }
            });
            flushL(); flushP();
            return html;
        }).join('');
    }

    function initLivePreview() {
        const preview = document.querySelector('[data-live-preview]');
        if (!preview) return;
        const render = (field) => {
            const label = document.querySelector(`label[for="${field.id}"]`)?.textContent?.trim() || '';
            const html = formatText(field.value);
            preview.innerHTML = (label ? `<p class="small muted">${escapeHtml(label)}</p>` : '') + (html || '<p class="placeholder">Champ vide.</p>');
        };
        $$('textarea[data-preview-source]').forEach((field) => {
            field.addEventListener('focus', () => render(field));
            field.addEventListener('input', () => render(field));
        });
    }

    /* ---------- Copie dans le presse-papiers ---------- */
    function initCopy() {
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-copy]');
            if (!btn) return;
            const target = document.querySelector(btn.dataset.copy);
            if (!target || !navigator.clipboard) return;
            navigator.clipboard.writeText(target.textContent).then(() => {
                const old = btn.textContent;
                btn.textContent = 'Copié ✔';
                setTimeout(() => { btn.textContent = old; }, 1500);
            });
        });
    }

    /* ---------- Collections de formulaires (ajout / retrait de lignes) ---------- */
    function initCollections() {
        $$('[data-collection]').forEach((list) => {
            const addButton = list.parentElement.querySelector('[data-collection-add]');
            addButton?.addEventListener('click', () => {
                const index = parseInt(list.dataset.index || '0', 10);
                const wrapper = document.createElement('div');
                wrapper.className = 'phase-row';
                wrapper.setAttribute('data-collection-item', '');
                wrapper.innerHTML = list.dataset.prototype.replace(/__name__/g, String(index));
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'btn btn-sm btn-ghost text-danger';
                remove.setAttribute('data-collection-remove', '');
                remove.textContent = 'Retirer';
                wrapper.appendChild(remove);
                list.appendChild(wrapper);
                list.dataset.index = String(index + 1);
                wrapper.querySelector('input')?.focus();
            });
            list.addEventListener('click', (e) => {
                const btn = e.target.closest('[data-collection-remove]');
                if (btn) btn.closest('[data-collection-item]')?.remove();
            });
        });
    }

    /* ---------- Copie d'un e-mail mis en forme (HTML riche + texte) ---------- */
    function initEmailCopy() {
        const frame = document.querySelector('iframe.email-frame');
        if (frame) {
            // Hauteur de l'aperçu ajustée au message.
            const fit = () => {
                const doc = frame.contentDocument;
                if (doc && doc.body) frame.style.height = (doc.documentElement.scrollHeight + 24) + 'px';
            };
            frame.addEventListener('load', fit);
            fit();
        }
        document.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-copy-email]');
            if (!btn) return;
            const source = document.querySelector(btn.dataset.copyEmail);
            const doc = source && source.contentDocument;
            if (!doc || !doc.body) return;
            const done = (ok) => {
                const old = btn.textContent;
                btn.textContent = ok ? (btn.dataset.copyDone || 'Copié ✔ — collez dans votre message') : 'Copie impossible : sélectionnez l’aperçu puis Ctrl+C';
                setTimeout(() => { btn.textContent = old; }, 3000);
            };
            try {
                if (navigator.clipboard && window.ClipboardItem) {
                    await navigator.clipboard.write([new ClipboardItem({
                        'text/html': new Blob([doc.body.innerHTML], { type: 'text/html' }),
                        'text/plain': new Blob([doc.body.innerText], { type: 'text/plain' }),
                    })]);
                    done(true);
                    return;
                }
            } catch (err) {
                // Repli ci-dessous (contexte non sécurisé, navigateur ancien…).
            }
            // Repli : sélection du message rendu dans l'aperçu puis copie (la mise en forme est conservée).
            const selection = doc.getSelection();
            const range = doc.createRange();
            range.selectNodeContents(doc.body);
            selection.empty();
            selection.addRange(range);
            let ok = false;
            try { ok = doc.execCommand('copy'); } catch (err) { ok = false; }
            selection.empty();
            done(ok);
        });
        $$('[data-select-on-focus]').forEach((input) => input.addEventListener('focus', () => input.select()));
    }

    /* ---------- Dépôt de fichier (glisser-déposer, nom et taille du fichier choisi) ---------- */
    function initDropzones() {
        $$('[data-dropzone]').forEach((zone) => {
            const input = zone.querySelector('input[type=file]');
            const text = zone.querySelector('[data-dropzone-text]');
            const action = zone.querySelector('[data-dropzone-action]');
            const clear = zone.querySelector('[data-dropzone-clear]');
            const error = zone.parentElement.querySelector('[data-dropzone-error]');
            const max = Number(zone.dataset.maxBytes);
            const idle = text.textContent;
            const size = (n) => (n >= 1048576 ? `${(n / 1048576).toFixed(1).replace('.', ',')} Mo` : `${Math.max(1, Math.round(n / 1024))} Ko`);
            const fail = (message) => { error.textContent = message; error.hidden = !message; };
            const update = () => {
                let file = input.files[0];
                fail('');
                if (file && file.size > max) {
                    fail(`« ${file.name} » est trop volumineux (${size(file.size)}, ${size(max)} au plus). Exportez moins de tickets, ou augmentez upload_max_filesize et post_max_size dans php.ini.`);
                    input.value = '';
                    file = null;
                }
                zone.classList.toggle('has-file', !!file);
                text.textContent = file ? `${file.name} (${size(file.size)})` : idle;
                action.textContent = file ? 'Changer de fichier' : 'Choisir un fichier';
                clear.hidden = !file;
            };
            input.addEventListener('change', update);
            clear.addEventListener('click', () => { input.value = ''; update(); input.focus(); });
            ['dragenter', 'dragover'].forEach((type) => zone.addEventListener(type, (e) => { e.preventDefault(); zone.classList.add('is-over'); }));
            zone.addEventListener('dragleave', (e) => { if (!zone.contains(e.relatedTarget)) zone.classList.remove('is-over'); });
            zone.addEventListener('drop', (e) => {
                e.preventDefault();
                zone.classList.remove('is-over');
                if (e.dataTransfer.files.length) { input.files = e.dataTransfer.files; update(); }
            });
            zone.classList.add('is-enhanced');
            update();
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        initDropzones();
        initCollections();
        initSidebar();
        initDismiss();
        initForms();
        initTabs();
        initFormatTabs();
        initProviderFields();
        initSortable();
        initLivePreview();
        initCopy();
        initEmailCopy();
    });
})();
