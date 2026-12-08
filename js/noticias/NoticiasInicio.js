import { pedir, esc, fechaSQL } from '../servidor.js';

/*
 * Noticias del Inicio (php/noticias/listar.php y detalle.php).
 * El servidor ya filtra: solo publicadas, vigentes y dirigidas al usuario (generales, por módulo o por rol),
 * ordenadas de la más reciente a la más antigua. Aquí solo se pintan.
 *   - La primera se muestra como noticia destacada; las demás, en lista.
 *   - Las que el usuario no ha abierto llevan la etiqueta "Nueva".
 *   - Al abrir una se muestra completa y el servidor la marca como leída.
 */

const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

export function fechaNoticia(sql) {
    const f = fechaSQL(sql);
    if (Number.isNaN(f.getTime())) return '';
    return `${f.getDate()} ${MESES[f.getMonth()]} ${f.getFullYear()}`;
}

/** Abre el modal de lectura con una noticia (sirve también para la vista previa de la administración). */
export function mostrarNoticia(n) {
    const modal = document.getElementById('noticia-modal');
    if (!modal) return;
    const img = document.getElementById('noticia-modal-imagen');
    if (n.imagen) { img.src = n.imagen; img.hidden = false; } else { img.removeAttribute('src'); img.hidden = true; }
    document.getElementById('noticia-modal-meta').innerHTML = `
        <span class="badge-light">${esc(n.destinatarios || 'General')}</span>
        <span>${esc(fechaNoticia(n.fechaPublicacion))}</span>
        ${n.autor ? `<span>· ${esc(n.autor)}</span>` : ''}`;
    document.getElementById('noticia-modal-titulo').textContent = n.titulo || '';
    const desc = document.getElementById('noticia-modal-descripcion');
    desc.textContent = n.descripcion || '';
    desc.hidden = !n.descripcion;
    // textContent + white-space: pre-wrap → respeta los saltos de línea sin interpretar HTML
    document.getElementById('noticia-modal-contenido').textContent = n.contenido || '';
    modal.classList.add('active');
}

let modalPreparado = false;
function prepararModal() {
    if (modalPreparado) return;
    modalPreparado = true;
    const modal = document.getElementById('noticia-modal');
    if (!modal) return;
    const cerrar = () => modal.classList.remove('active');
    document.getElementById('btn-cerrar-noticia')?.addEventListener('click', cerrar);
    document.getElementById('btn-cerrar-noticia-2')?.addEventListener('click', cerrar);
    modal.addEventListener('click', (e) => { if (e.target === modal) cerrar(); });
}

export class NoticiasInicio {
    constructor() {
        this.destacada = document.getElementById('noticias-destacada');
        this.lista = document.getElementById('noticias-lista');
        this.noticias = [];
        if (!this.destacada || !this.lista) return;

        prepararModal();

        // Clic en "Leer noticia" o en un elemento de la lista
        const alAbrir = (e) => {
            const el = e.target.closest('[data-noticia]');
            if (!el) return;
            e.preventDefault();
            this.abrir(Number(el.dataset.noticia));
        };
        this.destacada.addEventListener('click', alAbrir);
        this.lista.addEventListener('click', alAbrir);
        // Con teclado: Enter o Espacio sobre una noticia la abre
        this.lista.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') alAbrir(e);
        });

        this.cargar();
    }

    async cargar() {
        try {
            const data = await pedir('php/noticias/listar.php');
            this.noticias = data.noticias || [];
            this.error = null;
        } catch (error) {
            console.error('No se pudieron cargar las noticias:', error);
            this.error = error.message;
        }
        this.render();
    }

    render() {
        if (this.error && this.noticias.length === 0) {
            this.destacada.innerHTML = `<p class="inicio-vacio">No se pudieron cargar las noticias: ${esc(this.error)}</p>`;
            this.lista.innerHTML = '';
            return;
        }

        if (this.noticias.length === 0) {
            this.destacada.innerHTML = '<p class="inicio-vacio">Por ahora no hay noticias publicadas para ti.</p>';
            this.lista.innerHTML = '';
            return;
        }

        // Todas con el mismo formato: imagen a la izquierda, etiqueta de a quién va dirigida, fecha, título y descripción
        this.destacada.innerHTML = '';
        this.lista.innerHTML = this.noticias.map(n => {
            const general = (n.destinatarios || 'General') === 'General';
            return `
            <article class="noticia-fila ${general ? 'cat-general' : 'cat-dirigida'} ${n.leida ? 'leida' : ''}" data-noticia="${n.id}" tabindex="0" role="button" aria-label="Leer: ${esc(n.titulo)}">
                <div class="noticia-fila-imagen">
                    ${n.imagen
                        ? `<img src="${esc(n.imagen)}" alt="">`
                        : `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 3H4c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zM4 19V5h16v14H4zm2-12h8v6H6V7zm10 0h2v2h-2V7zm0 4h2v2h-2v-2zM6 15h12v2H6v-2z"/></svg>`}
                </div>
                <div class="noticia-fila-cuerpo">
                    <div class="noticia-fila-meta">
                        <span class="noticia-etiqueta">
                            ${general
                                ? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm6.93 6h-2.95a15.65 15.65 0 0 0-1.38-3.56A8.03 8.03 0 0 1 18.93 8zM12 4.04c.83 1.2 1.48 2.53 1.91 3.96h-3.82c.43-1.43 1.08-2.76 1.91-3.96zM4.26 14C4.1 13.36 4 12.69 4 12s.1-1.36.26-2h3.38c-.08.66-.14 1.32-.14 2s.06 1.34.14 2H4.26zm.82 2h2.95c.32 1.25.78 2.45 1.38 3.56A7.99 7.99 0 0 1 5.08 16zm2.95-8H5.08a7.99 7.99 0 0 1 4.33-3.56A15.65 15.65 0 0 0 8.03 8zM12 19.96c-.83-1.2-1.48-2.53-1.91-3.96h3.82c-.43 1.43-1.08 2.76-1.91 3.96zM14.34 14H9.66c-.09-.66-.16-1.32-.16-2s.07-1.35.16-2h4.68c.09.65.16 1.32.16 2s-.07 1.34-.16 2zm.25 5.56c.6-1.11 1.06-2.31 1.38-3.56h2.95a8.03 8.03 0 0 1-4.33 3.56zM16.36 14c.08-.66.14-1.32.14-2s-.06-1.34-.14-2h3.38c.16.64.26 1.31.26 2s-.1 1.36-.26 2h-3.38z"/></svg>'
                                : '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>'}
                            ${esc(n.destinatarios || 'General')}
                        </span>
                        ${n.leida ? '' : '<span class="noticia-nueva">Nueva</span>'}
                        <span class="noticia-fila-fecha">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 4h-1V2h-2v2H8V2H6v2H5c-1.11 0-2 .9-2 2v14c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 16H5V9h14v11z"/></svg>
                            ${esc(fechaNoticia(n.fechaPublicacion))}
                        </span>
                    </div>
                    <h4 class="noticia-fila-titulo">${esc(n.titulo)}</h4>
                    ${n.descripcion ? `<p class="noticia-fila-desc">${esc(n.descripcion)}</p>` : ''}
                    <div class="noticia-fila-pie">
                        <span class="link-red">Leer más →</span>
                        ${n.autor ? `<span class="noticia-fila-autor">Por ${esc(n.autor)}</span>` : ''}
                    </div>
                </div>
            </article>`;
        }).join('');
    }

    async abrir(id) {
        try {
            const data = await pedir(`php/noticias/detalle.php?id=${encodeURIComponent(id)}`);
            mostrarNoticia(data.noticia);
            const local = this.noticias.find(n => n.id === id);
            if (local && !local.leida) {
                local.leida = true;
                this.render();
            }
        } catch (error) {
            alert('No se pudo abrir la noticia: ' + error.message);
            this.cargar();   // pudo haberse despublicado: se actualiza la lista
        }
    }
}
