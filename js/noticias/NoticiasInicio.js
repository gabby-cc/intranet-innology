import { pedir, esc, fechaSQL } from '../servidor.js';

/*
 * Noticias del Inicio (php/noticias/listar.php y detalle.php).
 * El servidor ya filtra: solo publicadas, vigentes y dirigidas al usuario (generales, por módulo o por rol),
 * ordenadas de la más reciente a la más antigua. Aquí solo se pintan.
 *   - La primera se muestra como noticia destacada; las demás, en lista.
 *   - "Sin leer" deja solo las que el usuario no ha abierto.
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
        this.filtros = document.getElementById('noticias-filtros');
        this.noticias = [];
        this.filtro = 'todas';
        if (!this.destacada || !this.lista) return;

        prepararModal();

        this.filtros?.addEventListener('click', (e) => {
            const pill = e.target.closest('.pill[data-filtro]');
            if (!pill) return;
            this.filtros.querySelectorAll('.pill').forEach(p => p.classList.toggle('active', p === pill));
            this.filtro = pill.dataset.filtro;
            this.render();
        });

        // Clic en "Leer noticia" o en un elemento de la lista
        const alAbrir = (e) => {
            const el = e.target.closest('[data-noticia]');
            if (!el) return;
            e.preventDefault();
            this.abrir(Number(el.dataset.noticia));
        };
        this.destacada.addEventListener('click', alAbrir);
        this.lista.addEventListener('click', alAbrir);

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
            this.destacada.innerHTML = `<div class="card news-card"><p style="margin: 0;">No se pudieron cargar las noticias: ${esc(this.error)}</p></div>`;
            this.lista.innerHTML = '';
            return;
        }

        const visibles = this.filtro === 'nuevas' ? this.noticias.filter(n => !n.leida) : this.noticias;

        if (visibles.length === 0) {
            const texto = this.filtro === 'nuevas' ? 'Ya leíste todas las noticias. 🎉' : 'Por ahora no hay noticias publicadas para ti.';
            this.destacada.innerHTML = `<div class="card news-card"><p style="margin: 0;">${texto}</p></div>`;
            this.lista.innerHTML = '';
            return;
        }

        const [principal, ...resto] = visibles;
        this.destacada.innerHTML = `
            <div class="card news-card">
                ${principal.imagen ? `<img class="noticia-imagen-destacada" src="${esc(principal.imagen)}" alt="">` : ''}
                <div class="news-meta">
                    <span class="badge-light">${esc(principal.destinatarios)}</span>
                    <span>${esc(fechaNoticia(principal.fechaPublicacion))}</span>
                    ${principal.autor ? `<span>· ${esc(principal.autor)}</span>` : ''}
                    ${principal.leida ? '' : '<span class="noticia-nueva">Nueva</span>'}
                </div>
                <h3>${esc(principal.titulo)}</h3>
                <p>${esc(principal.descripcion)}</p>
                <a href="#" class="link-red" data-noticia="${principal.id}">Leer noticia →</a>
            </div>`;

        this.lista.innerHTML = resto.map(n => `
            <button type="button" class="noticia-item ${n.leida ? 'leida' : ''}" data-noticia="${n.id}">
                ${n.imagen ? `<img src="${esc(n.imagen)}" alt="">` : ''}
                <div class="noticia-item-texto">
                    <div class="noticia-item-titulo">${esc(n.titulo)}</div>
                    <div class="noticia-item-desc">${esc(n.descripcion)}</div>
                    <div class="news-meta" style="margin-top: 6px; font-size: 0.75rem;">
                        <span>${esc(fechaNoticia(n.fechaPublicacion))}</span>
                        <span>· ${esc(n.destinatarios)}</span>
                        ${n.leida ? '' : '<span class="noticia-nueva">Nueva</span>'}
                    </div>
                </div>
            </button>`).join('');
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
