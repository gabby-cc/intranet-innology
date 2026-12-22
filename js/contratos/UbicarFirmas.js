/*
 * Ubicar dentro del PDF del contrato dónde van la firma del cliente, la firma de Innology y la fecha.
 *
 * Muestra las páginas con pdf.js (js/vendor/pdfjs), busca solo los lugares (los textos «EL CLIENTE», «EL PRESTADOR»…
 * y «el día ____ de ______ de 20__») y deja moverlos, cambiarlos de tamaño, dibujarlos de nuevo o quitarlos.
 * Las medidas se manejan en fracción de la página (0 a 1, desde arriba a la izquierda), igual que php/contratos/ubicacion.php.
 *
 * abrir() devuelve una promesa: { accion: 'guardar', campos } · { accion: 'sinFirmas' } · null (canceló).
 */

export const CAMPOS_FIRMA = [
    { id: 'firma_cliente', nombre: 'Firma del cliente', color: '#2563EB', ancho: 190, alto: 58 },
    { id: 'firma_innology', nombre: 'Firma de Innology', color: '#C8102E', ancho: 190, alto: 58 },
    { id: 'fecha', nombre: 'Fecha', color: '#047857', ancho: 170, alto: 15 },
];

// Textos de la línea de firma de cada parte (un renglón que solo dice eso)
const ETIQUETA_CLIENTE = /^(?:(?:el|la)\s+)?(?:cliente|contratante)$/i;
// (no incluye cargos como «Consultor», que suelen ir debajo del nombre y bajarían el recuadro)
const ETIQUETA_INNOLOGY = /^(?:(?:el|la)\s+)?(?:prestador(?:a)?|proveedor(?:a)?|empresa|contratista)(?:\s+de(?:\s+los)?\s+servicios)?$|^innology(?:\s+services)?(?:,?\s+s\.?a\.?\s+de\s+c\.?v\.?)?$/i;
// "el día ____ de ______________ de 20____" → se toma desde la primera raya hasta la última
const LINEA_FECHA = /d[ií]a\s*(_{2,}\s*de(?:l\s+mes\s+de)?\s*_{2,}\s*del?\s*(?:20)?_{2,})/i;

let cargaPdfjs = null;
function pdfjs() {
    cargaPdfjs ??= import('../vendor/pdfjs/pdf.min.js').then((m) => {
        m.GlobalWorkerOptions.workerSrc = new URL('../vendor/pdfjs/pdf.worker.min.js', import.meta.url).href;
        return m;
    });
    return cargaPdfjs;
}

const limitar = (v, min, max) => Math.min(Math.max(v, min), max);
const $ = (id) => document.getElementById(id);

export class UbicarFirmas {
    constructor() {
        this.modal = $('ubicar-modal');
        this.paginas = $('ubicar-paginas');
        this.campos = {};
        this.activo = null;          // campo que se va a dibujar con el siguiente arrastre
        this.tamPaginas = {};        // página → { w, h } en puntos
        this.resolver = null;
        if (!this.modal) return;

        const cerrar = () => this.terminar(null);
        $('btn-cerrar-ubicar')?.addEventListener('click', cerrar);
        $('btn-ubicar-cancelar')?.addEventListener('click', cerrar);
        $('btn-ubicar-sin')?.addEventListener('click', () => this.terminar({ accion: 'sinFirmas' }));
        $('btn-ubicar-guardar')?.addEventListener('click', () => this.guardar());
        $('btn-ubicar-buscar')?.addEventListener('click', () => this.buscar(true));
        $('ubicar-campos')?.addEventListener('click', (e) => {
            const quitar = e.target.closest('[data-quitar-campo]');
            if (quitar) { delete this.campos[quitar.dataset.quitarCampo]; this.pintarTodo(); return; }
            const boton = e.target.closest('[data-elegir]');
            if (!boton) return;
            this.activo = this.activo === boton.dataset.elegir ? null : boton.dataset.elegir;
            this.pintarBotones();
            this.aviso(this.activo
                ? `Arrastra sobre la página para dibujar el recuadro de «${CAMPOS_FIRMA.find(c => c.id === this.activo).nombre}» (o haz clic donde va).`
                : 'Arrastra los recuadros para moverlos; la esquina de abajo a la derecha cambia su tamaño.');
        });
        this.conectarArrastre();
    }

    /**
     * @param url     PDF del contrato (php/contratos/archivo.php?id=…&ver=1)
     * @param campos  ubicación guardada (o {} para buscarla sola)
     * @param modo    'editar' (Guardar) | 'enviar' (Guardar y enviar / Enviar sin firmas en el contrato)
     */
    abrir({ url, campos = {}, modo = 'editar', folio = '' }) {
        this.campos = structuredClone(campos || {});
        this.activo = null;
        this.tamPaginas = {};
        $('ubicar-folio').textContent = folio;
        $('btn-ubicar-guardar').textContent = modo === 'enviar' ? 'Guardar y enviar' : 'Guardar';
        $('btn-ubicar-sin').style.display = modo === 'enviar' ? '' : 'none';
        this.modal.classList.add('active');
        this.cargar(url, Object.keys(this.campos).length === 0);
        return new Promise((resolver) => { this.resolver = resolver; });
    }

    terminar(resultado) {
        this.modal.classList.remove('active');
        this.paginas.innerHTML = '';
        this.pdf?.destroy();
        this.pdf = null;
        const resolver = this.resolver;
        this.resolver = null;
        resolver?.(resultado);
    }

    guardar() {
        const faltan = CAMPOS_FIRMA.filter(c => !this.campos[c.id]).map(c => c.nombre);
        if (faltan.length > 0 && !confirm(`No colocaste: ${faltan.join(', ')}.\n`
            + 'Lo que falte no aparecerá dentro del contrato (las firmas siempre van en la hoja de firmas al final). ¿Continuar así?')) return;
        this.terminar({ accion: 'guardar', campos: structuredClone(this.campos) });
    }

    aviso(texto, error = false) {
        const el = $('ubicar-aviso');
        if (!el) return;
        el.textContent = texto;
        el.style.color = error ? '#B91C1C' : '#374151';
    }

    /* ------------------------------------------------------------ páginas */

    async cargar(url, buscarSolo) {
        this.paginas.innerHTML = '<p style="text-align: center; color: #6B7280; padding: 40px;">Cargando el PDF…</p>';
        this.pintarBotones();
        this.aviso('Cargando el PDF…');
        try {
            const lib = await pdfjs();
            this.lib = lib;
            this.pdf = await lib.getDocument({ url, withCredentials: true }).promise;
            this.paginas.innerHTML = '';
            const ancho = Math.min(this.paginas.clientWidth - 32, 820);
            for (let n = 1; n <= this.pdf.numPages; n++) {
                if (!this.pdf) return;   // se cerró mientras cargaba
                const pagina = await this.pdf.getPage(n);
                const base = pagina.getViewport({ scale: 1 });
                this.tamPaginas[n] = { w: base.width, h: base.height };
                const vista = pagina.getViewport({ scale: ancho / base.width });
                const caja = document.createElement('div');
                caja.className = 'uf-pagina';
                caja.dataset.pagina = n;
                caja.style.cssText = `position: relative; width: ${vista.width}px; height: ${vista.height}px; margin: 0 auto 6px; background: #FFFFFF; box-shadow: 0 1px 4px rgba(0,0,0,.18); user-select: none;`;
                const canvas = document.createElement('canvas');
                const densidad = window.devicePixelRatio || 1;
                canvas.width = Math.round(vista.width * densidad);
                canvas.height = Math.round(vista.height * densidad);
                canvas.style.cssText = 'width: 100%; height: 100%; display: block;';
                caja.appendChild(canvas);
                const numero = document.createElement('div');
                numero.textContent = `Página ${n} de ${this.pdf.numPages}`;
                numero.style.cssText = 'text-align: center; font-size: 0.78rem; color: #6B7280; margin: 0 0 14px;';
                this.paginas.append(caja, numero);
                await pagina.render({ canvasContext: canvas.getContext('2d'), viewport: vista, transform: densidad !== 1 ? [densidad, 0, 0, densidad, 0, 0] : null }).promise;
                this.pintarTodo();
            }
            if (buscarSolo) await this.buscar(false);
            else this.aviso('Esta es la ubicación guardada. Arrastra los recuadros para moverlos; la esquina de abajo a la derecha cambia su tamaño.');
        } catch (error) {
            console.error(error);
            this.paginas.innerHTML = '';
            this.aviso('No se pudo mostrar el PDF: ' + (error?.message || error) + '. Puedes continuar sin firmas dentro del contrato.', true);
        }
    }

    /** Busca los lugares en el texto del PDF. Con $reemplazar, cambia también los que ya estaban puestos. */
    async buscar(reemplazar) {
        if (!this.pdf) return;
        this.aviso('Buscando dónde van las firmas y la fecha…');
        let encontrados;
        try {
            encontrados = await this.detectar();
        } catch (error) {
            console.error(error);
            encontrados = {};
        }
        for (const [campo, u] of Object.entries(encontrados)) {
            if (reemplazar || !this.campos[campo]) this.campos[campo] = u;
        }
        this.pintarTodo();
        const nombres = CAMPOS_FIRMA.filter(c => encontrados[c.id]).map(c => c.nombre.toLowerCase());
        const faltan = CAMPOS_FIRMA.filter(c => !this.campos[c.id]).map(c => `«${c.nombre}»`);
        this.aviso((nombres.length > 0 ? `Se encontró dónde va: ${nombres.join(', ')}. Revisa que estén en su lugar.` : 'No se encontraron los lugares en el texto del PDF.')
            + (faltan.length > 0 ? ` Para colocar ${faltan.join(', ')}, elígelo arriba y arrastra sobre la página.` : ' Puedes moverlos o cambiar su tamaño.'));
    }

    async detectar() {
        const res = {};
        const medir = document.createElement('canvas').getContext('2d');
        // De la última página a la primera: las firmas suelen ir al final
        for (let n = this.pdf.numPages; n >= 1 && Object.keys(res).length < 3; n--) {
            const pagina = await this.pdf.getPage(n);
            const vista = pagina.getViewport({ scale: 1 });
            const texto = await pagina.getTextContent();
            const items = texto.items.filter(i => typeof i.str === 'string' && i.str.trim() !== '').map((i) => {
                const t = this.lib.Util.transform(vista.transform, i.transform);
                const alto = Math.hypot(t[2], t[3]) || Math.abs(i.height) || 10;
                return { str: i.str, x: t[4], base: t[5], alto, ancho: i.width, familia: texto.styles[i.fontName]?.fontFamily || 'sans-serif' };
            });
            const fraccion = (x, y, w, h) => {
                const ancho = limitar(w, 20, vista.width);
                const alto = limitar(h, 8, vista.height);
                const x0 = limitar(x, 0, vista.width - ancho);
                const y0 = limitar(y, 0, vista.height - alto);
                return { pagina: n, x: x0 / vista.width, y: y0 / vista.height, ancho: ancho / vista.width, alto: alto / vista.height };
            };

            // Firmas: el recuadro va arriba del texto de la línea de firma ("EL CLIENTE", "EL PRESTADOR"…), centrado
            const firmaSobre = (regla, campo) => {
                if (res[campo]) return;
                const etiqueta = items.filter(i => regla.test(i.str.trim().replace(/[“”"«»:]/g, '').replace(/\s+/g, ' ')))
                    .sort((a, b) => b.base - a.base)[0];
                if (!etiqueta) return;
                const tope = etiqueta.base - etiqueta.alto;
                const ancho = limitar(etiqueta.ancho * 2.6, 150, 230);
                res[campo] = fraccion(etiqueta.x + etiqueta.ancho / 2 - ancho / 2, tope - 8 - 56, ancho, 56);
            };
            firmaSobre(ETIQUETA_CLIENTE, 'firma_cliente');
            firmaSobre(ETIQUETA_INNOLOGY, 'firma_innology');

            // Fecha: se arma cada renglón (pedazos con la misma altura) y se busca "día ____ de ____ de 20__"
            if (!res.fecha) {
                const renglones = [];
                for (const i of [...items].sort((a, b) => a.base - b.base || a.x - b.x)) {
                    const r = renglones.find(r => Math.abs(r.base - i.base) < i.alto * 0.5);
                    if (r) r.items.push(i); else renglones.push({ base: i.base, alto: i.alto, items: [i] });
                }
                for (const r of renglones.reverse()) {
                    r.items.sort((a, b) => a.x - b.x);
                    let linea = '';
                    const tramos = [];
                    let fin = null;
                    for (const i of r.items) {
                        if (fin !== null && i.x - fin > 1 && !/\s$/.test(linea) && !/^\s/.test(i.str)) linea += ' ';
                        tramos.push({ ...i, desde: linea.length });
                        linea += i.str;
                        fin = i.x + i.ancho;
                    }
                    const m = LINEA_FECHA.exec(linea);
                    if (!m) continue;
                    const inicio = m.index + m[0].indexOf(m[1]);
                    const xEn = (pos) => {
                        const t = tramos.filter(t => t.desde <= pos).at(-1);
                        if (!t) return tramos[0].x;
                        medir.font = `${t.alto}px ${t.familia}`;
                        const total = medir.measureText(t.str).width || 1;
                        const parte = medir.measureText(t.str.slice(0, Math.min(pos - t.desde, t.str.length))).width;
                        return t.x + t.ancho * (parte / total);
                    };
                    const x0 = xEn(inicio);
                    const x1 = xEn(inicio + m[1].length);
                    res.fecha = fraccion(x0 - 1, r.base - r.alto * 0.95, x1 - x0 + 2, r.alto * 1.3);
                    break;
                }
            }
        }
        return res;
    }

    /* ------------------------------------------------------------ recuadros */

    pintarTodo() {
        this.paginas.querySelectorAll('.uf-caja').forEach(c => c.remove());
        for (const c of CAMPOS_FIRMA) {
            const u = this.campos[c.id];
            const pagina = u && this.paginas.querySelector(`.uf-pagina[data-pagina="${u.pagina}"]`);
            if (!pagina) continue;
            const caja = document.createElement('div');
            caja.className = 'uf-caja';
            caja.dataset.campo = c.id;
            caja.style.cssText = `position: absolute; box-sizing: border-box; border: 2px solid ${c.color}; background: ${c.color}1F; border-radius: 4px; cursor: move; touch-action: none;`;
            caja.innerHTML = `
                <span style="position: absolute; left: -2px; bottom: 100%; margin-bottom: 2px; background: ${c.color}; color: #FFFFFF; font-size: 11px; padding: 1px 6px; border-radius: 4px; white-space: nowrap; pointer-events: none;">${c.nombre}</span>
                <button type="button" data-quitar-caja title="Quitar «${c.nombre}»" aria-label="Quitar ${c.nombre}" style="position: absolute; right: -10px; top: -10px; width: 20px; height: 20px; border-radius: 50%; border: none; background: ${c.color}; color: #FFFFFF; font-size: 13px; line-height: 20px; padding: 0; cursor: pointer;">×</button>
                <span data-tirador title="Cambiar tamaño" style="position: absolute; right: -7px; bottom: -7px; width: 12px; height: 12px; background: #FFFFFF; border: 2px solid ${c.color}; border-radius: 3px; cursor: nwse-resize;"></span>`;
            this.colocar(caja, u);
            pagina.appendChild(caja);
        }
        this.pintarBotones();
    }

    colocar(caja, u) {
        caja.style.left = `${u.x * 100}%`;
        caja.style.top = `${u.y * 100}%`;
        caja.style.width = `${u.ancho * 100}%`;
        caja.style.height = `${u.alto * 100}%`;
    }

    pintarBotones() {
        const barra = $('ubicar-campos');
        if (!barra) return;
        barra.innerHTML = CAMPOS_FIRMA.map((c) => {
            const u = this.campos[c.id];
            const activo = this.activo === c.id;
            return `
                <span style="display: inline-flex; align-items: center; gap: 6px; border: 2px solid ${activo ? c.color : '#E5E7EB'}; background: ${activo ? c.color + '14' : '#FFFFFF'}; border-radius: 8px; padding: 4px 6px 4px 10px;">
                    <button type="button" data-elegir="${c.id}" style="border: none; background: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; font-size: 0.85rem; padding: 2px 0; color: #111827;">
                        <span style="width: 10px; height: 10px; border-radius: 50%; background: ${c.color};"></span>
                        <strong>${c.nombre}</strong>
                        <span style="color: ${u ? '#047857' : '#9CA3AF'};">${u ? `pág. ${u.pagina}` : 'sin colocar'}</span>
                    </button>
                    ${u ? `<button type="button" data-quitar-campo="${c.id}" title="Quitar" style="border: none; background: none; cursor: pointer; color: #9CA3AF; font-size: 0.8rem; padding: 2px 4px;">Quitar</button>` : ''}
                </span>`;
        }).join('');
        this.paginas.querySelectorAll('.uf-pagina').forEach(p => {
            p.style.cursor = this.activo ? 'crosshair' : '';
            p.style.touchAction = this.activo ? 'none' : '';
        });
    }

    /** Mover, cambiar de tamaño y dibujar recuadros (mouse, dedo o lápiz). */
    conectarArrastre() {
        let arrastre = null;
        const punto = (pagina, e) => {
            const r = pagina.getBoundingClientRect();
            return { fx: limitar((e.clientX - r.left) / r.width, 0, 1), fy: limitar((e.clientY - r.top) / r.height, 0, 1) };
        };
        this.paginas.addEventListener('click', (e) => {
            const quitar = e.target.closest('[data-quitar-caja]');
            if (!quitar) return;
            delete this.campos[quitar.closest('.uf-caja').dataset.campo];
            this.pintarTodo();
        });
        this.paginas.addEventListener('pointerdown', (e) => {
            const pagina = e.target.closest('.uf-pagina');
            if (!pagina || e.target.closest('[data-quitar-caja]') || e.button > 0) return;
            const caja = e.target.closest('.uf-caja');
            const p = punto(pagina, e);
            if (caja) {
                const campo = caja.dataset.campo;
                arrastre = { modo: e.target.closest('[data-tirador]') ? 'tamano' : 'mover', campo, pagina, p, u: { ...this.campos[campo] } };
            } else if (this.activo) {
                const campo = this.activo;
                this.campos[campo] = { pagina: Number(pagina.dataset.pagina), x: p.fx, y: p.fy, ancho: 0, alto: 0 };
                arrastre = { modo: 'dibujar', campo, pagina, p };
                this.pintarTodo();
            } else {
                return;
            }
            e.preventDefault();
            pagina.setPointerCapture(e.pointerId);
        });
        this.paginas.addEventListener('pointermove', (e) => {
            if (!arrastre) return;
            e.preventDefault();
            const p = punto(arrastre.pagina, e);
            const dx = p.fx - arrastre.p.fx;
            const dy = p.fy - arrastre.p.fy;
            const u = this.campos[arrastre.campo];
            if (arrastre.modo === 'mover') {
                u.x = limitar(arrastre.u.x + dx, 0, 1 - u.ancho);
                u.y = limitar(arrastre.u.y + dy, 0, 1 - u.alto);
            } else if (arrastre.modo === 'tamano') {
                u.ancho = limitar(arrastre.u.ancho + dx, 0.03, 1 - u.x);
                u.alto = limitar(arrastre.u.alto + dy, 0.012, 1 - u.y);
            } else {
                u.x = Math.min(arrastre.p.fx, p.fx);
                u.y = Math.min(arrastre.p.fy, p.fy);
                u.ancho = Math.abs(dx);
                u.alto = Math.abs(dy);
            }
            const caja = arrastre.pagina.querySelector(`.uf-caja[data-campo="${arrastre.campo}"]`);
            if (caja) this.colocar(caja, u);
        });
        const soltar = () => {
            if (!arrastre) return;
            if (arrastre.modo === 'dibujar') {
                const u = this.campos[arrastre.campo];
                if (u.ancho < 0.03 || u.alto < 0.012) {
                    // Fue un clic: recuadro del tamaño de siempre, centrado donde se hizo clic
                    const tam = this.tamPaginas[u.pagina] || { w: 612, h: 792 };
                    const def = CAMPOS_FIRMA.find(c => c.id === arrastre.campo);
                    u.ancho = Math.min(def.ancho / tam.w, 1);
                    u.alto = Math.min(def.alto / tam.h, 1);
                    u.x = limitar(arrastre.p.fx - u.ancho / 2, 0, 1 - u.ancho);
                    u.y = limitar(arrastre.p.fy - u.alto / 2, 0, 1 - u.alto);
                }
                this.activo = null;
                this.aviso('Listo. Arrastra los recuadros para moverlos; la esquina de abajo a la derecha cambia su tamaño.');
            }
            arrastre = null;
            this.pintarTodo();
        };
        this.paginas.addEventListener('pointerup', soltar);
        this.paginas.addEventListener('pointercancel', soltar);
    }
}
