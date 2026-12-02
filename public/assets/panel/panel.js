/*
 * Comportamiento del panel. Todo funciona sin JS (formularios normales);
 * este archivo solo mejora la experiencia.
 */
(() => {
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];

    // ==========================================
    // CSRF (CodeIgniter regenera el token en cada POST)
    // ==========================================
    const csrf = {
        name: () => $('meta[name="csrf-token-name"]')?.content,
        value: () => $('meta[name="csrf-token"]')?.content,
        update(hash) {
            if (!hash) return;
            $('meta[name="csrf-token"]')?.setAttribute('content', hash);
            $$(`input[name="${csrf.name()}"]`).forEach(input => { input.value = hash; });
        }
    };

    // ==========================================
    // TEMA CLARO / OSCURO
    // ==========================================
    $$('[data-toggle-theme]').forEach(button => {
        button.addEventListener('click', () => {
            const root = document.documentElement;
            const isDark = root.dataset.theme
                ? root.dataset.theme === 'dark'
                : matchMedia('(prefers-color-scheme: dark)').matches;
            const next = isDark ? 'light' : 'dark';

            root.dataset.theme = next;
            try { localStorage.setItem('panel-theme', next); } catch (e) {}
        });
    });

    // ==========================================
    // MENÚ LATERAL (móvil) Y MENÚ DE USUARIO
    // ==========================================
    // En pantallas anchas oculta/muestra el menú (y recuerda la elección); en móvil lo abre como cajón.
    $$('[data-toggle-sidebar]').forEach(el =>
        el.addEventListener('click', () => {
            if (window.matchMedia('(min-width: 761px)').matches) {
                const hidden = document.documentElement.classList.toggle('sidebar-collapsed');
                try { localStorage.setItem('panel-sidebar', hidden ? 'hidden' : 'shown'); } catch (e) {}
            } else {
                document.body.classList.toggle('sidebar-open');
            }
        })
    );

    const menuButton = $('[data-toggle-menu]');
    const menu = menuButton?.nextElementSibling;

    menuButton?.addEventListener('click', event => {
        event.stopPropagation();
        menu.hidden = !menu.hidden;
    });

    document.addEventListener('click', event => {
        if (menu && !menu.hidden && !menu.contains(event.target)) menu.hidden = true;
    });

    // Los avisos de éxito desaparecen solos.
    $$('.flash-success[data-flash]').forEach(flash =>
        setTimeout(() => flash.remove(), 5000)
    );

    // ==========================================
    // FILTROS: se envían al cambiar
    // ==========================================
    $$('form[data-autosubmit]').forEach(form => {
        form.addEventListener('change', event => {
            if (event.target.matches('select')) form.requestSubmit();
        });
    });

    // Confirmación antes de enviar (ej. eliminar).
    $$('form[data-confirm]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!confirm(form.dataset.confirm)) event.preventDefault();
        });
    });

    // Al editar, lleva el formulario a la vista (útil en móvil).
    const editForm = $('.admin-form.is-edit');
    if (editForm && window.innerWidth < 1100) editForm.scrollIntoView({ block: 'start' });

    // Fila de tabla clicable.
    $$('tr[data-href]').forEach(row => {
        row.addEventListener('click', event => {
            if (event.target.closest('a, button, input, select')) return;
            if (window.getSelection()?.toString()) return;
            location.href = row.dataset.href;
        });
    });

    // ==========================================
    // SELECTS DEPENDIENTES (compañía → sucursal y categoría, categoría → subcategoría)
    // ==========================================
    $$('select[data-dependent]').forEach(target => {
        const key = target.dataset.dependent;
        const source = $(`select[data-dependent-source~="${key}"]`);

        if (!source) return;

        let selected = target.dataset.selected || '';

        // Avisa a los selects que dependen de este (ej. categoría → subcategoría).
        const changed = () => target.dispatchEvent(new Event('change'));

        const load = async () => {
            const placeholder = target.dataset.placeholder;

            if (!source.value) {
                target.innerHTML = `<option value="">${placeholder}</option>`;
                target.disabled = target.required;
                changed();
                return;
            }

            target.disabled = true;
            target.innerHTML = '<option value="">Cargando…</option>';

            try {
                const url = new URL(target.dataset.url, location.href);
                url.searchParams.set(target.dataset.param, source.value);

                const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                const rows = await response.json();

                const first = target.required
                    ? (rows.length ? 'Selecciona…' : (target.dataset.empty || 'Sin opciones'))
                    : placeholder;

                target.innerHTML = `<option value="">${first}</option>`;

                rows.forEach(row => {
                    const option = new Option(row.name, row.id, false, String(row.id) === selected);
                    target.add(option);
                });

                if (target.required && rows.length === 1) target.value = rows[0].id;
            } catch (error) {
                target.innerHTML = '<option value="">No se pudo cargar</option>';
            } finally {
                target.disabled = false;
                selected = '';
                changed();
            }
        };

        source.addEventListener('change', load);
        load();
    });

    // ==========================================
    // MATRIZ IMPACTO × URGENCIA
    // ==========================================
    const matrix = $('[data-matrix]');

    if (matrix) {
        const radios = $$('input[name="Priority"]');

        const highlightTarget = value => {
            $$('[data-target-for]').forEach(el => el.classList.toggle('active', el.dataset.targetFor === value));
        };

        matrix.addEventListener('click', event => {
            const cell = event.target.closest('.matrix-cell');
            if (!cell) return;

            $$('.matrix-cell', matrix).forEach(c => c.classList.toggle('selected', c === cell));

            const radio = radios.find(r => r.value === cell.dataset.priority);
            if (radio) radio.checked = true;
            highlightTarget(cell.dataset.priority);
        });

        radios.forEach(radio => radio.addEventListener('change', () => {
            $$('.matrix-cell', matrix).forEach(c => c.classList.remove('selected'));
            highlightTarget(radio.value);
        }));

        highlightTarget(radios.find(r => r.checked)?.value);
    }

    // ==========================================
    // ORDEN DE DESARROLLOS (arrastrar y soltar; el administrador)
    // ==========================================
    const reorder = $('tbody[data-reorder]');

    if (reorder) {
        let dragging = null;

        // Las flechas de los extremos se deshabilitan según la posición.
        const refreshArrows = () => {
            const rows = $$('tr[data-id]', reorder);
            rows.forEach((row, i) => {
                const [up, down] = $$('.order-btn', row);
                if (up) up.disabled = i === 0;
                if (down) down.disabled = i === rows.length - 1;
            });
        };

        const save = async () => {
            const body = new FormData();
            body.set(csrf.name(), csrf.value());
            body.set('mes', reorder.dataset.month);
            $$('tr[data-id]', reorder).forEach(row => body.append('ids[]', row.dataset.id));

            try {
                const response = await fetch(reorder.dataset.url, {
                    method: 'POST',
                    body,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await response.json().catch(() => ({}));
                csrf.update(data.csrf);
                if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el orden.');
                refreshArrows();
            } catch (error) {
                alert(error.message);
                location.reload();
            }
        };

        // Solo se arrastra desde el asa ⠿ (para no estorbar al seleccionar texto ni al hacer clic).
        const armRows = event => {
            const onHandle = !!event.target.closest('[data-drag-handle]');
            $$('tr[data-id]', reorder).forEach(row => { row.draggable = onHandle && row.contains(event.target); });
        };
        reorder.addEventListener('mousedown', armRows);

        reorder.addEventListener('dragstart', event => {
            dragging = event.target.closest?.('tr[data-id]') ?? null;
            if (!dragging) return;
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', dragging.dataset.id);
            requestAnimationFrame(() => dragging?.classList.add('is-dragging'));
        });

        reorder.addEventListener('dragover', event => {
            if (!dragging) return;
            event.preventDefault();

            const over = event.target.closest('tr[data-id]');
            if (!over || over === dragging) return;

            const box = over.getBoundingClientRect();
            reorder.insertBefore(dragging, event.clientY < box.top + box.height / 2 ? over : over.nextSibling);
        });

        reorder.addEventListener('drop', event => { if (dragging) event.preventDefault(); });

        reorder.addEventListener('dragend', () => {
            if (!dragging) return;
            dragging.classList.remove('is-dragging');
            dragging.draggable = false;
            dragging = null;
            save();
        });
    }

    // ==========================================
    // PRIORIDAD DE UN DESARROLLO (matriz impacto × urgencia en un modal)
    // ==========================================
    const prioModal = $('[data-prio-modal]');

    if (prioModal && typeof prioModal.showModal === 'function') {
        const form  = $('form', prioModal);
        const input = $('input[name="Priority"]', prioModal);
        const cells = $$('.matrix-cell', prioModal);
        const save  = $('[data-prio-save]', prioModal);
        const title = $('[data-prio-title]', prioModal);

        document.addEventListener('click', event => {
            const opener = event.target.closest('[data-prio-open]');
            if (!opener) return;

            event.preventDefault();
            form.action = opener.dataset.action;
            title.textContent = opener.dataset.title || '';
            input.value = '';
            save.disabled = true;
            cells.forEach(c => c.classList.remove('selected'));
            prioModal.showModal();
        });

        $('[data-dev-matrix]', prioModal).addEventListener('click', event => {
            const cell = event.target.closest('.matrix-cell');
            if (!cell) return;

            cells.forEach(c => c.classList.toggle('selected', c === cell));
            input.value = cell.dataset.priority;
            save.disabled = false;
        });

        $('[data-prio-cancel]', prioModal).addEventListener('click', () => prioModal.close());
        prioModal.addEventListener('click', event => { if (event.target === prioModal) prioModal.close(); });
    }

    // ==========================================
    // ADJUNTOS EN MODAL (imágenes, PDF y texto; el resto se descarga)
    // ==========================================
    const modal = $('[data-preview-modal]');

    if (modal && typeof modal.showModal === 'function') {
        const body = $('[data-preview-body]', modal);
        const close = () => { if (modal.open) modal.close(); };

        modal.addEventListener('close', () => { body.innerHTML = ''; });
        $('[data-preview-close]', modal).addEventListener('click', close);
        // Clic en el fondo oscuro cierra el modal.
        modal.addEventListener('click', event => { if (event.target === modal) close(); });

        document.addEventListener('click', event => {
            const link = event.target.closest('a[data-preview]');
            if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;

            event.preventDefault();

            body.innerHTML = '';
            const src = link.dataset.previewSrc;
            const node = document.createElement(link.dataset.preview === 'image' ? 'img' : 'iframe');
            node.src = src;
            node.title = node.alt = link.dataset.previewName || 'Adjunto';
            body.appendChild(node);

            $('[data-preview-title]', modal).textContent = link.dataset.previewName || '';
            $('[data-preview-download]', modal).href = link.href;
            modal.showModal();
        });
    }

    // ==========================================
    // CHAT DEL TICKET
    // ==========================================
    const thread = $('[data-chat]');
    const chatForm = $('[data-chat-form]');

    if (thread && chatForm) {
        const textarea = $('textarea', chatForm);
        const button = $('button[type="submit"]', chatForm);
        let lastId = Number(thread.dataset.lastId || 0);
        let polling = false;

        const scrollToBottom = (smooth = false) =>
            thread.scrollTo({ top: thread.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });

        const append = message => {
            if (!message || message.id <= lastId || $(`[data-message-id="${message.id}"]`, thread)) return;

            $('.chat-empty', thread)?.remove();

            const nearBottom = thread.scrollHeight - thread.scrollTop - thread.clientHeight < 120;
            const tpl = document.createElement('template');
            tpl.innerHTML = message.html.trim();

            const el = tpl.content.firstElementChild;
            el.classList.add('msg-new');
            thread.appendChild(el);

            lastId = Math.max(lastId, message.id);
            if (nearBottom) scrollToBottom(true);
        };

        const poll = async () => {
            if (polling || document.hidden) return;
            polling = true;

            try {
                const url = new URL(thread.dataset.pollUrl, location.href);
                url.searchParams.set('after', lastId);

                const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (response.ok) (await response.json()).messages.forEach(append);
            } catch (e) {
                // Sin conexión: se reintenta en el siguiente ciclo.
            } finally {
                polling = false;
            }
        };

        const autoresize = () => {
            textarea.style.height = 'auto';
            textarea.style.height = Math.min(textarea.scrollHeight, 180) + 'px';
        };

        textarea.addEventListener('input', autoresize);

        // Adjuntos de la respuesta: se pueden enviar solos o con texto.
        const fileInput = $('[data-chat-files]', chatForm);
        const fileLabel = $('[data-chat-files-label]', chatForm);

        const syncFiles = () => {
            const count = fileInput?.files.length || 0;
            if (!fileLabel) return;
            fileLabel.hidden = count === 0;
            fileLabel.textContent = count === 1 ? fileInput.files[0].name : `${count} archivos`;
        };

        fileInput?.addEventListener('change', syncFiles);

        textarea.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                chatForm.requestSubmit();
            }
        });

        chatForm.addEventListener('submit', async event => {
            event.preventDefault();

            const text = textarea.value.trim();
            if ((!text && !(fileInput?.files.length)) || button.disabled) return;

            button.disabled = true;

            try {
                const body = new FormData(chatForm);
                body.set(csrf.name(), csrf.value());

                const response = await fetch(chatForm.action, {
                    method: 'POST',
                    body,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });

                const data = await response.json().catch(() => ({}));
                csrf.update(data.csrf);

                if (!response.ok) throw new Error(data.message || 'No se pudo enviar el mensaje.');

                textarea.value = '';
                if (fileInput) { fileInput.value = ''; syncFiles(); }
                autoresize();
                append(data.message);
                scrollToBottom(true);
            } catch (error) {
                alert(error.message);
            } finally {
                button.disabled = false;
                textarea.focus();
            }
        });

        scrollToBottom();
        setInterval(poll, Math.max(3, Number(thread.dataset.pollSeconds || 10)) * 1000);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
    }

    // ==========================================
    // CRONÓMETRO DE TRABAJO
    // ==========================================
    const clock = $('[data-timer]');

    if (clock) {
        const base = Number(clock.dataset.base || 0);
        const started = clock.dataset.started ? Date.parse(clock.dataset.started) : null;
        const t0 = Date.now();
        const pad = n => String(n).padStart(2, '0');

        const render = () => {
            // El total del servidor ya incluye la sesión en curso al momento de cargar.
            const secs = base + (started ? Math.floor((Date.now() - t0) / 1000) : 0);
            clock.textContent = `${pad(Math.floor(secs / 3600))}:${pad(Math.floor(secs / 60) % 60)}:${pad(secs % 60)}`;
        };

        render();
        if (started) setInterval(render, 1000);
    }

    // ==========================================
    // EVIDENCIA AL CERRAR (pegar, arrastrar o elegir archivos)
    // ==========================================
    const manageForm = $('[data-manage-form]');

    if (manageForm) {
        const box = $('[data-close-evidence]', manageForm);
        const zone = $('[data-dropzone]', manageForm);
        const input = $('[data-file-input]', manageForm);
        const list = $('[data-file-list]', manageForm);
        const radios = $$('input[name="Status"]', manageForm);
        let files = [];

        const isClosing = () => radios.some(r => r.checked && r.value === 'cerrado');
        const sync = () => { box.hidden = !isClosing(); };
        const size = bytes => bytes > 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';

        const refresh = () => {
            const dt = new DataTransfer();
            files.forEach(f => dt.items.add(f));
            input.files = dt.files;

            list.innerHTML = '';
            files.forEach((file, i) => {
                const li = document.createElement('li');
                if (file.type.startsWith('image/')) {
                    const img = document.createElement('img');
                    img.src = URL.createObjectURL(file);
                    img.alt = '';
                    li.appendChild(img);
                }
                const name = document.createElement('span');
                name.textContent = `${file.name} · ${size(file.size)}`;
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'link-btn';
                remove.textContent = 'Quitar';
                remove.addEventListener('click', () => { files.splice(i, 1); refresh(); });
                li.append(name, remove);
                list.appendChild(li);
            });
        };

        const add = incoming => {
            const stamp = new Date().toISOString().replace(/[-:T]/g, '').slice(0, 14);

            Array.from(incoming).forEach(file => {
                // Las capturas pegadas llegan como "image.png": se les da un nombre útil.
                const named = /^image\.\w+$/i.test(file.name)
                    ? new File([file], `captura-${stamp}-${files.length + 1}.${file.type.split('/')[1] || 'png'}`, { type: file.type })
                    : file;
                files.push(named);
            });
            refresh();
        };

        radios.forEach(r => r.addEventListener('change', sync));
        sync();

        $('[data-pick]', manageForm).addEventListener('click', () => {
            const picker = document.createElement('input');
            picker.type = 'file';
            picker.multiple = true;
            picker.addEventListener('change', () => add(picker.files));
            picker.click();
        });

        document.addEventListener('paste', event => {
            if (!isClosing()) return;
            const pasted = Array.from(event.clipboardData?.files || []);
            if (!pasted.length) return;
            event.preventDefault();
            add(pasted);
        });

        ['dragenter', 'dragover'].forEach(name => zone.addEventListener(name, e => { e.preventDefault(); zone.classList.add('is-over'); }));
        ['dragleave', 'drop'].forEach(name => zone.addEventListener(name, e => { e.preventDefault(); zone.classList.remove('is-over'); }));
        zone.addEventListener('drop', e => add(e.dataTransfer.files));
    }
})();


/*
 * Tablas con filtro y orden en el navegador.
 *  - <table data-sortable>: clic en un encabezado ordena (otra vez invierte).
 *    El valor de una celda es su atributo data-v o, si no, su texto.
 *  - <input data-table-filter="#tabla">: filtra las filas por cualquier dato
 *    (el texto de la fila más sus atributos data-search).
 *  - <select data-table-filter-col="#tabla" data-key="estado">: filtra por
 *    el atributo data-<key> de cada fila.
 *  - <span data-table-count="#tabla">: "n de N".
 */
(function () {
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const norm = text => (text || '').toString().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');

    $$('table[data-sortable]').forEach(table => {
        const head = table.tHead && table.tHead.rows[0];
        const body = table.tBodies[0];
        if (!head || !body) return;

        $$('th', head).forEach((th, col) => {
            if (th.hasAttribute('data-nosort') || !th.textContent.trim()) return;
            th.classList.add('is-sortable');
            th.tabIndex = 0;

            const run = () => {
                const dir = th.dataset.dir === 'asc' ? 'desc' : 'asc';
                $$('th', head).forEach(h => { h.removeAttribute('data-dir'); h.removeAttribute('aria-sort'); });
                th.dataset.dir = dir;
                th.setAttribute('aria-sort', dir === 'asc' ? 'ascending' : 'descending');

                const value = tr => {
                    const cell = tr.cells[col];
                    return cell ? (cell.dataset.v !== undefined ? cell.dataset.v : cell.textContent.trim()) : '';
                };
                const rows = Array.from(body.rows);
                const isNum = v => v === '' || /^-?[\d.,]+\s*%?$/.test(v);
                const numeric = rows.every(tr => isNum(value(tr)));

                rows.sort((a, b) => {
                    const x = value(a), y = value(b);
                    const r = numeric
                        ? (parseFloat(x.replace(',', '.')) || 0) - (parseFloat(y.replace(',', '.')) || 0)
                        : norm(x).localeCompare(norm(y), 'es', { numeric: true });
                    return dir === 'asc' ? r : -r;
                });
                rows.forEach(tr => body.appendChild(tr));
            };

            th.addEventListener('click', run);
            th.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); run(); } });
        });
    });

    $$('input[data-table-filter]').forEach(input => {
        const table = document.querySelector(input.dataset.tableFilter);
        if (!table) return;
        const selects = $$('select[data-table-filter-col]').filter(s => s.dataset.tableFilterCol === input.dataset.tableFilter);

        const apply = () => {
            const terms = norm(input.value).split(/\s+/).filter(Boolean);
            let shown = 0;
            const rows = $$('tbody tr', table);

            rows.forEach(tr => {
                const haystack = norm(tr.textContent + ' ' + (tr.dataset.search || ''));
                let ok = terms.every(t => haystack.includes(t));

                selects.forEach(sel => {
                    if (ok && sel.value !== '') ok = (tr.dataset[sel.dataset.key] || '') === sel.value;
                });

                tr.hidden = !ok;
                if (ok) shown++;
            });

            $$('[data-table-count]').filter(c => c.dataset.tableCount === input.dataset.tableFilter)
                .forEach(c => { c.textContent = shown + ' de ' + rows.length; });
        };

        input.addEventListener('input', apply);
        selects.forEach(s => s.addEventListener('change', apply));
        apply();
    });
})();

/* Foto de usuario: avisa en el navegador si pesa más de lo permitido. */
(function () {
    document.querySelectorAll('input[type="file"][data-max-bytes]').forEach(input => {
        input.addEventListener('change', () => {
            const file = input.files && input.files[0];
            if (file && file.size > Number(input.dataset.maxBytes)) {
                alert('La foto pesa ' + (file.size / 1048576).toFixed(1) + ' MB. El máximo es ' + (Number(input.dataset.maxBytes) / 1048576) + ' MB.');
                input.value = '';
            }
        });
    });
})();
