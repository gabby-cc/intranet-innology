import { DocumentoModel } from '../models/DocumentoModel.js';
import { DocumentoView } from '../views/DocumentoView.js';

const POR_PAGINA = 8;

export class DocumentoController {
    /** @param sesion { esAdmin, ... } usuario que usa el panel */
    constructor({ sesion }) {
        this.model = new DocumentoModel();
        this.view = new DocumentoView();
        this.sesion = sesion;
        this.pagina = 1;
        this.plantillaEditando = null;

        this.conectarEventos();
        this.cargar();
    }

    conectarEventos() {
        const v = this.view;
        v.alCambiarFiltrosDocs(() => { this.pagina = 1; this.refrescarDocumentos(); });
        v.alLimpiarFiltrosDocs(() => { v.limpiarFiltrosDocs(); this.pagina = 1; this.refrescarDocumentos(); });
        v.alCambiarFiltrosPlant(() => this.refrescarPlantillas());
        v.alClicSubirDocumento(() => this.abrirSubirDocumento());
        v.alClicSubirPlantilla(() => { this.plantillaEditando = null; v.abrirModalPlantilla(); });
        v.alClicTablaDocs((id) => this.eliminarDocumento(id));
        v.alClicTablaPlantillas((accion, id) => this.accionPlantilla(accion, id));
        v.alCambiarTipoCartera(() => this.llenarEmpresas());
        v.alGuardarDocumento(() => this.guardarDocumento());
        v.alGuardarPlantilla(() => this.guardarPlantilla());
        v.alCerrarModales(() => v.cerrarModalDocumento(), () => { v.cerrarModalPlantilla(); this.plantillaEditando = null; });
    }

    async cargar() {
        try {
            await Promise.all([this.model.cargar(), this.model.cargarPlantillas()]);
            this.refrescarDocumentos();
            this.refrescarPlantillas();
        } catch (e) {
            this.view.mostrarErrorDocs(e.message);
        }
    }

    /* ---------- Documentos de empresas ---------- */
    refrescarDocumentos() {
        const filtrados = this.model.filtrarDocumentos(this.view.obtenerFiltrosDocs());
        const totalPaginas = Math.max(1, Math.ceil(filtrados.length / POR_PAGINA));
        if (this.pagina > totalPaginas) this.pagina = totalPaginas;
        const ini = (this.pagina - 1) * POR_PAGINA;

        this.view.renderDocumentos(filtrados.slice(ini, ini + POR_PAGINA), this.sesion.esAdmin);
        this.view.renderPaginacionDocs(
            { pagina: this.pagina, totalPaginas, desde: filtrados.length ? ini + 1 : 0, hasta: Math.min(ini + POR_PAGINA, filtrados.length), total: filtrados.length },
            (p) => { this.pagina = p; this.refrescarDocumentos(); }
        );
    }

    llenarEmpresas() {
        const tipo = $tipo(this);
        this.view.llenarEmpresas(tipo === 'alianza' ? this.model.opciones.alianzas : this.model.opciones.clientes);
    }

    async abrirSubirDocumento() {
        try { await this.model.cargarOpciones(); }
        catch (e) { alert('No se pudieron cargar las empresas: ' + e.message); return; }
        this.view.abrirModalDocumento();
        this.llenarEmpresas();
    }

    async guardarDocumento() {
        const d = this.view.leerDocumento();
        if (!d.id_empresa) { alert('Selecciona la empresa.'); return; }
        if (!d.tipo_documento) { alert('Selecciona el tipo de documento.'); return; }
        if (!d.archivo) { alert('Selecciona un archivo.'); return; }

        this.view.bloquearGuardarDocumento(true);
        try {
            await this.model.subir(d);
            this.view.cerrarModalDocumento();
            await this.model.cargar();
            this.pagina = 1;
            this.refrescarDocumentos();
        } catch (e) {
            alert('No se pudo subir el documento: ' + e.message);
        } finally {
            this.view.bloquearGuardarDocumento(false);
        }
    }

    async eliminarDocumento(id) {
        const d = this.model.documentos.find((x) => x.id === id);
        if (!d || !confirm(`¿Eliminar el documento "${d.nombre_archivo}"? Esta acción no se puede deshacer.`)) return;
        try {
            await this.model.eliminar(id);
            await this.model.cargar();
            this.refrescarDocumentos();
        } catch (e) {
            alert('No se pudo eliminar: ' + e.message);
        }
    }

    /* ---------- Plantillas ---------- */
    refrescarPlantillas() {
        this.view.renderPlantillas(this.model.filtrarPlantillas(this.view.obtenerFiltrosPlant()), this.sesion.esAdmin);
    }

    async accionPlantilla(accion, id) {
        const p = this.model.obtenerPlantilla(id);
        if (!p) return;
        if (accion === 'editar') {
            this.plantillaEditando = p;
            this.view.abrirModalPlantilla(p);
        } else if (accion === 'activo') {
            try {
                await this.model.cambiarActivo(id, !p.activo);
                this.refrescarPlantillas();
            } catch (e) {
                alert('No se pudo cambiar el estado: ' + e.message);
            }
        }
    }

    async guardarPlantilla() {
        const d = this.view.leerPlantilla();
        if (!d.nombre) { alert('El nombre de la plantilla es obligatorio.'); return; }
        if (!d.categoria) { alert('Selecciona la categoría.'); return; }
        if (!this.plantillaEditando && !d.archivo) { alert('Selecciona el archivo de la plantilla.'); return; }

        this.view.bloquearGuardarPlantilla(true);
        try {
            await this.model.guardarPlantilla({ ...d, id: this.plantillaEditando?.id ?? null });
            this.view.cerrarModalPlantilla();
            this.plantillaEditando = null;
            this.refrescarPlantillas();
        } catch (e) {
            alert('No se pudo guardar la plantilla: ' + e.message);
        } finally {
            this.view.bloquearGuardarPlantilla(false);
        }
    }
}

// Tipo de cartera elegido en el formulario de subida
function $tipo(ctrl) {
    return ctrl.view.leerDocumento().tipo_cartera;
}
