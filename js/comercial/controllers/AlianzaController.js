import { AlianzaModel } from '../models/AlianzaModel.js';
import { SeguimientoModel } from '../models/SeguimientoModel.js';
import { DocumentoModel } from '../models/DocumentoModel.js';
import { ReunionModel } from '../models/ReunionModel.js';
import { avisarDuplicado, quitarAviso } from '../../avisoDuplicado.js';
import { AlianzaView } from '../views/AlianzaView.js';
import { exportarCarteraConPlantilla, describirFiltros, fechaExcel } from '../views/util.js';

const POR_PAGINA = 8;

export class AlianzaController {
    /**
     * @param catalogos CatalogoModel ya cargado
     * @param sesion    { esAdmin, ... } usuario que usa el panel
     * @param navegar   función (vista, menu) que cambia de pantalla (viene de main-comercial.js)
     */
    constructor({ catalogos, sesion, navegar }) {
        this.model = new AlianzaModel();
        this.seguimiento = new SeguimientoModel('alianza');
        this.documentos = new DocumentoModel();
        this.reuniones = new ReunionModel();
        this.view = new AlianzaView();
        this.catalogos = catalogos;
        this.sesion = sesion;
        this.navegar = navegar;

        this.pagina = 1;
        this.editandoId = null;
        this.expedienteId = null;

        this.view.llenarCatalogos(catalogos);
        this.conectarEventos();
        this.cargar();
    }

    conectarEventos() {
        const v = this.view;
        v.alCambiarFiltros(() => { this.pagina = 1; this.refrescar(); });
        v.alLimpiarFiltros(() => { v.limpiarFiltros(); this.pagina = 1; this.refrescar(); });
        v.alClicNuevo(() => { this.editandoId = null; v.abrirModal(); });
        v.alClicExportar(() => this.exportar());
        v.alCerrarModal(() => this.cerrarModal());
        v.alGuardar(() => this.guardar());
        v.alClicTabla((accion, id) => { if (accion === 'ver') this.mostrarExpediente(id); });
        v.alVolver(() => this.volver());
        v.alEditarExpediente(() => this.editarDesdeExpediente());
        v.alEliminarExpediente(() => this.eliminar());
        v.alCambiarStatusExpediente((idStatus) => this.cambiarStatus(idStatus));
        v.alGuardarSeguimiento(() => this.guardarSeguimiento());
        v.alSubirDocumento(() => this.subirDocumento());
        v.alClicDocumentos((id) => this.eliminarDocumento(id));
    }

    async cargar() {
        try {
            await this.model.cargar();
            this.refrescar();
        } catch (error) {
            this.view.mostrarError(error.message);
        }
    }

    refrescar() {
        const filtrados = this.model.filtrar(this.view.obtenerFiltros());
        const totalPaginas = Math.max(1, Math.ceil(filtrados.length / POR_PAGINA));
        if (this.pagina > totalPaginas) this.pagina = totalPaginas;

        const inicio = (this.pagina - 1) * POR_PAGINA;
        const fin = inicio + POR_PAGINA;

        this.view.renderContadores(this.model.contarPorStatus());
        this.view.renderTabla(filtrados.slice(inicio, fin));
        this.view.renderPaginacion(
            {
                pagina: this.pagina,
                totalPaginas,
                desde: filtrados.length === 0 ? 0 : inicio + 1,
                hasta: Math.min(fin, filtrados.length),
                total: filtrados.length,
            },
            (nuevaPagina) => { this.pagina = nuevaPagina; this.refrescar(); }
        );
    }

    /* ---------- Exportar (lo que se ve con los filtros aplicados) ---------- */
    // Usa "plantillas excel/Plantilla_Exportacion_Cartera_Alianzas.xlsx" (columnas B..K de la hoja Alianzas)
    async exportar() {
        const filas = this.model.filtrar(this.view.obtenerFiltros()).map((c) => [
            c.numero_registro, fechaExcel(c.fecha), c.empresa, c.tipo || '', c.contacto_nombre || '',
            c.cargo || '', c.pais || '', c.red_social || '', c.status || '', c.intento || '',
        ]);
        if (filas.length === 0) { alert('No hay registros para exportar.'); return; }
        const f = this.view.filtros;
        try {
            await exportarCarteraConPlantilla({
                plantilla: 'Plantilla_Exportacion_Cartera_Alianzas.xlsx',
                hoja: 'Alianzas',
                nombreArchivo: 'Cartera_Alianzas',
                filas,
                alcance: describirFiltros('alianzas', [
                    ['Búsqueda', f.texto], ['País', f.pais], ['Tipo', f.tipo], ['Estado', f.status],
                    ['Intento', f.intento], ['Desde', f.desde], ['Hasta', f.hasta],
                ]),
            });
        } catch (e) {
            console.error('Error al exportar la cartera de alianzas:', e);
            alert('No se pudo generar el Excel: ' + e.message);
        }
    }

    /* ---------- Guardar (nueva o editar) ---------- */
    validar(d) {
        if (!d.empresa) return 'El nombre de la empresa es obligatorio.';
        if (!d.fecha) return 'La fecha es obligatoria.';
        return null;
    }

    /** forzar = eligió "Guardar de todos modos" en el aviso de registro duplicado. */
    async guardar(forzar = false) {
        const datos = this.view.leerFormulario();
        const error = this.validar(datos);
        if (error) { alert(error); return; }
        if (forzar) datos.guardarDuplicado = true;

        quitarAviso(this.view.modal);
        this.view.bloquearGuardar(true);
        try {
            if (this.editandoId) await this.model.actualizar(this.editandoId, datos);
            else await this.model.crear(datos);

            this.cerrarModal();
            this.pagina = 1;
            this.refrescar();

            // Si estaba abierto el expediente, se actualiza con los datos nuevos
            const abierto = this.expedienteId && this.model.obtener(this.expedienteId);
            if (abierto) this.view.renderExpediente(abierto);
        } catch (e) {
            if (!avisarDuplicado(this.view.modal, e, () => this.guardar(true))) alert('No se pudo guardar: ' + e.message);
        } finally {
            this.view.bloquearGuardar(false);
        }
    }

    cerrarModal() {
        quitarAviso(this.view.modal);
        this.view.cerrarModal();
        this.editandoId = null;
    }

    /* ---------- Expediente ---------- */
    async mostrarExpediente(id) {
        const alianza = this.model.obtener(id);
        if (!alianza) return;
        this.expedienteId = id;
        this.view.renderExpediente(alianza);
        this.view.activarPestana('general');
        this.view.renderSeguimiento([]);
        this.view.renderDocumentos([], false);
        this.view.renderReuniones([]);
        this.navegar('view-com-alianzas-expediente', 'view-com-alianzas');
        await this.cargarSeguimiento();
        await this.cargarDocumentos();
        await this.cargarReuniones();
    }

    async cargarSeguimiento() {
        try {
            this.view.renderSeguimiento(await this.seguimiento.cargar(this.expedienteId));
        } catch (e) {
            alert('No se pudo cargar el seguimiento: ' + e.message);
        }
    }

    volver() {
        this.expedienteId = null;
        this.navegar('view-com-alianzas', 'view-com-alianzas');
    }

    editarDesdeExpediente() {
        const alianza = this.model.obtener(this.expedienteId);
        if (!alianza) { alert('No se encontró la empresa.'); return; }
        this.editandoId = alianza.id;
        this.view.abrirModal(alianza);
    }

    async eliminar() {
        const alianza = this.model.obtener(this.expedienteId);
        if (!alianza) return;
        const ok = confirm(`¿Eliminar "${alianza.empresa}"?\n\nTambién se borrará su historial de seguimiento, sus documentos y sus reuniones. Esta acción no se puede deshacer.`);
        if (!ok) return;
        try {
            await this.model.eliminar(alianza.id);
            this.volver();
            this.refrescar();
        } catch (e) {
            alert('No se pudo eliminar: ' + e.message);
        }
    }

    async cambiarStatus(idStatus) {
        if (!this.expedienteId) return;
        try {
            await this.model.cambiarStatus(this.expedienteId, idStatus);
        } catch (e) {
            alert('No se pudo cambiar el estado: ' + e.message);
        }
        // En ambos casos se redibuja con el valor real que está en la BD
        const c = this.model.obtener(this.expedienteId);
        if (c) this.view.renderExpediente(c);
        this.refrescar();
    }

    /* ---------- Seguimiento ---------- */
    async guardarSeguimiento() {
        const d = this.view.leerSeguimiento();
        if (!d.comentario) { alert('Escribe el comentario de seguimiento.'); return; }

        this.view.bloquearSeguimiento(true);
        try {
            const lista = await this.seguimiento.agregar(this.expedienteId, d);
            this.view.renderSeguimiento(lista);
            this.view.limpiarSeguimiento();

            // El intento / estado de la empresa pudo cambiar: se recarga y se redibuja
            await this.model.cargar();
            const c = this.model.obtener(this.expedienteId);
            if (c) this.view.renderExpediente(c);
            this.refrescar();
        } catch (e) {
            alert('No se pudo guardar el seguimiento: ' + e.message);
        } finally {
            this.view.bloquearSeguimiento(false);
        }
    }

    /* ---------- Documentos y reuniones de la empresa ---------- */
    async cargarDocumentos() {
        try {
            this.view.renderDocumentos(await this.documentos.deEmpresa('alianza', this.expedienteId), this.sesion.esAdmin);
        } catch (e) {
            alert('No se pudieron cargar los documentos: ' + e.message);
        }
    }

    async cargarReuniones() {
        try {
            this.view.renderReuniones(await this.reuniones.porEmpresa('alianza', this.expedienteId));
        } catch (e) {
            alert('No se pudieron cargar las reuniones: ' + e.message);
        }
    }

    async subirDocumento() {
        const d = this.view.leerDocumento();
        if (!d.tipo_documento) { alert('Selecciona el tipo de documento.'); return; }
        if (!d.archivo) { alert('Selecciona un archivo.'); return; }

        this.view.bloquearDocumento(true);
        try {
            await this.documentos.subir({ tipo_cartera: 'alianza', id_empresa: this.expedienteId, ...d });
            this.view.limpiarDocumento();
            await this.cargarDocumentos();
        } catch (e) {
            alert('No se pudo subir el documento: ' + e.message);
        } finally {
            this.view.bloquearDocumento(false);
        }
    }

    async eliminarDocumento(id) {
        if (!confirm('¿Eliminar este documento? Esta acción no se puede deshacer.')) return;
        try {
            await this.documentos.eliminar(id);
            await this.cargarDocumentos();
        } catch (e) {
            alert('No se pudo eliminar: ' + e.message);
        }
    }

    /* Lo usa el Inicio para abrir el expediente de una empresa */
    async abrirExpediente(id) {
        if (!this.model.obtener(id)) await this.model.cargar();
        await this.mostrarExpediente(id);
    }
}
