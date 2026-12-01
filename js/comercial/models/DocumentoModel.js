import { api, apiForm } from '../api.js';

/* Documentos de empresas (clientes / alianzas) y plantillas comerciales */
export class DocumentoModel {
    constructor() {
        this.documentos = [];
        this.plantillas = [];
        this.opciones = { clientes: [], alianzas: [] };
    }

    async cargar() {
        this.documentos = await api('documentos.php');
        return this.documentos;
    }

    async cargarPlantillas() {
        this.plantillas = await api('documentos.php?plantillas=1');
        return this.plantillas;
    }

    // Empresas de ambas carteras para el formulario de subida
    async cargarOpciones() {
        this.opciones = await api('reuniones.php?opciones=1');
        return this.opciones;
    }

    // Documentos de una sola empresa (para su expediente). No toca this.documentos.
    deEmpresa(tipo, id) {
        return api(`documentos.php?tipo=${encodeURIComponent(tipo)}&id=${Number(id)}`);
    }

    obtenerPlantilla(id) {
        return this.plantillas.find((p) => p.id === Number(id));
    }

    filtrarDocumentos({ texto = '', tipo = '', cartera = '' } = {}) {
        const buscar = texto.toLowerCase().trim();
        return this.documentos.filter((d) => {
            if (buscar && !`${d.nombre_archivo} ${d.empresa}`.toLowerCase().includes(buscar)) return false;
            if (tipo && d.tipo_documento !== tipo) return false;
            if (cartera && d.tipo_cartera !== cartera) return false;
            return true;
        });
    }

    filtrarPlantillas({ texto = '', categoria = '' } = {}) {
        const buscar = texto.toLowerCase().trim();
        return this.plantillas.filter((p) => {
            if (buscar && !`${p.nombre} ${p.archivo}`.toLowerCase().includes(buscar)) return false;
            if (categoria && p.categoria !== categoria) return false;
            return true;
        });
    }

    /* ---------- Escritura (los archivos viajan como FormData) ---------- */
    async subir({ tipo_cartera, id_empresa, tipo_documento, archivo }) {
        const fd = new FormData();
        fd.append('accion', 'subir_documento');
        fd.append('tipo_cartera', tipo_cartera);
        fd.append('id_empresa', id_empresa);
        fd.append('tipo_documento', tipo_documento);
        if (archivo) fd.append('archivo', archivo);
        await apiForm('documentos.php', fd);
    }

    async eliminar(id) {
        const fd = new FormData();
        fd.append('accion', 'eliminar_documento');
        fd.append('id', id);
        await apiForm('documentos.php', fd);
    }

    async guardarPlantilla({ id = null, nombre, categoria, descripcion, activo, archivo }) {
        const fd = new FormData();
        fd.append('accion', id ? 'actualizar_plantilla' : 'subir_plantilla');
        if (id) fd.append('id', id);
        fd.append('nombre', nombre);
        fd.append('categoria', categoria);
        fd.append('descripcion', descripcion || '');
        fd.append('activo', activo);
        if (archivo) fd.append('archivo', archivo);
        await apiForm('documentos.php', fd);
        await this.cargarPlantillas();
    }

    async cambiarActivo(id, activo) {
        const fd = new FormData();
        fd.append('accion', 'cambiar_activo');
        fd.append('id', id);
        fd.append('activo', activo ? 1 : 0);
        await apiForm('documentos.php', fd);
        await this.cargarPlantillas();
    }
}
