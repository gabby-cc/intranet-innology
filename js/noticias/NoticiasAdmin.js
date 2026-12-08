import { pedir, esc } from '../servidor.js';
import { fechaNoticia, mostrarNoticia } from './NoticiasInicio.js';

/*
 * Pantalla "Gestión de Noticias" (solo con el módulo Noticias; el servidor también lo valida).
 *   php/noticias/gestion.php  → lista + catálogos de módulos y roles
 *   php/noticias/guardar.php  → crear / editar (multipart, con imagen) como borrador o publicada
 *   php/noticias/accion.php   → publicar, pasar a borrador o eliminar
 */

const ESTADOS = { borrador: 'Borrador', programada: 'Programada', publicada: 'Publicada', vencida: 'Vencida' };
const MAX_IMAGEN = 5 * 1024 * 1024;

/** "2026-12-07 10:30:00" → "2026-12-07T10:30" (valor de un input datetime-local) */
const aInput = (sql) => (sql ? String(sql).replace(' ', 'T').slice(0, 16) : '');

function ahoraInput() {
    const d = new Date();
    d.setMinutes(d.getMinutes() - d.getTimezoneOffset());   // hora local
    return d.toISOString().slice(0, 16);
}

export class NoticiasAdmin {
    constructor({ alCambiar } = {}) {
        this.alCambiar = alCambiar || (() => {});
        this.noticias = [];
        this.modulos = [];
        this.roles = [];
        this.quitarImagen = false;
        this.$ = (id) => document.getElementById(id);
        this.tbody = this.$('noticias-tbody');
        this.modal = this.$('noticia-form-modal');
        if (!this.tbody || !this.modal) return;

        this.$('btn-nueva-noticia')?.addEventListener('click', () => this.abrirFormulario(null));
        this.$('filtro-noticia-texto')?.addEventListener('input', () => this.render());
        this.$('filtro-noticia-estado')?.addEventListener('change', () => this.render());

        const cerrar = () => this.modal.classList.remove('active');
        this.$('btn-cerrar-noticia-form')?.addEventListener('click', cerrar);
        this.$('btn-cancelar-noticia-form')?.addEventListener('click', cerrar);
        this.$('btn-guardar-borrador-noticia')?.addEventListener('click', () => this.guardar('borrador'));
        this.$('btn-publicar-noticia')?.addEventListener('click', () => this.guardar('publicar'));

        document.querySelectorAll('input[name="noticia-audiencia"]').forEach(r =>
            r.addEventListener('change', () => this.actualizarAudiencia()));

        this.$('noticia-imagen')?.addEventListener('change', (e) => {
            const archivo = e.target.files[0];
            if (!archivo) return;
            if (!/\.(png|jpe?g)$/i.test(archivo.name)) {
                alert('La imagen debe ser .png o .jpg.');
                e.target.value = '';
                return;
            }
            if (archivo.size > MAX_IMAGEN) {
                alert('La imagen pesa más de 5 MB.');
                e.target.value = '';
                return;
            }
            this.quitarImagen = false;
            this.mostrarPreview(URL.createObjectURL(archivo));
        });
        this.$('btn-quitar-imagen-noticia')?.addEventListener('click', () => {
            this.$('noticia-imagen').value = '';
            this.quitarImagen = true;
            this.mostrarPreview(null);
        });

        this.tbody.addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-accion]');
            if (!btn) return;
            const noticia = this.noticias.find(n => n.id === Number(btn.dataset.id));
            if (noticia) this.ejecutar(btn.dataset.accion, noticia);
        });

        this.cargar();
    }

    async cargar() {
        try {
            const data = await pedir('php/noticias/gestion.php');
            this.noticias = data.noticias || [];
            this.modulos = data.modulos || [];
            this.roles = data.roles || [];
            this.error = null;
        } catch (error) {
            console.error('No se pudieron cargar las noticias:', error);
            this.error = error.message;
        }
        this.render();
    }

    render() {
        const cuenta = { publicada: 0, programada: 0, borrador: 0, vencida: 0 };
        this.noticias.forEach(n => { cuenta[n.estado] = (cuenta[n.estado] || 0) + 1; });
        this.$('noticias-total-publicadas').textContent = cuenta.publicada;
        this.$('noticias-total-programadas').textContent = cuenta.programada;
        this.$('noticias-total-borradores').textContent = cuenta.borrador;
        this.$('noticias-total-vencidas').textContent = cuenta.vencida;

        if (this.error) {
            this.tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding: 30px; color: #9CA3AF;">No se pudieron cargar las noticias: ${esc(this.error)}</td></tr>`;
            return;
        }

        const texto = (this.$('filtro-noticia-texto')?.value || '').toLowerCase().trim();
        const estado = this.$('filtro-noticia-estado')?.value || 'todos';
        const filas = this.noticias.filter(n =>
            (estado === 'todos' || n.estado === estado) &&
            (texto === '' || n.titulo.toLowerCase().includes(texto) || n.descripcion.toLowerCase().includes(texto)));

        if (filas.length === 0) {
            this.tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding: 30px; color: #9CA3AF;">${this.noticias.length === 0 ? 'Aún no hay noticias. Crea la primera con “+ Nueva noticia”.' : 'No hay noticias con esos filtros.'}</td></tr>`;
            return;
        }

        this.tbody.innerHTML = filas.map(n => `
            <tr>
                <td style="max-width: 320px;">
                    <strong>${esc(n.titulo)}</strong>
                    <div style="font-size: 0.8rem; color: #6B7280; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">${esc(n.descripcion || 'Sin descripción')}</div>
                    <div style="font-size: 0.75rem; color: #9CA3AF;">${n.autor ? 'Por ' + esc(n.autor) : ''}${n.imagen ? ' · con imagen' : ''}</div>
                </td>
                <td style="font-size: 0.85rem;">${esc(n.destinatarios)}</td>
                <td style="font-size: 0.85rem; white-space: nowrap;">
                    ${esc(fechaNoticia(n.fechaPublicacion))} ${esc(String(n.fechaPublicacion).slice(11, 16))}
                    ${n.fechaExpiracion ? `<div style="font-size: 0.75rem; color: #9CA3AF;">hasta ${esc(fechaNoticia(n.fechaExpiracion))}</div>` : ''}
                </td>
                <td><span class="badge-status ${esc(n.estado)}">${esc(ESTADOS[n.estado] || n.estado)}</span></td>
                <td style="text-align: center;">${n.lecturas}</td>
                <td>
                    <div class="noticias-acciones">
                        <button type="button" class="btn-secondary" data-accion="ver" data-id="${n.id}">Ver</button>
                        <button type="button" class="btn-secondary" data-accion="editar" data-id="${n.id}">Editar</button>
                        ${n.estatus === 'publicada'
                            ? `<button type="button" class="btn-secondary" data-accion="borrador" data-id="${n.id}">Pasar a borrador</button>`
                            : `<button type="button" class="btn-secondary" data-accion="publicar" data-id="${n.id}">Publicar</button>`}
                        <button type="button" class="btn-secondary btn-eliminar-noticia" data-accion="eliminar" data-id="${n.id}">Eliminar</button>
                    </div>
                </td>
            </tr>`).join('');
    }

    async ejecutar(accion, n) {
        if (accion === 'ver') { mostrarNoticia(n); return; }
        if (accion === 'editar') { this.abrirFormulario(n); return; }
        if (accion === 'eliminar' && !confirm(`¿Eliminar la noticia "${n.titulo}"? Dejará de mostrarse en el Inicio.`)) return;
        if (accion === 'borrador' && !confirm(`¿Pasar "${n.titulo}" a borrador? Dejará de mostrarse en el Inicio.`)) return;
        try {
            await pedir('php/noticias/accion.php', { method: 'POST', body: { id: n.id, accion } });
        } catch (error) {
            alert('No se pudo completar la acción: ' + error.message);
            return;
        }
        await this.cargar();
        this.alCambiar();
    }

    // ---------- Formulario ----------
    pintarChecks(contenedorId, nombre, lista, elegidos) {
        const ids = new Set(elegidos.map(e => e.id));
        this.$(contenedorId).innerHTML = lista.length === 0
            ? '<span style="color: #9CA3AF; font-size: 0.85rem;">Sin opciones registradas</span>'
            : lista.map(o => `<label class="noticia-check"><input type="checkbox" name="${nombre}" value="${o.id}" ${ids.has(o.id) ? 'checked' : ''}> ${esc(o.nombre)}</label>`).join('');
    }

    actualizarAudiencia() {
        const especifica = document.querySelector('input[name="noticia-audiencia"]:checked')?.value === 'especifica';
        this.$('noticia-destinatarios').hidden = !especifica;
    }

    mostrarPreview(url) {
        const img = this.$('noticia-imagen-preview');
        if (url) { img.src = url; img.hidden = false; } else { img.removeAttribute('src'); img.hidden = true; }
        this.$('btn-quitar-imagen-noticia').hidden = !url;
    }

    abrirFormulario(n) {
        this.$('noticia-form-titulo').textContent = n ? 'Editar noticia' : 'Nueva noticia';
        this.$('noticia-id').value = n ? n.id : '';
        this.$('noticia-titulo').value = n ? n.titulo : '';
        this.$('noticia-descripcion').value = n ? n.descripcion : '';
        this.$('noticia-contenido').value = n ? n.contenido : '';
        this.$('noticia-fecha-publicacion').value = n ? aInput(n.fechaPublicacion) : ahoraInput();
        this.$('noticia-fecha-expiracion').value = n ? aInput(n.fechaExpiracion) : '';
        this.$('noticia-imagen').value = '';
        this.quitarImagen = false;
        this.mostrarPreview(n?.imagen || null);

        const general = !n || n.esGeneral;
        document.querySelectorAll('input[name="noticia-audiencia"]').forEach(r => {
            r.checked = r.value === (general ? 'general' : 'especifica');
        });
        this.pintarChecks('noticia-modulos', 'noticia-modulo', this.modulos, n?.modulos || []);
        this.pintarChecks('noticia-roles', 'noticia-rol', this.roles, n?.roles || []);
        this.actualizarAudiencia();

        // Una noticia ya publicada se guarda con "Guardar cambios" (sigue publicada)
        this.$('btn-publicar-noticia').textContent = n && n.estatus === 'publicada' ? 'Guardar y mantener publicada' : 'Publicar';
        this.$('btn-guardar-borrador-noticia').textContent = n && n.estatus === 'publicada' ? 'Pasar a borrador' : 'Guardar borrador';

        this.modal.classList.add('active');
        this.$('noticia-titulo').focus();
    }

    async guardar(accion) {
        const titulo = this.$('noticia-titulo').value.trim();
        const descripcion = this.$('noticia-descripcion').value.trim();
        const contenido = this.$('noticia-contenido').value.trim();
        const pub = this.$('noticia-fecha-publicacion').value;
        const exp = this.$('noticia-fecha-expiracion').value;
        const general = document.querySelector('input[name="noticia-audiencia"]:checked')?.value !== 'especifica';
        const modulos = [...document.querySelectorAll('input[name="noticia-modulo"]:checked')].map(c => c.value);
        const roles = [...document.querySelectorAll('input[name="noticia-rol"]:checked')].map(c => c.value);

        // Las mismas reglas las valida guardar.php
        if (titulo === '') { alert('Escribe el título de la noticia.'); return; }
        if (accion === 'publicar' && (descripcion === '' || contenido === '')) {
            alert('Para publicar, escribe la descripción y el contenido.');
            return;
        }
        if (exp && pub && exp <= pub) { alert('La fecha "Visible hasta" debe ser posterior a la de publicación.'); return; }
        if (!general && modulos.length === 0 && roles.length === 0) {
            alert('Elige al menos un módulo o un rol, o marca la noticia como General.');
            return;
        }

        const fd = new FormData();
        fd.append('id', this.$('noticia-id').value);
        fd.append('accion', accion);
        fd.append('titulo', titulo);
        fd.append('descripcion', descripcion);
        fd.append('contenido', contenido);
        fd.append('fecha_publicacion', pub);
        fd.append('fecha_expiracion', exp);
        fd.append('es_general', general ? '1' : '0');
        if (!general) {
            modulos.forEach(m => fd.append('modulos[]', m));
            roles.forEach(r => fd.append('roles[]', r));
        }
        const archivo = this.$('noticia-imagen').files[0];
        if (archivo) fd.append('imagen', archivo);
        if (this.quitarImagen) fd.append('quitar_imagen', '1');

        const botones = [this.$('btn-publicar-noticia'), this.$('btn-guardar-borrador-noticia')];
        botones.forEach(b => { b.disabled = true; });
        try {
            await pedir('php/noticias/guardar.php', { formData: fd });
        } catch (error) {
            alert('No se pudo guardar la noticia: ' + error.message);
            return;
        } finally {
            botones.forEach(b => { b.disabled = false; });
        }
        this.modal.classList.remove('active');
        await this.cargar();
        this.alCambiar();
    }
}
